<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inova\NovaRewrite\Rules\Wordlists;
use Inova\NovaRewrite\Support\ContentConfig;
use RuntimeException;

/**
 * 统一 AI 网关客户端（OpenAI chat/completions 协议，json_object 输出）。
 * 默认接入 Magpie 网关；所有参数经 ContentConfig 3 层读取（后台 DB -> .env -> 包默认）。
 */
class AiClient
{
    public const COOLDOWN_KEY = 'nova_rewrite:ai:cooldown';

    public const TRANSPORT_COOLDOWN_KEY = 'nova_rewrite:ai:transport_cooldown';

    private const STAGE_TIMEOUTS = [
        'metadata' => 60,
        'planning' => 60,
        'extraction' => 120,
        'verification' => 120,
    ];

    public ?array $lastUsage = null;

    public function __construct(
        private readonly ?ContentConfig $config = null,
    ) {}

    public function coolingDown(): bool
    {
        return Cache::has(self::COOLDOWN_KEY) || Cache::has(self::TRANSPORT_COOLDOWN_KEY);
    }

    public function enabled(): bool
    {
        $cfg = $this->config();

        return (bool) $cfg->get('gateway.enabled', true) && filled($cfg->get('gateway.api_key'));
    }

    /** @return array<string, mixed> */
    public function json(string $instructions, array $input, int $maxTokens = 8000, ?string $model = null, ?string $stage = null): array
    {
        $cfg = $this->config();
        throw_unless($this->enabled(), RuntimeException::class, 'AI 网关未启用或未配置 API Key（请在 .env 中配置 REWRITE_API_KEY）。');

        $resolvedModel = filled($model) ? (string) $model : (string) $cfg->get('gateway.model', 'rewrite-default');
        $cooldownMinutes = max(1, (int) $cfg->get('gateway.cooldown_minutes', 15));
        $timeout = self::STAGE_TIMEOUTS[$stage ?? ''] ?? (int) $cfg->get('gateway.timeout', 120);
        $started = hrtime(true);
        $httpStatus = null;
        $requestId = null;
        $failure = null;

        try {
            $response = $this->request($instructions, $input, $maxTokens, $resolvedModel, $stage, $timeout);
            $httpStatus = $response->status();
            $rawReqId = $response->header('x-request-id');
            $requestId = $rawReqId !== '' ? preg_replace('/[^A-Za-z0-9._:-]/', '', substr($rawReqId, 0, 80)) : null;

            $payload = $response->json() ?? [];
            $this->lastUsage = $payload['usage'] ?? null;

            $this->assertNotStructuredRefusal($payload);
            $text = $this->outputText($payload);
            $this->assertNotRefusal($text);

            return self::decodeJsonObject($text);
        } catch (RequestException $e) {
            $httpStatus = $e->response->status();
            $failure = 'http_'.$httpStatus;
            if ($httpStatus === 429) {
                Cache::put(self::COOLDOWN_KEY, true, now()->addMinutes($cooldownMinutes));
            } elseif ($httpStatus >= 500) {
                Cache::add(self::TRANSPORT_COOLDOWN_KEY, true, now()->addSeconds(120));
            }
            throw $e;
        } catch (ConnectionException $e) {
            $failure = 'connection';
            Cache::add(self::TRANSPORT_COOLDOWN_KEY, true, now()->addSeconds(120));
            throw $e;
        } catch (RuntimeException $e) {
            $failure = 'invalid_output';
            throw $e;
        } finally {
            $elapsedMs = (int) round((hrtime(true) - $started) / 1_000_000);
            Log::info('nova_rewrite.ai_call', [
                'stage' => $stage,
                'model' => $resolvedModel,
                'elapsed_ms' => $elapsedMs,
                'timeout_seconds' => $timeout,
                'http_status' => $httpStatus,
                'request_id' => $requestId,
                'prompt_tokens' => $this->lastUsage['prompt_tokens'] ?? null,
                'cached_tokens' => $this->lastUsage['prompt_tokens_details']['cached_tokens'] ?? null,
                'completion_tokens' => $this->lastUsage['completion_tokens'] ?? null,
                'failure' => $failure,
            ]);
        }
    }

