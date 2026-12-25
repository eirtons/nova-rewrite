<?php

namespace Inova\NovaRewrite\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Inova\NovaAdmin\Services\SiteConfigService;

/**
 * 统一配置读取：
 * - 普通参数：后台数据库设置（SiteConfigService） -> .env 兜底 -> 包内默认值。
 * - 敏感密钥（API Key / 图库 Key）：仅走 .env 统一下发（webdeploy 唯一真相源），避免后台旧值覆盖轮换后的新 Key。
 */
class ContentConfig
{
    public const DB_PREFIX = 'nova_rewrite.';

    public const GROUP = 'nova_rewrite';

    /** @var array<string, array{env: list<string>, secret?: bool, type?: string}> */
    private const ENV_MAP = [
        'gateway.enabled' => ['env' => ['REWRITE_API_ENABLED', 'AI_GATEWAY_ENABLED'], 'type' => 'boolean'],
        'gateway.url' => ['env' => ['REWRITE_API_URL']],
        'gateway.api_key' => ['env' => ['REWRITE_API_KEY'], 'secret' => true],
        'gateway.model' => ['env' => ['REWRITE_MODEL']],
        'gateway.extract_model' => ['env' => ['REWRITE_EXTRACT_MODEL']],
        'gateway.timeout' => ['env' => ['REWRITE_API_TIMEOUT'], 'type' => 'integer'],
        'gateway.cooldown_minutes' => ['env' => ['REWRITE_COOLDOWN_MINUTES'], 'type' => 'integer'],
        'gateway.sampling.generation.temperature' => ['env' => ['REWRITE_GEN_TEMPERATURE'], 'type' => 'float'],
        'gateway.sampling.generation.frequency_penalty' => ['env' => ['REWRITE_GEN_FREQUENCY_PENALTY'], 'type' => 'float'],
        'decision.enabled' => ['env' => ['DECISION_ENABLED'], 'type' => 'boolean'],
        'decision.mode' => ['env' => ['DECISION_MODE']],
        'decision.url' => ['env' => ['DECISION_API_URL']],
        'decision.api_key' => ['env' => ['DECISION_API_KEY', 'GEMINI_API_KEY'], 'secret' => true],
        'decision.model' => ['env' => ['DECISION_MODEL']],
        'decision.timeout' => ['env' => ['DECISION_API_TIMEOUT'], 'type' => 'integer'],
        'decision.cooldown_minutes' => ['env' => ['DECISION_COOLDOWN_MINUTES'], 'type' => 'integer'],
        'stock_images.driver' => ['env' => ['IMAGE_API_DRIVER']],
        'stock_images.url' => ['env' => ['IMAGE_API_URL']],
        'stock_images.api_key' => ['env' => ['IMAGE_API_KEY', 'PIXABAY_API_KEY'], 'secret' => true],
        'gate_mode' => ['env' => ['CONTENT_GATE_MODE']],
        'paused' => ['env' => ['CONTENT_PAUSED'], 'type' => 'boolean'],
        'fast_fill' => ['env' => ['CONTENT_FAST_FILL'], 'type' => 'boolean'],
        'pace.section_daily_cap' => ['env' => ['CONTENT_SECTION_DAILY_CAP'], 'type' => 'integer'],
        'pace.window_start' => ['env' => ['CONTENT_WINDOW_START'], 'type' => 'integer'],
        'pace.window_end' => ['env' => ['CONTENT_WINDOW_END'], 'type' => 'integer'],
        'pace.fast_extract_limit' => ['env' => ['CONTENT_FAST_EXTRACT_LIMIT'], 'type' => 'integer'],
        'pace.fast_write_limit' => ['env' => ['CONTENT_FAST_WRITE_LIMIT'], 'type' => 'integer'],
        'drip.enabled' => ['env' => ['DRIP_ENABLED'], 'type' => 'boolean'],
        'drip.daily_limit' => ['env' => ['DRIP_DAILY_LIMIT'], 'type' => 'integer'],
        'drip.window_start' => ['env' => ['DRIP_WINDOW_START'], 'type' => 'integer'],
        'drip.window_end' => ['env' => ['DRIP_WINDOW_END'], 'type' => 'integer'],
    ];

    public function __construct(
        private readonly ?SiteConfigService $siteConfig = null,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $meta = self::ENV_MAP[$key] ?? [];
        $isSecret = (bool) ($meta['secret'] ?? false);

        // 1. 普通参数优先读后台数据库设置；敏感密钥仅走 .env / config 统一轮换下发
        if (! $isSecret) {
            $dbValue = $this->readDb($key, false);
            if ($dbValue !== null && $dbValue !== '') {
                return $this->castValue($dbValue, $meta['type'] ?? null);
            }
        }

        // 2. .env 兜底（兼容新旧变量名）
        foreach ($meta['env'] ?? [] as $envKey) {
            $envValue = env($envKey);
            if ($envValue !== null && $envValue !== '') {
                return $this->castValue($envValue, $meta['type'] ?? null);
            }
        }

        // 3. 包内/宿主 config/nova-rewrite.php 默认值
        return config('nova-rewrite.'.$key, $default);
    }

    public function set(string $key, mixed $value, ?string $type = null): void
    {
        $meta = self::ENV_MAP[$key] ?? [];
        $isSecret = (bool) ($meta['secret'] ?? false);

        if ($isSecret) {
            throw new \InvalidArgumentException("密钥 {$key} 仅通过 .env 统一下发与轮换，不支持写入数据库。");
        }

        $type ??= match (true) {
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_array($value) => 'json',
            default => 'string',
        };

        $this->store()->set(self::DB_PREFIX.$key, is_float($value) ? (string) $value : $value, $type, self::GROUP);
    }

    public function forget(string $key): void
    {
        $this->store()->forget(self::DB_PREFIX.$key);
    }

    public function hasSecret(string $key): bool
    {
        return filled($this->get($key));
    }

    public function secretSource(string $key): string
    {
        foreach (self::ENV_MAP[$key]['env'] ?? [] as $envKey) {
            if (filled(env($envKey))) {
                return 'env:'.$envKey;
            }
        }

        return filled(config('nova-rewrite.'.$key)) ? 'config' : 'missing';
    }

    public function paused(): bool
    {
        return (bool) $this->get('paused', false);
    }

    public function fastFill(): bool
    {
        return (bool) $this->get('fast_fill', false);
    }

    public function dripEnabled(): bool
    {
        return (bool) $this->get('drip.enabled', false);
    }

    public function gateMode(): string
    {
        $mode = (string) $this->get('gate_mode', 'enforce');

        return in_array($mode, ['enforce', 'observe'], true) ? $mode : 'enforce';
    }

    public function enforcing(): bool
    {
        return $this->gateMode() === 'enforce';
    }

    /** @return array<string, mixed> */
    public function gates(): array
    {
        $base = (array) config('nova-rewrite.gates', []);
        $db = $this->readDb('gates', false);

        return is_array($db) ? array_merge($base, $db) : $base;
    }

    private function readDb(string $key, bool $isSecret): mixed
    {
        $value = $this->store()->get(self::DB_PREFIX.$key);
        if ($value === null) {
            return null;
        }

        if (! $isSecret) {
            return $value;
        }

        try {
            return Crypt::decryptString((string) $value);
        } catch (DecryptException) {
            return null;
        }
    }

    private function castValue(mixed $value, ?string $type): mixed
    {
        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $value,
            'float' => (float) $value,
            default => $value,
        };
    }

    private function store(): SiteConfigService
    {
        return $this->siteConfig ?? app(SiteConfigService::class);
    }
}
