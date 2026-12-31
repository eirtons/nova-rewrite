<?php

namespace Inova\NovaRewrite\Collect;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 通用 HTTPS 安全抓取器（去业务耦合，保留白名单校验、SSRF 防护、429 冷却、大小上限与动态 UA）。
 */
class Fetch
{
    public static function resolve(string $base, string $ref): string
    {
        $url = UriResolver::resolve(new Uri($base), new Uri(trim($ref)))->withFragment('');
        $params = explode('&', $url->getQuery());

        return (string) $url->withQuery(implode('&', array_filter($params, fn ($p) => ! preg_match('/^(utm_[^=]*|gclid|fbclid)=/i', $p))));
    }

    public static function domain(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /** @param  list<string>  $domains */
    public static function validate(string $url, array $domains): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        throw_unless(
            filter_var($url, FILTER_VALIDATE_URL)
                && str_starts_with($url, 'https://')
                && ! parse_url($url, PHP_URL_USER)
                && ! parse_url($url, PHP_URL_PORT)
                && in_array(self::domain($url), $domains, true)
                && ! filter_var($host, FILTER_VALIDATE_IP),
            RuntimeException::class,
            '仅允许指定的 HTTPS 公共站点'
        );

        return $host;
    }

    public static function retryDelay(?string $wait): int
    {
        $seconds = is_numeric($wait) ? (int) $wait : (int) strtotime((string) $wait) - now()->timestamp;

        return min(604800, max(900, $seconds));
    }

    public static function coolingDown(string $url): bool
    {
        return Cache::has('nova_rewrite:source_cooldown:'.self::domain($url));
    }

    /** 并发采集与单次请求共享域名冷却。 */
    public static function recordRateLimit(string $url, ?string $retryAfter): void
    {
        Cache::put('nova_rewrite:source_cooldown:'.self::domain($url), true, self::retryDelay($retryAfter));
    }

    public static function userAgent(): string
    {
        $base = rtrim((string) config('app.url'), '/');

        return preg_match('~^https?://[^/]+~i', $base) === 1
            ? 'NovaRewrite/1.0 (+'.$base.')'
            : 'NovaRewrite/1.0';
    }

