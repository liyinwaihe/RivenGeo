<?php
/**
 * RivenGeo - JSON-LD 结构化数据注入器
 *
 * 在页面 <head> 内输出 schema.org 结构化数据，帮助 AI 搜索引擎与大模型
 * 准确解析页面实体、作者权威性与内容属性（E-E-A-T 信号）：
 *   - WebSite      站点实体（含 potentialAction 搜索）
 *   - Person       博主实体（作者权威性）
 *   - BlogPosting  文章实体（标题/正文/日期/作者/图片/关键词）
 *   - BreadcrumbList 面包屑（层级理解）
 *
 * 通过 Typecho 的 beforeRender / afterRender 钩子工作，主题无需任何改动。
 *
 * @package RivenGeo
 */

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/** 跨版本兼容层（接口别名、Helper 定位） */
require_once __DIR__ . '/Compat.php';

/** 插件主类：Action/JsonLd 均依赖其配置读取与工具方法 */
require_once __DIR__ . '/Plugin.php';

class RivenGeo_JsonLd
{
    /** 注入标记：避免与 </head> 拼接逻辑冲突 */
    const MARKER = '<!--riven-geo-jsonld-->';

    /** 已注入标记（防止重复输出） */
    private static $injected = false;

    /**
     * 生成好的 JSON-LD 片段。
     * 用静态存储而非挂到 archive 动态属性上：Typecho\Widget 的 __get 会走
     * 插件路由解析，动态属性读写行为随版本而异，静态存储更可预期。
     * @var string
     */
    private static $jsonLd = '';

    /**
     * beforeRender 钩子：此时模板尚未渲染，可安全读取归档上下文。
     * @param mixed $archive
     */
    public static function beforeRender($archive)
    {
        if (!RivenGeo_Plugin::hasFeature('jsonld')) {
            return;
        }

        try {
            self::$jsonLd = self::build($archive);
        } catch (\Throwable $e) {
            /** 结构化数据生成失败不应影响页面渲染 */
            self::$jsonLd = '';
        }
    }

    /**
     * afterRender 钩子：模板已输出，</head> 已闭合，无需在此处理。
     */
    public static function afterRender($archive)
    {
    }

    /**
     * 取已生成的 JSON-LD 片段（供主题 head.php 输出）
     * @return string
     */
    public static function get()
    {
        return self::$jsonLd;
    }

