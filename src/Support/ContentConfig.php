<?php

namespace Inova\NovaRewrite\Support;

use Inova\NovaAdmin\Services\SiteConfigService;

/**
 * 统一配置读取：
 * - 普通参数：后台数据库设置（SiteConfigService） -> config('nova-rewrite.*')（已统一绑定 .env 与包/宿主默认值）。
 * - 敏感密钥（API Key / 图库 Key）：禁止写库，仅经 config/nova-rewrite.php 绑定 .env 统一下发（webdeploy 唯一真相源）。
 */
class ContentConfig
{
    public const DB_PREFIX = 'nova_rewrite.';

    public const GROUP = 'nova_rewrite';

    /** @var array<string, list<string>> 敏感密钥及其诊断用 .env 键名（禁止写入数据库） */
    private const SECRET_ENVS = [
        'gateway.api_key' => ['REWRITE_API_KEY'],
        'stock_images.api_key' => ['IMAGE_API_KEY', 'PIXABAY_API_KEY'],
    ];

    /** @var array<string, 'boolean'|'integer'|'float'> 配置值类型强转表（DB 与 config 读取通用） */
    private const TYPES = [
        'gateway.enabled' => 'boolean',
        'gateway.image_judge_enabled' => 'boolean',
        'gateway.timeout' => 'integer',
        'gateway.cooldown_minutes' => 'integer',
        'gateway.sampling.generation.temperature' => 'float',
        'gateway.sampling.generation.frequency_penalty' => 'float',
        'paused' => 'boolean',
        'fast_fill' => 'boolean',
        'pace.section_daily_cap' => 'integer',
        'pace.window_start' => 'integer',
        'pace.window_end' => 'integer',
        'pace.fast_extract_limit' => 'integer',
        'pace.fast_write_limit' => 'integer',
    ];

    public function __construct(
        private readonly ?SiteConfigService $siteConfig = null,
        private readonly bool $useDatabase = true,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $type = self::TYPES[$key] ?? null;

        // 1. 普通参数优先读后台数据库设置；敏感密钥仅走 config/nova-rewrite.php（绑定 .env）统一轮换下发
        if (! isset(self::SECRET_ENVS[$key])) {
            $dbValue = $this->readDb($key);
            if ($dbValue !== null && $dbValue !== '') {
                return $this->castValue($dbValue, $type);
            }
        }

        // 2. 包内/宿主 config/nova-rewrite.php（已绑定 .env 与默认值，确保 config:cache 下行为一致）
        $value = config('nova-rewrite.'.$key, $default);

        return $value !== null && $value !== '' ? $this->castValue($value, $type) : $value;
    }

    public function set(string $key, mixed $value, ?string $type = null): void
    {
        if (isset(self::SECRET_ENVS[$key])) {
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
        $effective = config('nova-rewrite.'.$key);
        if (! filled($effective)) {
            return 'missing';
        }

        $effective = (string) $effective;
        foreach (self::SECRET_ENVS[$key] ?? [] as $envKey) {
            $envValue = env($envKey);
            if (filled($envValue) && hash_equals((string) $envValue, $effective)) {
                return 'env:'.$envKey;
            }
        }

        return 'config';
    }

    public function paused(): bool
    {
        return (bool) $this->get('paused', false);
    }

    public function fastFill(): bool
    {
        return (bool) $this->get('fast_fill', false);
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
        $db = $this->readDb('gates');

        return is_array($db) ? array_merge($base, $db) : $base;
    }

    private function readDb(string $key): mixed
    {
        return $this->useDatabase ? $this->store()->get(self::DB_PREFIX.$key) : null;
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
