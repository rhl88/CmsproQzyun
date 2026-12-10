# Assets 目录说明

本目录用于存放「全栈云盘」应用自有的静态资源（CSS / JS / 图片），按需建立子目录：

```
Assets/
├── css/    # 应用自有样式（当前页面样式内联在 Blade 视图，抽离时放这里）
└── js/     # 应用自有脚本
```

视图内引用方式（应用静态资源走框架 `asset()`，路径相对 `public/`）：

```blade
<link rel="stylesheet" href="{{ asset('app/CmsproQzyun/css/qzyun.css') }}">
```

约定：

1. 只放随代码发布的静态文件，**运行时生成的文件（上传临时分片、缓存、日志）禁止放此目录**。
2. 图标 `icon.svg` 保持在应用根目录，与 manifest 的 `icon` 字段配套，不放进 Assets。
3. 文件统一 UTF-8 无 BOM。
