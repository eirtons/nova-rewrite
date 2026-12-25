<?php

return [
    /*
    |--------------------------------------------------------------------------
    | AI 网关默认值（普通运行态参数：后台 DB 设置 -> .env 兜底 -> 此处默认值）
    | 敏感密钥禁止写入数据库或提交进仓库：REWRITE_API_URL / REWRITE_API_KEY /
    | REWRITE_MODEL / IMAGE_API_URL / IMAGE_API_KEY 统一由 webdeploy 通过 .env 下发与轮换。
    |--------------------------------------------------------------------------
    */
    'gateway' => [
        'enabled' => filter_var(env('REWRITE_API_ENABLED', env('AI_GATEWAY_ENABLED', true)), FILTER_VALIDATE_BOOLEAN),
        'url' => env('REWRITE_API_URL') ?: 'https://magpie.h5devops.top/v1/chat/completions',
        'api_key' => env('REWRITE_API_KEY') ?: null,
        'model' => env('REWRITE_MODEL') ?: 'rewrite-default',
        'extract_model' => env('REWRITE_EXTRACT_MODEL') ?: null,
        'timeout' => (int) (env('REWRITE_API_TIMEOUT') ?: 120),
        'connect_timeout' => 15,
        'retry_times' => 1,
        'retry_sleep_ms' => 5000,
        'cooldown_minutes' => (int) (env('REWRITE_COOLDOWN_MINUTES') ?: 15),
        'sampling' => [
            'extraction' => ['temperature' => 0.2],
            'planning' => ['temperature' => 0.2],
            'verification' => ['temperature' => 0.2],
            'revision' => ['temperature' => 0.35],
            'metadata' => ['temperature' => 0.35],
            'generation' => [
                'temperature' => env('REWRITE_GEN_TEMPERATURE') !== null && env('REWRITE_GEN_TEMPERATURE') !== ''
                    ? (float) env('REWRITE_GEN_TEMPERATURE')
                    : 0.55,
                'frequency_penalty' => env('REWRITE_GEN_FREQUENCY_PENALTY') !== null && env('REWRITE_GEN_FREQUENCY_PENALTY') !== ''
                    ? (float) env('REWRITE_GEN_FREQUENCY_PENALTY')
                    : 0.15,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 语义分诊网关默认值（Gemini Decisions API：零 output tokens，默认关闭）
    | 仅做写稿前快速粗筛/风险过滤；密钥仅走 .env（DECISION_API_KEY / GEMINI_API_KEY），禁止入库。
    |--------------------------------------------------------------------------
    */
    'decision' => [
        'enabled' => filter_var(env('DECISION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'mode' => env('DECISION_MODE') ?: 'observe', // observe | enforce
        'url' => env('DECISION_API_URL') ?: 'https://generativelanguage.googleapis.com/v1beta/decisions',
        'api_key' => env('DECISION_API_KEY') ?: (env('GEMINI_API_KEY') ?: null),
        'model' => env('DECISION_MODEL') ?: 'gemini-decision-2',
        'timeout' => (int) (env('DECISION_API_TIMEOUT') ?: 15),
        'connect_timeout' => 5,
        'cooldown_minutes' => (int) (env('DECISION_COOLDOWN_MINUTES') ?: 15),
        'thresholds' => [
            'min_us_audience' => 0.70,
            'min_on_topic' => 0.70,
            'min_adsense_safe' => 0.85,
            'min_original_media' => 0.70,
            'min_editorial_quality' => 3.2,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 图库网关默认值（4 站统一使用 pixabay，commons 免 Key 兜底）
    | 后续换图库只需改 IMAGE_API_DRIVER / IMAGE_API_URL / IMAGE_API_KEY，业务站零改动。
    |--------------------------------------------------------------------------
    */
    'stock_images' => [
        'driver' => env('IMAGE_API_DRIVER') ?: 'pixabay',
        'url' => env('IMAGE_API_URL') ?: null,
        'api_key' => env('IMAGE_API_KEY') ?: (env('PIXABAY_API_KEY') ?: null),
        'timeout' => 15,
        'cooldown_minutes' => 15,
        'cache_ttl_minutes' => 1440,
        'variants' => [
            800 => 74,
            560 => 74,
            320 => 78,
        ],
        'variant_suffix' => '',
        'min_width' => 640,
        'min_height' => 360,
        'max_pixels' => 25000000,
    ],

    /*
    |--------------------------------------------------------------------------
    | 单源衍生硬上限（防「一鱼多吃」踩 AdSense 重复内容红线）
    |--------------------------------------------------------------------------
    */
    'source_quota' => [
        'max_per_section' => 1,
        'max_global' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | 快速写稿默认值（全环境默认关）
    | 开启后跳过工作时段与节奏配额限制（质量门禁不变）。
    |--------------------------------------------------------------------------
    */
    'paused' => filter_var(env('CONTENT_PAUSED', false), FILTER_VALIDATE_BOOLEAN),

    'fast_fill' => filter_var(env('CONTENT_FAST_FILL', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | 写稿节奏与配额默认值（正常模式限额，快速写稿模式不受限）
    |--------------------------------------------------------------------------
    */
    'pace' => [
        'section_daily_cap' => (int) (env('CONTENT_SECTION_DAILY_CAP') ?: 1),
        'window_start' => env('CONTENT_WINDOW_START') !== null && env('CONTENT_WINDOW_START') !== ''
            ? (int) env('CONTENT_WINDOW_START')
            : 6,
        'window_end' => env('CONTENT_WINDOW_END') !== null && env('CONTENT_WINDOW_END') !== ''
            ? (int) env('CONTENT_WINDOW_END')
            : 23,
        'fast_extract_limit' => (int) (env('CONTENT_FAST_EXTRACT_LIMIT') ?: 6),
        'fast_write_limit' => (int) (env('CONTENT_FAST_WRITE_LIMIT') ?: 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | 库存缓释发布默认值（与 AI 自动写稿暂停开关解耦）
    | 仅控制放稿节奏与随机间隔，不绑定各站点 articles 表结构。
    |--------------------------------------------------------------------------
    */
    'drip' => [
        'enabled' => filter_var(env('DRIP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'daily_limit' => (int) (env('DRIP_DAILY_LIMIT') ?: 12),
        'window_start' => env('DRIP_WINDOW_START') !== null && env('DRIP_WINDOW_START') !== ''
            ? (int) env('DRIP_WINDOW_START')
            : 8,
        'window_end' => env('DRIP_WINDOW_END') !== null && env('DRIP_WINDOW_END') !== ''
            ? (int) env('DRIP_WINDOW_END')
            : 22,
        'timezone' => 'UTC',
    ],

    /*
    |--------------------------------------------------------------------------
    | 门禁模式与默认阈值（新规则/新站可先设 observe 只记录不拦截）
    |--------------------------------------------------------------------------
    */
    'gate_mode' => env('CONTENT_GATE_MODE') ?: 'enforce', // enforce | observe

    'gates' => [
        'shingle8_per_source' => 0.08,
        'shingle5_per_source' => 0.20,
        'shingle8_union' => 0.12,
        'max_common_run' => 12,
        'source_title_similarity' => 70.0,
        'site_title_similarity' => 72.0,
        'self_shingle8' => 0.15,
        'self_repeat_8gram_enabled' => true,
        'self_repeat_8gram_max' => 2,
        'min_words' => 400,
        'attribution_per_100_words' => 3.5,
        'attribution_min_count' => 14,
        'negative_h2_max' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | 站点插槽（宿主 config/nova-rewrite.php 仅需填写差异项，切勿整段复制包词表）
    |--------------------------------------------------------------------------
    */
    'site_profile' => [
        'role' => 'Senior domain editor writing accurate, direct analysis.',
        'reader' => 'Informed US readers looking for verified facts and clear context.',
        'emphasize' => [],
        'avoid' => [],
        'tone' => 'Clear, direct, restrained, and factual.',
    ],

    'exempt_phrases' => [],
    'avoid_terms' => [],
    'structure_headings' => [],

    // 追加到包内基座规则之上，升级包时新词自动生效
    'extra_stock_phrases' => [],
    'extra_prompt_leaks' => [],
    'extra_vague_attributions' => [],
    'extra_meta_outlet_patterns' => [],
    'extra_first_person_verbs' => [],
    'extra_placeholder_units' => [],

    // 如站点允许正文保留事实 URL，设为 true 仅跳过 prompt_leak 中的裸 URL 检测
    'prompt_leak_allow_urls' => false,

    // 按规则 ID 禁用个别通用规则（如 ['opening_contrast', 'attribution_density']）
    'disabled_rules' => [],

    /*
    |--------------------------------------------------------------------------
    | HTML 清洗白名单
    |--------------------------------------------------------------------------
    */
    'html' => [
        'allowed_classes' => ['example', 'specs', 'tablewrap'],
        'max_input_length' => 500000,
    ],
];
