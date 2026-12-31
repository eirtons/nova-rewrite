<?php

namespace Inova\NovaRewrite\Rules;

/**
 * 跨站通用改写门禁词表与正则基座（沉淀自 evnews / financewire / homeguide / touchline）。
 * 任何新增通用规则优先改这里并补单测，发版后接入站点 composer update 自动生效。
 */
final class Wordlists
{
    public const RULES_VERSION = '1.9.0';

    public const REFUSAL_MARKERS = [
        "i can't help",
        'i cannot help',
        "i'm sorry",
        'i am sorry',
        'unable to assist',
        'outside my capabilities',
        'as a development-focused ai assistant',
        'as an ai assistant',
        "i can't complete",
        'i cannot complete',
        'i need to see',
        'could you provide',
        'the html you',
        'appears to be cut off',
        'only contains the page header',
        'only includes the article',
        "doesn't contain the actual",
        "i'm looking for the content",
        "i can't discuss that",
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
        'the useful next step',
        'useful next step is',
        'next step is to',
        'as a way to',
        'the part most people overlook',
        "here's the thing:",
        'my read is',
        'it remains to be seen',
    ];

    /** 温和型 AI 常用词（单篇累计命中 >= 3 次才提示修订，避免正常英文用词误杀） */
    public const CLASSIC_FILLERS = [
        'robust',
        'leverage',
        'utilize',
        'facilitate',
        'cutting-edge',
        'state-of-the-art',
        'innovative solution',
        'moving forward',
        'going forward',
        'crucial',
        'comprehensive',
        'furthermore',
        'additionally',
        'moreover',
    ];

    /** 英文稿件混入的非拉丁文字（防路由模型偶发异语泄露） */
    public const FOREIGN_SCRIPT = '/[\p{Han}\p{Arabic}\p{Cyrillic}\p{Hebrew}\p{Thai}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Devanagari}]+/u';

    /** 空值与模板占位符残留 */
    public const PLACEHOLDERS = '/\b(None|null|undefined|NaN)\s+(percent|%|billion|million|points?|miles?|mi|km|kWh|kW|mph|hours?|minutes?)\b|(?:^|[:(\[]\s*)undefined\b|\bTODO\b|(?i:lorem ipsum)|\[(insert|source|citation)[^\]]*\]|\{\{|\}\}/';

    /** 第一人称实测/亲历表述（扫描前需先剥离双引号直接引语） */
    public const FIRST_PERSON = '/\b(we|our team|our editors|I)\s+(tested|reviewed|analyzed|drove|test-drove|measured|owned|spoke with|interviewed|visited|witnessed|spent a week)\b/i';

    /** 缺料元评论与二手报告元引用（阈值 = 1） */
    public const MISSING_INFO_META = '/\b(?:the\s+reported\s+(?:details|facts|figures|information)\s+do(?:es)?\s+not|the\s+available\s+(?:information|data|details|facts|figures|report)\s+do(?:es)?\s+not|the\s+cited\s+(?:information|data|figures|report|source)|(?:the|this|that)\s+(?:available\s+|cited\s+|reported\s+)?(?:report|information|data|source)\s+(?:do(?:es)?\s+not|doesn\'t|(?:describes|identifies)(?:[^.!?]|\.\d){0,80}\bbut\s+do(?:es)?\s+not)|(?:they|it|these\s+(?:figures|details|numbers|results)|those\s+(?:figures|details|numbers|results))\s+do(?:es)?\s+not\s+(?:establish|isolate|quantify|prove|explain|specify|indicate|show)|(?:the|this|that)\s+(?:program\s+description|project\s+description|video\s+description|interview|release|article|piece|page|description)\s+(?:does\s+not|doesn(?:\'|’)t|gives?\s+no|offers?\s+no|provides?\s+no)\s+(?:independent\s+)?(?:detail|describe|specify|mention|explain|establish|provide|give|offer|report|include|contain|disclose|identify|show|results|pricing|figures|accuracy|evidence)|not\s+established\s+by\s+the\s+(?:program\s+|project\s+)?description|through\s+the\s+options\s+described|(?:the|this)\s+(?:guide|trip\s+account)\s+(?:provides?\s+no|gives?\s+no|offers?\s+no|does\s+not|doesn(?:\'|’)t))\b/i';

