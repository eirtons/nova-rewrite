<?php

namespace Inova\NovaRewrite\Support;

/**
 * 源站 URL 规范化：剥离常见追踪参数与 #fragment，统一小写 scheme/host、默认端口、尾斜杠与查询参数排序，
 * 供采集去重与任务幂等键复用。
 */
class UrlNormalizer
{
    private const TRACKING_PARAMS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
        'utm_name', 'utm_cid', 'utm_reader', 'utm_referrer',
        'fbclid', 'gclid', 'msclkid', 'mc_cid', 'mc_eid', 'ref', 'ref_src',
        'spm', 'source', 'rss', 'igshid',
    ];

    public static function normalize(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return $url;
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) && ! in_array((int) $parts['port'], [80, 443], true) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '/';
        $path = (string) (preg_replace('#/+#', '/', $path) ?: '/');
        if ($path !== '/' && ! str_contains(basename($path), '.')) {
            $path = rtrim($path, '/').'/';
        }

        $query = '';
        if (! empty($parts['query'])) {
            // 手工按 & 分割保留原参数名，避免 PHP parse_str() 将带 "." 或空格的参数名篡改为下划线
            $keptPairs = [];
            foreach (explode('&', $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $eqPos = strpos($pair, '=');
                $rawKey = $eqPos === false ? $pair : substr($pair, 0, $eqPos);
                if (in_array(strtolower(urldecode($rawKey)), self::TRACKING_PARAMS, true)) {
                    continue;
                }
                $keptPairs[] = $pair;
            }
            if ($keptPairs !== []) {
                sort($keptPairs, SORT_STRING);
                $query = '?'.implode('&', $keptPairs);
            }
        }

        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    /**
     * 对含未编码空格或非 ASCII 字符的远程 http(s) URL 做 path 百分号编码，不二次编码已有 %XX。
     */
    public static function encodeRemote(string $url): ?string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        if (filter_var($url, FILTER_VALIDATE_URL)) {
            return $url;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path !== '') {
            $path = (string) preg_replace_callback(
                '/[^\x21-\x7E]|[\s"\'<>\\\\^`{|}]/u',
                static fn (array $m): string => rawurlencode($m[0]),
                $path
            );
        }

        $rebuilt = $parts['scheme'].'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .$path
            .(isset($parts['query']) ? '?'.str_replace(' ', '%20', $parts['query']) : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');

        return filter_var($rebuilt, FILTER_VALIDATE_URL) ? $rebuilt : null;
    }

    public static function hash(string $url): string
    {
        return sha1(self::normalize($url));
    }
}
