<?php
/**
 * RivenGeo 跨版本兼容层
 *
 * Typecho 1.2 与 1.3 的接口/类布局差异较大，此处统一抹平，
 * 供 Plugin.php / Action.php / JsonLd.php 共同载入。
 *
 * @package RivenGeo
 */

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/** 插件接口：1.3 为 \Typecho\Plugin\PluginInterface，1.2 为全局同名接口 */
if (!interface_exists('Typecho_Plugin_Interface')
    && interface_exists('\\Typecho\\Plugin\\PluginInterface')) {
    class_alias('\\Typecho\\Plugin\\PluginInterface', 'Typecho_Plugin_Interface');
}

/**
 * Action 入口接口：1.2 要求 do()，1.3 改为只要求 action()。
 * 两个都做别名，任一版本都能正常实例化。
 */
if (!interface_exists('Widget_Interface_Do')) {
    if (interface_exists('\\Widget\\ActionInterface')) {
        class_alias('\\Widget\\ActionInterface', 'Widget_Interface_Do');
    } else {
        /** 兜底：最小契约，避免类加载失败 */
        interface Widget_Interface_Do
        {
            public function action();
        }
    }
}

/**
 * Helper 定位：1.2 的 Helper 是全局类，1.3 迁到 Utils\Helper 命名空间。
 */
if (!function_exists('riven_geo_helper')) {
    function riven_geo_helper()
    {
        if (class_exists('\\Utils\\Helper')) {
            return '\\Utils\\Helper';
        }
        return 'Helper';
    }
}
