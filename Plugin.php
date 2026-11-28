<?php
/**
 * RivenGeo - 生成式引擎优化（Generative Engine Optimization）插件
 *
 * 面向 AI 搜索引擎与大模型引用优化，让站点内容更容易被 AI 引擎抓取、理解与引用：
 *   - AI 友好的内容摘要接口：/geo/feed.json、/geo/feed.md
 *   - llms.txt 站点说明书：/llms.txt、/llms-full.txt
 *   - JSON-LD 结构化数据：WebSite / Person / BlogPosting / BreadcrumbList
 *   - AI 爬虫策略：robots.txt 放行声明与访问统计
 *
 * 兼容 Typecho 1.2.x / 1.3.x，数据库层经 Typecho_Db，天然支持 MySQL / SQLite / PostgreSQL。
 *
 * @package RivenGeo
 */

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/** 跨版本兼容层（接口别名、Helper 定位） */
require_once __DIR__ . '/Compat.php';

class RivenGeo_Plugin implements Typecho_Plugin_Interface
{
    /** 路由名 / 地址 */
    const ROUTE_NAME = 'riven_geo';
    const ROUTE_URL  = '/geo';

    /** 各端点路由名 */
    const ROUTE_FEED_JSON = 'riven_geo_feed_json';
    const ROUTE_FEED_MD   = 'riven_geo_feed_md';
    const ROUTE_LLMS      = 'riven_geo_llms';
    const ROUTE_LLMS_FULL = 'riven_geo_llms_full';

    /** 缓存文件名（存于 usr/cache/） */
    const CACHE_FEED    = 'riven-geo-feed.json';
    const CACHE_FEED_MD = 'riven-geo-feed.md';
    const CACHE_LLMS    = 'riven-geo-llms.txt';
    const CACHE_LLMSFULL= 'riven-geo-llms-full.txt';

    /** 爬虫访问日志（存于 usr/cache/） */
    const LOG_FILE = 'riven-geo-crawlers.log';

    /**
     * 启用：注册各端点路由。
     * 插到 action 路由之后（表靠前位置），避免被其它模式抢先匹配。
     * llms.txt 按 llmstxt.org 规范放在站点根路径。
     */
    public static function activate()
    {
        riven_geo_helper()::addRoute(self::ROUTE_FEED_JSON, '/geo/feed.json', 'RivenGeo_Action', 'feedJson', 'do');
        riven_geo_helper()::addRoute(self::ROUTE_FEED_MD, '/geo/feed.md', 'RivenGeo_Action', 'feedMarkdown', 'do');
        riven_geo_helper()::addRoute(self::ROUTE_LLMS, '/llms.txt', 'RivenGeo_Action', 'llmsTxt', 'do');
        riven_geo_helper()::addRoute(self::ROUTE_LLMS_FULL, '/llms-full.txt', 'RivenGeo_Action', 'llmsFullTxt', 'do');
        riven_geo_helper()::addAction('rivengeo', 'RivenGeo_Action');

        /**
         * 写入默认配置。
         *
         * Typecho 1.3 的 Options::plugin() 在配置项缺失时直接抛 500 异常
         * （1.2 是返回空），而后台插件配置页直接调用它且不做兜底，
         * 于是「启用后从未保存过设置」会导致配置页 500。
         * 此外 1.3 停用插件时会删除 plugin:<name> 配置行，
         * 所以每次启用都必须重新写入默认值。
         */
        self::seedConfig();

        return _t('RivenGeo 已启用：%s', self::feedUrl());
    }

