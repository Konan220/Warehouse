<?php

declare(strict_types=1);

/**
 * 数据库连接配置
 *   host 保持 127.0.0.1：PHP 与 MySQL 始终在同一台机器上，不要改成域名
 *   各环境的差异（库名/账号/密码）写到同目录的 config.local.php，
 *   该文件不提交仓库，所以 git pull 不会覆盖服务器上的配置
 *   结构脚本见 /database/warehouse.sql
 */
$config = [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'warehouse',
        'user'    => 'root',
        'pass'    => 'root',
        'charset' => 'utf8mb4',
    ],
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $override = require $local;
    if (is_array($override)) {
        $config = array_replace_recursive($config, $override);
    }
}

return $config;
