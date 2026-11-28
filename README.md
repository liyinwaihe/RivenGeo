# RivenGeo

[![Typecho](https://img.shields.io/badge/Typecho-1.1%20%7C%201.2%20%7C%201.3-8c5a4f)](https://typecho.org)
[![PHP](https://img.shields.io/badge/PHP-%E2%89%A57.2-777bb3)](https://www.php.net)
[![License](https://img.shields.io/badge/license-GPL--3.0-blue)](LICENSE)
[![Version](https://img.shields.io/badge/version-1.0.0-orange)]()

> 面向 AI 搜索引擎与大模型引用的 Typecho 插件（生成式引擎优化 / Generative Engine Optimization）

把文章转成机器可直接消费的结构化数据，省去 AI 爬虫抓取并解析整页 HTML 的成本，
同时补齐实体与作者权威性信号（E-E-A-T），让内容更容易被 AI 引擎理解和引用。

**独立仓库** — 本插件可脱离 [Riven](https://github.com/liyinwaihe/riven) 主题单独使用，
兼容任意 Typecho 1.1 / 1.2 / 1.3 站点。

---

## 核心能力

### 1. AI 友好的内容摘要接口

| 端点 | 格式 | 说明 |
| --- | --- | --- |
| `/geo/feed.json` | JSON | 结构化摘要，含标题、URL、摘要正文、作者、发布日期、分类标签、配图 |
| `/geo/feed.md` | Markdown | 同样内容的 Markdown 呈现，便于语言模型直接读取 |

每篇文章输出：

```json
{
  "title": "文章标题",
  "url": "https://example.com/26.html",
  "id": "26",
  "summary": "自动提取的摘要正文……",
  "content": "去除标签后的纯文本全文",
  "published": "2026-11-09T01:39:00+08:00",
  "modified": "2026-11-09T01:39:00+08:00",
  "author": "狄伊",
  "categories": ["生活"],
  "tags": ["Typecho", "性能优化"],
  "image": "https://example.com/usr/uploads/2026/11/cover.jpg"
}
```

摘要提取规则：

- 优先取 `<!--more-->` 之前的内容（与主流主题摘要逻辑一致）
- 剔除主题自定义语法块（`{mx_hide}`、`{mx_timeline}`、`{cat_collapse}` 等）
- 剥离 `script` / `style` / `form` / `svg` 等非正文标签
- 剔除 Markdown 图片语法（`![alt](url)` 与引用式 `![alt][1]`）、链接语法与控制字符
- 配图同时识别 HTML `<img>` 与 Markdown 两种图片语法，相对路径自动转绝对地址
- 保留代码块内容（标记为 `[代码]`），AI 引用时有用
- 按句末标点截断，尽量不截半句话

### 2. 站点说明书 llms.txt

| 端点 | 说明 |
| --- | --- |
| `/llms.txt` | 站点概览 + 固定页面 + 最近文章索引（含摘要） |
| `/llms-full.txt` | 站点概览 + 最近文章**全文** |

遵循 [llmstxt.org](https://llmstxt.org/) 规范：H1 为站点名，blockquote 为站点描述，
`##` 分节列出内容，条目格式为 `- [标题](URL): 摘要`。

### 3. JSON-LD 结构化数据

在前台页面 `<head>` 内输出 `application/ld+json`，用 `@graph` 组织多个实体：

| 实体 | 出现位置 | 作用 |
| --- | --- | --- |
| `WebSite` | 全站 | 站点实体，含 `SearchAction`（站内搜索结构） |
| `Person` | 全站 | 博主实体，承载作者权威性 |
| `BlogPosting` | 文章页 | 标题、日期、作者、封面图、字数、分类标签 |
| `BreadcrumbList` | 文章页 | 层级结构，帮助 AI 理解内容归属 |

> 若主题已有 microdata（`itemscope`），JSON-LD 是增量补充，两者互不冲突。

### 4. AI 爬虫访问统计

记录已知 AI 搜索引擎爬虫的访问（GPTBot、ChatGPT-User、OAI-SearchBot、ClaudeBot、
Claude-SearchBot、PerplexityBot、Google-Extended、CCBot、Baiduspider、bingbot 等共 18 种），
写入 `usr/cache/riven-geo-crawlers.log`，便于了解是否被收录与引用。

普通访客**不写日志**，避免日志膨胀。日志格式：

```
2026-11-28 12:00:00	PerplexityBot	1.2.3.4	/26.html
```

---

## 安装

把 `RivenGeo` 目录放到 Typecho 的 `usr/plugins/` 下，在后台「控制台 → 设置 → 插件」启用即可。

启用后建议在站点根目录 `robots.txt` 中加入：

```
# AI 搜索引擎爬虫
User-agent: GPTBot
Allow: /
User-agent: ClaudeBot
Allow: /
User-agent: PerplexityBot
Allow: /

# 内容摘要接口
Sitemap: https://example.com/geo/feed.json
```

---

## 配置项

后台「控制台 → 设置 → 插件 → RivenGeo → 设置」：

| 配置项 | 默认 | 说明 |
| --- | --- | --- |
| 启用功能 | 全部开启 | 可单独关闭摘要接口 / llms.txt / JSON-LD，关闭后对应端点返回 404 |
| 摘要长度 | 300 | 每篇文章输出的摘要最大字符数，推荐 200~500 |
| 摘要接口条目数 | 50 | 每次输出多少篇文章，上限 500 |
| 缓存有效期 | 3600 | 秒。0 表示每次实时生成（不写缓存） |
| 加密内容 | 排除 | 是否收录设了访问密码的文章（推荐排除） |
| AI 爬虫访问统计 | 开启 | 是否记录 AI 爬虫访问 |

配置页还提供各端点的直达链接与「立即清空缓存」入口。

---

## 实现要点

### 与主题解耦

JSON-LD 通过 Typecho 的 `beforeRender` / `afterRender` 钩子工作，**主题无需任何改动**。
插件生成结构化数据后，主题 `parts/head.php` 中只需一行读取：

```php
if (class_exists('RivenGeo_JsonLd')) {
    echo RivenGeo_JsonLd::get();
}
```

插件未启用时 `class_exists` 返回 false，主题照常工作；停用插件也不会报错。

> ⚠️ **钩子注册注意**：Typecho 的 `Plugin::call()` 用 `$handle . ':' . $component` 拼 key，
> 组件名是 `Widget_Archive`，所以钩子必须注册为 `Widget_Archive:beforeRender`，
> 裸 `beforeRender` 永远不会被触发。

### 缓存

所有端点均支持缓存与条件请求：

- 缓存文件写入 `usr/cache/`（不可写时自动退化为实时生成）
- 响应带 `ETag` + `Last-Modified`
- 命中 `If-None-Match` / `If-Modified-Since` 直接返回 304

### 安全

- `u` / `path` 类参数只用于选择端点，不参与 SQL 与文件路径拼接
- 所有数据库查询经 `Typecho_Db` 参数化占位符
- 输出经 `htmlspecialchars` / `json_encode` 转义
- 后台清缓存动作校验管理员身份 + CSRF 令牌（`Helper::security()->protect()`）

### 兼容性

- **Typecho 1.1 / 1.2 / 1.3**：1.3 将 `Helper` 迁至 `Utils\Helper` 命名空间、
  `Widget_Interface_Do` 改为 `Widget\ActionInterface`、`Typecho_Db::JOIN_INNER` 改为 `INNER_JOIN`，
  均由 `RivenGeo/Compat.php` 统一抹平
- **数据库**：MySQL / SQLite / PostgreSQL（经 `Typecho_Db`）
- **PHP**：7.2+

---

## 文件结构

```
RivenGeo/
├── Plugin.php     插件主类：路由注册、后台配置、配置读取
├── Action.php     端点实现：摘要接口、llms.txt、缓存、爬虫统计
├── JsonLd.php     JSON-LD 结构化数据生成
├── Compat.php     Typecho 跨版本兼容层
└── README.md      本文档
```

---

## 相关项目

- [Riven](https://github.com/liyinwaihe/riven) — Typecho 博客主题（安全加固版），本插件为配套出品
- [RivenSitemap](https://github.com/liyinwaihe/riven) — XML 站点地图，给传统搜索引擎收录

两者互补：RivenSitemap 回答「有哪些页面」，RivenGeo 回答「这些页面讲了什么、由谁写的」。

---

## License

GPL-3.0
