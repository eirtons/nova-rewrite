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

    public static function userAgent(): string
    {
        $base = rtrim((string) config('app.url'), '/');

        return preg_match('~^https?://[^/]+~i', $base) === 1
            ? 'NovaRewrite/1.0 (+'.$base.')'
            : 'NovaRewrite/1.0';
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
                Cache::put('nova_rewrite:source_cooldown:'.self::domain($url), true, self::retryDelay($r->header('Retry-After')));
            }
            if ($r->redirect() && $r->header('Location')) {
                $url = self::resolve($url, $r->header('Location'));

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
            return Http::withUserAgent(self::userAgent())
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

            return Http::withUserAgent(self::userAgent())
                ->withoutRedirecting()
                ->withOptions($options)
                ->connectTimeout(5)
                ->timeout(18)
                ->get($url);
        }
    }
}