    /**
     * 容错解析 JSON 对象：剥离首尾代码块，必要时截取最外层 {...}。
     *
     * @return array<string, mixed>
     */
    public static function decodeJsonObject(string $text): array
    {
        $cleaned = preg_replace('/^```[a-z]*\s*|\s*```$/i', '', trim($text));
        $data = json_decode((string) $cleaned, true);
        if (! is_array($data) && preg_match('/\{.*\}/s', (string) $cleaned, $m)) {
            $data = json_decode($m[0], true);
        }

        throw_unless(is_array($data), RuntimeException::class, 'AI 返回的不是合法 JSON：'.Str::limit((string) $cleaned, 200));

        return $data;
    }

    /**
     * 按调用阶段返回分阶段采样参数，打破全链路单一低温导致的句法收敛。
     *
     * @return array<string, float>
     */
    public function samplingFor(?string $stage): array
    {
        $cfg = $this->config();

        return match ($stage) {
            'extraction', 'planning', 'verification' => ['temperature' => (float) $cfg->get('gateway.sampling.extraction.temperature', 0.2)],
            'revision', 'metadata' => ['temperature' => (float) $cfg->get('gateway.sampling.revision.temperature', 0.35)],
            'generation' => array_filter([
                'temperature' => (float) $cfg->get('gateway.sampling.generation.temperature', 0.55),
                'frequency_penalty' => (float) $cfg->get('gateway.sampling.generation.frequency_penalty', 0.15),
            ], fn (float $v, string $k) => $k !== 'frequency_penalty' || $v > 0.0, ARRAY_FILTER_USE_BOTH),
            default => [],
        };
    }

    private function assertNotStructuredRefusal(array $payload): void
    {
        $msgRefusal = $payload['choices'][0]['message']['refusal'] ?? null;
        if (filled($msgRefusal)) {
            throw new RuntimeException('AI 返回结构化拒答：'.Str::limit((string) $msgRefusal, 160));
        }
        foreach ($payload['output'] ?? [] as $item) {
            foreach ($item['content'] ?? [] as $content) {
                if (($content['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('AI 返回结构化拒答：'.Str::limit((string) ($content['refusal'] ?? ''), 160));
                }
            }
        }
    }

    private function assertNotRefusal(string $text): void
    {
        $clean = mb_strtolower(str_replace('’', "'", html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)));
        foreach (Wordlists::REFUSAL_MARKERS as $marker) {
            if (str_contains($clean, $marker)) {
                throw new RuntimeException('AI 返回拒答文本：'.Str::limit($text, 160));
            }
        }
    }

    private function request(string $instructions, array $input, int $maxTokens, string $model, ?string $stage, int $timeout): Response
    {
        $cfg = $this->config();
        $body = array_merge([
            'model' => $model,
            'response_format' => ['type' => 'json_object'],
            'max_tokens' => $maxTokens,
            'messages' => [
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            ],
        ], $this->samplingFor($stage));

        return Http::withToken((string) $cfg->get('gateway.api_key'))
            ->acceptJson()
            ->connectTimeout((int) $cfg->get('gateway.connect_timeout', 15))
            ->timeout($timeout)
            ->retry(
                (int) $cfg->get('gateway.retry_times', 1),
                (int) $cfg->get('gateway.retry_sleep_ms', 5000),
                fn ($e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                throw: true
            )
            ->post((string) $cfg->get('gateway.url'), $body)
            ->throw();
    }

    private function outputText(array $response): string
    {
        if (isset($response['choices'][0]['message']['content'])) {
            return (string) $response['choices'][0]['message']['content'];
        }

        foreach ($response['output'] ?? [] as $item) {
            foreach ($item['content'] ?? [] as $content) {
                if (($content['type'] ?? null) === 'output_text') {
                    return (string) ($content['text'] ?? '');
                }
            }
        }

        return '';
    }

    private function config(): ContentConfig
    {
        return $this->config ?? app(ContentConfig::class);
    }
}
