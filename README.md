# MediaWiki 贡献热力图扩展 (`ContribHeatmap`) 部署与使用指南

`ContribHeatmap` 是一个专为 MediaWiki 1.40+（兼容 1.47）开发的轻量级原生扩展。它直接在后端通过数据库聚合查询编辑记录并渲染高清 SVG 矢量图，内置 **APCu 内存缓存（WANObjectCache）**，支持**过去 365 天自动滚动视图**、**指定年份视图**、**单用户/全站统计**以及**暗色模式适配**。

---

## 一、 核心特性与性能表现

1. **零前端依赖与零 API 开销**：后端直接通过数据库联合索引（`rev_actor` + `rev_timestamp`）执行 `GROUP BY` 按天汇总，单次查询最多返回 366 行结果，耗时在 **2~5 ms** 以内。
2. **双层缓存机制**：
   - **页面级缓存（Parser Cache）**：渲染生成的 SVG 直接进入 MediaWiki 页面缓存，普通访客访问耗时 **0 ms**。
   - **数据级内存缓存（WANObjectCache / APCu）**：统计结果写入内存缓存并设置 **1 小时（3600s）TTL**，即便页面被频繁执行 `?action=purge` 刷新也不会穿透查询数据库。
3. **高度可定制**：支持过去 365 天滚动日历（`year=auto`）或指定自然年（如 `year=2026`），坐标轴与底部图例均支持按需开关。

---

## 二、 目录结构说明

扩展位于 MediaWiki 根目录下的 `extensions/ContribHeatmap/`，包含以下三个核心文件：

```text
extensions/ContribHeatmap/
├── extension.json                 # 扩展元数据、类自动加载与解析器钩子配置
├── ContribHeatmap.i18n.magic.php  # 中英文解析器函数魔术字注册（UTF-8 无 BOM）
└── includes/
    └── ContribHeatmapHooks.php    # 数据库聚合查询、WANObjectCache 缓存及 SVG 渲染逻辑
```

---

## 三、 安装启用与缓存刷新步骤

### 1. 在 `LocalSettings.php` 中启用扩展

在 `LocalSettings.php` 的扩展加载区域添加（确保位于有效执行区，不在 `return;` 语句之后）：

```php
wfLoadExtension( 'ContribHeatmap' );
```

### 2. 清理 BOM 头、修复权限并重建魔术字缓存

在服务器 MediaWiki 根目录执行以下命令，确保 Web 服务用户（`www-data`）能正常读取本地化缓存：

```bash
# 1. 清除可能存在的 UTF-8 BOM 头
sed -i '1s/^\xEF\xBB\xBF//' extensions/ContribHeatmap/extension.json
sed -i '1s/^\xEF\xBB\xBF//' extensions/ContribHeatmap/ContribHeatmap.i18n.magic.php
sed -i '1s/^\xEF\xBB\xBF//' extensions/ContribHeatmap/includes/ContribHeatmapHooks.php

# 2. 清理旧的本地化缓存文件并修正目录属主
rm -f cache/l10n_cache-*.cdb
chown -R www-data:www-data extensions/ContribHeatmap cache/
chmod -R 755 extensions/ContribHeatmap cache/

# 3. 以 Web 用户身份重建本地化缓存
sudo -u www-data php maintenance/run.php rebuildLocalisationCache --force

# 4. 重启 PHP-FPM 刷新内存缓存
systemctl restart php*-fpm
```

### 3. 验证安装

访问站点的 `Special:Version` 页面，确认扩展列表中已出现 `ContribHeatmap` 条目。

---

## 四、 语法参数与调用示例

### 参数列表

| 参数名   | 默认值    | 说明                                                                                 |
| :------- | :-------- | :----------------------------------------------------------------------------------- |
| `user`   | _(空)_    | 统计指定用户名（不区分首字母大小写）；**留空则统计全站所有贡献**                     |
| `year`   | `auto`    | `auto` 为过去 365 天滚动日历；传入四位数字（如 `2026`）则展示对应自然年              |
| `color`  | `#2da44e` | 贡献格子主色调（十六进制色值）                                                       |
| `bg`     | `#ebedf0` | 无编辑日期的底格背景色                                                               |
| `text`   | `#656d76` | 坐标轴与统计文字颜色                                                                 |
| `axes`   | `1`       | 是否显示顶部月份（Jan–Dec）与左侧星期（Mon/Wed/Fri）坐标轴（传 `0` 或 `false` 关闭） |
| `legend` | `1`       | 是否显示底部统计文案与 `Less / More` 图例（传 `0` 或 `false` 关闭）                  |

### Wikitext 调用示例

- **默认展示（指定用户 + 过去 365 天自动滚动 + 完整坐标轴与图例）**：

  ```wikitext
  {{#contribheatmap: user=kangkk }}
  ```

- **使用中文魔术字别名调用**：

  ```wikitext
  {{#贡献热力图: user=kangkk | year=auto }}
  ```

- **统计全站所有贡献（指定年份与蓝色主题）**：

  ```wikitext
  {{#contribheatmap: year=2026 | color=#3b82f6 }}
  ```

- **暗色皮肤适配（自定义底格与文字色）**：

  ```wikitext
  {{#contribheatmap: user=kangkk | year=auto | color=#39d353 | bg=#161b22 | text=#8b949e }}
  ```

- **极简纯格子模式（隐藏坐标轴与底部图例）**：

  ```wikitext
  {{#contribheatmap: user=kangkk | axes=0 | legend=0 }}
  ```

---

## 五、 图片示例

默认绿色主题：

![默认绿色主题](assets/exp1.png)

自定义蓝色主题：

![自定义蓝色主题](assets/exp2.png)

暗色皮肤（自定义颜色）：

![暗色皮肤](assets/exp3.png)

---

## 六、 常见排查要点

1. **`Special:Version` 中未显示扩展**：检查 `wfLoadExtension( 'ContribHeatmap' );` 是否被注释或放在了 `LocalSettings.php` 的 `return;` 语句之后，并确认目录层级为 `extensions/ContribHeatmap/extension.json`（无多余嵌套目录）。
2. **页面原样显示 `{{#contribheatmap:...}}`**：通常是 `rebuildLocalisationCache` 由 `root` 身份运行导致 `cache/` 目录权限冲突，重新执行第三节中的 `chown` 与 `sudo -u www-data` 重建命令后，编辑保存一次测试页面即可刷新 Parser Cache。

## 七、错误排查

```bash
php maintenance/run.php eval.php <<< 'use MediaWiki\MediaWikiServices; use MediaWiki\Title\Title; use MediaWiki\Parser\ParserOptions; echo MediaWikiServices::getInstance()->getParser()->parse("{{#contribheatmap: user=kangkk | year=2026 }}", Title::newMainPage(), ParserOptions::newFromAnon())->getContentHolderText();'
```
