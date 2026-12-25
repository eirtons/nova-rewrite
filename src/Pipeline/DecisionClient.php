<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inova\NovaRewrite\Support\ContentConfig;

/**
 * 通用零输出语义分诊客户端（Gemini Decisions API）。
 * 默认关闭；启用后用于写稿前的毫秒级筛选，减少劣质/偏题/高风险源文进入生成链路。
 * 保持 100% 通用，不内置任何站点垂类词或业务逻辑。
 */
class DecisionClient
{
    public const COOLDOWN_KEY = 'nova_rewrite:decision:cooldown';

    public const TRANSPORT_COOLDOWN_KEY = 'nova_rewrite:decision:transport_cooldown';

    public function __construct(
        private readonly ?ContentConfig $config = null,
    ) {}

    public function enabled(): bool
    {
        $cfg = $this->config();

        return (bool) $cfg->get('decision.enabled', false) && filled($cfg->get('decision.api_key'));
    }

    public function coolingDown(): bool
    {
        return Cache::has(self::COOLDOWN_KEY) || Cache::has(self::TRANSPORT_COOLDOWN_KEY);
    }

    public function mode(): string
    {
        $mode = (string) $this->config()->get('decision.mode', 'observe');

        return in_array($mode, ['observe', 'enforce'], true) ? $mode : 'observe';
    }

    /**
     * 调用 Decisions API 对共享输入并行评估结构化问题（零 output tokens）。
     *
     * @param  array<string, array<string, mixed>>  $questions
     * @return array<string, mixed>
     */
    public function evaluate(string $input, array $questions, ?string $model = null): array
    {
        $cfg = $this->config();
        $url = (string) $cfg->get('decision.url', 'https://generativelanguage.googleapis.com/v1beta/decisions');
        $apiKey = (string) $cfg->get('decision.api_key', '');
        $resolvedModel = filled($model) ? (string) $model : (string) $cfg->get('decision.model', 'gemini-decision-2');
        $timeout = max(3, (int) $cfg->get('decision.timeout', 15));
        $connectTimeout = max(2, (int) config('nova-rewrite.decision.connect_timeout', 5));
        $cooldownMinutes = max(1, (int) $cfg->get('decision.cooldown_minutes', 15));

        $started = hrtime(true);
        $httpStatus = null;
        $failure = null;

        try {
            $response = Http::connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($url, [
                    'model' => $resolvedModel,
                    'input' => $input,
                    'questions' => $questions,
                ]);

            $httpStatus = $response->status();
            $response->throw();

            $payload = $response->json();

            return is_array($payload) ? $payload : [];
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
        } finally {
            $elapsedMs = (int) round((hrtime(true) - $started) / 1_000_000);
            Log::info('nova_rewrite.decision_call', [
                'model' => $resolvedModel,
                'elapsed_ms' => $elapsedMs,
                'http_status' => $httpStatus,
                'failure' => $failure,
            ]);
        }
    }

