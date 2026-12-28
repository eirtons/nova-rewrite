<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inova\NovaRewrite\Rules\Wordlists;
use Inova\NovaRewrite\Support\ContentConfig;
use RuntimeException;

/**
 * 统一 AI 网关客户端，支持 Chat Completions、Responses 和 Anthropic Messages。
 * 默认接入 Magpie 网关；所有参数经 ContentConfig 读取（后台 DB -> config/nova-rewrite.php）。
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
        return $this->runJson($instructions, $input, $maxTokens, $model, $stage, false);
    }

    /** 遵守站点冷却和超时，不重试网络故障，不透传模型原文。 */
    public function jsonOnce(string $instructions, array $input, int $maxTokens = 8000, string $stage = 'generation'): array
    {
        return $this->runJson($instructions, $input, $maxTokens, null, $stage, true);
    }

    private function runJson(string $instructions, array $input, int $maxTokens, ?string $model, ?string $stage, bool $singleAttempt): array
    {
        $this->lastUsage = null;
        $cfg = $this->config();
        throw_unless($this->enabled(), RuntimeException::class, 'AI 网关未启用或未配置 API Key（请在 .env 中配置 REWRITE_API_KEY）。');

        $resolvedModel = filled($model)
            ? (string) $model
            : ($stage === 'extraction' && filled($cfg->get('gateway.extract_model'))
                ? (string) $cfg->get('gateway.extract_model')
                : (string) $cfg->get('gateway.model', 'rewrite-default'));
        $gateway = new GatewayRequest((string) $cfg->get('gateway.url'), (string) $cfg->get('gateway.api_key'), $resolvedModel);
        $timeout = (int) $cfg->get('gateway.timeout', 120);
        $connect = (int) $cfg->get('gateway.connect_timeout', 15);
        $timeout = $singleAttempt ? max(15, $timeout) : (self::STAGE_TIMEOUTS[$stage ?? ''] ?? $timeout);
        $started = hrtime(true);
        $response = null;
        $failure = null;
        $cooldown = 0;

        try {
            if ($singleAttempt && $this->coolingDown()) {
                $failure = 'cooldown';
                throw new RuntimeException('AI 网关冷却中，请稍后重试');
            }
            $sampling = $this->samplingFor($stage);
            if ($singleAttempt) {
                $sampling['temperature'] ??= 0.3;
                $request = $gateway->http($timeout, max(5, $connect))->truncateExceptionsAt(0);
            } else {
                $request = $gateway->http($timeout, $connect)->retry(
                    (int) $cfg->get('gateway.retry_times', 1),
                    (int) $cfg->get('gateway.retry_sleep_ms', 5000),
                    fn ($e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                    throw: true
                );
            }
            $response = $gateway->send($request, $instructions, GatewayRequest::encode($input), $sampling, $maxTokens)->throw();
            $payload = $response->json();
            if ($singleAttempt && ! is_array($payload)) {
                $failure = 'invalid_json';
                throw new RuntimeException('AI 返回的不是 JSON');
            }

            $text = $this->read($response, $gateway->format);
            try {
                $this->assertNotStructuredRefusal(is_array($payload) ? $payload : []);
                $this->assertNotRefusal($text);
            } catch (RuntimeException $e) {
                $failure = 'refusal';
                throw $singleAttempt ? new RuntimeException('AI 拒绝了生成请求') : $e;
            }
            try {
                return self::decodeJsonObject($text);
            } catch (RuntimeException $e) {
                $failure = 'invalid_json';
                throw $singleAttempt ? new RuntimeException('AI 返回的不是 JSON') : $e;
            }
        } catch (RequestException $e) {
            $response = $e->response;
            $status = $response->status();
            $failure = match (true) {
                $status === 429 => 'rate_limit',
                in_array($status, [401, 403], true) => 'authentication',
                $status >= 500 => 'upstream',
                default => 'http_client',
            };
            if ($status === 429) {
                $cooldown = max(1, (int) $cfg->get('gateway.cooldown_minutes', 15)) * 60;
                Cache::put(self::COOLDOWN_KEY, true, now()->addSeconds($cooldown));
            } elseif ($status >= 500) {
                $cooldown = 120;
                Cache::add(self::TRANSPORT_COOLDOWN_KEY, true, now()->addSeconds($cooldown));
            }
            throw $e;
        } catch (ConnectionException $e) {
            $failure = match (true) {
                str_contains($e->getMessage(), 'SSL connection timeout') => 'tls_timeout',
                str_contains($e->getMessage(), 'cURL error 28') => 'timeout',
                default => 'connection',
            };
            $cooldown = 120;
            Cache::add(self::TRANSPORT_COOLDOWN_KEY, true, now()->addSeconds($cooldown));
            throw $e;
        } finally {
            $requestId = $response?->header('x-request-id') ?: $response?->header('request-id') ?: $response?->json('request_id');
            $inputTokens = $this->lastUsage['input_tokens'] ?? null;
            $cached = $this->lastUsage['cached_tokens'] ?? null;
            $output = $this->lastUsage['output_tokens'] ?? null;
            $context = [
                'stage' => $stage,
                'model' => $resolvedModel,
                'elapsed_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
                'timeout_seconds' => $timeout,
                'http_status' => $response?->status(),
                'request_id' => is_string($requestId) && preg_match('/^[a-zA-Z0-9._:-]{1,200}$/D', $requestId) ? $requestId : null,
                'prompt_tokens' => $inputTokens,
                'cached_tokens' => $cached,
                'completion_tokens' => $output,
                'failure' => $failure,
                'cooldown_seconds' => $cooldown,
            ] + GatewayRequest::metrics($instructions, $stage, $inputTokens, $cached, (array) ($input['issues'] ?? []));
            if ($singleAttempt) {
                $context += ['input' => $inputTokens ?? 0, 'cached' => $cached ?? 0, 'output' => $output ?? 0];
            }
            Log::log($failure === null ? 'info' : 'warning', 'nova_rewrite.ai_call', $context);
        }
    }

    /**
     * 容错解析 JSON 对象：剥离首尾代码块与非法控制字符，修复尾逗号，必要时截取最外层 {...}。
     * 失败时带上 json_last_error_msg() 与长度诊断，便于快速定位模型畸形输出。
     *
     * @return array<string, mixed>
     */
    public static function decodeJsonObject(string $text): array
    {
        $cleaned = trim((string) preg_replace('/^```[a-z]*\s*|\s*```$/i', '', trim($text)));
        $cleaned = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $cleaned);

        $tryDecode = static function (string $json): ?array {
            $data = json_decode($json, true);
            if (is_array($data)) {
                return $data;
            }
            // 移除对象/数组闭合前的尾逗号（常见模型 JSON 小毛病）
            $noTrailing = (string) preg_replace('/,\s*([}\]])/', '$1', $json);
            if ($noTrailing !== $json) {
                $data = json_decode($noTrailing, true);
                if (is_array($data)) {
                    return $data;
                }
            }

            return null;
        };

        if (($data = $tryDecode($cleaned)) !== null) {
            return $data;
        }

        if (preg_match('/\{.*\}/s', $cleaned, $m) && ($data = $tryDecode($m[0])) !== null) {
            return $data;
        }

        // 兜底：若存在裸换行/制表符落在 JSON 字符串字面量内（CTRL_CHAR），转义后再试一次
        if (json_last_error() === JSON_ERROR_CTRL_CHAR) {
            $escaped = str_replace(["\r\n", "\r", "\n", "\t"], ['\\n', '\\n', '\\n', '\\t'], $m[0] ?? $cleaned);
            if (($data = $tryDecode($escaped)) !== null) {
                return $data;
            }
        }

        $reason = json_last_error_msg();
        $len = mb_strlen($cleaned);
        $tail = mb_substr($cleaned, max(0, $len - 120));

        throw new RuntimeException(sprintf(
            'AI 返回的不是合法 JSON（%s, len=%d）：%s … %s',
            $reason,
            $len,
            Str::limit($cleaned, 160),
            $tail
        ));
    }

    /** 容错提取字符串字段，防模型偶发把标量返回成数组导致类型错误 */
    public static function extractStringField(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item) && trim($item) !== '') {
                    return trim($item);
                }
            }
        }

        return '';
    }

    /** 在 HTML 段落/标题闭合边界处安全截断长文，避免切断标签 */
    public static function truncateAtParagraph(string $content, int $maxLength): string
    {
        if (mb_strlen($content, 'UTF-8') <= $maxLength) {
            return $content;
        }

        $truncated = mb_substr($content, 0, $maxLength, 'UTF-8');
        $positions = array_filter([
            strrpos($truncated, '</p>'),
            strrpos($truncated, '</div>'),
            strrpos($truncated, '</h1>'),
            strrpos($truncated, '</h2>'),
            strrpos($truncated, '</h3>'),
        ], static fn ($pos) => $pos !== false);

        if ($positions !== []) {
            $gtPos = strpos($truncated, '>', max($positions));
            if ($gtPos !== false) {
                return substr($truncated, 0, $gtPos + 1);
            }
        }

        return $truncated;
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
            'extraction', 'planning', 'verification', 'competition' => ['temperature' => (float) $cfg->get('gateway.sampling.extraction.temperature', 0.2)],
            'revision', 'revision_patch', 'revise', 'metadata' => ['temperature' => (float) $cfg->get('gateway.sampling.revision.temperature', 0.35)],
            'generation', 'rewrite_all' => array_filter([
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

    /** 读取非流式 JSON 或 SSE，输出用量统一为输入、缓存输入和输出。 */
    public function read(Response $response, string $format): string
    {
        $payload = $response->json();
        $this->lastUsage = $this->normalizeUsage($payload['usage'] ?? null, $format);

        return is_array($payload)
            ? $this->outputText($payload, $format)
            : $this->parseSseText($response->body(), $format);
    }

    /** @return array<string, mixed>|null */
    private function normalizeUsage(mixed $usage, string $format): ?array
    {
        if (! is_array($usage)) {
            return null;
        }

        if ($format === 'openai-chat' && ! isset($usage['prompt_tokens']) && isset($usage['input_tokens'])) {
            $format = 'openai-responses';
        }

        return match ($format) {
            'anthropic' => [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0),
                'cached_tokens' => (int) ($usage['cache_read_input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            ],
            'openai-responses' => [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'cached_tokens' => (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            ],
            default => [
                'input_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'cached_tokens' => (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            ],
        };
    }

    private function outputText(array $response, string $format = 'openai-chat'): string
    {
        if ($format === 'anthropic' && is_array($response['content'] ?? null)) {
            $parts = [];
            foreach ($response['content'] as $item) {
                if (($item['type'] ?? '') === 'text' && is_string($item['text'] ?? null)) {
                    $parts[] = $item['text'];
                }
            }

            return implode('', $parts);
        }

        if (isset($response['choices'][0]['message']['content'])) {
            return (string) $response['choices'][0]['message']['content'];
        }

        if (is_string($response['output_text'] ?? null) && $response['output_text'] !== '') {
            return $response['output_text'];
        }

        $text = '';
        foreach ($response['output'] ?? [] as $item) {
            foreach ($item['content'] ?? [] as $content) {
                if (($content['type'] ?? 'output_text') === 'output_text' && is_string($content['text'] ?? null)) {
                    $text .= $content['text'];
                }
            }
        }

        return $text;
    }

    private function parseSseText(string $body, string $format): string
    {
        $content = '';
        $usage = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (! str_starts_with($line, 'data: ')) {
                continue;
            }
            $data = substr($line, 6);
            if ($data === '[DONE]') {
                break;
            }
            $decoded = json_decode($data, true);
            if (! is_array($decoded)) {
                continue;
            }
            if ($format === 'anthropic') {
                $usage = array_replace($usage, (array) ($decoded['message']['usage'] ?? []), (array) ($decoded['usage'] ?? []));
            } else {
                $usage = $decoded['usage'] ?? $decoded['response']['usage'] ?? null;
            }
            if (is_array($usage) && $usage !== []) {
                $this->lastUsage = $this->normalizeUsage($usage, $format);
            }
            $content .= match ($format) {
                'anthropic' => ($decoded['type'] ?? '') === 'content_block_delta' ? (string) ($decoded['delta']['text'] ?? '') : '',
                'openai-responses' => ($decoded['type'] ?? '') === 'response.output_text.delta' ? (string) ($decoded['delta'] ?? '') : '',
                default => (string) ($decoded['choices'][0]['delta']['content'] ?? ''),
            };
        }

        return $content;
    }

    private function config(): ContentConfig
    {
        return $this->config ?? app(ContentConfig::class);
    }
}
