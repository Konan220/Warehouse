<?php

declare(strict_types=1);

/**
 * 数据库连接配置（EServer 自带 MySQL 8.0，默认端口 3306）
 * 结构脚本见 /database/warehouse.sql
 */
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'warehouse',
        'user'    => 'root',
        'pass'    => 'root',
        'charset' => 'utf8mb4',
    ],
];
