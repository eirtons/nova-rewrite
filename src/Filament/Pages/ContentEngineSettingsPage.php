<?php

namespace Inova\NovaRewrite\Filament\Pages;

use BackedEnum;
use Closure;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Inova\NovaRewrite\Pipeline\DripScheduler;
use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Rules\Wordlists;
use Inova\NovaRewrite\Support\ContentConfig;
use UnitEnum;

/**
 * 通用内容引擎设置页：仅保留单站运行态参数（开关、采样、超时、门禁模式）。
 * 网关地址、模型路由、图库地址与全部密钥统一由 webdeploy 下发，排查用 php artisan content:doctor。
 */
class ContentEngineSettingsPage extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = '系统';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = '内容引擎';

    protected static ?string $title = '内容引擎设置（规则 v'.Wordlists::RULES_VERSION.'）';

    protected static ?string $slug = 'content-engine-settings';

    protected string $view = 'nova-rewrite::filament.pages.auto-save-settings';

    public ?array $data = [];

    private static ?Closure $nextDripAtResolver = null;

    /** 注册宿主自定义“下次预计放稿时刻”查询器（返回 CarbonInterface|string|null）。 */
    public static function resolveNextDripAtUsing(?Closure $resolver): void
    {
        self::$nextDripAtResolver = $resolver;
    }

    public static function getNavigationBadge(): ?string
    {
        $cfg = app(ContentConfig::class);

        return match (true) {
            $cfg->paused() && $cfg->dripEnabled() => '缓释中',
            $cfg->paused() => '已暂停',
            ! $cfg->enforcing() => '观察模式',
            $cfg->fastFill() => '快速写稿',
            default => null,
        };
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $cfg = app(ContentConfig::class);

        return match (true) {
            $cfg->paused() && $cfg->dripEnabled() => 'info',
            $cfg->paused() => 'danger',
            default => 'warning',
        };
    }

    public function mount(): void
    {
        $cfg = app(ContentConfig::class);

        $this->form->fill([
            'write_mode' => match (true) {
                $cfg->paused() => 'paused',
                $cfg->fastFill() => 'fast',
                default => 'normal',
            },
            'section_daily_cap' => (int) $cfg->get('pace.section_daily_cap', 1),
            'window_start' => (int) $cfg->get('pace.window_start', 6),
            'window_end' => (int) $cfg->get('pace.window_end', 23),
            'fast_extract_limit' => (int) $cfg->get('pace.fast_extract_limit', 6),
            'fast_write_limit' => (int) $cfg->get('pace.fast_write_limit', 3),
            'drip_enabled' => $cfg->dripEnabled(),
            'drip_daily_limit' => (int) $cfg->get('drip.daily_limit', 12),
            'drip_window_start' => (int) $cfg->get('drip.window_start', 8),
            'drip_window_end' => (int) $cfg->get('drip.window_end', 22),
            'gateway_timeout' => (int) $cfg->get('gateway.timeout', 120),
            'gateway_cooldown_minutes' => (int) $cfg->get('gateway.cooldown_minutes', 15),
            'gen_temperature' => (float) $cfg->get('gateway.sampling.generation.temperature', 0.55),
            'gen_frequency_penalty' => (float) $cfg->get('gateway.sampling.generation.frequency_penalty', 0.15),
            'gate_mode' => $cfg->gateMode(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('文章生成')
                ->description('控制自动采集与 AI 改写')
                ->schema([
                    ViewField::make('write_mode')
                        ->view('nova-rewrite::filament.forms.write-mode-cards')
                        ->hiddenLabel()
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (?string $state) => $this->saveWriteMode($state)),
                    Grid::make(3)
                        ->visible(fn ($get) => ($get('write_mode') ?? 'normal') === 'normal')
                        ->schema([
                            TextInput::make('section_daily_cap')->label('单栏每日篇数')
                                ->integer()->minValue(1)->maxValue(50)->required()->live(onBlur: true)
                                ->afterStateUpdated(fn ($state) => $this->saveNumberField('section_daily_cap', 'pace.section_daily_cap', $state, 'integer', 1, 50, '单栏每日篇数已保存'))
                                ->helperText('每栏每日上限'),
                            TextInput::make('window_start')->label(fn () => $this->formatWindowHourLabel(false, 'UTC'))
                                ->integer()->minValue(0)->maxValue(23)->required()->live(debounce: 500)
                                ->afterStateUpdated(fn ($state) => $this->saveWindowHour('window_start', 'pace.window_start', 'pace.window_end', $state, false, '写稿开始小时已保存'))
                                ->helperText(fn ($get) => $this->formatWindowHourHelper($get('window_start'), false, 'UTC')),
                            TextInput::make('window_end')->label(fn () => $this->formatWindowHourLabel(true, 'UTC'))
                                ->integer()->minValue(1)->maxValue(24)->required()->live(debounce: 500)
                                ->afterStateUpdated(fn ($state) => $this->saveWindowHour('window_end', 'pace.window_end', 'pace.window_start', $state, true, '写稿结束小时已保存'))
                                ->helperText(fn ($get) => $this->formatWindowHourHelper($get('window_end'), true, 'UTC')),
                        ]),
                    Grid::make(2)
                        ->visible(fn ($get) => ($get('write_mode') ?? 'normal') === 'fast')
                        ->schema([
                            TextInput::make('fast_extract_limit')->label('快速抽取/轮')
                                ->integer()->minValue(1)->maxValue(50)->required()->live(onBlur: true)
                                ->afterStateUpdated(fn ($state) => $this->saveNumberField('fast_extract_limit', 'pace.fast_extract_limit', $state, 'integer', 1, 50, '快速抽取上限已保存'))
                                ->helperText('单轮抽取事实卡'),
                            TextInput::make('fast_write_limit')->label('快速成稿/轮')
                                ->integer()->minValue(1)->maxValue(50)->required()->live(onBlur: true)
                                ->afterStateUpdated(fn ($state) => $this->saveNumberField('fast_write_limit', 'pace.fast_write_limit', $state, 'integer', 1, 50, '快速成稿上限已保存'))
                                ->helperText('单轮连续写稿'),
                        ]),
                ]),
            Section::make('库存缓释发布')
                ->description('按时间段随机间隔公开已有草稿（不调 AI）')
                ->columns(3)
                ->schema([
                    Toggle::make('drip_enabled')->label('启用库存缓释发布')->onColor('info')->live()
                        ->afterStateUpdated(fn (bool $state) => $this->saveSwitch('drip.enabled', $state, $state ? '库存缓释发布已开启' : '库存缓释发布已关闭'))
                        ->columnSpanFull(),
                    TextInput::make('drip_daily_limit')->label('每日缓释上限')
                        ->integer()->minValue(1)->maxValue(200)->required()->live(onBlur: true)
                        ->afterStateUpdated(fn ($state) => $this->saveNumberField('drip_daily_limit', 'drip.daily_limit', $state, 'integer', 1, 200, '每日缓释上限已保存'))
                        ->helperText('与站点每日上限取较小值')
                        ->visible(fn ($get) => (bool) $get('drip_enabled')),
                    TextInput::make('drip_window_start')->label(fn () => $this->formatWindowHourLabel(false))
                        ->integer()->minValue(0)->maxValue(23)->required()->live(debounce: 500)
                        ->afterStateUpdated(fn ($state) => $this->saveWindowHour('drip_window_start', 'drip.window_start', 'drip.window_end', $state, false, '缓释开始小时已保存'))
                        ->helperText(fn ($get) => $this->formatWindowHourHelper($get('drip_window_start'), false))
                        ->visible(fn ($get) => (bool) $get('drip_enabled')),
                    TextInput::make('drip_window_end')->label(fn () => $this->formatWindowHourLabel(true))
                        ->integer()->minValue(1)->maxValue(24)->required()->live(debounce: 500)
                        ->afterStateUpdated(fn ($state) => $this->saveWindowHour('drip_window_end', 'drip.window_end', 'drip.window_start', $state, true, '缓释结束小时已保存'))
                        ->helperText(fn ($get) => $this->formatWindowHourHelper($get('drip_window_end'), true))
                        ->visible(fn ($get) => (bool) $get('drip_enabled')),
                    Placeholder::make('drip_next_at')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->visible(fn ($get) => (bool) $get('drip_enabled'))
                        ->content(fn () => $this->renderNextDripAt()),
                ]),
            Section::make('采样与超时')
                ->description('仅影响写正文阶段；抽取/核验固定 0.2，修订固定 0.35')
                ->columns(4)
                ->schema([
                    TextInput::make('gen_temperature')->label('生成温度（创意度）')->numeric()->minValue(0)->maxValue(1)->step(0.05)->required()->live(onBlur: true)
                        ->afterStateUpdated(fn ($state) => $this->saveNumberField('gen_temperature', 'gateway.sampling.generation.temperature', $state, 'float', 0, 1, '生成温度已保存'))
                        ->helperText('越低越稳、越高越灵活；建议 0.45–0.65'),
                    TextInput::make('gen_frequency_penalty')->label('重复惩罚（防复读）')->numeric()->minValue(0)->maxValue(1)->step(0.05)->required()->live(onBlur: true)
                        ->afterStateUpdated(fn ($state) => $this->saveNumberField('gen_frequency_penalty', 'gateway.sampling.generation.frequency_penalty', $state, 'float', 0, 1, '重复惩罚已保存'))
                        ->helperText('抑制同篇重复用词，0 为关闭；建议 0.1–0.25'),
                    TextInput::make('gateway_timeout')->label('请求超时（秒）')->integer()->minValue(15)->maxValue(300)->required()->live(onBlur: true)
                        ->afterStateUpdated(fn ($state) => $this->saveNumberField('gateway_timeout', 'gateway.timeout', $state, 'integer', 15, 300, '请求超时已保存'))
                        ->helperText('单次 AI 接口等待上限'),
                    TextInput::make('gateway_cooldown_minutes')->label('429 冷却（分钟）')->integer()->minValue(1)->maxValue(120)->required()->live(onBlur: true)
                        ->afterStateUpdated(fn ($state) => $this->saveNumberField('gateway_cooldown_minutes', 'gateway.cooldown_minutes', $state, 'integer', 1, 120, '429 冷却时长已保存'))
                        ->helperText('触发限流后暂停请求时长'),
                ]),
            Section::make('门禁模式')->schema([
                Select::make('gate_mode')->label('规则门禁模式')
                    ->options([
                        'enforce' => 'enforce（正式拦截）',
                        'observe' => 'observe（观察模式，仅记录不拦截）',
                    ])->selectablePlaceholder(false)->live()->required()
                    ->afterStateUpdated(fn (?string $state) => $this->saveGateMode($state))
                    ->helperText('升级规则后可先切 observe 观察 20–50 篇再启用拦截'),
                Placeholder::make('active_rules_list')
                    ->hiddenLabel()
                    ->content(fn ($get) => $this->renderRulesList((string) ($get('gate_mode') ?? 'enforce'))),
            ]),
        ]);
    }

    private function formatWindowHourLabel(bool $exclusive, ?string $tz = null): string
    {
        $tz ??= (string) app(ContentConfig::class)->get('drip.timezone', 'UTC');
        $tzLabel = $this->shortTimezone($tz);
        $prefix = $exclusive ? '结束小时（1-24，' : '开始小时（0-23，';

        return $prefix.$tzLabel.'）';
    }

    private function shortTimezone(string $tz, ?\Carbon\CarbonInterface $at = null): string
    {
        if ($tz === 'Asia/Shanghai') {
            return '北京时间';
        }

        $abbr = (string) ($at !== null ? Carbon::instance($at) : Carbon::now($tz))->setTimezone($tz)->format('T');

        return $abbr !== '' ? $abbr : $tz;
    }

    private function formatWindowHourHelper(mixed $rawHour, bool $exclusive, ?string $tz = null): ?string
    {
        $tz ??= (string) app(ContentConfig::class)->get('drip.timezone', 'UTC');
        $suffix = $exclusive ? '（不含）' : '';

        if ($tz === 'Asia/Shanghai') {
            return $exclusive ? '不含该小时' : null;
        }

        $min = $exclusive ? 1 : 0;
        $max = $exclusive ? 24 : 23;
        if (! is_numeric($rawHour)) {
            return $exclusive ? '不含该小时' : null;
        }

        $hour = (int) $rawHour;
        if ($hour < $min || $hour > $max) {
            return $exclusive ? '不含该小时' : null;
        }

        $base = Carbon::today($tz);
        $beijing = $base->copy()->addHours($hour)->setTimezone('Asia/Shanghai');
        $prefix = match (true) {
            $beijing->toDateString() > $base->toDateString() => '次日 ',
            $beijing->toDateString() < $base->toDateString() => '前一日 ',
            default => '',
        };

        return '北京 '.$prefix.$beijing->format('H:i').$suffix;
    }

    private function renderNextDripAt(?\Carbon\CarbonInterface $now = null): HtmlString
    {
        $cfg = app(ContentConfig::class);
        $tz = (string) $cfg->get('drip.timezone', 'UTC');
        $raw = self::$nextDripAtResolver !== null
            ? (self::$nextDripAtResolver)()
            : app(DripScheduler::class)->nextReleaseAt();

        if ($raw === null || $raw === '') {
            $localNow = ($now !== null ? Carbon::instance($now) : Carbon::now($tz))->setTimezone($tz);
            $start = max(0, min(23, (int) $cfg->get('drip.window_start', 8)));
            $end = max(1, min(24, (int) $cfg->get('drip.window_end', 22)));

            if (! $this->isInDripWindow($localNow, $start, $end)) {
                $nextOpen = $this->nextDripWindowStart($localNow, $start, $end);
                $label = $this->formatTimeWithBeijing($nextOpen, $tz);

                return new HtmlString('<span style="font-size:13px;color:#475569;font-weight:500;">当前未到放稿时间段，预计 '.e($label).'开启并自动排期</span>');
            }

            return new HtmlString('<span style="font-size:13px;color:#6b7280;">已进入放稿时间段，等待下次调度排期（若持续为空，请检查待发草稿或今日上限）</span>');
        }

        $time = $raw instanceof \Carbon\CarbonInterface
            ? Carbon::instance($raw)->setTimezone($tz)
            : Carbon::parse((string) $raw)->setTimezone($tz);

        return new HtmlString('<span style="font-size:13px;color:#0369a1;font-weight:500;">下次预计放稿：'.e($this->formatTimeWithBeijing($time, $tz)).'</span>');
    }

    private function formatTimeWithBeijing(Carbon $time, string $tz): string
    {
        if ($tz === 'Asia/Shanghai') {
            return $time->format('Y-m-d H:i').' 北京时间';
        }

        $beijing = $time->copy()->setTimezone('Asia/Shanghai')->format('m-d H:i');

        return $time->format('Y-m-d H:i').' '.$this->shortTimezone($tz, $time).'（北京时间 '.$beijing.'）';
    }

    private function isInDripWindow(Carbon $now, int $start, int $end): bool
    {
        $hour = (int) $now->format('G');
        if ($start === $end) {
            return true;
        }

        return $start < $end
            ? ($hour >= $start && $hour < $end)
            : ($hour >= $start || $hour < $end);
    }

    private function nextDripWindowStart(Carbon $now, int $start, int $end): Carbon
    {
        $todayStart = $now->copy()->startOfDay()->addHours($start);
        if ($start < $end && (int) $now->format('G') >= $end) {
            return $todayStart->addDay();
        }

        return $todayStart;
    }

    private function renderRulesList(string $mode): HtmlString
    {
        $rules = app(RuleSet::class)->catalog();
        $gates = app(ContentConfig::class)->gates();
        $isObserve = $mode === 'observe';

        $rows = '';
        foreach ($rules as $rule) {
            $status = $rule['enabled']
                ? '<span style="color:#15803d;font-weight:500;">生效</span>'
                : '<span style="color:#9ca3af;">已禁用</span>';
            if ($isObserve) {
                $level = '<span style="color:#2563eb;">仅记录</span>';
            } else {
                $level = $rule['severity'] === 'reject'
                    ? '<span style="color:#dc2626;">直接拒稿</span>'
                    : '<span style="color:#d97706;">触发修订</span>';
            }
            $rows .= sprintf(
                '<tr style="border-top:1px solid #e5e7eb;"><td style="padding:6px 10px;">%s</td><td style="padding:6px 10px;color:#6b7280;font-family:monospace;font-size:12px;">%s</td><td style="padding:6px 10px;">%s</td><td style="padding:6px 10px;">%s</td></tr>',
                e($rule['label']),
                e($rule['id']),
                $level,
                $status
            );
        }

        $thresholds = sprintf(
            '最小词数 %d · 最长连续重合 %d 词 · 单源 8-gram %.0f%% · 5-gram %.0f%% · 站内标题相似度 %.0f%% · 单篇 8-gram 重复上限 %d 次',
            (int) ($gates['min_words'] ?? 400),
            (int) ($gates['max_common_run'] ?? 12),
            ((float) ($gates['shingle8_per_source'] ?? 0.08)) * 100,
            ((float) ($gates['shingle5_per_source'] ?? 0.20)) * 100,
            (float) ($gates['site_title_similarity'] ?? 72),
            (int) ($gates['self_repeat_8gram_max'] ?? 2),
        );

        $modeLabel = $isObserve ? '观察模式' : '正式拦截';

        return new HtmlString(
            '<details style="margin-top:4px;border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px;background:#fafafa;">'
            .'<summary style="cursor:pointer;font-size:13px;font-weight:500;color:#374151;">查看当前规则清单（v'.e(Wordlists::RULES_VERSION).' · '.$modeLabel.'，共 '.count($rules).' 条）</summary>'
            .'<div style="margin-top:8px;font-size:12px;color:#6b7280;">'.e($thresholds).'</div>'
            .'<table style="width:100%;margin-top:8px;border-collapse:collapse;font-size:13px;text-align:left;">'
            .'<thead><tr style="color:#6b7280;font-size:12px;"><th style="padding:6px 10px;">规则</th><th style="padding:6px 10px;">ID</th><th style="padding:6px 10px;">动作</th><th style="padding:6px 10px;">状态</th></tr></thead>'
            .'<tbody>'.$rows.'</tbody></table></details>'
        );
    }

    private function saveWriteMode(?string $mode): void
    {
        $cfg = app(ContentConfig::class);
        [$paused, $fastFill, $message] = match ($mode) {
            'paused' => [true, false, '已切换为暂停（停止采集与 AI 改写）'],
            'fast' => [false, true, '已切换为快速模式'],
            'normal' => [false, false, '已切换为正常模式'],
            default => [null, null, null],
        };

        if ($paused === null) {
            return;
        }

        $cfg->set('paused', $paused, 'boolean');
        $cfg->set('fast_fill', $fastFill, 'boolean');
        Notification::make()->title($message)->success()->send();
    }

    private function saveSwitch(string $key, bool $value, string $message): void
    {
        app(ContentConfig::class)->set($key, $value, 'boolean');
        Notification::make()->title($message)->success()->send();
    }

    private function saveGateMode(?string $state): void
    {
        if (! in_array($state, ['enforce', 'observe'], true)) {
            return;
        }

        app(ContentConfig::class)->set('gate_mode', $state, 'string');
        Notification::make()->title($state === 'observe' ? '已切换为观察模式' : '已切换为正式拦截模式')->success()->send();
    }

    private function saveWindowHour(
        string $stateKey,
        string $configKey,
        string $pairedConfigKey,
        mixed $state,
        bool $exclusive,
        string $message,
    ): void {
        $min = $exclusive ? 1 : 0;
        $max = $exclusive ? 24 : 23;
        $field = 'data.'.$stateKey;
        $cfg = app(ContentConfig::class);
        $errorMessage = "请输入 {$min}–{$max} 之间的整数";

        $validator = Validator::make([$stateKey => $state], [$stateKey => ['required', 'integer', "min:{$min}", "max:{$max}"]], [
            "{$stateKey}.required" => $errorMessage,
            "{$stateKey}.integer" => $errorMessage,
            "{$stateKey}.min" => $errorMessage,
            "{$stateKey}.max" => $errorMessage,
        ]);
        if ($validator->fails()) {
            $this->rejectNumberField($stateKey, $field, (int) $cfg->get($configKey, $min), $errorMessage);

            return;
        }

        $hour = (int) $state;
        $paired = (int) $cfg->get($pairedConfigKey, $exclusive ? 0 : 24);
        if (($exclusive && $hour <= $paired) || (! $exclusive && $hour >= $paired)) {
            $this->rejectNumberField(
                $stateKey,
                $field,
                (int) $cfg->get($configKey, $min),
                $exclusive ? '结束小时必须大于开始小时' : '开始小时必须小于结束小时',
            );

            return;
        }

        $this->resetErrorBag($field);
        $cfg->set($configKey, $hour, 'integer');
        Notification::make()->title($message)->success()->send();
    }

    private function saveNumberField(
        string $stateKey,
        string $configKey,
        mixed $state,
        string $type,
        int|float $min,
        int|float $max,
        string $message,
    ): void {
        $field = 'data.'.$stateKey;
        $cfg = app(ContentConfig::class);
        $rules = $type === 'integer'
            ? ['required', 'integer', "min:{$min}", "max:{$max}"]
            : ['required', 'numeric', "min:{$min}", "max:{$max}"];
        $unit = $type === 'integer' ? '整数' : '数字';
        $errorMessage = "请输入 {$min}–{$max} 之间的{$unit}";

        $validator = Validator::make([$stateKey => $state], [$stateKey => $rules], [
            "{$stateKey}.required" => $errorMessage,
            "{$stateKey}.integer" => $errorMessage,
            "{$stateKey}.numeric" => $errorMessage,
            "{$stateKey}.min" => $errorMessage,
            "{$stateKey}.max" => $errorMessage,
        ]);
        if ($validator->fails()) {
            $fallback = $type === 'integer'
                ? (int) $cfg->get($configKey, $min)
                : (float) $cfg->get($configKey, $min);
            $this->rejectNumberField($stateKey, $field, $fallback, $errorMessage);

            return;
        }

        $this->resetErrorBag($field);
        $value = $type === 'integer' ? (int) $state : (float) $state;
        $cfg->set($configKey, $value, $type === 'integer' ? 'integer' : 'string');

        Notification::make()->title($message)->success()->send();
    }

    private function rejectNumberField(string $stateKey, string $field, int|float $revertValue, string $errorMessage): void
    {
        $this->data[$stateKey] = $revertValue;
        $this->resetErrorBag($field);
        $this->addError($field, $errorMessage);
        Notification::make()->title($errorMessage.'，已恢复原值')->warning()->send();
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $cfg = app(ContentConfig::class);

        if (array_key_exists('write_mode', $state)) {
            $mode = (string) $state['write_mode'];
            $cfg->set('paused', $mode === 'paused', 'boolean');
            $cfg->set('fast_fill', $mode === 'fast', 'boolean');
        } else {
            $cfg->set('paused', ! (bool) ($state['auto_write'] ?? true), 'boolean');
            $cfg->set('fast_fill', (bool) ($state['fast_fill'] ?? false), 'boolean');
        }
        $cfg->set('pace.section_daily_cap', (int) $state['section_daily_cap'], 'integer');
        $cfg->set('pace.window_start', (int) $state['window_start'], 'integer');
        $cfg->set('pace.window_end', (int) $state['window_end'], 'integer');
        $cfg->set('pace.fast_extract_limit', (int) $state['fast_extract_limit'], 'integer');
        $cfg->set('pace.fast_write_limit', (int) $state['fast_write_limit'], 'integer');
        $cfg->set('drip.enabled', (bool) $state['drip_enabled'], 'boolean');
        if (array_key_exists('drip_daily_limit', $state)) {
            $cfg->set('drip.daily_limit', (int) $state['drip_daily_limit'], 'integer');
        }
        if (array_key_exists('drip_window_start', $state)) {
            $cfg->set('drip.window_start', (int) $state['drip_window_start'], 'integer');
        }
        if (array_key_exists('drip_window_end', $state)) {
            $cfg->set('drip.window_end', (int) $state['drip_window_end'], 'integer');
        }
        $cfg->set('gateway.timeout', (int) $state['gateway_timeout'], 'integer');
        $cfg->set('gateway.cooldown_minutes', (int) $state['gateway_cooldown_minutes'], 'integer');
        $cfg->set('gateway.sampling.generation.temperature', (float) $state['gen_temperature'], 'string');
        $cfg->set('gateway.sampling.generation.frequency_penalty', (float) $state['gen_frequency_penalty'], 'string');
        $cfg->set('gate_mode', (string) $state['gate_mode'], 'string');

        Notification::make()->title('内容引擎设置已保存')->success()->send();
    }
}
