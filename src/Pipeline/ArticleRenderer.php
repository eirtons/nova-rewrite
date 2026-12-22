<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Support\Str;

/**
 * 文章正文后处理：
 * 1. 为每个 <h2> 注入唯一稳定的 slug 锚点并返回 toc 列表；
 * 2. 将原生 <table> 包裹在 <div class="tablewrap"> 中，防止移动端横向溢出。
 */
class ArticleRenderer
{
    /** @return array{html: string, toc: list<array{id: string, label: string}>} */
    public function render(string $bodyHtml): array
    {
        $toc = [];
        $used = [];

        $html = (string) preg_replace_callback('#<h2(\s[^>]*)?>(.*?)</h2>#is', function (array $m) use (&$toc, &$used): string {
            $attrs = (string) ($m[1] ?? '');
            $inner = (string) $m[2];
            $label = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5));

            $id = '';
            if (preg_match('/\bid=(["\'])([^"\']+)\1/i', $attrs, $idMatch)) {
                $id = Str::slug($idMatch[2]);
            }
            if ($id === '') {
                $id = Str::slug($label) ?: 'section';
            }

            $base = $id;
            $n = 2;
            while (isset($used[$id])) {
                $id = $base.'-'.$n++;
            }
            $used[$id] = true;
            $toc[] = ['id' => $id, 'label' => $label];

            return '<h2 id="'.e($id).'">'.$inner.'</h2>';
        }, $bodyHtml);

        $html = (string) preg_replace('#(?<!tablewrap">)<table\b(.*?)</table>#is', '<div class="tablewrap"><table$1</table></div>', $html);

        return ['html' => $html, 'toc' => $toc];
    }
}
