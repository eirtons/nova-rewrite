<?php

declare(strict_types=1);

namespace Inova\NovaRewrite\Collect;

/**
 * 多站点复用的通用图库选图、过滤与排序内核（无状态、零垂类硬编码、不依赖业务 Model）：
 * - 主题检索词清洗（自动剥离人名/品牌弯直撇号所有格、全大写品牌缩写、年份、泛词，展开通用视觉同义词）
 * - 跨垂类自动守卫（根据目标站垂类词表动态放行，统一拦掉非目标领域的眼影/理发/博物馆/商场/货币/角磨机/磁带/太阳镜/雪景）
 * - 主标签 + 主题密度 + 垂类上下文统一打分（保证以文章主题为主体的清晰实拍排封面位）
 * - 同摄影师孪生上传 URL 前缀识别（防 -1412227 / -1412228 类同批连传图重复入池）
 * - 幂等 alt 格式化（截断 4 词时优先保留命中主题词与垂类词，杜绝入库通过但次日巡检误删）
 */
final class StockImageMatcher
{
    public const EXCLUDE_SUBJECT = '/\b(ai[- ]generated|digital ?art|digitalartist|composite|photomontage|montage|collage|mockup|fantasy|abstract|neon|cgi|surreal|fractal|futuristic|cartoon|clipart|anime|illustration|vector|3d render|drawing|sketch|painting|watercolor|comic|pixel art|logo|icon|flag|diagram|chart|graph|screenshot|silhouette|wallpaper|backgrounds|watermark|infographic|template|banner|poster|flyer|frame|border)\b/i';

    /** 在图库搜索中极易跑偏或无具象含义的泛词/停用词 */
    public const STOP_AND_AMBIGUOUS_WORDS = [
        'us', 'and', 'or', 'the', 'of', 'for', 'in', 'on', 'to', 'a', 'an', 'with', 'from', 'into', 'every', 'your',
        'news', 'guide', 'guides', 'tip', 'tips', 'review', 'reviews', 'idea', 'ideas', 'basic', 'basics',
        'styling', 'style', 'styles', 'palette', 'palettes', 'trend', 'trends', 'strategy', 'strategies', 'planning', 'plan', 'plans',
        'management', 'overview', 'update', 'updates', 'general', 'everyday', 'personal', 'modern', 'best', 'top',
        'diy', 'pro', 'pros', 'how', 'tos', 'setup', 'setups', 'system', 'systems', 'routine', 'routines',
        'solution', 'solutions', 'story', 'stories', 'project', 'projects', 'change', 'changes', 'issue', 'issues',
        'help', 'care', 'maintenance', 'activity', 'activities', 'life', 'world', 'daily', 'local', 'public',
        'give', 'gives', 'add', 'adds', 'make', 'makes', 'can', 'new', 'more', 'look', 'feel', 'room', 'way', 'ways',
    ];

    /** 仅用于标题相关性打分与主题词构造时忽略的弱形容词/颜色/动作泛词 */
    public const TITLE_SCORE_IGNORE_WORDS = [
        'green', 'blue', 'red', 'white', 'black', 'pink', 'yellow', 'orange', 'purple', 'brown', 'gray', 'grey', 'gold', 'golden', 'silver',
        'warm', 'warmer', 'cool', 'cooler', 'cold', 'hot', 'fresh', 'soft', 'softer', 'hard', 'clean', 'cleaner', 'dirty',
        'small', 'smaller', 'large', 'larger', 'big', 'tiny', 'tall', 'short', 'long', 'wide', 'narrow', 'thin', 'thick', 'compact',
        'old', 'older', 'young', 'handmade', 'natural', 'organic', 'simple', 'simpler', 'easy', 'easier', 'quick', 'fast', 'slow',
        'good', 'better', 'great', 'nice', 'pretty', 'beautiful', 'bright', 'dark', 'light', 'heavy', 'rich', 'deep', 'depth', 'high', 'low',
        'full', 'empty', 'open', 'close', 'near', 'far', 'early', 'late', 'next', 'last', 'first', 'second', 'third', 'real', 'true',
        'right', 'left', 'back', 'front', 'side', 'inside', 'outside', 'behind', 'through', 'over', 'under', 'tight', 'loose',
        'color', 'colors', 'colour', 'colours', 'tone', 'tones', 'finish', 'context', 'detail', 'details', 'focal', 'point', 'comfort',
        'shift', 'space', 'spaces', 'room', 'rooms', 'home', 'homes', 'house', 'houses', 'year', 'years', 'time', 'times',
        'work', 'works', 'part', 'parts', 'piece', 'pieces', 'spot', 'spots', 'route', 'loss', 'sale', 'comparison',
        'lead', 'leads', 'bring', 'brings', 'keep', 'keeps', 'turn', 'turns', 'show', 'shows', 'leave', 'leaves', 'offer', 'offers',
        'choose', 'build', 'builds', 'replace', 'replaces', 'handle', 'handles', 'conceal', 'conceals', 'welcoming', 'playful', 'earthy',
        'visual', 'visually', 'classic', 'common', 'popular', 'smart', 'luxurious', 'minimalist', 'contemporary', 'stately', 'frameless', 'slatted',
    ];