    /**
     * 生成 JSON-LD 脚本内容
     * @param mixed $archive
     * @return string
     */
    public static function build($archive)
    {
        $options = Typecho_Widget::widget('Widget_Options');
        $db = Typecho_Db::get();

        $siteUrl = rtrim((string) $options->index, '/');
        $siteName = (string) $options->title;
        $siteDesc = trim((string) $options->description);

        /** 博主实体 */
        $userRow = $db->fetchRow($db->select('screenName', 'url', 'mail', 'created')
            ->from('table.users')->where('uid = ?', 1)->limit(1));
        $authorName = is_array($userRow) && !empty($userRow['screenName']) ? (string) $userRow['screenName'] : $siteName;
        $authorUrl = is_array($userRow) && !empty($userRow['url']) ? (string) $userRow['url'] : $siteUrl;

        $graph = array();

        /** WebSite */
        $website = array(
            '@type'    => 'WebSite',
            '@id'      => $siteUrl . '/#website',
            'url'      => $siteUrl,
            'name'     => $siteName,
        );
        if ($siteDesc !== '') {
            $website['description'] = $siteDesc;
        }
        $website['inLanguage'] = 'zh-CN';
        $website['publisher'] = array(
            '@type' => 'Person',
            '@id'   => $siteUrl . '/#author',
            'name'  => $authorName,
            'url'   => $authorUrl,
        );
        $website['potentialAction'] = array(
            '@type'       => 'SearchAction',
            'target'      => array(
                '@type'       => 'EntryPoint',
                'urlTemplate' => $siteUrl . '/search/{search_term_string}',
            ),
            'query-input' => 'required name=search_term_string',
        );
        $graph[] = $website;

        /** Person（博主） */
        $person = array(
            '@type' => 'Person',
            '@id'   => $siteUrl . '/#author',
            'name'  => $authorName,
            'url'   => $authorUrl,
        );
        if (is_array($userRow) && !empty($userRow['mail'])) {
            $person['email'] = 'mailto:' . $userRow['mail'];
        }
        $graph[] = $person;

        /** 文章详情页：补 BlogPosting 与面包屑 */
        if (is_object($archive) && method_exists($archive, 'is') && $archive->is('single')) {
            $cid = isset($archive->cid) ? (int) $archive->cid : 0;
            if ($cid > 0) {
                $row = $db->fetchRow($db->select()->from('table.contents')
                    ->where('cid = ?', $cid)->limit(1));
                if (is_array($row) && $row['type'] === 'post') {
                    $graph[] = self::blogPosting($row, $archive, $siteUrl, $authorName, $authorUrl, $db);
                    $graph[] = self::breadcrumb($row, $archive, $siteUrl, $db);
                }
            }
        }

        $json = json_encode(
            array('@context' => 'https://schema.org', '@graph' => $graph),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($json === false) {
            return '';
        }

        return '<script type="application/ld+json">' . $json . '</script>';
    }

    /**
     * BlogPosting 实体
     */
    private static function blogPosting(array $row, $archive, $siteUrl, $authorName, $authorUrl, $db)
    {
        $created = (int) $row['created'];
        $modified = (int) $row['modified'];

        $post = array(
            '@type'            => 'BlogPosting',
            'headline'         => trim((string) $row['title']),
            'datePublished'    => date('c', $created),
            'dateModified'     => date('c', $modified > 0 ? $modified : $created),
            'author'           => array(
                '@type' => 'Person',
                'name'  => $authorName,
                'url'   => $authorUrl,
            ),
            'publisher'        => array(
                '@type' => 'Person',
                'name'  => $authorName,
                'url'   => $authorUrl,
            ),
            'mainEntityOfPage' => array(
                '@type' => 'WebPage',
                '@id'   => self::currentUrl($archive, $siteUrl),
            ),
            'inLanguage'       => 'zh-CN',
        );

        /** 永久链接 */
        $url = self::permalink($archive, $row, $siteUrl, $db);
        if ($url !== '') {
            $post['url'] = $url;
            $post['mainEntityOfPage']['@id'] = $url;
        }

        /** 摘要：优先用 Typecho 自己算好的 excerpt */
        $desc = '';
        if (isset($archive->excerpt) && trim((string) $archive->excerpt) !== '') {
            $desc = trim((string) $archive->excerpt);
        } elseif (isset($archive->description)) {
            $desc = trim((string) $archive->description);
        }
        if ($desc !== '') {
            $desc = RivenGeo_Action::htmlToText($desc);
            if ($desc !== '') {
                $post['description'] = mb_substr($desc, 0, 300, 'UTF-8');
            }
        }

        /** 关键词 */
        if (isset($archive->keywords) && trim((string) $archive->keywords) !== '') {
            $kw = array_filter(array_map('trim', explode(',', (string) $archive->keywords)));
            if (count($kw) > 0) {
                $post['keywords'] = array_values($kw);
            }
        }

        /** 分类与标签 */
        $cats = self::metaNames($db, (int) $row['cid'], 'category');
        if (count($cats) > 0) {
            $post['articleSection'] = $cats;
        }
        $tags = self::metaNames($db, (int) $row['cid'], 'tag');
        if (count($tags) > 0) {
            $post['keywords'] = array_values(array_unique(array_merge(
                isset($post['keywords']) ? $post['keywords'] : array(),
                $tags
            )));
        }

        /** 封面图 */
        $img = self::firstImage($row['text']);
        if ($img !== '') {
            if (!preg_match('#^https?://#i', $img)) {
                $img = rtrim($siteUrl, '/') . '/' . ltrim($img, '/');
            }
            $post['image'] = array(
                '@type'  => 'ImageObject',
                'url'    => $img,
                'width'  => 1200,
                'height' => 630,
            );
        }

        /** 字数统计有助于 AI 判断内容深度 */
        $text = RivenGeo_Action::htmlToText($row['text']);
        if ($text !== '') {
            $post['wordCount'] = mb_strlen($text, 'UTF-8');
        }

        return $post;
    }

    /**
     * BreadcrumbList 实体
     */
    private static function breadcrumb(array $row, $archive, $siteUrl, $db)
    {
        $items = array(
            array(
                '@type'    => 'ListItem',
                'position' => 1,
                'name'     => '首页',
                'item'     => $siteUrl,
            ),
        );

        $catSlug = '';
        $catName = '';
        $cats = $db->fetchAll($db->select('name', 'slug')->from('table.relationships')
            ->where('cid = ?', (int) $row['cid'])
            ->join('table.metas', 'table.metas.mid = table.relationships.mid', Typecho_Db::INNER_JOIN)
            ->where('table.metas.type = ?', 'category')
            ->limit(1));
        if (isset($cats[0])) {
            $catName = (string) $cats[0]['name'];
            $catSlug = (string) $cats[0]['slug'];
        }
        if ($catName !== '') {
            $items[] = array(
                '@type'    => 'ListItem',
                'position' => 2,
                'name'     => $catName,
                'item'     => self::metaUrl('category', $catSlug, $siteUrl),
            );
        }

        $items[] = array(
            '@type'    => 'ListItem',
            'position' => count($items) + 1,
            'name'     => trim((string) $row['title']),
        );

        return array(
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $items,
        );
    }

    /**
     * 元数据 URL
     */
    private static function metaUrl($type, $slug, $siteUrl)
    {
        if ($slug === '') {
            return $siteUrl;
        }
        if (class_exists('Typecho_Router')) {
            return Typecho_Router::url($type, array('slug' => $slug, 'directory' => $slug), $siteUrl);
        }
        return \Typecho\Router::url($type, array('slug' => $slug, 'directory' => $slug), $siteUrl);
    }

    /**
     * 文章永久链接
     */
    private static function permalink($archive, array $row, $siteUrl, $db)
    {
        if (isset($archive->permalink)) {
            return (string) $archive->permalink;
        }

        $created = (int) $row['created'];
        $catSlug = '';
        $cats = $db->fetchAll($db->select('slug')->from('table.relationships')
            ->where('cid = ?', (int) $row['cid'])
            ->join('table.metas', 'table.metas.mid = table.relationships.mid', Typecho_Db::INNER_JOIN)
            ->where('table.metas.type = ?', 'category')
            ->limit(1));
        if (isset($cats[0])) {
            $catSlug = (string) $cats[0]['slug'];
        }

        $params = array(
            'cid'       => $row['cid'],
            'slug'      => urlencode((string) $row['slug']),
            'category'  => urlencode($catSlug),
            'directory' => urlencode($catSlug),
            'year'      => date('Y', $created),
            'month'     => date('m', $created),
            'day'       => date('d', $created),
            'created'   => $created,
            'author'    => '',
        );

        if (class_exists('Typecho_Router')) {
            return Typecho_Router::url('post', $params, $siteUrl);
        }
        return \Typecho\Router::url('post', $params, $siteUrl);
    }

    /**
     * 当前页面 URL
     */
    private static function currentUrl($archive, $siteUrl)
    {
        if (isset($archive->permalink) && $archive->permalink !== '') {
            return (string) $archive->permalink;
        }
        return $siteUrl;
    }

    /**
     * 取分类/标签名
     */
    private static function metaNames($db, $cid, $type)
    {
        $rows = $db->fetchAll($db->select('name')->from('table.relationships')
            ->where('cid = ?', (int) $cid)
            ->join('table.metas', 'table.metas.mid = table.relationships.mid', Typecho_Db::INNER_JOIN)
            ->where('table.metas.type = ?', $type));
        $names = array();
        foreach ($rows as $row) {
            $n = trim((string) $row['name']);
            if ($n !== '') {
                $names[] = $n;
            }
        }
        return $names;
    }

    /**
     * 正文首图（兼容 HTML <img> 与 Markdown 图片语法）
     */
    private static function firstImage($html)
    {
        $html = (string) $html;

        if (preg_match('#<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']#i', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        if (preg_match('/!\[[^\]]*\]\(\s*([^)\s]+)/', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        if (preg_match('/!\[[^\]]*\]\[([^\]]*)\]/', $html, $m)) {
            $ref = trim($m[1]);
            if ($ref !== '') {
                $escaped = preg_quote($ref, '/');
                if (preg_match('/^\s*\[' . $escaped . '\]:\s*(\S+)/mi', $html, $m2)) {
                    return html_entity_decode($m2[1], ENT_QUOTES, 'UTF-8');
                }
            }
            if (preg_match('/^\s*\[[^\]]+\]:\s*(\S+)/mi', $html, $m3)) {
                return html_entity_decode($m3[1], ENT_QUOTES, 'UTF-8');
            }
        }
        return '';
    }
}
