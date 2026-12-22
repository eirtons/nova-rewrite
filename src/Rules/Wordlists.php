<?php

namespace Inova\NovaRewrite\Rules;

/**
 * 跨站通用改写门禁词表与正则基座（沉淀自 evnews / financewire / homeguide / touchline）。
 * 任何新增通用规则优先改这里并补单测，发版后接入站点 composer update 自动生效。
 */
final class Wordlists
{
    public const RULES_VERSION = '1.1.0';

    public const REFUSAL_MARKERS = [
        "i can't help",
        'i cannot help',
        "i'm sorry",
        'i am sorry',
        'unable to assist',
        'outside my capabilities',
        'as an ai assistant',
        "i can't complete",
        'i cannot complete',
        'i need to see',
    ];

    /** AI 陈词滥调、防御性对冲与万能对比套句 */
    public const AI_CLICHES = [
        'delve',
        'navigate the landscape',
        'navigating the landscape',
        'in conclusion',
        'game-changer',
        'groundbreaking',
        'a testament to',
        'ever-evolving',
        'it is worth noting',
        'it is important to note',
        'seamlessly',
        'buckle up',
        'stay tuned',
        'only time will tell',
        'needless to say',
        'without a doubt',
        'at the end of the day',
        "in today's world",
        "in today's fast-paced",
        'in the ever-changing',
        'in the realm of',
        'that distinction matters',
        'the practical question is',
        'do(?:es)? not,?\s+by (?:itself|themselves)',
        'say(?:s)? nothing,?\s+by (?:itself|themselves)',
        'there is no basis',
        'should not be treated as',
        'is only one part of',
        'is not a promise that',
        'answer different(?:\s+\w+){0,2}\s+questions',
        'serve different(?:\s+\w+){0,2}\s+purposes',
        'measure different(?:\s+\w+){0,2}\s+things',
    ];

    /** 缺料元评论与二手报告元引用（阈值 = 1） */
    public const MISSING_INFO_META = '/\b(?:the\s+reported\s+(?:details|facts|figures|information)\s+do(?:es)?\s+not|the\s+available\s+(?:information|data|details|facts|figures|report)\s+do(?:es)?\s+not|the\s+cited\s+(?:information|data|figures|report|source|study)|(?:the|this|that)\s+(?:available\s+|cited\s+|reported\s+)?(?:report|information|data|source)\s+(?:do(?:es)?\s+not|doesn\'t|describes|identifies(?:[^.!?]|\.\d){0,80}\bbut\s+do(?:es)?\s+not)|(?:they|it|these\s+(?:figures|details|numbers|results)|those\s+(?:figures|details|numbers|results))\s+do(?:es)?\s+not\s+(?:establish|isolate|quantify|prove|explain|specify|indicate|show)|do(?:es)?\s+not\s+establish)\b/i';

    /**
     * 元报道指代腔（阈值 = 1）：
     * "the outlet" 必须强绑定报道动词，避免误杀 "wall outlet" / "attacking outlet"。
     */
    public const META_OUTLET = '/\bthe\s+outlet\s+(?:reports?|notes?|says?|said|states?|adds?|describes?|claims?|writes?|wrote|does\s+not\s+(?:specify|confirm|say|report|provide|disclose|state|identify|establish|indicate|include|mention))\b|\bthe\s+publication\s+(?:reports?|notes?|says?|said|states?|adds?|describes?|claims?|writes?|wrote|does\s+not)\b/i';

    /**
     * 指令泄露检测：严禁匹配裸 "supplied" 或裸 "the input"。
     */
    public const PROMPT_LEAKS = [
        '\b(?:in|from|among|within|across|of)\s+the\s+(?:supplied|provided)\b',
        '\bthe\s+(?:supplied|provided)\s+(?:data|figures|material|facts|information|sources?|evidence)\b',
        '\b(?:supplied|provided)\s+(?:facts|data|evidence|here)\b',
        '\bthe\s+inputs?\s+(?:provided|given|supplied)\b',
        '\bfact\s+sheet\b',
        '\bdata\s+block\b',
        '\bas\s+an\s+ai\b',
        '\blorem\s+ipsum\b',
        '\bTODO\b',
        '\bwe\s+(?:interviewed|tested|witnessed|drove|measured|analyzed)\b',
        '\bour\s+(?:reporters|editors|team)\b',
        '\bit\s+remains\s+to\s+be\s+seen\b',
        '\[\[',
        'https?:\/\/',
    ];

    public const BOILERPLATE_OPENING_PREAMBLE = '/^\s*(?:in recent years|a major development|in the rapidly evolving|as .+ become increasingly|when it comes to)\b/i';

    public const BOILERPLATE_OPENING_CONTRAST = '/\b(?:(?:is|was|are|were|will\s+(?:be|establish|do|test|mean)|has\s+become|represents?|carries|demands?|demanded|means?|goes?|extends?|signals?|marks?)\s+(?:much\s+|far\s+)?more\s+than\s+(?:just\s+)?(?:a|an|one|mere|simply)\b|not\s+just\s+(?:a|an|about|another|one)\b|rather\s+than\s+(?:simply|merely|just)\b)/i';

    public const VAGUE_ATTRIBUTIONS = [
        'experts\s+say',
        'analysts\s+believe',
        'industry\s+insiders\s+say',
        'observers\s+note',
    ];

    public const STOCK_H2_PREFIX = '/^(?:(?:the short answer|quick overview|what it is|key takeaways)\s*:|(?:overview|key takeaways|the short answer|in conclusion|final thoughts)$)/i';

    public const NEGATIVE_H2 = '/,\s*not\s+\w|\b(?:is|are)\s+not\s+(?:a|an|the)?\s*\w|\b(?:without|no|unconfirmed)\b|\bnot\s+just\b/i';

    /** 克制版报道动词：避开裸 report/state/note，防 solid-state / United States 误杀 */
    public const ATTRIBUTION_VERBS = '/\b(?:reports|reported|says|said|stated|notes|noted|according to)\b/i';

    public const TRACKED_TITLE_VERBS = [
        'adds', 'targets', 'reports', 'offers', 'plans', 'seeks', 'eyes',
        'faces', 'signs', 'backs', 'weighs', 'signals', 'marks',
    ];
}