    /** 常见细分英文实词到图库高频视觉词的通用映射 */
    public const VISUAL_TOKEN_SYNONYMS = [
        'bookcase' => ['bookshelf', 'library'],
        'bookcases' => ['bookshelf', 'library'],
        'countertop' => ['counter', 'kitchen'],
        'countertops' => ['counter', 'kitchen'],
        'backsplash' => ['tile', 'kitchen'],
        'backsplashes' => ['tile', 'kitchen'],
        'basin' => ['sink', 'bathroom'],
        'basins' => ['sink', 'bathroom'],
        'powder' => ['bathroom', 'vanity'],
        'shade' => ['blinds', 'curtain'],
        'shades' => ['blinds', 'curtain'],
        'flagstone' => ['stone', 'patio'],
        'gravel' => ['stone', 'pathway'],
        'spackle' => ['plaster', 'drywall'],
        'pantry' => ['shelf', 'kitchen'],
        'range' => ['stove', 'oven'],
        'trim' => ['molding', 'window'],
        'plank' => ['wood', 'timber'],
        'planks' => ['wood', 'timber'],
        'cedar' => ['wood', 'timber'],
        'porcelain' => ['ceramic', 'tile'],
        'quartzite' => ['marble', 'granite'],
        'rotary' => ['drill', 'tool'],
        'shower' => ['bathroom', 'bath'],
        'bathtub' => ['bathroom', 'bath'],
        'couch' => ['sofa', 'living'],
        'lawn' => ['grass', 'yard'],
        'backyard' => ['yard', 'garden'],
        'driveway' => ['paving', 'garage'],
    ];

    /**
     * 跨领域误入拦截组（零垂类硬编码，按目标站垂类词表自动放行）：
     * 若候选图命中某组强场景词，但目标站垂类词表不含该组任一允许词，则判定为跨类歪图。
     *
     * @var list<array{pattern: string, allow_if_domain_has: list<string>}>
     */
    public const CROSS_DOMAIN_GUARDS = [
        [
            'pattern' => '/\b(eyeshadow|eye[- ]shadow|makeup|make[- ]up|cosmetics?|lipstick|mascara|barbershop|barber|haircut|hairdresser|hairstyle|salon)\b/i',
            'allow_if_domain_has' => ['beauty', 'makeup', 'cosmetic', 'skincare', 'hair', 'fashion', 'grooming'],
        ],
        [
            'pattern' => '/\b(museum|cathedral|church|mosque|temple|palace|castle|monument|ruins|escalator|shopping[- ]mall|mall|airport|subway|metro[- ]station|stadium|conference[- ]room|meeting[- ]room|office[- ]lobby|building[- ]lobby|lobby|restaurant|nightclub)\b/i',
            'allow_if_domain_has' => ['travel', 'tourism', 'hotel', 'restaurant', 'dining', 'food', 'culture', 'history', 'museum', 'business', 'office', 'workplace', 'commercial', 'football', 'soccer', 'sports', 'stadium'],
        ],
        [
            'pattern' => '/\b(banknote|currency|cryptocurrency|bitcoin|mortgage|loan|piggy[- ]bank|dollar[- ]bill|stock[- ]market)\b/i',
            'allow_if_domain_has' => ['finance', 'money', 'invest', 'investing', 'investment', 'bank', 'banking', 'tax', 'retirement', 'mortgage', 'economy', 'crypto', 'wealth', 'budget', 'insurance'],
        ],
        [
            'pattern' => '/\b(angle[- ]grinder|metalwork|welding|welder|foundry|factory[- ]floor|industrial[- ]machine|excavator|bulldozer)\b/i',
            'allow_if_domain_has' => ['industrial', 'manufacturing', 'construction', 'machinery', 'metalwork', 'engineering', 'automotive'],
        ],
        [
            'pattern' => '/\b(sunglasses|eyewear|chess|chessboard|cassette|magnetic[- ]tape|vhs|vinyl[- ]record|beach|seashore|ocean[- ]wave|snow|snowflake|snowman|glacier)\b/i',
            'allow_if_domain_has' => ['travel', 'beach', 'fashion', 'eyewear', 'music', 'audio', 'game', 'gaming', 'chess', 'sports', 'winter', 'ski', 'weather', 'nature'],
        ],
    ];

