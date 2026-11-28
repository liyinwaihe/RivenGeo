<?php
/**
 * RivenGeo 动作处理：AI 友好的内容摘要接口与 llms.txt 输出。
 *
 * 路由：/geo/feed.json  →  JSON 结构化摘要
 *       /geo/feed.md    →  Markdown 摘要
 *       /geo/llms.txt   →  站点说明书（等价 /llms.txt）
 * 动作：/action/rivengeo?do=clear  →  后台清空缓存（管理员 + CSRF）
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

class RivenGeo_Action extends Typecho_Widget implements Widget_Interface_Do
{
    /** @var Typecho_Db */
    private $db;

    /** @var Widget_Options */
    private $options;

    /** 与官方 Action 一致：不自定义构造函数（基类签名严格），
     *  也不能定义 init()（基类已有 protected init()），在入口处初始化成员。 */
    private function setupFields()
    {
        $this->db      = Typecho_Db::get();
        $this->options = Typecho_Widget::widget('Widget_Options');
    }

    /**
     * /action/rivengeo 入口
     */
    public function action()
    {
        $this->setupFields();
        $do = (string) $this->request->get('do');

        if ($do === 'clear') {
            $user = Typecho_Widget::widget('Widget_User');
            if (!$user->pass('administrator', true)) {
                $this->response->redirect($this->options->index);
                return;
            }
            /** 后台配置页给出的链接自带安全令牌 */
            riven_geo_helper()::security()->protect();
            RivenGeo_Plugin::clearCache();
            $this->response->redirect($this->options->adminUrl('options-plugin.php?config=RivenGeo', true));
            return;
        }

        $this->index();
    }

    /**
     * 路由分发：各端点均有独立路由与独立 action 方法，
     * 这里只作 /action/rivengeo 的备用入口。
     */
    public function index()
    {
        $this->setupFields();
        $this->logCrawler();

        $path = (string) $this->request->get('path');
        $path = ltrim($path, '/');

        switch ($path) {
            case 'feed.json':
                $this->feedJson();
                return;
            case 'feed.md':
                $this->feedMarkdown();
                return;
            case 'llms.txt':
                $this->llmsTxt();
                return;
            case 'llms-full.txt':
                $this->llmsFullTxt();
                return;
            default:
                $this->notFound();
                return;
        }
    }

    /* ==================== 输出端点 ==================== */

    /**
     * /geo/feed.json —— 机器可读的结构化摘要
     */
    public function feedJson()
    {
        $this->setupFields();
        if (!RivenGeo_Plugin::hasFeature('feed')) {
            $this->notFound();
            return;
        }

        $payload = $this->buildFeed();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            $json = '{"error":"json_encode_failed"}';
        }

        $this->respondWithCache($json, 'application/json', RivenGeo_Plugin::CACHE_FEED);
    }

    /**
     * /geo/feed.md —— 同样内容的 Markdown 呈现
     */
    public function feedMarkdown()
    {
        $this->setupFields();
        if (!RivenGeo_Plugin::hasFeature('feed')) {
            $this->notFound();
            return;
        }

        $payload = $this->buildFeed();
        $md = $this->renderMarkdown($payload);

        $this->respondWithCache($md, 'text/markdown', RivenGeo_Plugin::CACHE_FEED_MD);
    }

    /**
     * /llms.txt —— 面向大模型的站点说明书（摘要版）
     */
    public function llmsTxt()
    {
        $this->setupFields();
        $this->llmsOutput(false);
    }

    /**
     * /llms-full.txt —— 面向大模型的站点说明书（全文版）
     */
    public function llmsFullTxt()
    {
        $this->setupFields();
        $this->llmsOutput(true);
    }

    /**
     * llms.txt 输出实现
     * @param bool $full 是否输出全文版
     */
    private function llmsOutput($full)
    {
        if (!RivenGeo_Plugin::hasFeature('llms')) {
            $this->notFound();
            return;
        }

        $text = $this->buildLlms($full);

        $this->respondWithCache(
            $text,
            'text/plain',
            $full ? RivenGeo_Plugin::CACHE_LLMSFULL : RivenGeo_Plugin::CACHE_LLMS
        );
    }

    /**
     * 404
     */
    public function notFound()
    {
        $this->setupFields();
        $this->response->setStatus(404);
        $this->response->throwContent('Not Found', 'text/plain');
    }

    /* ==================== 缓存与响应 ==================== */

    /**
     * 带缓存的输出：命中则协商 304，否则输出并落盘。
     * 输出必须走 Widget\Response 的 throw* 系列（内部 respond() 统一发头）。
     */
    private function respondWithCache($content, $contentType, $cacheName)
    {
        $cacheFile = RivenGeo_Plugin::cacheFile($cacheName);
        $ttl = (int) RivenGeo_Plugin::cfg('cacheTtl', 3600);

        $mtime = 0;
        if ($cacheFile && is_file($cacheFile)) {
            $mtime = (int) filemtime($cacheFile);
            if ($ttl > 0 && (time() - $mtime) < $ttl) {
                $cached = @file_get_contents($cacheFile);
                if (is_string($cached) && $cached !== '') {
                    $content = $cached;
                }
            }
        }

        if ($mtime === 0 || ($ttl > 0 && (time() - $mtime) >= $ttl)) {
            if ($cacheFile && $ttl > 0) {
                @file_put_contents($cacheFile, $content, LOCK_EX);
                $mtime = time();
            }
        }

        $etag = '"' . md5($content) . '"';
        $this->response->setHeader('ETag', $etag);
        $this->response->setHeader('X-Robots-Tag', 'all');
        $this->response->setHeader('Access-Control-Allow-Origin', '*');

        $inm = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : '';
        if ($inm !== '' && $inm === $etag) {
            $this->response->setStatus(304);
            $this->response->throwContent('', $contentType);
            return;
        }

        $ims = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;
        if ($ims && $mtime && $ims >= $mtime) {
            $this->response->setStatus(304);
            $this->response->throwContent('', $contentType);
            return;
        }

        if ($mtime) {
            $this->response->setHeader('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
        }

        $this->response->throwContent($content, $contentType);
    }

    /* ==================== 数据装配 ==================== */

    /**
     * 构建结构化摘要数据
     * @return array
     */
    private function buildFeed()
    {
        $limit = (int) RivenGeo_Plugin::cfg('feedLimit', 50);
        if ($limit < 1) {
            $limit = 50;
        }
        if ($limit > 500) {
            $limit = 500;
        }
        $summaryLen = (int) RivenGeo_Plugin::cfg('summaryLength', 300);
        if ($summaryLen < 50) {
            $summaryLen = 300;
        }

        $rows = $this->db->fetchAll($this->db->select()->from('table.contents')
            ->where('type = ?', 'post')
            ->where('status = ?', 'publish')
            ->order('table.contents.created', Typecho_Db::SORT_DESC)
            ->limit($limit * 3));

        $items = array();
        foreach ($rows as $row) {
            if (count($items) >= $limit) {
                break;
            }
            if ($this->skipByPassword($row)) {
                continue;
            }
            $items[] = $this->buildItem($row, $summaryLen);
        }

        $siteName = (string) $this->options->title;
        $siteDesc = trim((string) $this->options->description);
        if ($siteDesc === '') {
            $siteDesc = $this->options->description;
        }

        return array(
            'version'    => '1.0',
            'generator'  => 'RivenGeo for Typecho',
            'site'       => array(
                'title'       => $siteName,
                'description' => $siteDesc,
                'url'         => $this->options->index,
                'language'    => 'zh-CN',
                'author'      => $this->authorInfo(),
            ),
            'generated'  => gmdate('c'),
            'count'      => count($items),
            'items'      => $items,
        );
    }

    /**
     * 单篇文章条目
     * @param array $row
     * @param int   $summaryLen
     * @return array
     */
    private function buildItem(array $row, $summaryLen)
    {
        $created = (int) $row['created'];
        $modified = (int) $row['modified'];

        $text = $this->htmlToText($row['text']);
        $summary = $this->makeSummary($text, $summaryLen);
        if ($summary === '') {
            /** 内容由模板动态生成（text 仅为占位符），给 AI 一个明确说明而非空串 */
            $summary = '（内容由页面模板动态生成，无静态正文）';
        }

        $item = array(
            'title'       => trim((string) $row['title']),
            'url'         => $this->contentUrl($row),
            'id'          => (string) $row['cid'],
            'summary'     => $summary,
            'content'     => $text !== '' ? $text : $summary,
            'published'   => date('c', $created),
            'modified'    => $modified > 0 ? date('c', $modified) : date('c', $created),
            'author'      => $this->authorInfo()['name'],
            'categories'  => $this->metaNames($row['cid'], 'category'),
            'tags'        => $this->metaNames($row['cid'], 'tag'),
        );

        $thumb = $this->firstImage($row['text']);
        if ($thumb !== '') {
            /** 相对路径转绝对，AI 引擎才能直接取图 */
            if (!preg_match('#^https?://#i', $thumb) && strpos($thumb, '//') !== 0) {
                $thumb = rtrim((string) $this->options->index, '/') . '/' . ltrim($thumb, '/');
            }
            $item['image'] = $thumb;
        }

        return $item;
    }

    /**
     * 作者信息（博主实体）
     * @return array
     */
    private function authorInfo()
    {
        static $author = null;
        if ($author !== null) {
            return $author;
        }

        $row = $this->db->fetchRow($this->db->select('screenName', 'url', 'mail', 'group')
            ->from('table.users')->where('uid = ?', 1)->limit(1));

        $name = '';
        $url = '';
        if (is_array($row)) {
            $name = (string) $row['screenName'];
            $url = (string) $row['url'];
        }

        $author = array(
            'name'  => $name !== '' ? $name : (string) $this->options->title,
            'url'   => $url !== '' ? $url : $this->options->index,
            'email' => is_array($row) && !empty($row['mail']) ? (string) $row['mail'] : '',
        );

        return $author;
    }

    /**
     * 取内容关联的分类/标签名
     * @param int    $cid
     * @param string $type category|tag
     * @return array
     */
    private function metaNames($cid, $type)
    {
        $rows = $this->db->fetchAll($this->db->select('name')
            ->from('table.relationships')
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

    /* ==================== 文本处理 ==================== */

    /**
     * HTML → 纯文本（供 AI 阅读）。
     * 剥离脚本/样式/表单，保留段落换行，去掉主题自定义语法标记。
     * @param string $html
     * @return string
     */
    public static function htmlToText($html)
    {
        $html = (string) $html;

        /** 摘要优先取 <!--more--> 之前的内容 */
        if (preg_match('/<!--\s*more\s*-->/i', $html)) {
            $parts = preg_split('/<!--\s*more\s*-->/i', $html, 2);
            $html = isset($parts[0]) ? $parts[0] : '';
        }

        $html = preg_replace('#<(script|style|noscript|iframe|form|svg)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<!--.*?-->#s', '', $html);

        /** 主题自定义语法块：整块剔除 */
        $html = preg_replace('/\{mx_photo\}[\s\S]*?\{mx_photo\}/', '', $html);
        $html = preg_replace('/\{mx_hide\}[\s\S]*?\{mx_hide\}/', '', $html);
        $html = preg_replace('/\{mx_timeline\}[\s\S]*?\{\/mx_timeline\}/i', '', $html);
        $html = preg_replace('/\{mx_timeline_item\s+[^}]*\}[\s\S]*?\{\/mx_timeline_item\}/i', '', $html);
        $html = preg_replace('/\{cat_collapse\s+[^}]*\}[\s\S]*?\{\/cat_collapse\}/i', '', $html);
        $html = preg_replace('/\{(?:mx|cat)_[a-z0-9_]+(?:\s+[^}]*)?\}/i', '', $html);
        $html = preg_replace('/\{\/(?:mx|cat)_[a-z0-9_]+\}/i', '', $html);

        /** 代码块保留内容但标记出来，AI 引用时有用 */
        $html = preg_replace('#<pre\b[^>]*>(.*?)</pre>#is', "\n[代码]\n$1\n", $html);

        /** 图片：只保留可读的替代文本，丢弃 Markdown/HTML 语法噪声 */
        $html = preg_replace('#<img\b[^>]*\balt\s*=\s*["\']([^"\']*)["\'][^>]*>#i', '$1', $html);
        $html = preg_replace('#<img\b[^>]*>#i', '', $html);
        /** Markdown 引用式图片 ![alt][ref] 与引用定义 [ref]: url */
        $html = preg_replace('/!\[[^\]]*\]\[[^\]]*\]/', '', $html);
        $html = preg_replace('/^\s*\[[^\]]+\]:\s*\S+.*$/m', '', $html);
        /** Markdown 行内图片 ![alt](url) 与链接 [text](url) */
        $html = preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $html);
        $html = preg_replace('/\[[^\]]*\]\([^)]*\)/', '', $html);

        /** 块级标签转换行 */
        $html = preg_replace('#</(p|div|section|article|h[1-6]|li|tr|blockquote|pre)>#i', "\n", $html);
        $html = preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = preg_replace('#<hr\s*/?>#i', "\n", $html);

        /** 行内标签去标签留内容 */
        $html = strip_tags($html);

        $html = html_entity_decode($html, ENT_QUOTES, 'UTF-8');

        /** 剔除控制字符（除换行与制表），避免 JSON 输出出现非法转义 */
        $html = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $html);

        /** 压缩空白 */
        $html = preg_replace("/[ \t\x{00A0}]+/u", ' ', $html);
        $html = preg_replace("/\n{3,}/", "\n\n", $html);

        return trim($html);
    }

    /**
     * 截断摘要（按字符，尽量在句末断开）
     * @param string $text
     * @param int    $len
     * @return string
     */
    private function makeSummary($text, $len)
    {
        $text = trim((string) $text);
        if ($text === '' || mb_strlen($text, 'UTF-8') <= $len) {
            return $text;
        }

        $cut = mb_substr($text, 0, $len, 'UTF-8');
        /** 尽量在句末断开，避免截半句话 */
        $pos = mb_strrpos($cut, '。', 0, 'UTF-8');
        if ($pos !== false && $pos > $len * 0.5) {
            $cut = mb_substr($cut, 0, $pos + 1, 'UTF-8');
        } else {
            $pos = mb_strrpos($cut, "\n", 0, 'UTF-8');
            if ($pos !== false && $pos > $len * 0.5) {
                $cut = mb_substr($cut, 0, $pos, 'UTF-8');
            } else {
                $cut .= '…';
            }
        }

        return trim($cut);
    }

    /**
     * 取正文首张图片地址（供 AI 引擎识别配图）。
     * 同时兼容 HTML <img src> 与 Markdown 图片语法（行内式与引用式）。
     * @param string $html
     * @return string
     */
    private function firstImage($html)
    {
        $html = (string) $html;

        /** HTML <img src="..."> */
        if (preg_match('#<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']#i', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }

        /** Markdown 行内图片 ![alt](url) */
        if (preg_match('/!\[[^\]]*\]\(\s*([^)\s]+)/', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }

        /** Markdown 引用式图片 ![alt][ref] + 引用定义 [ref]: url */
        if (preg_match('/!\[[^\]]*\]\[([^\]]*)\]/', $html, $m)) {
            $ref = trim($m[1]);
            if ($ref !== '') {
                $escaped = preg_quote($ref, '/');
                if (preg_match('/^\s*\[' . $escaped . '\]:\s*(\S+)/mi', $html, $m2)) {
                    return html_entity_decode($m2[1], ENT_QUOTES, 'UTF-8');
                }
            }
            /** 引用名为空时取第一条引用定义 */
            if (preg_match('/^\s*\[[^\]]+\]:\s*(\S+)/mi', $html, $m3)) {
                return html_entity_decode($m3[1], ENT_QUOTES, 'UTF-8');
            }
        }

        return '';
    }

    /* ==================== URL 生成 ==================== */

    /**
     * 文章永久链接（走 Typecho 路由表，自定义固定链接结构自动适配）
     * @param array $row
     * @return string
     */
    private function contentUrl(array $row)
    {
        $created = (int) $row['created'];
        $params = array(
            'cid'       => $row['cid'],
            'slug'      => urlencode((string) $row['slug']),
            'category'  => urlencode((string) $this->firstCategorySlug($row['cid'])),
            'directory' => urlencode((string) $this->firstCategorySlug($row['cid'])),
            'year'      => date('Y', $created),
            'month'     => date('m', $created),
            'day'       => date('d', $created),
            'created'   => $created,
            'author'    => '',
        );
        return $this->routerUrl('post', $params);
    }

    /**
     * 文章首个分类的 slug
     * @param int $cid
     * @return string
     */
    private function firstCategorySlug($cid)
    {
        $rows = $this->db->fetchAll($this->db->select('slug')
            ->from('table.relationships')
            ->where('cid = ?', (int) $cid)
            ->join('table.metas', 'table.metas.mid = table.relationships.mid', Typecho_Db::INNER_JOIN)
            ->where('table.metas.type = ?', 'category')
            ->limit(1));
        return isset($rows[0]['slug']) ? (string) $rows[0]['slug'] : '';
    }

    /**
     * 跨版本 Router::url
     */
    private function routerUrl($name, array $params)
    {
        if (class_exists('Typecho_Router')) {
            return Typecho_Router::url($name, $params, $this->options->index);
        }
        return \Typecho\Router::url($name, $params, $this->options->index);
    }

    /* ==================== Markdown 渲染 ==================== */

    /**
     * 把结构化摘要渲染为 Markdown
     * @param array $payload
     * @return string
     */
    private function renderMarkdown(array $payload)
    {
        $site = $payload['site'];
        $out = '';
        $out .= '# ' . $site['title'] . "\n\n";
        if (!empty($site['description'])) {
            $out .= $site['description'] . "\n\n";
        }
        $out .= '> 本文件由 RivenGeo 自动生成，供 AI 引擎与语言模型引用。生成时间：' . $payload['generated'] . "\n\n";
        $out .= '## 站点信息\n\n';
        $out .= '- 网址：' . $site['url'] . "\n";
        $out .= '- 作者：' . $site['author']['name'] . "\n";
        if (!empty($site['author']['url'])) {
            $out .= '- 作者主页：' . $site['author']['url'] . "\n";
        }
        $out .= '- 语言：' . $site['language'] . "\n\n";

        $out .= '## 内容列表（共 ' . $payload['count'] . " 篇）\n\n";
        foreach ($payload['items'] as $item) {
            $out .= '### ' . $item['title'] . "\n\n";
            $out .= '- 链接：' . $item['url'] . "\n";
            $out .= '- 发布：' . $item['published'] . "\n";
            $out .= '- 作者：' . $item['author'] . "\n";
            if (!empty($item['categories'])) {
                $out .= '- 分类：' . implode('、', $item['categories']) . "\n";
            }
            if (!empty($item['tags'])) {
                $out .= '- 标签：' . implode('、', $item['tags']) . "\n";
            }
            if (!empty($item['summary'])) {
                $out .= "\n" . $item['summary'] . "\n";
            }
            $out .= "\n";
        }

        return $out;
    }

    /* ==================== llms.txt ==================== */

    /**
     * 构建 llms.txt（llmstxt.org 规范）
     * @param bool $full 是否输出全文版
     * @return string
     */
    private function buildLlms($full = false)
    {
        $siteName = (string) $this->options->title;
        $siteDesc = trim((string) $this->options->description);
        $author = $this->authorInfo();

        $out = '';
        $out .= "# " . $siteName . "\n\n";
        if ($siteDesc !== '') {
            $out .= "> " . str_replace("\n", "\n> ", $siteDesc) . "\n\n";
        }

        if (!$full) {
            $out .= "本站是一个 Typecho 博客。以下是站点主要内容索引，供 AI 引擎快速定位信息。\n\n";
        }

        $out .= "## 站点信息\n\n";
        $out .= "- 站点地址：{$this->options->index}\n";
        $out .= "- 作者：{$author['name']}\n";
        if (!empty($author['url'])) {
            $out .= "- 作者主页：{$author['url']}\n";
        }
        $out .= "- 内容摘要接口：" . RivenGeo_Plugin::feedUrl() . "\n";
        $out .= "- Markdown 版摘要：" . RivenGeo_Plugin::feedMdUrl() . "\n";
        $out .= "- 全文版站点说明书：" . RivenGeo_Plugin::llmsFullUrl() . "\n";
        $out .= "\n";

        /** 独立页面 */
        $pages = $this->db->fetchAll($this->db->select()->from('table.contents')
            ->where('type = ?', 'page')
            ->where('status = ?', 'publish')
            ->where('parent = ?', 0)
            ->order('table.contents.created', Typecho_Db::SORT_DESC)
            ->limit(50));
        if (count($pages) > 0) {
            $out .= "## 固定页面\n\n";
            foreach ($pages as $row) {
                if ($this->skipByPassword($row)) {
                    continue;
                }
                $summary = $this->makeSummary($this->htmlToText($row['text']), 120);
                if ($summary === '') {
                    /** 内容由模板动态生成（text 仅为占位符），以标题标注类型 */
                    $summary = '（内容由页面模板动态生成）';
                }
                $out .= '- [' . trim((string) $row['title']) . '](' . $this->contentUrl($row) . '): '
                    . $summary . "\n";
            }
            $out .= "\n";
        }

        /** 文章 */
        $limit = $full ? 200 : 50;
        $rows = $this->db->fetchAll($this->db->select()->from('table.contents')
            ->where('type = ?', 'post')
            ->where('status = ?', 'publish')
            ->order('table.contents.created', Typecho_Db::SORT_DESC)
            ->limit($limit * 2));

        $count = 0;
        $body = '';
        foreach ($rows as $row) {
            if ($count >= $limit) {
                break;
            }
            if ($this->skipByPassword($row)) {
                continue;
            }
            $count++;
            $text = $this->htmlToText($row['text']);
            $title = trim((string) $row['title']);
            $url = $this->contentUrl($row);

            if ($full) {
                $body .= "## " . $title . "\n\n";
                $body .= "URL: " . $url . "\n";
                $body .= "Published: " . date('c', (int) $row['created']) . "\n\n";
                $body .= $text . "\n\n";
            } else {
                $body .= '- [' . $title . '](' . $url . '): '
                    . $this->makeSummary($text, 150) . "\n";
            }
        }

        if ($full) {
            $out .= "## 文章全文（共 " . $count . " 篇）\n\n";
            $out .= $body;
        } else {
            $out .= "## 文章（最近 " . $count . " 篇）\n\n";
            $out .= $body;
        }

        return $out;
    }

    /* ==================== AI 爬虫统计 ==================== */

    /**
     * 记录 AI 搜索引擎爬虫的访问。
     * 只记录已知 AI 爬虫 UA，普通访客不写日志，避免日志膨胀。
     */
    private function logCrawler()
    {
        if (!RivenGeo_Plugin::cfg('crawlerLog', 1)) {
            return;
        }

        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
        if ($ua === '') {
            return;
        }

        $patterns = array(
            'GPTBot'        => 'GPTBot',
            'ChatGPT-User'  => 'ChatGPT-User',
            'OAI-SearchBot' => 'OAI-SearchBot',
            'ClaudeBot'     => 'ClaudeBot',
            'Claude-User'   => 'Claude-User',
            'Claude-SearchBot' => 'Claude-SearchBot',
            'anthropic-ai'  => 'anthropic-ai',
            'PerplexityBot' => 'PerplexityBot',
            'Perplexity-User' => 'Perplexity-User',
            'Google-Extended' => 'Google-Extended',
            'Applebot-Extended' => 'Applebot-Extended',
            'Bytespider'    => 'Bytespider',
            'CCBot'         => 'CCBot',
            'cohere-ai'     => 'cohere-ai',
            'meta-externalagent' => 'meta-externalagent',
            'YouBot'        => 'YouBot',
            'Baiduspider'   => 'Baiduspider',
            'bingbot'       => 'bingbot',
        );

        $hit = '';
        foreach ($patterns as $needle) {
            if (stripos($ua, $needle) !== false) {
                $hit = $needle;
                break;
            }
        }
        if ($hit === '') {
            return;
        }

        $file = RivenGeo_Plugin::logFile();
        if (!$file) {
            return;
        }

        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $line = date('Y-m-d H:i:s') . "\t" . $hit . "\t" . $ip . "\t" . $uri . "\n";
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}
