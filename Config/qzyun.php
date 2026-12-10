<?php

/**
 * 全栈云盘应用默认配置（配置键：apps.cmspro.qzyun）。
 *
 * 这里的值是「未保存设置」时的兜底默认值；后台「应用设置」保存后
 * 以 app_cmspro_qzyun_settings 表为准（见 SettingService）。
 */
return [
    // 云盘站点默认地址，新建连接时作为占位参考
    'default_base_url' => 'https://pan.qzyun.net',

    // 云盘接口普通请求超时（秒）
    'timeout' => 20,

    // 上传 / 下载等传输类请求超时（秒）
    'transfer_timeout' => 600,

    // 浏览器切片大小（MB）：受 PHP upload_max_filesize / post_max_size 约束，
    // 服务端会把切片拼成云盘要求的分片大小后再上传
    'client_chunk_mb' => 4,

    // 单文件上传上限（MB），云盘存储策略本身也有上限
    'max_upload_mb' => 10240,

    // 目录默认视图：list / grid
    'default_view' => 'list',

    // 目录每页条数
    'page_size' => 100,

    // 是否显示图片缩略图
    'show_thumbnail' => true,
];
