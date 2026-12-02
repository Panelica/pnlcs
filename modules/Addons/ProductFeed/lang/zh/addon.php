<?php

return [
    'intro' => '以 JSON 格式提供的商店目录，供您的网站使用：未隐藏且未停售的产品、默认货币的价格、选项和附加组件。与商店一样，任何人都可以读取。',
    'parameters' => '参数：group=<分组别名>，product=<产品别名>，lang=<语言代码>（该语言的描述和订购链接）。',
    'published_groups' => '已发布的分组',
    'no_groups' => '没有已发布的分组。',
    'groups' => '要发布的分组',
    'groups_hint' => '分组别名，用逗号分隔。留空：商店中列出的所有分组。',
    'allowed_origins' => '允许从浏览器读取的网站',
    'allowed_origins_hint' => '每行一个地址，例如 https://www.example.com，或用 * 表示全部。如果您的网站在服务器上或构建时读取该源，则无需设置。',
    'cache_minutes' => '缓存（分钟）',
    'cache_minutes_hint' => '响应在重新生成前保留的时间。价格变更会在此时间后显示。0 表示关闭缓存。',
];