    /**
     * 写入插件默认配置（已存在则不覆盖用户已保存的值）。
     * @return bool 是否写入成功
     */
    public static function seedConfig()
    {
        $defaults = self::defaultConfig();

        try {
            /** 已配置过则保留用户设置，不覆盖 */
            $existing = riven_geo_helper()::options()->plugin('RivenGeo');
            if ($existing) {
                return false;
            }
        } catch (\Exception $e) {
            /** 配置不存在，继续写入默认值 */
        } catch (\Throwable $e) {
            /** 兼容 PHP 7 的 Throwable */
        }

        try {
            riven_geo_helper()::setOption('plugin:RivenGeo', $defaults);
            return true;
        } catch (\Exception $e) {
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 默认配置值（与 config() 表单的默认值一致）。
     * @return array
     */
    public static function defaultConfig()
    {
        return array(
            'features'        => array('feed', 'llms', 'jsonld'),
            'summaryLength'   => '300',
            'feedLimit'       => '50',
            'cacheTtl'        => '3600',
            'excludePassword' => '1',
            'crawlerLog'      => '1',
        );
    }

    /** 停用：移除路由并清缓存 */
    public static function deactivate()
    {
        riven_geo_helper()::removeRoute(self::ROUTE_FEED_JSON);
        riven_geo_helper()::removeRoute(self::ROUTE_FEED_MD);
        riven_geo_helper()::removeRoute(self::ROUTE_LLMS);
        riven_geo_helper()::removeRoute(self::ROUTE_LLMS_FULL);
        riven_geo_helper()::removeAction('rivengeo');
        self::clearCache();
        return _t('RivenGeo 已停用，路由与缓存已清理');
    }

    /**
     * 后台配置表单
     * @param Typecho_Widget_Helper_Form $form
     */
    public static function config($form)
    {
        $cacheDir = self::cacheDir();

        try {
            $clear = riven_geo_helper()::security()->getIndex('/action/rivengeo?do=clear');
            $clearHtml = ' · <a href="' . htmlspecialchars($clear, ENT_QUOTES, 'UTF-8') . '">' . _t('立即清空缓存') . '</a>';
        } catch (\Exception $e) {
            $clearHtml = '';
        }

        $infoHtml =
            '<div style="line-height:1.9">'
            . '<strong>' . _t('内容摘要接口') . '</strong>：<a href="' . htmlspecialchars(self::feedUrl(), ENT_QUOTES, 'UTF-8') . '" target="_blank">'
            . htmlspecialchars(self::feedUrl(), ENT_QUOTES, 'UTF-8') . '</a>'
            . ' &nbsp;/&nbsp; <a href="' . htmlspecialchars(self::feedMdUrl(), ENT_QUOTES, 'UTF-8') . '" target="_blank">'
            . htmlspecialchars(self::feedMdUrl(), ENT_QUOTES, 'UTF-8') . '</a><br>'
            . '<strong>' . _t('站点说明书') . '</strong>：<a href="' . htmlspecialchars(self::llmsUrl(), ENT_QUOTES, 'UTF-8') . '" target="_blank">'
            . htmlspecialchars(self::llmsUrl(), ENT_QUOTES, 'UTF-8') . '</a>'
            . ' &nbsp;/&nbsp; <a href="' . htmlspecialchars(self::llmsFullUrl(), ENT_QUOTES, 'UTF-8') . '" target="_blank">'
            . htmlspecialchars(self::llmsFullUrl(), ENT_QUOTES, 'UTF-8') . '</a><br>'
            . '<strong>' . _t('缓存目录') . '</strong>：' . htmlspecialchars($cacheDir === null ? _t('不可写，功能将实时生成') : $cacheDir, ENT_QUOTES, 'UTF-8')
            . $clearHtml . '<br>'
            . '<span style="color:#8c857d">' . _t('摘要接口把文章转成机器可直接引用的结构化数据，省去 AI 抓取并解析整页 HTML 的成本；建议在 robots.txt 中放行 AI 爬虫以便其发现该接口。') . '</span>'
            . '</div>';

        /** Form 无 setDescription 方法（extends Layout），信息块用 Fake 元素的 description 承载 */
        $info = new Typecho_Widget_Helper_Form_Element_Fake('geoInfo', null);
        $info->description($infoHtml);
        $form->addInput($info);

        $features = new Typecho_Widget_Helper_Form_Element_Checkbox('features', array(
            'feed'    => _t('内容摘要接口（/geo/feed.json、/geo/feed.md）'),
            'llms'    => _t('站点说明书（/llms.txt、/llms-full.txt）'),
            'jsonld'  => _t('JSON-LD 结构化数据'),
        ), self::cfg('features', array('feed', 'llms', 'jsonld')), _t('启用功能'), _t('关闭某项功能后对应端点将返回 404，前台也不再注入对应内容。'));
        $form->addInput($features);

        $summaryLen = new Typecho_Widget_Helper_Form_Element_Text('summaryLength', null, (string) self::cfg('summaryLength', 300),
            _t('摘要长度（字符）'), _t('每篇文章输出给 AI 的摘要最大长度。过长会拖慢抓取，过短则丢失关键信息，推荐 200~500。'));
        $form->addInput($summaryLen);

        $limit = new Typecho_Widget_Helper_Form_Element_Text('feedLimit', null, (string) self::cfg('feedLimit', 50),
            _t('摘要接口条目数'), _t('每次输出多少篇文章。AI 引擎通常只抓取最近若干篇，50 条足够覆盖主要内容。'));
        $form->addInput($limit);

        $ttl = new Typecho_Widget_Helper_Form_Element_Text('cacheTtl', null, (string) self::cfg('cacheTtl', 3600),
            _t('缓存有效期（秒）'), _t('缓存超过该时长后下次访问自动重建。填 0 表示每次实时生成（不写缓存）。'));
        $form->addInput($ttl);

        $exclude = new Typecho_Widget_Helper_Form_Element_Radio('excludePassword', array(
            1 => _t('排除'),
            0 => _t('收录'),
        ), (int) self::cfg('excludePassword', 1), _t('加密内容'), _t('是否排除设置了访问密码的文章与页面（推荐排除）。'));
        $form->addInput($exclude);

        $crawler = new Typecho_Widget_Helper_Form_Element_Radio('crawlerLog', array(
            1 => _t('开启'),
            0 => _t('关闭'),
        ), (int) self::cfg('crawlerLog', 1), _t('AI 爬虫访问统计'), _t('记录 AI 搜索引擎爬虫（GPTBot、ClaudeBot、PerplexityBot 等）对本站的访问，便于了解是否被收录与引用。'));
        $form->addInput($crawler);
    }

    public static function personalConfig($form)
    {
    }

    /* ==================== 钩子 ==================== */

    /**
     * beforeRender：模板输出前触发。
     * 用于生成 JSON-LD 结构化数据（此时归档上下文已就绪）。
     * @param mixed $archive
     */
    public static function beforeRender($archive)
    {
        if (!class_exists('RivenGeo_JsonLd')) {
            require_once __DIR__ . '/JsonLd.php';
        }
        RivenGeo_JsonLd::beforeRender($archive);
    }

    /**
     * afterRender：模板输出后触发。
     * @param mixed $archive
     */
    public static function afterRender($archive)
    {
        if (class_exists('RivenGeo_JsonLd')) {
            RivenGeo_JsonLd::afterRender($archive);
        }
    }

    /* ==================== 工具方法 ==================== */

    /**
     * 读插件配置（未配置时返回默认值）。
     * 注意：Typecho\Config 的数据在私有 currentConfig 里，get_object_vars 拿不到，
     * 必须走 __get 属性访问。
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    public static function cfg($key, $default = null)
    {
        static $plugin = false;
        if ($plugin === false) {
            try {
                /**
                 * Typecho 1.3 的 Options::plugin() 在配置缺失时抛异常，
                 * 1.2 则返回空。这里统一按「取不到即用默认值」处理。
                 */
                $plugin = riven_geo_helper()::options()->plugin('RivenGeo');
            } catch (\Exception $e) {
                $plugin = null;
            } catch (\Throwable $e) {
                $plugin = null;
            }
        }
        if ($plugin) {
            try {
                $val = $plugin->$key;
                if ($val !== null) {
                    return $val;
                }
            } catch (\Exception $e) {
            } catch (\Throwable $e) {
            }
        }
        return $default;
    }

    /** 某功能是否开启 */
    public static function hasFeature($name)
    {
        $features = self::cfg('features', array('feed', 'llms', 'jsonld'));
        return is_array($features) && in_array($name, $features);
    }

    /** 内容摘要接口完整地址（不含扩展名） */
    public static function feedUrl()
    {
        return Typecho_Common::url('/geo/feed.json', riven_geo_helper()::options()->index);
    }

    /** Markdown 版摘要地址 */
    public static function feedMdUrl()
    {
        return Typecho_Common::url('/geo/feed.md', riven_geo_helper()::options()->index);
    }

    /** llms.txt 完整地址 */
    public static function llmsUrl()
    {
        return Typecho_Common::url('/llms.txt', riven_geo_helper()::options()->index);
    }

    /** llms-full.txt 完整地址 */
    public static function llmsFullUrl()
    {
        return Typecho_Common::url('/llms-full.txt', riven_geo_helper()::options()->index);
    }

    /** 缓存目录绝对路径（优先 usr/cache；不可写时返回 null 退化为实时生成） */
    public static function cacheDir()
    {
        $dir = __TYPECHO_ROOT_DIR__ . '/usr/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
        return null;
    }

    /** 缓存文件绝对路径 */
    public static function cacheFile($name)
    {
        $dir = self::cacheDir();
        return $dir === null ? null : $dir . '/' . $name;
    }

    /** 清空全部缓存 */
    public static function clearCache()
    {
        $names = array(self::CACHE_FEED, self::CACHE_FEED_MD, self::CACHE_LLMS, self::CACHE_LLMSFULL);
        foreach ($names as $name) {
            $file = self::cacheFile($name);
            if ($file && is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** 爬虫访问日志路径 */
    public static function logFile()
    {
        return self::cacheFile(self::LOG_FILE);
    }
}
