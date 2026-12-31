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
    public const EXCLUDE_SUBJECT = '/\b(ai[- ]generated|digital ?art|digitalartist|composite|photomontage|montage|collage|mockup|fantasy|abstract|neon|cgi|surreal|fractal|futuristic|cartoon|clipart|anime|illustration|vector|3d render|drawing|sketch|painting|watercolor|comic|pixel art|logo|icon|flag|diagram|chart|graph|screenshot|silhouette|wallpaper|backgrounds|watermark|infographic|template|banner|poster|flyer|frame|border|copy[- ]?space|pooping|poop|toilets?|urinals?|gout|adwords|google[- ]grants|wise[- ]saying|inspirational[- ]quotes?|motivational[- ]quotes?|quote[- ]cards?|text[- ]quotes?|inscriptions?|greeting[- ]?cards?|kermit|covid[- ]?19|face[- ]?masks?|christmas[- ]?motif|take[- ]?down)\b/i';

    /** 保底封面禁用纯装饰/排版/涂鸦特征（跨全垂类拦截，绝不作零空封面最后保底） */
    private const FALLBACK_UNSAFE_DECORATIVE_PATTERN = '/\b(wallpapers?|abstract[- ]?swirl|cartoons?|clipart|word[- ]?clouds?|lettering|typography|graffiti|silhouettes?)\b/i';

    /** 保底封面禁用古旧书卷/羊皮纸/书法特征（仅对历史/艺术/书籍/文学等强相关领域放行） */
    private const FALLBACK_ANTIQUATED_PATTERN = '/\b(scrolls?|parchment|papyrus|old[- ]books?|antique[- ]papers?|vintage[- ]papers?|book[- ]pages?|calligraphy)\b/i';

    /** @var list<string> */
    private const FALLBACK_ANTIQUATED_ALLOW_DOMAINS = [
        'history', 'art', 'arts', 'books', 'book', 'literature', 'museum', 'library', 'crafts', 'collectibles',
    ];

    /** 在图库搜索中极易跑偏或无具象含义的泛词/停用词（含 12 个英文月份全称与高歧义弱词） */
    public const STOP_AND_AMBIGUOUS_WORDS = [
        'us', 'and', 'or', 'the', 'of', 'for', 'in', 'on', 'to', 'a', 'an', 'with', 'from', 'into', 'every', 'your',
        'news', 'guide', 'guides', 'tip', 'tips', 'review', 'reviews', 'idea', 'ideas', 'basic', 'basics',
        'styling', 'style', 'styles', 'palette', 'palettes', 'trend', 'trends', 'strategy', 'strategies', 'planning', 'plan', 'plans',
        'management', 'overview', 'update', 'updates', 'general', 'everyday', 'personal', 'modern', 'best', 'top',
        'diy', 'pro', 'pros', 'how', 'tos', 'setup', 'setups', 'system', 'systems', 'routine', 'routines',
        'solution', 'solutions', 'story', 'stories', 'project', 'projects', 'change', 'changes', 'issue', 'issues',
        'help', 'care', 'maintenance', 'activity', 'activities', 'life', 'world', 'daily', 'local', 'public',
        'give', 'gives', 'add', 'adds', 'make', 'makes', 'can', 'new', 'more', 'look', 'feel', 'room', 'way', 'ways',
        // 12 个月份全称（防 March Madness 命中三八节咖啡杯等）
        'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december',
        // 高歧义弱修饰词/多义词（防 traditional ira -> traditional 命中和服、small business -> small 命中乐高等）
        'traditional', 'small', 'side', 'power', 'growth', 'textured', 'launch', 'move', 'switch', 'track',
        'label', 'trust', 'threat', 'risk', 'policy', 'word', 'agent', 'copilot', 'data', 'hand',
        'plate', 'cup', 'screen', 'machine', 'learning', 'deadline', 'deadlines',
        // Round 2 第二批单字多义词（防 remote->电视遥控器、plant->蜂蜜植物、storage->皮箱、window->旧楼窗户等）
        'remote', 'plant', 'panel', 'core', 'model', 'score', 'target', 'control', 'leak', 'pad',
        'smoking', 'window', 'independence', 'round', 'storage',
        // Round 3 高歧义科技/财经单字（须依赖复合短语或垂类词共同命中，严禁单字孤立配图）
        'server', 'token', 'hardware', 'framework', 'transfer', 'family', 'market', 'limit',
    ];

    /**
     * 仅在特定白名单垂类保留的条件性垂类词（避免跨领域误放行歪图，由宿主传入 domain 对照过滤）。
     *
     * @var array<string, list<string>>
     */
    public const CONDITIONAL_DOMAIN_TOKENS = [
        'treatment' => ['health', 'beauty'],
        'treatments' => ['health', 'beauty'],
        'organizer' => ['aitools', 'bizapps', 'smallbiz', 'education', 'collegeprep'],
        'organizers' => ['aitools', 'bizapps', 'smallbiz', 'education', 'collegeprep'],
        'office' => ['smallbiz', 'bizapps', 'itpro', 'aitools', 'marketing', 'finance', 'personalfinance', 'insurance', 'architecture', 'realestate'],
        'offices' => ['smallbiz', 'bizapps', 'itpro', 'aitools', 'marketing', 'finance', 'personalfinance', 'insurance', 'architecture', 'realestate'],
        'dining' => ['food', 'grilling', 'baking', 'travel'],
        'food' => ['food', 'grilling', 'baking', 'health', 'agriculture', 'travel', 'pets'],
        'foods' => ['food', 'grilling', 'baking', 'health', 'agriculture', 'travel', 'pets'],
        'coffee' => ['food', 'grilling', 'baking', 'travel'],
        'spice' => ['food', 'grilling', 'baking'],
        'spices' => ['food', 'grilling', 'baking'],
        'baking' => ['food', 'grilling', 'baking'],
        'vinegar' => ['food', 'grilling', 'baking'],
        'soda' => ['food', 'grilling', 'baking'],
        'display' => ['tech', 'gadgets', 'gaming', 'itpro', 'engineering', 'design', 'marketing', 'photography'],
        'displays' => ['tech', 'gadgets', 'gaming', 'itpro', 'engineering', 'design', 'marketing', 'photography'],
        'budget' => ['finance', 'personalfinance', 'retirement', 'creditrewards', 'insurance', 'smallbiz'],
        'budgets' => ['finance', 'personalfinance', 'retirement', 'creditrewards', 'insurance', 'smallbiz'],
        'saving' => ['finance', 'personalfinance', 'retirement', 'creditrewards', 'insurance', 'smallbiz'],
        'savings' => ['finance', 'personalfinance', 'retirement', 'creditrewards', 'insurance', 'smallbiz'],
        'tour' => ['travel', 'outdoors', 'realestate', 'architecture'],
        'tours' => ['travel', 'outdoors', 'realestate', 'architecture'],
        'art' => ['design', 'crafts', 'photography', 'entertainment', 'books', 'collectibles', 'architecture'],
        'arts' => ['design', 'crafts', 'photography', 'entertainment', 'books', 'collectibles', 'architecture'],
        'outdoor' => ['outdoors', 'gardening', 'homeexterior', 'travel', 'sports', 'photography'],
        'outdoors' => ['outdoors', 'gardening', 'homeexterior', 'travel', 'sports', 'photography'],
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
        'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
        'upper', 'lower', 'north', 'south', 'east', 'west', 'central', 'middle', 'start', 'head', 'shape', 'tone', 'line', 'gap', 'find', 'finds', 'double', 'doubles', 'anchor', 'anchors', 'hold', 'holds', 'become', 'becomes', 'fill', 'fills', 'share', 'shares', 'put', 'puts', 'set', 'sets', 'give', 'gives', 'take', 'takes', 'use', 'uses', 'guest', 'guests', 'rental', 'secondhand', 'reclaimed', 'salvaged', 'converted', 'conversion', 'extension', 'module', 'modules', 'piece', 'pieces', 'around', 'into', 'from', 'with', 'without', 'retired', 'studio', 'length', 'lengths',
        'display', 'displays', 'advice', 'week', 'weeks', 'connect', 'connects', 'connected',
        'pick', 'picks', 'choice', 'choices', 'block', 'blocks', 'where', 'when', 'what', 'why', 'which', 'while', 'month', 'months',
        'day', 'days', 'today', 'pair', 'pairs', 'paired', 'question', 'questions', 'answer', 'answers', 'mistake', 'mistakes',
        'reason', 'reasons', 'rule', 'rules', 'option', 'options', 'step', 'steps', 'factor', 'factors', 'benefit', 'benefits',
        'result', 'results', 'effect', 'impact', 'value', 'cost', 'costs', 'price', 'prices', 'worth', 'avoid', 'avoids',
        'create', 'creates', 'check', 'checks', 'need', 'needs', 'want', 'wants', 'know', 'knows', 'learn', 'try', 'tries',
        'clear', 'clears', 'bold', 'calm', 'quiet', 'thing', 'things', 'item', 'items', 'element', 'elements', 'feature', 'features',
        'makeover', 'refresh', 'upgrade', 'upgrades', 'transform', 'balance', 'contrast',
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
            'pattern' => '/\b(angle[- ]grinder|metalwork|welding|welder|foundry|factory[- ]floor|industrial[- ]machine|excavator|bulldozer|milling[- ]machine|lathe|cnc|drill[- ]press|steam[- ]engine|washing[- ]machine)\b/i',
            'allow_if_domain_has' => ['industrial', 'manufacturing', 'construction', 'machinery', 'metalwork', 'engineering', 'automotive'],
        ],
        [
            'pattern' => '/\b(power[- ]pole|transmission[- ]tower|high[- ]voltage|pylon|electrical[- ]cabinet|wires|power[- ]plant|cooling[- ]tower|nuclear[- ]power|turbine)\b/i',
            'allow_if_domain_has' => ['climate', 'energy', 'power', 'nuclear', 'industrial', 'engineering', 'utility', 'ev', 'electric', 'charging', 'battery'],
        ],
        [
            'pattern' => '/\b(sunglasses|eyewear|beach|seashore|ocean[- ]wave)\b/i',
            'allow_if_domain_has' => ['travel', 'beach', 'fashion', 'eyewear', 'outdoors'],
        ],
        [
            'pattern' => '/\b(chess|chessboard)\b/i',
            'allow_if_domain_has' => ['chess', 'game', 'gaming', 'sports'],
        ],
        [
            'pattern' => '/\b(cassette|magnetic[- ]tape|vhs|vinyl[- ]record)\b/i',
            'allow_if_domain_has' => ['music', 'audio', 'retro'],
        ],
        [
            'pattern' => '/\b(snow|snowflake|snowman|glacier)\b/i',
            'allow_if_domain_has' => ['winter', 'ski', 'weather', 'nature', 'climate', 'environment', 'ecology', 'conservation', 'outdoors', 'travel'],
        ],
        [
            'pattern' => '/\b(bird|birds|wildlife|plover|duck|eagle|seagull|pigeon|owl|deer|fox|squirrel|tree[- ]frog|giant[- ]trevally|jackfish|frog)\b/i',
            'allow_if_domain_has' => ['pets', 'animal', 'wildlife', 'nature', 'bird', 'outdoors', 'climate', 'environment', 'ecology', 'conservation', 'aquarium', 'fishing', 'biology', 'science'],
        ],
        [
            'pattern' => '/\b(teleconverter|focal[- ]length|camera[- ]lens|dslr)\b/i',
            'allow_if_domain_has' => ['photography', 'camera', 'lens'],
        ],
        [
            'pattern' => '/\b(tram|streetcar|light[- ]rail|locomotive|train[- ]station)\b/i',
            'allow_if_domain_has' => ['travel', 'transport', 'rail', 'train'],
        ],
        [
            'pattern' => '/\b(windmill|road[- ]sign|traffic[- ]sign|one[- ]way[- ]sign)\b/i',
            'allow_if_domain_has' => ['travel', 'transport', 'auto', 'automotive', 'outdoors'],
        ],
        [
            'pattern' => '/\b(portrait|headshot|selfie|full[- ]length|fashion[- ]model|photo[- ]studio|dancing|baby|babies|toddler|toddlers|infant|infants|newborn|newborns|girlfriends|friendship|hug|hugging|valentine|valentines|romance|romantic)\b/i',
            'allow_if_domain_has' => ['parenting', 'family', 'retirement', 'health', 'fitness', 'beauty', 'fashion', 'wedding', 'sports', 'lifestyle', 'people', 'dating', 'baby', 'kids'],
        ],
        [
            'pattern' => '/\b(elderly|elderly[- ]woman|elderly[- ]man|senior|woman|man|girl|boy|child|children|couple|student|students|teacher|teachers|developer|office[- ]worker)\b/i',
            'allow_if_domain_has' => ['parenting', 'family', 'retirement', 'health', 'fitness', 'beauty', 'fashion', 'wedding', 'sports', 'lifestyle', 'people', 'dating', 'baby', 'kids', 'education', 'school', 'k12', 'k12schools', 'college', 'career', 'workplace', 'tech', 'technology', 'itpro', 'ai', 'business', 'smallbiz', 'finance', 'personalfinance', 'cybersecurity', 'science', 'auto', 'automotive', 'ev', 'electric', 'charging'],
        ],
        [
            'pattern' => '/\b(forest|stream|river|waterfall|mountain|canyon|desert|autumn|sunset|sunrise|cliff|boulder|wilderness|dactylifera)\b/i',
            'allow_if_domain_has' => ['outdoors', 'travel', 'nature', 'camping', 'hiking', 'weather', 'photography', 'landscape', 'adventure', 'climate', 'environment', 'ecology', 'conservation'],
        ],
        [
            'pattern' => '/\b(spices?|seasonings?|paprika|turmeric|cinnamon|cumin|curry[- ]powder|chili[- ]powder|flour|dough|butter|bake|baking|bakery|pastry|pastries|cupcakes?|candies|candy|sweets|confections?|lollipops?|cookies?|biscuits?|glass[- ]of[- ]milk|cup[- ]of[- ]milk|milk[- ]bottle|milk[- ]pitcher|milk[- ]cookies|dairy|wine[- ]barrel|wooden[- ]barrel|oak[- ]barrel|beer[- ]barrel|whiskey[- ]barrel|barrel(?!\s+(?:chair|chairs|armchair|vault|ceiling))|breakfast|fried[- ]eggs?|sandwich|sandwiches|toast|coffee[- ]cup|coffee[- ]mug|mug|espresso|smoothie|cheese[- ]grater|liquor|alcohol|spirits|cocktail|whiskey|vodka|wine[- ]bottle|canapes?|appetizers?|finger[- ]food|hors[- ]?doeuvre|tapas|snacks?)\b/i',
            'allow_if_domain_has' => ['food', 'baking', 'grilling', 'cooking', 'recipe', 'culinary', 'agriculture', 'health', 'restaurant', 'dining', 'travel', 'wine', 'beverage'],
        ],
        [
            'pattern' => '/\b(honey|honeycomb|beeswax)\b/i',
            'allow_if_domain_has' => ['food', 'cooking', 'baking', 'beekeeping', 'agriculture', 'gardening', 'garden', 'nature'],
        ],
        [
            'pattern' => '/\b(toys?|lego|minifigures?|figurines?|dolls?|model[- ]cars?|toy[- ]cars?)\b/i',
            'allow_if_domain_has' => ['parenting', 'kids', 'toy', 'toys', 'gaming', 'collectibles', 'family'],
        ],
        [
            'pattern' => '/\b(kimono|geisha|geishas|traditional[- ]clothing|dancers?|ballerina|ballet|easter[- ]eggs?|halloween|lanterns?|barefoot|denim|jeans|fabric)\b/i',
            'allow_if_domain_has' => ['fashion', 'culture', 'travel', 'dance', 'holiday', 'crafts', 'art', 'clothing'],
        ],
        [
            'pattern' => '/\b(motorcycles?|motorbikes?|rally[- ]car|sports[- ]car|ferrari|suv|range[- ]rover|speed[- ]limit)\b/i',
            'allow_if_domain_has' => ['auto', 'automotive', 'ev', 'electric', 'motorcycle', 'racing', 'motorsports'],
        ],
        [
            'pattern' => '/\b(deep[- ]space|supernova|nebula|galaxy|constellation|cassiopeia)\b/i',
            'allow_if_domain_has' => ['space', 'astronomy', 'science', 'photography'],
        ],
        [
            'pattern' => '/\b(poker|pokerchip|poker[- ]chip|casino|gambling|roulette)\b/i',
            'allow_if_domain_has' => ['casino', 'gambling', 'poker', 'gaming'],
        ],
        [
            'pattern' => '/\b(hammer|claw[- ]hammer|wrench|screwdriver)\b/i',
            'allow_if_domain_has' => ['home', 'diy', 'tools', 'remodeling', 'construction', 'workshop'],
        ],
        [
            'pattern' => '/\b(sewing[- ]kit|sewing|needle[- ]thread|thread|scissors)\b/i',
            'allow_if_domain_has' => ['crafts', 'sewing', 'fashion', 'diy', 'tailoring', 'textile'],
        ],
        [
            'pattern' => '/\b(tesla[- ]coil|plasma)\b/i',
            'allow_if_domain_has' => ['science', 'physics', 'education'],
        ],
        [
            'pattern' => '/\b(flea[- ]market|postcard|vintage[- ]card)\b/i',
            'allow_if_domain_has' => ['collectibles', 'travel', 'crafts', 'history'],
        ],
        [
            'pattern' => '/\b(cockpit|pilot|aircraft|jet[- ]engine|turbofan|helicopter)\b/i',
            'allow_if_domain_has' => ['aviation', 'airline', 'flight', 'aerospace'],
        ],
        [
            'pattern' => '/\b(space[- ]shuttle|rockets?)\b/i',
            'allow_if_domain_has' => ['space', 'astronomy', 'aerospace'],
        ],
        [
            'pattern' => '/\b(cruise[- ]ship)\b/i',
            'allow_if_domain_has' => ['travel', 'cruise', 'maritime', 'boating'],
        ],
        [
            'pattern' => '/\b(floppy[- ]disks?)\b/i',
            'allow_if_domain_has' => ['retro', 'computing-history', 'museum'],
        ],
        [
            'pattern' => '/\b(remote[- ]control|tv[- ]remote)\b/i',
            'allow_if_domain_has' => ['tv', 'television', 'electronics', 'gadgets', 'audio', 'home-theater'],
        ],
        [
            'pattern' => '/\b(suitcase|luggage|packing)\b/i',
            'allow_if_domain_has' => ['travel', 'tourism', 'flights', 'hotel', 'vacation'],
        ],
        [
            'pattern' => '/\b(darts?|dartboard)\b/i',
            'allow_if_domain_has' => ['sports', 'games', 'gaming', 'pub'],
        ],
        [
            'pattern' => '/\b(faucets?|showerhead)\b/i',
            'allow_if_domain_has' => ['home', 'plumbing', 'remodeling', 'bathroom', 'interior'],
        ],
        [
            'pattern' => '/\b(cherry[- ]blossoms?|tulips|butterfly|butterflies|dandelion|volcano|hydrothermal|geothermal|rice[- ]field)\b/i',
            'allow_if_domain_has' => ['gardening', 'garden', 'plants', 'flowers', 'nature', 'outdoors', 'travel', 'climate', 'environment', 'ecology', 'conservation', 'science', 'geology', 'agriculture'],
        ],
        [
            'pattern' => '/\b(saluki|sighthound|greyhound)\b/i',
            'allow_if_domain_has' => ['pets', 'dog', 'dogs', 'animal', 'animals'],
        ],
        [
            'pattern' => '/\b(fist|clenched|riot[- ]squad|police)\b/i',
            'allow_if_domain_has' => ['law', 'crime', 'justice', 'policing'],
        ],
        [
            'pattern' => '/\b(auditorium|theatre[- ]seats)\b/i',
            'allow_if_domain_has' => ['theater', 'theatre', 'entertainment', 'architecture'],
        ],
        [
            'pattern' => '/\b(wheelchair)\b/i',
            'allow_if_domain_has' => ['health', 'medical', 'disability', 'accessibility'],
        ],
        [
            'pattern' => '/\b(pencil[- ]sharpener|broken[- ]pencil)\b/i',
            'allow_if_domain_has' => ['education', 'school', 'stationery', 'art', 'crafts'],
        ],
        [
            'pattern' => '/\b(tin[- ]can|gift[- ]box|parcel)\b/i',
            'allow_if_domain_has' => ['food', 'recycling', 'shopping', 'holiday', 'crafts'],
        ],
        [
            'pattern' => '/\b(rope|bollard)\b/i',
            'allow_if_domain_has' => ['marine', 'sailing', 'boating'],
        ],
        [
            'pattern' => '/\b(garlic|onions?|broccoli|cauliflower|cabbage|carrots?|potatoes?|tomatoes?|avocado|apples?|bananas?|lemons?|strawberries|eggplants?|aubergines?|vegetables?|veggies|lettuce|fresh[- ]herbs?|herbs?|basil|parsley|cilantro|rosemary|cooking|produce)\b/i',
            'allow_if_domain_has' => ['food', 'baking', 'grilling', 'cooking', 'recipe', 'garden', 'gardening', 'agriculture', 'health', 'outdoors'],
        ],
        [
            'pattern' => '/\b(doctors?|physicians?|nurses?|patients?|hospitals?|clinics?|medical|medicine|medications?|pharmacy|pharmacist|pills?|syringes?|stethoscope|consultation|diagnosis|prescription|surgery|surgeon|dentist|dental|therapist|healthcare|vaccine|ambulance)\b/i',
            'allow_if_domain_has' => ['health', 'medical', 'medicine', 'wellness', 'parenting', 'retirement', 'insurance', 'science', 'pets', 'veterinary'],
        ],
        [
            'pattern' => '/\b(tax|taxes|taxation|tax[- ]consultant|tax[- ]return|tax[- ]form|accountant|accounting|bookkeeping|payroll|paycheck|salary|salaries|invoice|invoices|audit|auditor|financial[- ]advisor|calendar[- ]pay|pay[- ]day|payday)\b/i',
            'allow_if_domain_has' => ['finance', 'money', 'tax', 'accounting', 'investing', 'investment', 'retirement', 'business', 'insurance', 'realestate'],
        ],
        [
            'pattern' => '/\b(keyboards?|computer[- ]mouse|mousepad|enter[- ]key|keycaps?|smartphones?|iphone|ipad|android[- ]phone|mobile[- ]phone|cell[- ]?phones?|laptop[- ]screen|computer[- ]screen|motherboard|microchip|usb[- ]drive|hard[- ]drive|headphones?|earbuds?|gamepad|joystick|server[- ]rack|data[- ]center)\b/i',
            'allow_if_domain_has' => ['tech', 'technology', 'gadget', 'software', 'hardware', 'cybersecurity', 'computing', 'engineering', 'gaming', 'audio', 'marketing', 'business', 'photography', 'education'],
        ],
        [
            'pattern' => '/\b(calendars?|day[- ]planner|year[- ]planner|weekly[- ]planner|planner[- ]\d{4}|datebook|agenda|question[- ]mark|exclamation[- ]mark|chalkboard|blackboard|whiteboard|sticky[- ]notes?|clipboard)\b/i',
            'allow_if_domain_has' => ['education', 'school', 'college', 'productivity', 'software', 'business', 'marketing', 'office'],
        ],
        [
            'pattern' => '/\b(statues?|sculptures?|madonna|virgin[- ]mary|jesus|christ|crucifix|saint|buddha|deity|altar|basilica|chapel|synagogue|abbey|monastery|shrine|exhibition|visitors[- ]exhibition|museum[- ]visitors)\b/i',
            'allow_if_domain_has' => ['travel', 'tourism', 'culture', 'history', 'architecture', 'religion', 'museum', 'art', 'photography'],
        ],
        [
            'pattern' => '/\b(graffiti|street[- ]art|berlin[- ]wall|vandalism|spray[- ]paint|street[- ]sign|signpost|billboard|highway[- ]sign)\b/i',
            'allow_if_domain_has' => ['travel', 'art', 'photography', 'entertainment', 'automotive', 'car', 'city'],
        ],
        [
            'pattern' => '/\b(garbage|trash|rubbish|litter|landfill|waste[- ]paper|crumpled[- ]paper|scrap[- ]paper|dumpster|junkyard|debris|trash[- ]can|garbage[- ]bag)\b/i',
            'allow_if_domain_has' => ['climate', 'environment', 'recycling', 'waste', 'science'],
        ],
        [
            'pattern' => '/\b(mandolin|guitars?|violins?|cello|pianos?|drums?|drumkit|trumpet|saxophone|flute|clarinet|banjo|ukulele|harp|accordion|orchestra|concert[- ]hall|musical[- ]instrument)\b/i',
            'allow_if_domain_has' => ['music', 'audio', 'instrument', 'entertainment', 'education', 'crafts', 'collectibles'],
        ],
        [
            'pattern' => '/\b(facades?|medieval|building[- ]infrastructure|infrastructure|skyscrapers?|cityscape|skyline|downtown|colonnade|bell[- ]tower|clock[- ]tower|roma[- ]ceiling|historic(?:al)?[- ]building|old[- ]town|cobblestone[- ]street|fountains?|outdoor[- ]faucet|drinking[- ]fountain|corrugated|left[- ]house|abandoned|derelict|urbex)\b/i',
            'allow_if_domain_has' => ['architecture', 'exterior', 'realestate', 'construction', 'travel', 'tourism', 'photography', 'outdoors', 'city'],
        ],
        [
            'pattern' => '/\b(cost[- ]of[- ]living|euros?|concept|creativity|idea[- ]lightbulb|lightbulb[- ]idea|smoke[- ]crack|incandescent[- ]smoke|dreamcatcher|straw[- ]bales?)\b/i',
            'allow_if_domain_has' => ['finance', 'economy', 'business', 'marketing', 'agriculture', 'farm', 'crafts', 'outdoors', 'travel'],
        ],
        [
            'pattern' => '/\b(grocery|supermarket|aisle|clothing[- ]store|fashion[- ]store|clothes[- ]rack|retail[- ]aisle)\b/i',
            'allow_if_domain_has' => ['retail', 'shopping', 'fashion', 'clothing', 'food', 'grocery', 'business', 'marketing'],
        ],
        [
            'pattern' => '/\b(dumbbells?|barbells?|kettlebells?|weight[- ]?lifting|weight[- ]?plates?|bench[- ]press|bodybuilding|bodybuilder)\b/i',
            'allow_if_domain_has' => ['fitness', 'health', 'wellness', 'sports', 'workout', 'exercise', 'gym', 'training', 'lifestyle'],
        ],
        [
            'pattern' => '/\b(soldiers?|military|army|infantry|troops|camouflage|warfare|battlefield|military[- ]uniform|armored[- ]vehicle|battle[- ]tank|artillery)\b/i',
            'allow_if_domain_has' => ['defense', 'defence', 'military', 'history', 'news', 'politics', 'world', 'security', 'geopolitics', 'veterans'],
        ],
        [
            'pattern' => '/\b(poverty|homeless|homelessness|beggar|beggars|begging|panhandler|panhandling|slum|slums|shantytown|destitute|impoverished|soup[- ]kitchen|homeless[- ]shelter)\b/i',
            'allow_if_domain_has' => ['news', 'society', 'policy', 'politics', 'charity', 'nonprofit', 'humanitarian', 'welfare', 'social'],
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

    /**
     * 仅返回用于跨领域守卫（violatesCrossDomainGuard）的规范化垂类核心标识词：
     * 严格隔离整站栏目描述泛词（如 "living space" / "auto insurance" / "credit history"），
     * 防止泛词击穿航空、汽车或宇宙等不相干守卫组。
     *
     * @return list<string>
     */
    public static function guardDomainTokens(string $domain, string $domainLabel = ''): array
    {
        $normDomain = strtolower(trim($domain));
        $tokens = [];

        if ($normDomain !== '') {
            $tokens[] = $normDomain;
            foreach (preg_split('/[^a-z0-9]+/', $normDomain, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (mb_strlen($part) >= 2 && ! is_numeric($part)) {
                    $tokens[] = $part;
                }
            }
        }

        if ($domainLabel !== '') {
            $leakyCrossWords = ['space', 'history', 'auto'];
            foreach (self::tokenizeRelevantWords($domainLabel) as $tok) {
                if (in_array($tok, $leakyCrossWords, true) && $tok !== $normDomain) {
                    continue;
                }
                $tokens[] = $tok;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * 按 CONDITIONAL_DOMAIN_TOKENS 过滤非目标垂类的歧义词（上沉自宿主池服务，保证零垂类误放行）。
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    public static function filterConditionalDomainTokens(array $tokens, string $domain): array
    {
        $normalizedDomain = strtolower(trim($domain));

        return array_values(array_filter(
            $tokens,
            static function (string $token) use ($normalizedDomain): bool {
                $lower = strtolower($token);
                if (! isset(self::CONDITIONAL_DOMAIN_TOKENS[$lower])) {
                    return true;
                }

                return in_array($normalizedDomain, self::CONDITIONAL_DOMAIN_TOKENS[$lower], true);
            }
        ));
    }

    /**
     * 归一化标题/关键词中的歧义复合词（如将非美食/美妆领域的 "powder room" / "powder bath" 替换为 "bathroom vanity"）。
     */
    public static function normalizeTitleForMatching(string $articleTitle, string $domain = ''): string
    {
        $normalizedDomain = strtolower(trim($domain));
        if (in_array($normalizedDomain, ['food', 'baking', 'beauty'], true)) {
            return $articleTitle;
        }

        return preg_replace('/\bpowder[-\s]+(?:rooms?|baths?|bathrooms?)\b/iu', 'bathroom vanity', $articleTitle) ?? $articleTitle;
    }

    /**
     * 多词短语优先的领域相关性判定：
     * 1. 先检查完整多词短语是否连续命中 tags/source_url（如 "traditional ira" / "small business" / "machine learning"），
     *    严禁将复合短语拆成高歧义单字独立放行；
     * 2. 回退到经 STOP_AND_AMBIGUOUS_WORDS 与 CONDITIONAL_DOMAIN_TOKENS 过滤后的有效单词交集。
     *
     * @param  list<string>  $phrases
     * @param  list<string>  $fallbackTokens
     */
    public static function matchesDomainPhrases(
        string $tags,
        string $sourceUrl,
        array $phrases,
        array $fallbackTokens = [],
        string $domain = '',
    ): bool {
        $hayNormalized = strtolower(trim(str_replace(['-', '_'], ' ', $tags).' '.self::extractUrlWords($sourceUrl)));
        if ($hayNormalized === '') {
            return false;
        }

        foreach ($phrases as $phrase) {
            $clean = strtolower(trim((string) preg_replace('/[^a-z0-9\s]+/i', ' ', $phrase)));
            if ($clean === '') {
                continue;
            }
            $words = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) >= 2) {
                $pattern = '/\b'.implode('\s+', array_map(static fn (string $w): string => preg_quote($w, '/'), $words)).'\b/i';
                if (preg_match($pattern, $hayNormalized) === 1) {
                    return true;
                }
            }
        }

        $safeTokens = self::filterConditionalDomainTokens(
            self::tokenizeRelevantWords(implode(' ', $phrases)),
            $domain
        );
        $merged = array_values(array_unique(array_merge($safeTokens, self::filterConditionalDomainTokens($fallbackTokens, $domain))));

        return $merged !== [] && self::matchesAnyToken($tags, $sourceUrl, $merged);
    }

    /**
     * 校验候选图（使用原始全量 tags + source_url）是否同时通过黑名单与跨领域守卫。
     *
     * @param  list<string>  $domainTokens
     */
    public static function passesIngestionGuards(
        string $tags,
        string $sourceUrl,
        string $author = '',
        array $domainTokens = [],
    ): bool {
        if (self::isExcludedSubject(trim($tags.' '.$sourceUrl.' '.$author))) {
            return false;
        }

        return ! self::violatesCrossDomainGuard(trim($tags.' '.$sourceUrl), $domainTokens);
    }

    /**
     * 零空封面最后保底安全校验：先执行常规黑名单与跨领域守卫，
     * 再过滤明显偏题/古旧/装饰性、不适合作为通用保底封面的视觉特征（强相关历史/艺术/书籍/文学域对古旧书卷类合理放行）。
     *
     * @param  list<string>  $domainTokens
     */
    public static function isSafeFallbackCandidate(string $tags, string $sourceUrl, string $author = '', array $domainTokens = []): bool
    {
        if (! self::passesIngestionGuards($tags, $sourceUrl, $author, $domainTokens)) {
            return false;
        }

        $normalized = strtolower(trim(str_replace(['-', '_'], ' ', $tags).' '.self::extractUrlWords($sourceUrl)));
        if ($normalized === '') {
            return false;
        }
        $semantic = trim((string) preg_replace('/\b(?:photos?|images?|imgs?|jpe?g|png|webp|gif|svg|media|uploads?|files?)\b|\d+/', '', $normalized));
        if (preg_match('/[a-z]{2,}/', $semantic) !== 1) {
            return false;
        }

        if (preg_match(self::FALLBACK_UNSAFE_DECORATIVE_PATTERN, $normalized) === 1) {
            return false;
        }

        if (preg_match(self::FALLBACK_ANTIQUATED_PATTERN, $normalized) === 1) {
            $domainSet = array_flip(array_map('strtolower', $domainTokens));
            foreach (self::FALLBACK_ANTIQUATED_ALLOW_DOMAINS as $allowWord) {
                $stem = self::simpleStem($allowWord);
                if (isset($domainSet[$allowWord]) || ($stem !== '' && isset($domainSet[$stem]))) {
                    return true;
                }
            }

            return false;
        }

        return true;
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
            if ($stem !== '' && mb_strlen($stem) >= 3 && ! is_numeric($stem) && ! isset($stopSet[$stem])) {
                $set[$stem] = true;
            }
        }

        return array_map('strval', array_keys($set));
    }

    /**
     * 提取用于文章标题配图打分的具象主题词（过滤泛形容词/颜色词/动作词及额外忽略词，并展开通用视觉同义词）。
     *
     * @param  list<string>  $extraIgnoreWords
     * @return list<string>
     */
    public static function tokenizeTitleForScoring(string $articleTitle, array $extraIgnoreWords = [], string $domain = ''): array
    {
        $normalizedTitle = self::normalizeTitleForMatching($articleTitle, $domain);
        $rawTokens = self::tokenizeRelevantWords($normalizedTitle);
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
     * 若传入 $domainTokens，优先把命中本站垂类词表或通用视觉词表的词排在前面，避免地名/工作室名（如 Kentish/Dulwich/Boulder）抢占检索词。
     *
     * @param  list<string>  $extraIgnoreWords
     * @param  list<string>  $domainTokens
     * @return list<string>
     */
    public static function buildTopicQueries(
        string $articleTitle,
        string $domainAnchor = '',
        array $extraIgnoreWords = [],
        int $maxQueries = 3,
        array $domainTokens = [],
    ): array {
        // 剥离 "powder room" / "powder bath" 复合词（非美食/美妆域），防止图库搜出香料/面粉粉末
        $articleTitle = self::normalizeTitleForMatching($articleTitle, $domainAnchor);
        // 剥离双词人名所有格（如 "First Last's"）与单词品牌所有格（如 "Brand's"）
        $cleaned = preg_replace('/\b[A-Z][a-z]+\s+[A-Z][a-z]+(?:[’\']s|s[’\'])(?=\s|$|[^A-Za-z0-9])/u', ' ', $articleTitle) ?? $articleTitle;
        $cleaned = preg_replace('/\b[A-Za-z0-9]+(?:[’\']s|s[’\'])(?=\s|$|[^A-Za-z0-9])/u', ' ', $cleaned) ?? $cleaned;
        // 剥离全大写品牌缩写（2+ 字母）与 4 位年份/年代词（如 2026 / 1970s）
        $cleaned = preg_replace('/\b(?:[A-Z]{2,}|\d{4}s?)\b/', ' ', $cleaned) ?? $cleaned;

        $rawWords = preg_split('/[^a-zA-Z]+/', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ignore = array_flip(array_merge(self::STOP_AND_AMBIGUOUS_WORDS, self::TITLE_SCORE_IGNORE_WORDS));
        foreach ($extraIgnoreWords as $ew) {
            foreach (self::tokenizeRelevantWords($ew) as $dw) {
                $ignore[$dw] = true;
            }
        }

        $domainSet = array_flip(array_map('strtolower', $domainTokens));
        $visualSet = self::knownVisualTokenSet();
        $prioritized = [];
        $fallback = [];

        foreach ($rawWords as $w) {
            $lower = strtolower($w);
            if (mb_strlen($lower) < 3 || str_ends_with($lower, 'ly')) {
                continue;
            }
            $stem = self::simpleStem($lower);
            if (isset($ignore[$lower]) || ($stem !== '' && isset($ignore[$stem]))) {
                continue;
            }
            $isKnownVisual = isset($visualSet[$lower])
                || ($stem !== '' && isset($visualSet[$stem]))
                || isset($domainSet[$lower])
                || ($stem !== '' && isset($domainSet[$stem]));

            if ($isKnownVisual) {
                $prioritized[] = $lower;
            } else {
                $fallback[] = $lower;
            }
        }

        $prioritized = array_values(array_unique($prioritized));
        $fallback = array_values(array_unique(array_diff($fallback, $prioritized)));
        $concrete = array_merge($prioritized, $fallback);
        if ($concrete === []) {
            return [];
        }

        $anchor = strtolower(trim($domainAnchor));
        $queries = [];
        $first = $concrete[0];
        $second = $concrete[1] ?? null;

        // 优先用已确认属于本站垂类/视觉词表的词组合，防止未知地名混入 Query 1
        if (count($prioritized) >= 2) {
            $queries[] = $prioritized[0].' '.$prioritized[1];
        } elseif (count($prioritized) === 1 && $anchor !== '' && $prioritized[0] !== $anchor) {
            $queries[] = $prioritized[0].' '.$anchor;
        } elseif ($second !== null) {
            $queries[] = $first.' '.$second;
        }

        foreach (array_slice($concrete, 0, 3) as $word) {
            $syn = self::VISUAL_TOKEN_SYNONYMS[$word] ?? self::VISUAL_TOKEN_SYNONYMS[self::simpleStem($word)] ?? null;
            if ($syn !== null) {
                $queries[] = implode(' ', array_slice($syn, 0, 2));
                break;
            }
        }

        if ($second !== null) {
            $queries[] = $first.' '.$second;
        }

        $anchorWord = $prioritized[0] ?? ($second !== null && mb_strlen($second) >= mb_strlen($first) ? $second : $first);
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
     * 校验主题搜图候选是否同时满足「命中标题词 + 垂类上下文兜底」，
     * 防止未知地名/人名（如 Kentish/Dulwich/Boulder）单独命中海鸟、电车、相机镜头或山石。
     *
     * @param  list<string>  $topicTokens
     * @param  list<string>  $domainTokens
     */
    public static function passesTopicAndDomainGate(
        string $tags,
        string $sourceUrl,
        array $topicTokens,
        array $domainTokens = [],
    ): bool {
        if ($topicTokens === []) {
            return false;
        }

        $haySet = self::extractHaystackTokenSet($tags, $sourceUrl);
        if ($haySet === []) {
            return false;
        }

        $domainSet = array_flip(array_map('strtolower', $domainTokens));
        $visualSet = self::knownVisualTokenSet();
        $matchedAnyTopic = false;
        $matchedKnownTopic = false;

        foreach ($topicTokens as $tk) {
            if (! isset($haySet[$tk])) {
                continue;
            }
            $matchedAnyTopic = true;
            $stem = self::simpleStem($tk);
            if (
                isset($domainSet[$tk])
                || ($stem !== '' && isset($domainSet[$stem]))
                || isset($visualSet[$tk])
                || ($stem !== '' && isset($visualSet[$stem]))
            ) {
                $matchedKnownTopic = true;
            }
        }

        if (! $matchedAnyTopic) {
            return false;
        }

        // 美式橄榄球主题严禁误配英式足球/角球/门将实拍图
        $americanFootballSignals = ['nfl', 'quarterback', 'touchdown', 'gridiron', 'linebacker', 'scrimmage', 'superbowl'];
        if (array_intersect($topicTokens, $americanFootballSignals) !== []) {
            $normalizedMeta = str_replace(['-', '_'], ' ', $tags.' '.self::extractUrlWords($sourceUrl));
            if (preg_match('/\b(soccer|corner\s+ball|futsal|goalkeeper|penalty\s+kick)\b/i', $normalizedMeta) === 1) {
                return false;
            }
        }

        if ($domainTokens === [] || $matchedKnownTopic) {
            return true;
        }

        // 若命中的是未知词（如地名/人名/冷门词），则候选图自身必须至少命中 1 个本站垂类词
        foreach ($domainTokens as $dt) {
            if (isset($haySet[strtolower($dt)])) {
                return true;
            }
        }

        return false;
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

    /**
     * 规范化 AI 输出的具象配图检索词（2 条以内、纯英文短词组，供图库池精准搜图）。
     *
     * @return list<string>
     */
    public static function normalizePreferredQueries(mixed $raw, int $max = 2): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[,;\n]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $queries = [];
        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }
            $clean = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9\s]+/', ' ', strip_tags($item))));
            $words = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $words = array_values(array_filter($words, static fn (string $w): bool => mb_strlen($w) >= 2 && ! is_numeric($w)));
            if ($words === []) {
                continue;
            }
            $phrase = implode(' ', array_slice($words, 0, 4));
            if (mb_strlen($phrase) >= 4 && mb_strlen($phrase) <= 48) {
                $queries[] = $phrase;
            }
        }

        return array_slice(array_values(array_unique($queries)), 0, max(1, $max));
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

    /** @return array<string, bool> */
    private static function knownVisualTokenSet(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $set = [];
        foreach (self::VISUAL_TOKEN_SYNONYMS as $k => $values) {
            $set[$k] = true;
            $kStem = self::simpleStem($k);
            if ($kStem !== '') {
                $set[$kStem] = true;
            }
            foreach ($values as $v) {
                $set[$v] = true;
                $vStem = self::simpleStem($v);
                if ($vStem !== '') {
                    $set[$vStem] = true;
                }
            }
        }

        return $cached = $set;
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