    /**
     * 通用源文写稿前分诊：禁用/冷却/网络异常时默认放行，不阻塞主链路。
     *
     * @param  array<string, float|int>  $thresholds
     * @return array{passed: bool, skipped: bool, mode: string, reason: ?string, scores: array<string, float>}
     */
    public function screenSource(
        string $title,
        string $excerpt,
        string $verticalDescription,
        array $thresholds = [],
    ): array {
        $mode = $this->mode();

        if (! $this->enabled()) {
            return ['passed' => true, 'skipped' => true, 'mode' => $mode, 'reason' => 'disabled', 'scores' => []];
        }

        if ($this->coolingDown()) {
            return ['passed' => true, 'skipped' => true, 'mode' => $mode, 'reason' => 'cooldown', 'scores' => []];
        }

        $merged = array_merge((array) config('nova-rewrite.decision.thresholds', []), $thresholds);
        $input = json_encode([
            'title' => Str::limit(trim($title), 240, ''),
            'excerpt' => Str::limit(trim($excerpt), 1600, ''),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: trim($title);

        $questions = [
            'is_us_audience' => [
                'type' => 'noul',
                'instructions' => 'Is this article primarily relevant to a US audience?',
            ],
            'is_on_topic' => [
                'type' => 'noul',
                'instructions' => 'Is this article genuinely focused on this vertical: '.trim($verticalDescription).'?',
            ],
            'is_adsense_safe' => [
                'type' => 'noul',
                'instructions' => 'Is this article free of clinical medical/YMYL advice, gambling, adult content, piracy, or pure PR wire spam?',
            ],
            'is_original_media' => [
                'type' => 'noul',
                'instructions' => 'Does this read like substantive reporting/analysis rather than thin aggregation or store promotion?',
            ],
            'editorial_quality' => [
                'type' => 'score',
                'instructions' => 'Rate source value for factual rewriting (0=spam/thin/PR, 4=fact-rich authoritative reporting).',
                'criteria' => [
                    'Spam, clickbait, scraped aggregation, or pure PR/promo',
                    'Thin post with minimal verifiable facts',
                    'Decent niche article with usable factual details',
                    'Solid original reporting or analysis with clear facts',
                    'Authoritative, fact-rich primary reporting',
                ],
            ],
        ];

        try {
            $resp = $this->evaluate($input, $questions);
        } catch (\Throwable $e) {
            return [
                'passed' => true,
                'skipped' => true,
                'mode' => $mode,
                'reason' => 'error:'.$e->getMessage(),
                'scores' => [],
            ];
        }

        $scores = [
            'us' => round(self::extractMetric($resp, 'is_us_audience'), 4),
            'topic' => round(self::extractMetric($resp, 'is_on_topic'), 4),
            'safe' => round(self::extractMetric($resp, 'is_adsense_safe'), 4),
            'orig' => round(self::extractMetric($resp, 'is_original_media'), 4),
            'qual' => round(self::extractMetric($resp, 'editorial_quality'), 4),
        ];

        $reasons = [];
        if ($scores['us'] < (float) ($merged['min_us_audience'] ?? 0.70)) {
            $reasons[] = 'us<'.($merged['min_us_audience'] ?? 0.70);
        }
        if ($scores['topic'] < (float) ($merged['min_on_topic'] ?? 0.70)) {
            $reasons[] = 'topic<'.($merged['min_on_topic'] ?? 0.70);
        }
        if ($scores['safe'] < (float) ($merged['min_adsense_safe'] ?? 0.85)) {
            $reasons[] = 'safe<'.($merged['min_adsense_safe'] ?? 0.85);
        }
        if ($scores['orig'] < (float) ($merged['min_original_media'] ?? 0.70)) {
            $reasons[] = 'orig<'.($merged['min_original_media'] ?? 0.70);
        }
        if ($scores['qual'] < (float) ($merged['min_editorial_quality'] ?? 2.2)) {
            $reasons[] = 'qual<'.($merged['min_editorial_quality'] ?? 2.2);
        }

        $rawPass = $reasons === [];
        $passed = $mode === 'enforce' ? $rawPass : true;

        return [
            'passed' => $passed,
            'skipped' => false,
            'mode' => $mode,
            'reason' => $rawPass ? null : implode(',', $reasons),
            'scores' => $scores,
        ];
    }

    /** 兼容 Decisions API 返回结构，提取概率或期望评分 */
    public static function extractMetric(array $response, string $key): float
    {
        $container = $response['answers'] ?? $response['decisions'] ?? $response;
        $box = is_array($container) ? ($container[$key] ?? null) : null;

        if (is_int($box) || is_float($box)) {
            return (float) $box;
        }

        if (is_array($box)) {
            foreach (['noul', 'score', 'probability', 'prob', 'expectedScore', 'expected_score', 'value'] as $field) {
                if (isset($box[$field]) && (is_int($box[$field]) || is_float($box[$field]))) {
                    return (float) $box[$field];
                }
            }
        }

        return 0.0;
    }

    private function config(): ContentConfig
    {
        return $this->config ?? app(ContentConfig::class);
    }
}