    /**
     * 通用并发批量抓取（curl_multi）：统一处理协议白名单、8MB 体积上限、代理与分批并发。
     * 适用于 RSS 批量预取与短摘要原文批量抽取，免除各宿主重复维护 curl_multi 样板。
     *
     * @param  array<int, string>  $urls
     * @param  array{
     *   concurrency?: int,
     *   timeout?: int,
     *   connect_timeout?: int,
     *   max_bytes?: int,
     *   max_redirects?: int,
     *   user_agent?: ?string,
     *   headers?: list<string>,
     *   proxy?: string,
     *   select_timeout?: float,
     * }  $options
     * @return array<string, array{ok: bool, status: int, body: string, error: string}>
     */
    public static function getBatch(array $urls, array $options = []): array
    {
        $urls = array_values(array_unique(array_filter(array_map('strval', $urls))));
        if ($urls === []) {
            return [];
        }

        $concurrency = max(1, (int) ($options['concurrency'] ?? 10));
        $timeout = max(1, (int) ($options['timeout'] ?? 20));
        $connectTimeout = max(1, (int) ($options['connect_timeout'] ?? 8));
        $maxBytes = max(1024, (int) ($options['max_bytes'] ?? 8 * 1024 * 1024));
        $maxRedirects = max(0, (int) ($options['max_redirects'] ?? 5));
        $userAgent = trim((string) ($options['user_agent'] ?? '')) ?: static::userAgent();
        $proxy = trim((string) ($options['proxy'] ?? ''));
        $selectTimeout = max(0.05, (float) ($options['select_timeout'] ?? 0.5));
        $headers = $options['headers'] ?? [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9',
            'Accept-Encoding: gzip, deflate',
            'Cache-Control: no-cache',
        ];

        $results = [];
        foreach (array_chunk($urls, $concurrency) as $batch) {
            $mh = curl_multi_init();
            $handles = [];

            $retryAfter = [];
            foreach ($batch as $url) {
                if (self::coolingDown($url)) {
                    $results[$url] = self::limitedResponse();
                    continue;
                }
                $ch = self::buildCurlHandle($url, $timeout, $connectTimeout, $maxBytes, $maxRedirects, $userAgent, $headers, $proxy, $retryAfter[$url]);
                curl_multi_add_handle($mh, $ch);
                $handles[$url] = $ch;
            }

            do {
                $status = curl_multi_exec($mh, $active);
                if ($active) {
                    curl_multi_select($mh, $selectTimeout);
                }
            } while ($active && $status === CURLM_OK);

            foreach ($handles as $url => $ch) {
                $body = curl_multi_getcontent($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                if ($httpCode === 429) {
                    self::recordRateLimit($url, $retryAfter[$url]);
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);

                if ($httpCode === 200 && is_string($body) && $body !== '') {
                    $results[$url] = [
                        'ok' => true,
                        'status' => $httpCode,
                        'body' => $body,
                        'error' => '',
                    ];
                } else {
                    $results[$url] = [
                        'ok' => false,
                        'status' => $httpCode,
                        'body' => '',
                        'error' => $curlError ?: "HTTP {$httpCode}",
                    ];
                }
            }

            curl_multi_close($mh);
        }

        return $results;
    }

    /**
     * 通用单链接重试抓取（适用于 RSS feed 拉取与不可达状态判定），与 getBatch 共用 cURL 配置构建。
     *
     * @param  array{
     *   max_retries?: int,
     *   timeout?: int,
     *   connect_timeout?: int,
     *   max_bytes?: int,
     *   max_redirects?: int,
     *   user_agent?: ?string,
     *   headers?: list<string>,
     *   proxy?: string,
     *   retry_sleep?: bool,
     * }  $options
     * @return array{ok: bool, status: int, body: string, error: string, unreachable: bool}
     */
    public static function getWithRetry(string $url, array $options = []): array
    {
        $maxRetries = max(1, (int) ($options['max_retries'] ?? 2));
        $timeout = max(1, (int) ($options['timeout'] ?? 20));
        $connectTimeout = max(1, (int) ($options['connect_timeout'] ?? 8));
        $maxBytes = max(1024, (int) ($options['max_bytes'] ?? 8 * 1024 * 1024));
        $maxRedirects = max(0, (int) ($options['max_redirects'] ?? 5));
        $userAgent = trim((string) ($options['user_agent'] ?? '')) ?: static::userAgent();
        $proxy = trim((string) ($options['proxy'] ?? ''));
        $retrySleep = (bool) ($options['retry_sleep'] ?? ! app()->runningUnitTests());
        $headers = $options['headers'] ?? [
            'Accept: application/rss+xml, application/xml, text/xml, application/atom+xml, */*',
            'Accept-Language: en-US,en;q=0.9',
            'Accept-Encoding: gzip, deflate',
            'Cache-Control: no-cache',
        ];

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            if (self::coolingDown($url)) {
                return self::limitedResponse() + ['unreachable' => false];
            }
            if ($attempt > 1 && $retrySleep) {
                sleep((int) pow(2, $attempt - 1));
            }

            $ch = self::buildCurlHandle($url, $timeout, $connectTimeout, $maxBytes, $maxRedirects, $userAgent, $headers, $proxy, $retryAfter);
            $response = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);
            curl_close($ch);

            if ($httpCode === 429) {
                self::recordRateLimit($url, $retryAfter);

                return self::limitedResponse() + ['unreachable' => false];
            }

            if ($response !== false && $httpCode === 200) {
                return [
                    'ok' => true,
                    'status' => 200,
                    'body' => (string) $response,
                    'error' => '',
                    'unreachable' => false,
                ];
            }

            if ($response === false) {
                $error = "cURL error [{$curlErrno}]: {$curlError}";
                if (in_array($curlErrno, [7, 28, 35, 52, 56], true) && $attempt < $maxRetries) {
                    continue;
                }

                return [
                    'ok' => false,
                    'status' => 0,
                    'body' => '',
                    'error' => $error,
                    'unreachable' => false,
                ];
            }

            $error = "HTTP {$httpCode}";
            if (($httpCode >= 500 || $httpCode === 403) && $attempt < $maxRetries) {
                continue;
            }

            return [
                'ok' => false,
                'status' => $httpCode,
                'body' => '',
                'error' => $error,
                'unreachable' => in_array($httpCode, [403, 404, 410], true),
            ];
        }
    }

    private static function limitedResponse(): array
    {
        return ['ok' => false, 'status' => 429, 'body' => '', 'error' => 'HTTP 429'];
    }

    /**
     * @param  list<string>  $headers
     */
    private static function buildCurlHandle(
        string $url,
        int $timeout,
        int $connectTimeout,
        int $maxBytes,
        int $maxRedirects,
        string $userAgent,
        array $headers,
        string $proxy,
        ?string &$retryAfter,
    ): \CurlHandle {
        $retryAfter = null;
        $ch = curl_init();
        $curlOpts = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $maxRedirects > 0,
            CURLOPT_MAXREDIRS => $maxRedirects,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $retryAfter = null;
                } elseif (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = trim(substr($line, 12));
                }

                return strlen($line);
            },
            CURLOPT_ENCODING => '',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static fn ($res, int $dlTotal, int $dlNow): int => ($dlNow > $maxBytes || $dlTotal > $maxBytes) ? 1 : 0,
        ];
        if ($proxy !== '') {
            $curlOpts[CURLOPT_PROXY] = $proxy;
        }
        curl_setopt_array($ch, $curlOpts);

        return $ch;
    }

    /** @param  list<string>  $domains */
    public function get(string $url, array $domains, int $max = 5500000): string
    {
        for ($i = 0; $i < 4; $i++) {
            $host = self::validate($url, $domains);
            throw_if(self::coolingDown($url), RuntimeException::class, '来源限流，等待重试');

            $options = [
                'on_headers' => function ($response) use ($max): void {
                    $length = $response->getHeaderLine('Content-Length');
                    if (is_numeric($length) && (int) $length > $max) {
                        throw new RuntimeException('响应过大');
                    }
                },
                'progress' => function ($total, $downloaded) use ($max): void {
                    if (max($total, $downloaded) > $max) {
                        throw new RuntimeException('响应过大');
                    }
                },
            ];

            if (! app()->runningUnitTests()) {
                $ip = gethostbyname($host);
                throw_unless(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE), RuntimeException::class, '非公网来源或域名不可解析');
                $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:443:{$ip}"], CURLOPT_PROXY => ''];
                if (! Cache::add('nova_rewrite:source_limit:'.$host, 1, 2)) {
                    sleep(2);
                }
            }

            $r = $this->sendWithHttp2Fallback($url, $options);

            if ($r->status() === 429) {
                self::recordRateLimit($url, $r->header('Retry-After'));
            }
            if ($r->redirect() && $r->header('Location')) {
                $url = static::resolve($url, $r->header('Location'));

                continue;
            }
            $r->throw();
            throw_unless($r->ok() && strlen($r->body()) <= $max, RuntimeException::class, '正文不可用');

            return $r->body();
        }

        throw new RuntimeException('超出跳转限制');
    }

    /**
     * 发送请求并在命中 HTTP/2 断流（cURL 56 / 92）时自动降级 HTTP/1.1 重试一次。
     *
     * @param  array<string, mixed>  $options
     */
    private function sendWithHttp2Fallback(string $url, array $options): \Illuminate\Http\Client\Response
    {
        try {
            return Http::withUserAgent(static::userAgent())
                ->withoutRedirecting()
                ->withOptions($options)
                ->connectTimeout(5)
                ->timeout(18)
                ->retry(
                    2,
                    app()->runningUnitTests() ? 0 : 2000,
                    fn ($e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && $e->response->serverError()),
                    throw: false
                )
                ->get($url);
        } catch (ConnectionException $e) {
            if (! preg_match('/cURL error (?:56|92)|HTTP\/2/i', $e->getMessage())) {
                throw $e;
            }
            $options['curl'] = ($options['curl'] ?? []) + [CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1];

            return Http::withUserAgent(static::userAgent())
                ->withoutRedirecting()
                ->withOptions($options)
                ->connectTimeout(5)
                ->timeout(18)
                ->get($url);
        }
    }
}
