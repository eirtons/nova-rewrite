<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class GatewayRequest
{
    public readonly string $format;

    /** @var array{system_bytes: int, user_bytes: int, payload_bytes: int, cache_key_sent: bool}|null */
    public ?array $lastRequestMeta = null;

    public function __construct(
        private readonly string $url,
        private readonly string $key,
        private readonly string $model,
    ) {
        $this->format = match (true) {
            str_contains($url, '/v1/messages') => 'anthropic',
            str_contains($url, '/responses') => 'openai-responses',
            default => 'openai-chat',
        };
    }

    public function http(int $timeout, int $connectTimeout): PendingRequest
    {
        return Http::withToken($this->key)->acceptJson()->connectTimeout($connectTimeout)->timeout($timeout);
    }

    public function send(
        PendingRequest $request, ?string $system, string $prompt, array $sampling,
        ?int $maxTokens = null, bool $jsonMode = true, ?string $cacheKey = null,
    ): Response {
        $this->lastRequestMeta = null;
        $body = ['model' => $this->model];
        $responses = $this->format === 'openai-responses';
        if ($maxTokens !== null) {
            $body[$responses ? 'max_output_tokens' : 'max_tokens'] = $maxTokens;
        }
        if ($this->format === 'openai-chat') {
            $body += $sampling;
        } elseif (isset($sampling['temperature'])) {
            $body['temperature'] = $sampling['temperature'];
        }

        $messages = [];
        $cacheKeySent = false;
        if ($this->format === 'anthropic') {
            if ($system !== null) {
                $body['system'] = [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]];
            }
        } else {
            if ($system !== null) {
                $messages[] = ['role' => 'system', 'content' => $system];
            }
            if ($jsonMode) {
                $json = ['type' => 'json_object'];
                $body[$responses ? 'text' : 'response_format'] = $responses ? ['format' => $json] : $json;
            }
            if ($cacheKey !== null && $cacheKey !== '') {
                $body['prompt_cache_key'] = substr($cacheKey, 0, 64);
                $cacheKeySent = true;
            }
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];
        $body[$responses ? 'input' : 'messages'] = $messages;

        $this->lastRequestMeta = [
            'system_bytes' => strlen((string) $system),
            'user_bytes' => strlen($prompt),
            'payload_bytes' => strlen(self::encode($body)),
            'cache_key_sent' => $cacheKeySent,
        ];

        return self::post($request, $this->url, $body);
    }

    public static function encode(array $input): string
    {
        return json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** 同一路由组可能切到只接受默认采样的模型。仅在明确拒绝采样参数时重发一次，保护 429 与非参数 400 语义。 */
    public static function post(PendingRequest $request, string $url, array $body): Response
    {
        try {
            $response = $request->post($url, $body);
        } catch (RequestException $e) {
            // Laravel 配置了多次 retry 时，非重试类 400 也会直接抛异常；429/5xx 等非 400 状态原样上抛。
            if ($e->response->status() !== 400) {
                throw $e;
            }
            $response = $e->response;
        }

        if ($response->status() !== 400 || (! isset($body['messages']) && ! isset($body['input']))
            || isset($body['system']) || ! array_intersect_key($body, array_flip(['temperature', 'frequency_penalty', 'prompt_cache_key']))) {
            return $response;
        }

        $message = $response->json('error.message') ?? $response->json('message') ?? $response->json('error');
        if (! is_string($message)
            || ! preg_match('/\b(temperature|frequency_penalty|prompt_cache_key)\b/i', $message)
            || ! preg_match('/unsupported (value|parameter)|does not support|not supported|only the default|omit the listed fields|unexpected keyword argument|extra inputs are not permitted/i', $message)) {
            return $response;
        }

        if (preg_match('/\bprompt_cache_key\b/i', $message)) {
            unset($body['prompt_cache_key']);
        }
        if (preg_match('/\b(temperature|frequency_penalty)\b/i', $message)) {
            unset($body['temperature'], $body['frequency_penalty']);
        }

        // 重发严格限制为单次（retry(1, 0) 覆盖上层 retry 配置），即使重发遇到 429/5xx/400 也直接返回给调用方处理。
        return (clone $request)->retry(1, 0)->post($url, $body);
    }

    /**
     * 只记录固定模板分层指纹、阶段、字节长度和计数，不记录任何输入、正文或密钥。
     *
     * @param  array{user_bytes?: int|null, payload_bytes?: int|null, cache_key_sent?: bool|null}  $extra
     */
    public static function metrics(string $system, ?string $stage, ?int $input, ?int $cached, array $issues = [], array $extra = []): array
    {
        $codes = [];
        foreach ($issues as $issue) {
            $code = is_array($issue) ? ($issue['code'] ?? $issue['rule'] ?? null) : null;
            if (is_string($code) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code)) {
                $codes[] = $code;
            }
        }

        return [
            'project' => config('nova-rewrite.project'),
            'stage' => $stage,
            'phase' => match ($stage) {
                'rewrite_all' => 'generation',
                'revise', 'revision_patch' => 'revision',
                default => $stage,
            },
            'prompt_version' => substr(hash('sha256', $system), 0, 16),
            'prefix_hash' => substr(hash('sha256', substr($system, 0, 4096)), 0, 16),
            'prefix_hashes' => self::prefixHashes($system),
            'system_bytes' => strlen($system),
            'user_bytes' => isset($extra['user_bytes']) ? (int) $extra['user_bytes'] : null,
            'payload_bytes' => isset($extra['payload_bytes']) ? (int) $extra['payload_bytes'] : null,
            'cache_key_sent' => array_key_exists('cache_key_sent', $extra) ? (bool) $extra['cache_key_sent'] : null,
            'uncached_tokens' => $input !== null && $cached !== null ? max(0, $input - $cached) : null,
            'issue_codes' => array_values(array_unique($codes)),
        ];
    }

    /**
     * 为 OpenAI / Magpie 网关生成稳定的 prompt_cache_key：
     * 长共享前缀（>= 5120 字节）按前 5120 字节指纹跨项目归组并分片到 4 个固定桶，兼顾缓存命中与 Codex 账号池均衡；
     * 短模板按阶段与完整哈希稳定复用。
     */
    public static function resolveCacheKey(
        string $system,
        ?string $stage = null,
        ?string $project = null,
        ?string $shardSeed = null,
        int $shards = 4,
    ): string {
        $sharedWindow = 5120;
        if (strlen($system) >= $sharedWindow) {
            $prefixId = substr(hash('sha256', substr($system, 0, $sharedWindow)), 0, 12);
            $rawSeed = trim((string) ($shardSeed ?? config('app.url', '')));
            if ($rawSeed === '' || in_array($rawSeed, ['http://localhost', 'https://localhost', 'http://127.0.0.1'], true)) {
                $rawSeed = trim((string) ($project ?: config('app.name', 'default')));
            }
            $shard = $shards > 1 ? abs(crc32($rawSeed !== '' ? $rawSeed : 'default')) % $shards : 0;

            return "nr-{$prefixId}-s{$shard}";
        }

        $shortId = substr(hash('sha256', $system), 0, 12);
        $stageSlug = preg_replace('/[^a-z0-9_-]/i', '', (string) ($stage ?: 'call')) ?: 'call';
        $projSlug = preg_replace('/[^a-z0-9_-]/i', '', (string) ($project ?? ''));

        return substr($projSlug !== '' ? "nr-{$projSlug}-{$stageSlug}-{$shortId}" : "nr-{$stageSlug}-{$shortId}", 0, 64);
    }

    /** @return array<string, string> */
    public static function prefixHashes(string $system): array
    {
        $hashes = [];
        foreach ([2048, 4096, 6144, 8192, 16384] as $bytes) {
            $hashes[(string) $bytes] = substr(hash('sha256', substr($system, 0, $bytes)), 0, 16);
        }

        return $hashes;
    }
}