    public static function isExcludedSubject(string $text): bool
    {
        return trim($text) !== '' && preg_match(self::EXCLUDE_SUBJECT, $text) === 1;
    }

    /**
     * 检查候选图元数据是否触发跨领域误入拦截（目标站垂类词表包含该组允许词时自动放行）。
     *
     * @param  list<string>  $domainTokens
     */
    public static function violatesCrossDomainGuard(string $text, array $domainTokens): bool
    {
        if (trim($text) === '') {
            return false;
        }

        $normalized = str_replace(['-', '_'], ' ', $text);
        $domainSet = array_flip(array_map('strtolower', $domainTokens));

        foreach (self::CROSS_DOMAIN_GUARDS as $guard) {
            if (preg_match($guard['pattern'], $normalized) !== 1) {
                continue;
            }

            $allowed = false;
            foreach ($guard['allow_if_domain_has'] as $allowWord) {
                $stem = self::simpleStem($allowWord);
                if (isset($domainSet[$allowWord]) || ($stem !== '' && isset($domainSet[$stem]))) {
                    $allowed = true;
                    break;
                }
            }

            if (! $allowed) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public static function tokenizeRelevantWords(string $text): array
    {
        $clean = strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $text) ?? '');
        $words = preg_split('/\s+/', trim($clean), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stopSet = array_flip(self::STOP_AND_AMBIGUOUS_WORDS);
        $set = [];

        foreach ($words as $w) {
            if (mb_strlen($w) < 3 || is_numeric($w) || isset($stopSet[$w])) {
                continue;
            }
            $set[$w] = true;
            $stem = self::simpleStem($w);
            if ($stem !== '' && mb_strlen($stem) >= 3 && ! isset($stopSet[$stem])) {
                $set[$stem] = true;
            }
        }

        return array_keys($set);
    }

    /**
     * 提取用于文章标题配图打分的具象主题词（过滤泛形容词/颜色词/动作词及额外忽略词，并展开通用视觉同义词）。
     *
     * @param  list<string>  $extraIgnoreWords
     * @return list<string>
     */
    public static function tokenizeTitleForScoring(string $articleTitle, array $extraIgnoreWords = []): array
    {
        $rawTokens = self::tokenizeRelevantWords($articleTitle);
        if ($rawTokens === []) {
            return [];
        }

        $ignore = array_flip(self::TITLE_SCORE_IGNORE_WORDS);
        foreach ($extraIgnoreWords as $ew) {
            $lower = strtolower(trim($ew));
            if ($lower !== '') {
                $ignore[$lower] = true;
                $stem = self::simpleStem($lower);
                if ($stem !== '') {
                    $ignore[$stem] = true;
                }
            }
        }

        $filtered = [];
        foreach ($rawTokens as $token) {
            if (isset($ignore[$token])) {
                continue;
            }
            $filtered[] = $token;
            $syn = self::VISUAL_TOKEN_SYNONYMS[$token] ?? self::VISUAL_TOKEN_SYNONYMS[self::simpleStem($token)] ?? null;
            if ($syn !== null) {
                foreach ($syn as $sw) {
                    $filtered[] = $sw;
                    $sStem = self::simpleStem($sw);
                    if ($sStem !== '') {
                        $filtered[] = $sStem;
                    }
                }
            }
        }

        return array_values(array_unique($filtered));
    }

    /**
     * 从任意英文文章标题自动构造 1–3 个去人名/品牌弯直撇号所有格的具象图库检索词。
     *
     * @param  list<string>  $extraIgnoreWords
     * @return list<string>
     */
    public static function buildTopicQueries(
        string $articleTitle,
        string $domainAnchor = '',
        array $extraIgnoreWords = [],
        int $maxQueries = 3,
    ): array {
        // 剥离双词人名所有格（Jenny Marrs’ / Christina Haack’s）与单词品牌所有格（Zillow’s / Ryobi’s）
        $cleaned = preg_replace('/\b[A-Z][a-z]+\s+[A-Z][a-z]+(?:[’\']s|s[’\'])(?=\s|$|[^A-Za-z0-9])/u', ' ', $articleTitle) ?? $articleTitle;
        $cleaned = preg_replace('/\b[A-Za-z0-9]+(?:[’\']s|s[’\'])(?=\s|$|[^A-Za-z0-9])/u', ' ', $cleaned) ?? $cleaned;
        // 剥离全大写品牌缩写（如 IKEA / BILLY / PVC）与 4 位年份
        $cleaned = preg_replace('/\b(?:[A-Z]{2,}|\d{4})\b/', ' ', $cleaned) ?? $cleaned;

        $rawWords = preg_split('/[^a-zA-Z]+/', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ignore = array_flip(array_merge(self::STOP_AND_AMBIGUOUS_WORDS, self::TITLE_SCORE_IGNORE_WORDS));
        foreach ($extraIgnoreWords as $ew) {
            foreach (self::tokenizeRelevantWords($ew) as $dw) {
                $ignore[$dw] = true;
            }
        }

        $concrete = [];
        foreach ($rawWords as $w) {
            $lower = strtolower($w);
            if (mb_strlen($lower) < 3 || str_ends_with($lower, 'ly')) {
                continue;
            }
            $stem = self::simpleStem($lower);
            if (isset($ignore[$lower]) || ($stem !== '' && isset($ignore[$stem]))) {
                continue;
            }
            $concrete[] = $lower;
        }
        $concrete = array_values(array_unique($concrete));
        if ($concrete === []) {
            return [];
        }

        $queries = [];
        $first = $concrete[0];
        $second = $concrete[1] ?? null;

        if ($second !== null) {
            $queries[] = $first.' '.$second;
        }

        foreach (array_slice($concrete, 0, 3) as $word) {
            $syn = self::VISUAL_TOKEN_SYNONYMS[$word] ?? self::VISUAL_TOKEN_SYNONYMS[self::simpleStem($word)] ?? null;
            if ($syn !== null) {
                $queries[] = implode(' ', array_slice($syn, 0, 2));
                break;
            }
        }

        if ($second !== null && isset($concrete[2])) {
            $queries[] = $second.' '.$concrete[2];
        }

        $anchor = strtolower(trim($domainAnchor));
        $anchorWord = $second !== null && mb_strlen($second) >= mb_strlen($first) ? $second : $first;
        if ($anchor !== '' && $anchorWord !== $anchor) {
            $queries[] = $anchorWord.' '.$anchor;
        } else {
            $queries[] = $anchorWord;
        }

        return array_slice(
            array_values(array_unique(array_filter($queries, static fn (string $q): bool => trim($q) !== ''))),
            0,
            max(1, $maxQueries)
        );
    }

    /**
     * 校验候选图（tags + source_url）与目标词集合是否存在至少 1 个词元交集。
     *
     * @param  list<string>  $tokens
     */
    public static function matchesAnyToken(string $tags, string $sourceUrl, array $tokens): bool
    {
        if ($tokens === []) {
            return true;
        }

        $haySet = self::extractHaystackTokenSet($tags, $sourceUrl);
        if ($haySet === []) {
            return false;
        }

        foreach ($tokens as $token) {
            if (isset($haySet[strtolower($token)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * 计算候选图命中的标题具象词数量（用于门槛校验与统计）。
     *
     * @param  list<string>  $topicTokens
     */
    public static function titleMatchCount(string $tags, string $sourceUrl, array $topicTokens): int
    {
        if ($topicTokens === []) {
            return 0;
        }

        $haySet = array_flip(self::tokenizeRelevantWords($tags.' '.self::extractUrlWords($sourceUrl)));
        if ($haySet === []) {
            return 0;
        }

        $hits = 0;
        foreach ($topicTokens as $token) {
            if (isset($haySet[$token])) {
                $hits++;
            }
        }

        return $hits;
    }

    /**
     * 通用主题候选图排序分（决定封面优先级）：
     * 1. 命中不同标题具象词数（×20，最高权重）；
     * 2. 第 1 标签直接命中标题主题词（+12，确保封面图以文章主题为主体而非边角配角）；
     * 3. 多标签重复提及主题词密度（每个标签 +3，上限 +9）；
     * 4. 与目标站点垂类词表交集（每词 +4，上限 +12，如 modern bathroom + interior design 胜过 plant + nature）。
     *
     * @param  list<string>  $topicTokens
     * @param  list<string>  $domainTokens
     */
    public static function scoreCandidate(string $tags, string $sourceUrl, array $topicTokens, array $domainTokens = []): int
    {
        if ($topicTokens === []) {
            return 0;
        }

        $urlWords = self::extractUrlWords($sourceUrl);
        $hayTokens = array_flip(self::tokenizeRelevantWords($tags.' '.$urlWords));
        $uniqueHits = 0;
        foreach ($topicTokens as $tk) {
            if (isset($hayTokens[$tk])) {
                $uniqueHits++;
            }
        }
        if ($uniqueHits < 1) {
            return 0;
        }

        $topicSet = array_flip($topicTokens);
        $tagParts = array_values(array_filter(array_map('trim', explode(',', $tags))));
        $primaryBonus = 0;
        $densityBonus = 0;

        foreach ($tagParts as $idx => $part) {
            $matchedPart = false;
            foreach (self::tokenizeRelevantWords($part) as $w) {
                if (isset($topicSet[$w])) {
                    $matchedPart = true;
                    break;
                }
            }
            if ($matchedPart) {
                if ($idx === 0) {
                    $primaryBonus = 12;
                }
                $densityBonus = min(9, $densityBonus + 3);
            }
        }

        $domainBonus = 0;
        foreach ($domainTokens as $dt) {
            if (isset($hayTokens[strtolower($dt)])) {
                $domainBonus = min(12, $domainBonus + 4);
            }
        }

        return ($uniqueHits * 20) + $primaryBonus + $densityBonus + $domainBonus;
    }

    /** 提取图库 URL 去数字编号后的 slug 前缀（拦截同摄影师连传的孪生图，如 -1412227 / -1412228） */
    public static function sourceUrlSlugPrefix(string $sourceUrl): string
    {
        $path = trim((string) parse_url($sourceUrl, PHP_URL_PATH), '/');
        if ($path === '') {
            return '';
        }

        $base = strtolower(basename($path));
        $prefix = preg_replace('/-\d+$/', '', $base) ?? $base;

        return mb_strlen($prefix) >= 8 ? $prefix : '';
    }

    /**
     * 幂等 alt 格式化：最多保留 $maxTags 个标签，优先保留命中主题词与垂类词的标签，保证入库与次日巡检一致。
     *
     * @param  list<string>  $priorityTokens
     */
    public static function formatAlt(
        string $tags,
        string $fallback,
        array $priorityTokens = [],
        int $maxTags = 4,
        int $maxChars = 100,
    ): string {
        if ($tags !== '') {
            $parts = array_values(array_unique(array_filter(
                array_map(static fn (string $t): string => trim(strip_tags($t)), explode(',', $tags))
            )));
            if ($parts !== []) {
                $tokenSet = array_flip(array_map('strtolower', $priorityTokens));
                $matched = [];
                $others = [];
                foreach ($parts as $part) {
                    $isRelevant = false;
                    foreach (self::tokenizeRelevantWords($part) as $w) {
                        if (isset($tokenSet[$w])) {
                            $isRelevant = true;
                            break;
                        }
                    }
                    if ($isRelevant) {
                        $matched[] = $part;
                    } else {
                        $others[] = $part;
                    }
                }
                $ordered = array_slice(array_merge($matched, $others), 0, max(1, $maxTags));

                return self::limitChars(ucfirst(implode(', ', $ordered)), $maxChars);
            }
        }

        return self::limitChars(ucfirst(trim($fallback)), $maxChars);
    }

    public static function simpleStem(string $word): string
    {
        if (mb_strlen($word) > 4 && str_ends_with($word, 'ies')) {
            return substr($word, 0, -3).'y';
        }
        if (mb_strlen($word) > 4 && str_ends_with($word, 'es') && preg_match('/(?:sh|ch|x|z|s)es$/', $word) === 1) {
            return substr($word, 0, -2);
        }
        if (mb_strlen($word) > 3 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss')) {
            return substr($word, 0, -1);
        }

        return $word;
    }

    private static function extractUrlWords(string $sourceUrl): string
    {
        $urlPath = (string) parse_url($sourceUrl, PHP_URL_PATH);

        return preg_replace('/[^a-z0-9]+/i', ' ', str_replace(['-', '_'], ' ', $urlPath)) ?? '';
    }

    /** @return array<string, bool> */
    private static function extractHaystackTokenSet(string $tags, string $sourceUrl): array
    {
        $haystack = strtolower(trim($tags.' '.self::extractUrlWords($sourceUrl)));
        if ($haystack === '') {
            return [];
        }

        $hayWords = array_values(array_unique(preg_split('/[^a-z0-9]+/', $haystack, -1, PREG_SPLIT_NO_EMPTY) ?: []));
        $haySet = [];
        foreach ($hayWords as $w) {
            $haySet[$w] = true;
            $stem = self::simpleStem($w);
            if ($stem !== '') {
                $haySet[$stem] = true;
            }
        }

        return $haySet;
    }

    private static function limitChars(string $value, int $maxChars): string
    {
        if (mb_strlen($value) <= $maxChars) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $maxChars), ',; ');
    }
}
