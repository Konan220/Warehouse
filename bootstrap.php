<?php

declare(strict_types=1);

/** 业务校验失败（返回 400 给前端） */
final class ApiError extends RuntimeException
{
}

function config(): array
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/config.php';
    }

    return $config;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $c = config()['db'];
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);

    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}

function ok(array $data = []): never
{
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): never
{
    http_response_code($status);
    echo json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 合并 JSON 请求体、表单与查询参数 */
function input(): array
{
    static $data = null;
    if (is_array($data)) {
        return $data;
    }

    $data = [];
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $data = $json;
        }
    }

    return $data + $_POST + $_GET;
}

function field(array $data, string $key, mixed $default = null): mixed
{
    return array_key_exists($key, $data) ? $data[$key] : $default;
}

function parse_int(mixed $value, string $label, int $min = 0): int
{
    if (is_bool($value) || !is_numeric($value)) {
        throw new ApiError($label . '必须是数字');
    }

    $number = (int) $value;
    if ($number < $min) {
        throw new ApiError($label . '不能小于 ' . $min);
    }

    return $number;
}

/**
 * 通配跨域：允许任意来源调用（含 *.warehose.dingdingyu.cn 这类泛解析子域）
 */
function cors(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
}

function parse_text(mixed $value, string $label, int $maxLength, bool $required = false): string
{
    $text = is_scalar($value) ? trim((string) $value) : '';
    if ($required && $text === '') {
        throw new ApiError($label . '不能为空');
    }
    if (mb_strlen($text) > $maxLength) {
        throw new ApiError($label . '不能超过 ' . $maxLength . ' 个字符');
    }

    return $text;
}
