<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class GatewayRequest
{
    public readonly string $format;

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
            if ($cacheKey !== null && parse_url($this->url, PHP_URL_HOST) === 'api.openai.com') {
                $body['prompt_cache_key'] = $cacheKey;
            }
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];
        $body[$responses ? 'input' : 'messages'] = $messages;

        return self::post($request, $this->url, $body);
    }

    public static function encode(array $input): string
    {
        return json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** 同一路由组可能切到只接受默认采样的模型。仅在明确拒绝参数时重发一次。 */
    public static function post(PendingRequest $request, string $url, array $body): Response
    {
        try {
            $response = $request->post($url, $body);
        } catch (RequestException $e) {
            // Laravel 配置了多次 retry 时，非重试类 400 也会直接抛异常。
            $response = $e->response;
            if ($response->status() !== 400) {
                throw $e;
            }
        }

        if ($response->status() !== 400 || (! isset($body['messages']) && ! isset($body['input']))
            || isset($body['system']) || ! array_intersect_key($body, array_flip(['temperature', 'frequency_penalty']))) {
            return $response;
        }

        $message = $response->json('error.message') ?? $response->json('message') ?? $response->json('error');
        if (! is_string($message)
            || ! preg_match('/\b(temperature|frequency_penalty)\b/i', $message)
            || ! preg_match('/unsupported (value|parameter)|does not support|not supported|only the default|omit the listed fields/i', $message)) {
            return $response;
        }

        unset($body['temperature'], $body['frequency_penalty']);

        return (clone $request)->retry(1, 0)->post($url, $body);
    }

    /** 只记录固定模板指纹、阶段和计数，不记录输入或正文。 */
    public static function metrics(string $system, ?string $stage, ?int $input, ?int $cached, array $issues = []): array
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
            'phase' => match ($stage) {
                'rewrite_all' => 'generation',
                'revise', 'revision_patch' => 'revision',
                default => $stage,
            },
            'prompt_version' => substr(hash('sha256', $system), 0, 16),
            'prefix_hash' => substr(hash('sha256', substr($system, 0, 4096)), 0, 16),
            'uncached_tokens' => $input !== null && $cached !== null ? max(0, $input - $cached) : null,
            'issue_codes' => array_values(array_unique($codes)),
        ];
    }
}
