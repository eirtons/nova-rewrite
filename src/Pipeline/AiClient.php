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

    public function imageJudgeEnabled(): bool
    {
        $val = $this->config()->get('gateway.image_judge_enabled', true);

        return $this->enabled() && ($val === null ? true : (bool) $val);
    }

    /** @return array<string, mixed> */
    public function json(string $instructions, array $input, int $maxTokens = 8000, ?string $model = null, ?string $stage = null): array
    {
        return $this->runJson($instructions, GatewayRequest::encode($input), $maxTokens, $model, $stage, issues: (array) ($input['issues'] ?? []));
    }

    /** 遵守站点冷却和超时，不重试网络故障，不透传模型原文。 */
    public function jsonOnce(string $instructions, array $input, int $maxTokens = 8000, string $stage = 'generation'): array
    {
        return $this->runJson($instructions, GatewayRequest::encode($input), $maxTokens, null, $stage, singleAttempt: true, issues: (array) ($input['issues'] ?? []));
    }

    /**
     * 轻量 JSON 调用（用于选图语义裁决等短平快任务）：
     * 遵守 enabled 与 coolingDown，不重试、短超时，走统一遥测日志；
     * 429 触发全局冷却，5xx 仅在与主改写共用默认模型时触发全局 120s 传输冷却，独立轻量模型 5xx 与短超时/连接超时不熔断主链。
     *
     * @return array<string, mixed>
     */
    public function jsonLight(
        string $instructions,
        string $userText,
        int $maxTokens = 200,
        string $stage = 'image_judge',
        ?string $model = null,
        ?int $timeout = null,
        float $temperature = 0.0,
    ): array {
        return $this->runJson(
            $instructions,
            $userText,
            $maxTokens,
            $model,
            $stage,
            light: true,
            timeoutOverride: $timeout,
            samplingOverride: ['temperature' => $temperature],
        );
    }

    /**
     * @param  array<int, mixed>  $issues
     * @param  array<string, float>|null  $samplingOverride
     * @return array<string, mixed>
     */
    private function runJson(
        string $instructions,
        string $promptText,
        int $maxTokens,
        ?string $model,
        ?string $stage,
        bool $singleAttempt = false,
        bool $light = false,
        ?int $timeoutOverride = null,
        ?array $samplingOverride = null,
        array $issues = [],
    ): array {
        $this->lastUsage = null;
        $cfg = $this->config();
        throw_unless($this->enabled(), RuntimeException::class, 'AI 网关未启用或未配置 API Key（请在 .env 中配置 REWRITE_API_KEY）。');

        $mainModel = (string) $cfg->get('gateway.model', 'rewrite-default');
        $resolvedModel = $this->resolveModel($model, $stage, $cfg);
        $gateway = new GatewayRequest((string) $cfg->get('gateway.url'), (string) $cfg->get('gateway.api_key'), $resolvedModel);
        $cfgTimeout = (int) $cfg->get('gateway.timeout', 120);
        $cfgConnect = (int) $cfg->get('gateway.connect_timeout', 15);
        if ($light) {
            $timeout = $timeoutOverride !== null ? max(1, $timeoutOverride) : min(10, max(1, $cfgTimeout));
            $connect = min(5, max(1, $cfgConnect), $timeout);
        } elseif ($singleAttempt) {
            $timeout = max(15, $cfgTimeout);
            $connect = max(5, $cfgConnect);
        } else {
            $timeout = self::STAGE_TIMEOUTS[$stage ?? ''] ?? $cfgTimeout;
            $connect = $cfgConnect;
        }
        $started = hrtime(true);
        $response = null;
        $failure = null;
        $cooldown = 0;
        $jsonDiagnostic = null;

        try {
            if (($singleAttempt || $light) && $this->coolingDown()) {
                $failure = 'cooldown';
                throw new RuntimeException('AI 网关冷却中，请稍后重试');
            }
            $sampling = $samplingOverride ?? $this->samplingFor($stage);
            if ($light) {
                $request = $gateway->http($timeout, $connect)->retry(0, 0)->truncateExceptionsAt(0);
            } elseif ($singleAttempt) {
                $sampling['temperature'] ??= 0.3;
                $request = $gateway->http($timeout, $connect)->truncateExceptionsAt(0);
            } else {
                $request = $gateway->http($timeout, $connect)->retry(
                    (int) $cfg->get('gateway.retry_times', 1),
                    (int) $cfg->get('gateway.retry_sleep_ms', 5000),
                    fn ($e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                    throw: true
                );
            }
            $cacheKey = GatewayRequest::resolveCacheKey($instructions, $stage, (string) $cfg->get('project', ''));
            $response = $gateway->send($request, $instructions, $promptText, $sampling, $maxTokens, cacheKey: $cacheKey)->throw();
            $payload = $response->json();
            if (($singleAttempt || $light) && ! is_array($payload)) {
                $failure = 'invalid_json';
                $jsonDiagnostic = self::diagnoseJsonFailure((string) $response->body());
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
                $jsonDiagnostic = self::diagnoseJsonFailure($text);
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
            } elseif ($status >= 500 && (! $light || $resolvedModel === $mainModel)) {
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
            if (! $light) {
                $cooldown = 120;
                Cache::add(self::TRANSPORT_COOLDOWN_KEY, true, now()->addSeconds($cooldown));
            }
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
            ] + ($jsonDiagnostic !== null ? ['json_error' => $jsonDiagnostic] : [])
              + GatewayRequest::metrics($instructions, $stage, $inputTokens, $cached, $issues, $gateway->lastRequestMeta ?? []);
            if ($singleAttempt || $light) {
                $context += ['input' => $inputTokens ?? 0, 'cached' => $cached ?? 0, 'output' => $output ?? 0];
            }
            Log::log($failure === null ? 'info' : 'warning', 'nova_rewrite.ai_call', $context);
        }
    }

    private function resolveModel(?string $model, ?string $stage, ContentConfig $cfg): string
    {
        if (filled($model)) {
            return (string) $model;
        }

        if ($stage === 'image_judge' && filled($cfg->get('gateway.image_judge_model'))) {
            return (string) $cfg->get('gateway.image_judge_model');
        }

        if (in_array($stage, ['extraction', 'image_judge'], true) && filled($cfg->get('gateway.extract_model'))) {
            return (string) $cfg->get('gateway.extract_model');
        }

        return (string) $cfg->get('gateway.model', 'rewrite-default');
    }

    /**
     * 无损容错解析 JSON 对象：
     * 1) 剥离 UTF-8 BOM 与 Markdown 代码块（支持前后附带说明文字）；
     * 2) 以字符串感知的括号配对提取完整 {...}；
     * 3) 仅在字符串字面量内转义裸换行/回车/制表与多余 \'，仅在字符串外剔除尾逗号、NBSP 与零宽字符；
     *    不修改合法字符串内容，也不对截断 JSON 做危险猜补。
     *
     * @return array<string, mixed>
     */
    public static function decodeJsonObject(string $text): array
    {
        $stripped = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $trimmed = trim($stripped);
        $cleaned = trim((string) preg_replace('/^```[a-z0-9_-]*\s*|\s*```$/i', '', $trimmed));

        $candidates = [$cleaned];
        if (preg_match_all('/```(?:json)?\s*\R([\s\S]*?)\R?```/i', $trimmed, $fenceMatches)) {
            foreach ($fenceMatches[1] as $block) {
                $block = trim($block);
                if ($block !== '') {
                    $candidates[] = $block;
                }
            }
        }
        foreach (self::extractBalancedJsonObjects($cleaned) as $span) {
            $candidates[] = $span;
        }

        $candidates = array_values(array_unique(array_filter($candidates, static fn (string $c): bool => $c !== '')));
        $lastCode = JSON_ERROR_SYNTAX;
        $lastMsg = 'Syntax error';

        foreach ($candidates as $candidate) {
            $data = json_decode($candidate, true);
            if (is_array($data)) {
                return $data;
            }
            $lastCode = json_last_error();
            $lastMsg = json_last_error_msg();

            $sanitized = self::sanitizeJsonStructure($candidate);
            if ($sanitized !== $candidate) {
                $data = json_decode($sanitized, true);
                if (is_array($data)) {
                    return $data;
                }
                if ($lastCode === JSON_ERROR_CTRL_CHAR) {
                    $lastCode = json_last_error();
                    $lastMsg = json_last_error_msg();
                }
            }
        }

        $len = mb_strlen($cleaned);
        $tail = mb_substr($cleaned, max(0, $len - 120));

        throw new RuntimeException(sprintf(
            'AI 返回的不是合法 JSON（%s, len=%d）：%s … %s',
            $lastMsg,
            $len,
            Str::limit($cleaned, 160),
            $tail
        ));
    }

    /**
     * 安全生成无效 JSON 的结构诊断，不含任何响应原文或密钥。
     *
     * @return array{response_bytes: int, json_error_code: int, json_error_msg: string, has_open_brace: bool, has_close_brace: bool, starts_with_brace: bool, ends_with_brace: bool, had_code_fence: bool}
     */
    public static function diagnoseJsonFailure(string $raw): array
    {
        $trimmed = trim(preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw);
        $noFence = trim((string) preg_replace('/^```[a-z0-9_-]*\s*|\s*```$/i', '', $trimmed));
        $sanitized = self::sanitizeJsonStructure($noFence);
        json_decode($sanitized, true);

        return [
            'response_bytes' => strlen($raw),
            'json_error_code' => json_last_error(),
            'json_error_msg' => json_last_error_msg(),
            'has_open_brace' => str_contains($noFence, '{'),
            'has_close_brace' => str_contains($noFence, '}'),
            'starts_with_brace' => str_starts_with(ltrim($noFence), '{'),
            'ends_with_brace' => str_ends_with(rtrim($noFence), '}'),
            'had_code_fence' => str_contains($trimmed, '```'),
        ];
    }

    /** @return list<string> */
    private static function extractBalancedJsonObjects(string $text): array
    {
        $objects = [];
        $len = strlen($text);
        $depth = 0;
        $start = null;
        $inString = false;
        $escape = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($depth > 0 && $ch === '"') {
                $inString = true;

                continue;
            }

            if ($ch === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($ch === '}' && $depth > 0) {
                $depth--;
                if ($depth === 0 && $start !== null) {
                    $objects[] = substr($text, $start, $i - $start + 1);
                    $start = null;
                }
            }
        }

        return $objects;
    }

    /** 单遍状态机：字符串外清理 BOM/NBSP/零宽字符与合法值后的尾逗号，字符串内转义裸换行/制表及多余 \'。 */
    private static function sanitizeJsonStructure(string $json): string
    {
        $out = '';
        $len = strlen($json);
        $inString = false;
        $heldComma = false;
        $lastSignificantOutside = 'open';

        for ($i = 0; $i < $len; $i++) {
            $ch = $json[$i];
            $ord = ord($ch);

            if ($inString) {
                if ($ch === '\\') {
                    $next = $json[$i + 1] ?? '';
                    if ($next === "'") {
                        $out .= "'";
                        $i++;
                    } elseif ($next !== '') {
                        $out .= '\\'.$next;
                        $i++;
                    } else {
                        $out .= '\\';
                    }
                } elseif ($ch === '"') {
                    $out .= '"';
                    $inString = false;
                    $lastSignificantOutside = 'value';
                } elseif ($ch === "\r") {
                    if (($json[$i + 1] ?? '') === "\n") {
                        $i++;
                    }
                    $out .= '\\n';
                } elseif ($ch === "\n") {
                    $out .= '\\n';
                } elseif ($ch === "\t") {
                    $out .= '\\t';
                } elseif ($ord >= 0x20) {
                    $out .= $ch;
                }

                continue;
            }

            if ($ch === "\xEF" && substr($json, $i, 3) === "\xEF\xBB\xBF") {
                $i += 2;

                continue;
            }
            if ($ch === "\xE2" && isset($json[$i + 2]) && $json[$i + 1] === "\x80" && ord($json[$i + 2]) >= 0x8B && ord($json[$i + 2]) <= 0x8D) {
                $i += 2;

                continue;
            }
            if ($ch === "\xC2" && ($json[$i + 1] ?? '') === "\xA0") {
                $out .= ' ';
                $i++;

                continue;
            }

            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                $out .= $ch;

                continue;
            }
            if ($ord < 0x20) {
                continue;
            }

            if ($ch === ',') {
                if (! $heldComma && $lastSignificantOutside === 'value') {
                    $heldComma = true;
                } else {
                    if ($heldComma) {
                        $out .= ',';
                        $heldComma = false;
                    }
                    $out .= ',';
                    $lastSignificantOutside = 'open';
                }

                continue;
            }

            if ($ch === '}' || $ch === ']') {
                $heldComma = false;
                $out .= $ch;
                $lastSignificantOutside = 'value';

                continue;
            }

            if ($heldComma) {
                $out .= ',';
                $heldComma = false;
            }

            if ($ch === '"') {
                $out .= '"';
                $inString = true;

                continue;
            }

            $out .= $ch;
            $lastSignificantOutside = ($ch === '{' || $ch === '[' || $ch === ':') ? 'open' : 'value';
        }

        if ($heldComma) {
            $out .= ',';
        }

        return $out;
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