    /**
     * 元报道指代腔（阈值 = 1）：
     * "the outlet" / "the article" / "the piece" / "the guide" 必须强绑定元报道或转述建议动词，避免误杀 "wall outlet" / 法条 Article / 实物 piece/post / 影视 story / tour guide。
     */
    public const META_OUTLET = '/\bthe\s+outlet\s+(?:reports?|notes?|says?|said|states?|adds?|describes?|claims?|writes?|wrote|does\s+not\s+(?:specify|confirm|say|report|provide|disclose|state|identify|establish|indicate|include|mention))\b|\bthe\s+publication\s+(?:reports?|notes?|says?|said|states?|adds?|describes?|claims?|writes?|wrote|does\s+not)\b|\b(?:the|this)\s+(?:article|piece)\s+(?:also\s+)?(?:advises?|recommends?|points?\s+to|proposes?\s+(?:comparing|using|a\b|to\b)|applies\s+the\s+same)\b|\b(?:this|the)\s+article\s+(?:also\s+)?(?:places|puts|frames|tracks|credits|mentions|notes|adds|cites|lists|covers|shows|explains|describes|highlights|focuses|examines|looks|takes|gives|offers|leaves|brings|keeps)\b|\b(?:this|the)\s+(?:post|piece|story)\s+(?:also\s+)?(?:places|puts|frames|tracks|credits|mentions|notes|adds|cites|lists|covers|explains|describes|highlights|focuses|examines)\b|\b(?:the|this)\s+(?:guide|trip\s+account)\s+(?:gives?|recommends?|lists?|suggests?|covers?|explains?|outlines?|compares?|shows?|highlights?|warns?|advises?|says?|notes?|argues?|argued|includes?|omits?)\b|\b(?:the|this)\s+guide\s+(?:places|puts|frames|tracks|organizes)\b|\b(?:the|this)\s+(?:article|trip)(?:\'|’)s\s+(?:climbers|readers|participants|users|logistics\s+guidance|author|writer)\b|\b(?:the|this)\s+(?:article|source)(?:\'|’|&#039;)s\s+(?:example|chart|table|figures?|data|comparison|breakdown|summary|scenario|distinction|argument|claim|conclusion|focus|scope)\b/i';

    /** 去第一人称后的拙劣替身 "the reviewer" 连用（用 (*SKIP)(*F) 豁免 peer/licensing/grant 等正常评审者，单篇 >= 2 次触发） */
    public const REPEATED_REVIEWER = '/\b(?:peer|licensing|grant|plan|external|code|security|medical)\s+reviewer(?:(?:\'|’)s)?\b(*SKIP)(*F)|\bthe\s+reviewer(?:(?:\'|’)s)?\b/i';

    /** 元评测指代 "the review + 动词" 连用（单篇 >= 2 次触发，避免误杀科研/安全综述） */
    public const REPEATED_REVIEW = '/\b(?:the|this)\s+review\s+(?:says?|said|argues?|argued|notes?|noted|describes?|claims?|reports?|estimates?|compares?|places?|considers?)\b/i';

