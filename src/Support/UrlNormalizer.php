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
        'fbclid', 'gclid', 'msclkid', 'mc_cid', 'mc_eid', 'ref', 'ref_src', 'source',
    ];

    public static function normalize(string $url): string
    {
        $url = trim($url);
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
            parse_str($parts['query'], $params);
            foreach (self::TRACKING_PARAMS as $k) {
                unset($params[$k]);
            }
            if ($params !== []) {
                ksort($params);
                $query = '?'.http_build_query($params);
            }
        }

        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    public static function hash(string $url): string
    {
        return sha1(self::normalize($url));
    }
}