    /**
     * 指令泄露检测：严禁匹配裸 "supplied" 或裸 "the input"。
     */
    public const PROMPT_LEAKS = [
        '\b(?:in|from|among|within|across|of)\s+the\s+(?:supplied|provided)\s+(?:data|figures?|material|facts|information|sources?|evidence|text|report|article|notes?|brief|draft|excerpt|summary|context|details|inputs?|prompt|copy|breakdown|outline)\b',
        '\bthe\s+(?:supplied|provided)\s+(?:data|figures|material|facts|information|sources?|evidence)\b',
        '\b(?:supplied|provided)\s+(?:facts|data|evidence|here)\b',
        '\bthe\s+inputs?\s+(?:provided|given|supplied)\b',
        '\bfact\s+sheet\b',
        '\bdata\s+block\b',
        '\bas\s+an\s+ai\b',
        '\bthe\s+summary\s+box\b',
        '\bthe\s+(?:original|source)\s+article\b',
        '\b(?:in|from|within|across)\s+the\s+source\b(?!\s+(?:code|files?|tree|repo|repository|directory|folder|control|branch|water|materials?|rock|plant|facility|region|country|signal|circuit|voltage|current))',
        '\bthe\s+source\s+of\s+the\s+(?:project|story|article|report|piece|feature|post)\s+(?:describes?|presents?|gives?|offers?|provides?|states?|notes?|says?|said|mentions?|identifies?|lists?|shows?|explains?|recommends?|suggests?|credits?|names?|reports?|adds?|includes?|contains?|ties|links|cites|connects|frames|compares|places|puts|does\s+not|doesn(?:\'|’)t)\b',
        '\bthe\s+source\s+(?:describes?|presents?|gives?|offers?|provides?|states?|notes?|mentions?|identifies?|lists?|shows?|explains?|recommends?|suggests?|credits?|names?|reports?|adds?|includes?|contains?|ties|links|cites|connects|frames|compares|places|puts|does\s+not|doesn(?:\'|’)t)\b',
        '\b(?:the|this|that)\s+project\s+description\b',
        '\bthe\s+source(?:\'|’)s\s+(?:argument|claim|point|premise|data|figures?|examples?|account|focus|position)\b',
        '\b(?:the|this)\s+writer(?:\'|’)s\s+(?:organization|company|employer|team|firm|school|group)\b',
        '\b(?:the|this)\s+(?:writer|author)(?:\'|’)s\s+(?:class|sister|brother|family|criticism|reading|view|analysis|argument|point|opinion|note|notes|comment|comments|essay|post|piece)\b',
        '\b(?:the|this)\s+writer\s+(?:puts?|notes?|writes?|wrote|adds?|argues?|claims?|explains?|describes?|observes?)\b',
        '\bthis\s+author\s+(?:puts?|notes?|writes?|wrote|adds?|argues?|claims?|explains?|describes?|observes?)\b',
        '\bthe\s+author\s+(?:puts?|notes?|writes?|wrote|adds?|claims?|explains?|describes?|observes?)\b',
        '\bdescribed\s+by\s+the\s+(?:writer|author)\b',
        '\bthe\s+described\s+(?:example|case|scenario|option|calculation)(?:(?:\'|’)s)?\b',
        '\buniversal\s+(?:ranking|benchmark|verdict|rule)\b',
        '\b(?:Established\s+(?:trip|source|project|article|report|story|event|case|program|filing|guide|review|release|brief|background)\s+facts|What\s+remains\s+variable)\b',
        '\b(?:his|her)\s+account\s+(?:also\s+)?(?:notes?|mentions?|adds?|includes?|holds?|shows?|focuses?\s+on|centers?\s+on|describes?)\b(?![^.!?;]{0,70}\b(?:bank|checking|savings|retirement|ira|401k|roth|brokerage|credit|loan|escrow|treasury|deposit|deposits|cash|balance|balances|interest|atm|card|tax|investment|equity|margin|pension|funds?|dollars?|two[- ]factor|2fa|mfa|backup|codes?|password|passkey|login|credentials?|recovery|token|tokens|key|keys|email|profile|subscription|overdraft|fee|fees|limit|limits|transfer|transfers|billing|invoice|points|rewards|miles|storage|quota|files?|photos?|messages?|settings|permissions|access|devices?|sessions?|security|authentication|otp|authenticator)\b)',
        '\bin\s+(?:his|her)\s+account\s*:',
        '\b(?:the|this|that)\s+account\s+(?:does\s+not|doesn(?:\'|’)t)\s+(?:describe|specify|mention|state|indicate|confirm|say|report|explain|include|note|identify|detail|provide|give|offer|list|disclose)\b',
        '\b(?:her|his|their)\s+account\s+(?:does\s+not|doesn(?:\'|’)t|gives?\s+no|offers?\s+no)\s+(?:detail|specify|mention|state|indicate|confirm|say|report|explain|include|note|identify|describe|provide|disclose)\b',
        '\b(?:in|from|cited\s+in|before)\s+the\s+account\s+of\s+(?:its|the)\s+(?:launch|impact|incident|trip|event|project|rollout|study|visit)\b',
        '\bcited\s+in\s+the\s+account\b',
        '\b(?:in|from)\s+(?:its|the|this)\s+(?:launch|program)\s+account\b',
        '\b(?:the|this|that)\s+account\s+(?:(?:gives?\s+no|offers?\s+no|provides?\s+no)\s+(?:independent\s+)?(?:details?|dates?|figures?|numbers?|pricing|prices?|cost|costs?|timeline|breakdown|evidence|explanation|context|reason|reasons?|names?|dimensions?|measurements?|specifics?|proof|confirmation|indication|information|data|examples?|estimates?)|omits?|leaves?\s+out)\b',
        '\b(?:before-and-after\s+video|visible\s+(?:after|before)\s+frame|finished\s+frame)\b',
        '\bthe\s+video\s+description\s+(?:identifies|documents|notes|describes|gives|does\s+not|doesn(?:\'|’)t)\b',
        '\b(?:a|the)\s+caption\s+(?:describing|noting|showing|counting|identifying|explaining)\b',
        '\b(?:the|this)\s+(?:source|provided|supplied|original|article(?:\'|’)s)\s+guidance\s+(?:recommends?|suggests?|notes?|says?|states?|describes?|calls\s+for|advises?)\b',
        '\b(?:described|named|featured|outlined|detailed|listed|discussed|presented)\s+here\b',
        '\bthe\s+described\s+(?:approach|design|layout|project|plan|method|setup|style|palette|system|process)\b',
        '\bthe\s+named\s+(?:shapes?|pieces?|items?|materials?|elements?|options?|examples?|tools?|colors?|features?|models?)\b',
        '\bmeasured\s+performance\s+claims?\b',
        '\b(?:rather\s+than|not)\s+a\s+universal\s+formula\b',
        '\buniversal\s+formula\s+for\s+(?:other|every|all)\b',
        '\bit\s+(?:gives?|offers?|provides?)\s+no\s+(?:dimensions?|measurements?|budget|cost\s+figures?)\b',
        '\b(?:it|they)\s+(?:do(?:es)?\s+not|doesn(?:\'|’)t)\s+(?:identify|describe|mention|disclose|list)\s+(?:a\s+particular|any\s+(?:specific|exact|particular)|exact|specific)\b',
        '\b(?:the|this)\s+project(?:\'|’)s\s+instructions\b',
        '\bbefore\s+the\s+(?:project|story|article|report)\s+was\s+described\b',
        '\b(?:mentioned\s+in\s+the\s+(?:article|report|guide|post)|(?:outlook|figures?|details?|timeline)\s+in\s+the\s+report\s+(?:is|are)\s+an?\s+attributed\b|attributed\s+expectation,\s+not\s+a\s+completed\s+milestone)',
        '\b(?:cited|mentioned|described|listed|reported|shown|noted|included|explained)\s+in\s+the\s+(?:source\s+material|provided\s+material|source\s+text|material(?=\s*(?:[,.;:?!]|found\b|shows?\b|indicates?\b|suggests?\b|states?\b|notes?\b|reports?\b|does\b|$)))',
        '\b(?:its|our)\s+(?:reviewer|author|writer)\s+(?:still\s+)?(?:prefers?|kept|notes?|adds?|says?|wrote|found|tested|recommends?|argues?|points?\s+out|has\s+(?:kept|used|tested|noted))\b',
        '\bthe\s+(?:reviewer|writer)\s+(?:still\s+)?(?:prefers?|kept|notes?|adds?|says?|wrote|found|tested|recommends?|argues?|points?\s+out|has\s+(?:kept|used|tested|noted))\b',
        '\bthe\s+author\s+(?:still\s+)?(?:prefers?|kept|notes?|adds?|says?|wrote|found|tested|recommends?|points?\s+out|has\s+(?:kept|used|tested|noted))\b',
        '\bour\s+(?:reporters|editors|team)\b',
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

    /** 机械读者套路收尾框（供写稿/修订软门禁调用，绝不挂落库硬门禁） */
    public const FORMULAIC_CLOSER = '/(?:^For\s+(?:[A-Za-z0-9-]+\s+){0,1}(?:fans|supporters|clubs|managers|coaches|readers|followers|players|teams|buyers|drivers|owners|homeowners|investors|users|consumers|businesses|operators)\b|(?:^|[.!?]\s+)For\s+(?:[A-Za-z0-9-]+\s+){1,5}(?:customers|teams|users|buyers|owners|readers|shippers|MSPs|retirees|investors|operators|families|providers|travelers),\s+the\s+(?:key|main|near-term|practical|central|deciding|immediate)\s+(?:consideration|checkpoint|question|distinction|issue|detail|point|takeaway|step)\s+(?:is|remains|concerns?)\b|\b(?:will\s+determine\s+(?:how|whether)|will\s+depend\s+on\s+whether)\b)/i';

    /** 段首机械复述体（软门禁：单篇独立段落首命中 >= 2 次触发） */
    public const AI_RECAP_OPENERS = '/^(?:That|Those|These)\s+(?:approach|shift|change|choice|choices|distinction|setup|mix|combination|structure|model|design|effort|comparison|features|results|options|findings)\s+(?:also\s+)?(?:gives?|leaves?|makes?|lets?|means?|shows?|points?|puts?|keeps?|fits?|changes?|brings?|could\s+(?:add|make|help)|may\s+(?:be|make|help)|is\s+(?:aimed|designed|part)|are\s+(?:part|designed))\b/i';

    /** 克制版报道动词：避开裸 report/state/note，防 solid-state / United States 误杀 */
    public const ATTRIBUTION_VERBS = '/\b(?:reports|reported|says|said|stated|notes|noted|according to)\b/i';

    public const TRACKED_TITLE_VERBS = [
        'adds', 'targets', 'reports', 'offers', 'plans', 'seeks', 'eyes',
        'faces', 'signs', 'backs', 'weighs', 'signals', 'marks',
        'launches', 'unveils', 'reveals', 'expands', 'brings', 'updates',
        'puts', 'sets', 'tests', 'rules', 'costs', 'leads', 'shows',
        'gives', 'turns', 'changes', 'limits', 'finds', 'keeps',
        'outlines', 'highlights',
    ];

    /** 标题句末凑字数公文空洞尾缀（限定标题尾部防正文误报） */
    public const TITLE_BLAND_SUFFIXES = '/\b(in\s+focus|in\s+the\s+spotlight|under\s+scrutiny|under\s+pressure|under\s+review|to\s+the\s+test|at\s+the\s+center)\s*[.!?]?$/i';

    /** 标题温吞公文表达（供多候选吸引力评分器降权） */
    public const TITLE_WEAK_PHRASES = '/\b(?:puts?\b.{1,45}\bin\s+focus|puts?\b.{1,45}\bat\s+the\s+center|puts?\b.{1,45}\bunder\s+review|plans?\s+to\s+keep\b|faces?\s+a\b.{1,30}\btest\b|sets?\s+out\b|sets?\s+(?:rules|steps|notice\s+rules|a\s+plan|guidelines|standards)\b|outlines?\b|highlights?\b|addresses?\b|examines?\b|explores?\b|tracks?\s+different\b)\b/i';

    /** 指南类祈使动词模具开头（防全站 Choose a / Plan a 刷屏） */
    public const TITLE_IMPERATIVE_OPENER = '/^(?:choose|plan|pick|select|match|build|arrange|style|treat)\s+(?:a|an|the|your)\b/i';

    /** 机械是非疑问句开头（仅匹配问号结尾的是非问句，排除 Which 选择问句与无问号祈使句，允许适度比例，超阈值动态规避） */
    public const TITLE_YESNO_OPENER = '/^(?:(?:is|are|was|were|does|do|did|can|could|will|would|should)\s+(?:the|a|an|your|this|these|those|it|they|you|we|he|she)\b[^?]*\?$|(?:is|are|was|were|does|do|did|can|could|will|would|should)\b[^?]{4,}\?$)/i';

    /** 通用模型拒答识别（忽略 HTML 标签、弯直撇号与多余空白） */
    public static function isRefusalText(string $text): bool
    {
        $normalized = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace('’', "'", $normalized))));
        if ($normalized === '') {
            return false;
        }

        foreach (self::REFUSAL_MARKERS as $marker) {
            if (str_contains($normalized, $marker)) {
                return true;
            }
        }

        return false;
    }
}
