<?php

declare(strict_types=1);

/**
 * 仓库管理系统 API 入口
 *   GET  index.php?action=list                      分类树 + 全部型号 + 汇总
 *   POST index.php?action=create     {name, total_qty?, unit?, remark?, category_id?}
 *   POST index.php?action=update     {id, name?, total_qty?, unit?, remark?}
 *   POST index.php?action=adjust     {id, type: in|out, qty, remark?}
 *   POST index.php?action=delete     {id}
 *   GET  index.php?action=logs&id=1                 某个型号的库存流水
 *   GET  index.php?action=logs_all                  全量流水（筛选 + 分页）
 *   GET  index.php?action=settings_get              系统设置
 *   POST index.php?action=settings_save             {app_name?, logo_text?, low_stock_threshold?}
 *   GET  index.php?action=db_stats                  数据库概况
 *   GET  index.php?action=export&type=products|logs 导出 CSV
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require __DIR__ . '/bootstrap.php';

cors();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    match ((string) ($_GET['action'] ?? '')) {
        'list'   => action_list(),
        'create' => action_create(),
        'update' => action_update(),
        'adjust' => action_adjust(),
        'delete' => action_delete(),
        'logs'   => action_logs(),
        'logs_all' => action_logs_all(),
        'settings_get'  => action_settings_get(),
        'settings_save' => action_settings_save(),
        'db_stats'      => action_db_stats(),
        'export'        => action_export(),
        'version'       => action_version(),
        default  => fail('未知接口：' . ($_GET['action'] ?? '(空)'), 404),
    };
} catch (ApiError $e) {
    fail($e->getMessage(), 400);
} catch (PDOException $e) {
    fail('数据库错误：' . $e->getMessage(), 500);
} catch (Throwable $e) {
    fail('服务器错误：' . $e->getMessage(), 500);
}

function products_sql(): string
{
    return 'SELECT p.id, p.category_id, c.name AS category_name, p.name, p.unit,
                   p.total_qty, p.stock_qty, p.remark, p.created_at, p.updated_at
            FROM products p
            JOIN categories c ON c.id = p.category_id';
}

function shape_product(array $row): array
{
    $total = (int) $row['total_qty'];
    $stock = (int) $row['stock_qty'];

    return [
        'id'            => (int) $row['id'],
        'category_id'   => (int) $row['category_id'],
        'category_name' => $row['category_name'],
        'name'          => $row['name'],
        'unit'          => $row['unit'],
        'total_qty'     => $total,
        'stock_qty'     => $stock,
        'used_qty'      => max(0, $total - $stock),
        'percent'       => $total > 0 ? (int) round($stock * 100 / $total) : 0,
        'remark'        => $row['remark'],
        'updated_at'    => $row['updated_at'],
    ];
}

function fetch_product(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(products_sql() . ' WHERE p.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new ApiError('型号不存在或已被删除');
    }

    return shape_product($row);
}

/** 读取并锁定一行库存，防并发改写 */
function lock_product(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new ApiError('型号不存在或已被删除');
    }

    $row['total_qty'] = (int) $row['total_qty'];
    $row['stock_qty'] = (int) $row['stock_qty'];

    return $row;
}

function log_stock(
    PDO $pdo,
    int $productId,
    string $action,
    int $qty,
    int $beforeTotal,
    int $afterTotal,
    int $beforeStock,
    int $afterStock,
    ?string $remark
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO stock_logs (product_id, action, qty, before_total, after_total, before_stock, after_stock, remark)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$productId, $action, $qty, $beforeTotal, $afterTotal, $beforeStock, $afterStock, $remark]);
}

/** 找到型号所属的末级分类；未指定时在「饮水机」下复用或新建同名分类 */
function resolve_category_id(PDO $pdo, int $categoryId, string $name): int
{
    if ($categoryId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM categories WHERE id = ?');
        $stmt->execute([$categoryId]);
        if ($stmt->fetchColumn() === false) {
            throw new ApiError('分类不存在');
        }

        return $categoryId;
    }

    $parentId = default_category_id($pdo);

    $stmt = $pdo->prepare('SELECT id FROM categories WHERE parent_id = ? AND name = ? LIMIT 1');
    $stmt->execute([$parentId, $name]);
    $existing = $stmt->fetchColumn();
    if ($existing !== false) {
        return (int) $existing;
    }

    $stmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM categories WHERE parent_id = ?');
    $stmt->execute([$parentId]);
    $sort = (int) $stmt->fetchColumn();

    $pdo->prepare('INSERT INTO categories (parent_id, name, sort_order) VALUES (?, ?, ?)')
        ->execute([$parentId, $name, $sort]);

    return (int) $pdo->lastInsertId();
}

/** 型号删除后，若其分类已是空的末级分类，一并清理 */
function cleanup_category(PDO $pdo, int $categoryId): void
{
    $stmt = $pdo->prepare('SELECT parent_id FROM categories WHERE id = ?');
    $stmt->execute([$categoryId]);
    $category = $stmt->fetch();
    if (!$category || $category['parent_id'] === null) {
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE parent_id = ?');
    $stmt->execute([$categoryId]);
    if ((int) $stmt->fetchColumn() > 0) {
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM products WHERE category_id = ?');
    $stmt->execute([$categoryId]);
    if ((int) $stmt->fetchColumn() > 0) {
        return;
    }

    $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$categoryId]);
}

function default_category_id(PDO $pdo): int
{
    $stmt = $pdo->prepare('SELECT id FROM categories WHERE name = ? ORDER BY id LIMIT 1');
    $stmt->execute(['饮水机']);
    $id = $stmt->fetchColumn();
    if ($id === false) {
        $id = $pdo->query('SELECT id FROM categories ORDER BY sort_order, id LIMIT 1')->fetchColumn();
    }
    if ($id === false) {
        throw new ApiError('分类数据缺失，请先导入 database/warehouse.sql');
    }

    return (int) $id;
}

function action_list(): never
{
    $pdo = db();

    $categories = array_map(
        static fn(array $c): array => [
            'id'        => (int) $c['id'],
            'parent_id' => $c['parent_id'] === null ? null : (int) $c['parent_id'],
            'name'      => $c['name'],
        ],
        $pdo->query('SELECT id, parent_id, name FROM categories ORDER BY sort_order, id')->fetchAll()
    );

    $products = array_map(
        'shape_product',
        $pdo->query(products_sql() . ' ORDER BY p.category_id, p.id')->fetchAll()
    );

    ok([
        'categories' => $categories,
        'products'   => $products,
        'stats'      => [
            'types'     => count($products),
            'total_qty' => array_sum(array_column($products, 'total_qty')),
            'stock_qty' => array_sum(array_column($products, 'stock_qty')),
        ],
    ]);
}

function action_create(): never
{
    $data = input();
    $pdo = db();

    $name = parse_text(field($data, 'name', ''), '型号名称', 128, true);
    $unit = parse_text(field($data, 'unit', '台'), '单位', 16) ?: '台';
    $remark = parse_text(field($data, 'remark', ''), '备注', 255) ?: null;
    $total = parse_int(field($data, 'total_qty', 0), '总数');
    $categoryId = (int) field($data, 'category_id', 0);

    $stmt = $pdo->prepare('SELECT id FROM products WHERE name = ?');
    $stmt->execute([$name]);
    if ($stmt->fetchColumn() !== false) {
        throw new ApiError('型号「' . $name . '」已存在');
    }

    $pdo->beginTransaction();
    try {
        $categoryId = resolve_category_id($pdo, $categoryId, $name);
        $stmt = $pdo->prepare(
            'INSERT INTO products (category_id, name, unit, total_qty, stock_qty, remark) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$categoryId, $name, $unit, $total, $total, $remark]);
        $id = (int) $pdo->lastInsertId();
        log_stock($pdo, $id, 'create', $total, 0, $total, 0, $total, $remark);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    ok(['message' => '已新增型号', 'id' => $id]);
}

function action_update(): never
{
    $data = input();
    $pdo = db();
    $id = parse_int(field($data, 'id', 0), '型号 ID', 1);

    $pdo->beginTransaction();
    try {
        $product = lock_product($pdo, $id);
        $beforeTotal = $product['total_qty'];
        $beforeStock = $product['stock_qty'];

        $sets = [];
        $params = [];

        if (array_key_exists('name', $data)) {
            $name = parse_text($data['name'], '型号名称', 128, true);
            if ($name !== $product['name']) {
                $stmt = $pdo->prepare('SELECT id FROM products WHERE name = ? AND id <> ?');
                $stmt->execute([$name, $id]);
                if ($stmt->fetchColumn() !== false) {
                    throw new ApiError('型号「' . $name . '」已存在');
                }
                $sets[] = 'name = ?';
                $params[] = $name;
            }
        }

        if (array_key_exists('unit', $data)) {
            $sets[] = 'unit = ?';
            $params[] = parse_text($data['unit'], '单位', 16) ?: '台';
        }

        if (array_key_exists('remark', $data)) {
            $sets[] = 'remark = ?';
            $params[] = parse_text($data['remark'], '备注', 255) ?: null;
        }

        $newTotal = array_key_exists('total_qty', $data)
            ? parse_int($data['total_qty'], '总数')
            : $beforeTotal;

        // 总数调小时，余量不能超过总数，自动向下收拢
        $newStock = array_key_exists('stock_qty', $data)
            ? parse_int($data['stock_qty'], '余量')
            : min($beforeStock, $newTotal);

        if ($newStock > $newTotal) {
            throw new ApiError('余量不能大于总数');
        }

        if ($newTotal !== $beforeTotal || $newStock !== $beforeStock) {
            $sets[] = 'total_qty = ?';
            $params[] = $newTotal;
            $sets[] = 'stock_qty = ?';
            $params[] = $newStock;
            log_stock(
                $pdo,
                $id,
                'edit',
                $newTotal - $beforeTotal,
                $beforeTotal,
                $newTotal,
                $beforeStock,
                $newStock,
                $product['remark']
            );
        }

        if ($sets !== []) {
            $params[] = $id;
            $pdo->prepare('UPDATE products SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    ok(['message' => '已保存', 'product' => fetch_product($pdo, $id)]);
}

function action_adjust(): never
{
    $data = input();
    $pdo = db();
    $id = parse_int(field($data, 'id', 0), '型号 ID', 1);
    $type = (string) field($data, 'type', '');
    if (!in_array($type, ['in', 'out'], true)) {
        throw new ApiError('操作类型只能是 in（增加）或 out（删减）');
    }
    $qty = parse_int(field($data, 'qty', 1), '数量', 1);
    $remark = parse_text(field($data, 'remark', ''), '备注', 255) ?: null;

    $pdo->beginTransaction();
    try {
        $product = lock_product($pdo, $id);
        $beforeTotal = $product['total_qty'];
        $beforeStock = $product['stock_qty'];

        if ($type === 'in') {
            $afterTotal = $beforeTotal + $qty;
            $afterStock = $beforeStock + $qty;
        } else {
            if ($qty > $beforeStock) {
                throw new ApiError('余量不足，当前余量 ' . $beforeStock . ' ' . $product['unit']);
            }
            $afterTotal = $beforeTotal;
            $afterStock = $beforeStock - $qty;
        }

        $pdo->prepare('UPDATE products SET total_qty = ?, stock_qty = ? WHERE id = ?')
            ->execute([$afterTotal, $afterStock, $id]);

        log_stock($pdo, $id, $type, $qty, $beforeTotal, $afterTotal, $beforeStock, $afterStock, $remark);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    ok([
        'message' => $type === 'in' ? '已增加 ' . $qty : '已删减 ' . $qty,
        'product' => fetch_product($pdo, $id),
    ]);
}

function action_delete(): never
{
    $data = input();
    $pdo = db();
    $id = parse_int(field($data, 'id', 0), '型号 ID', 1);

    $product = fetch_product($pdo, $id);

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
        cleanup_category($pdo, $product['category_id']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    ok(['message' => '已删除「' . $product['name'] . '」及其全部记录']);
}

function action_logs(): never
{
    $pdo = db();
    $id = parse_int(field(input(), 'id', 0), '型号 ID', 1);
    $product = fetch_product($pdo, $id);

    $stmt = $pdo->prepare(
        'SELECT id, action, qty, before_total, after_total, before_stock, after_stock, remark, created_at
         FROM stock_logs WHERE product_id = ? ORDER BY id DESC LIMIT 100'
    );
    $stmt->execute([$id]);

    $labels = log_action_labels();
    $logs = array_map(
        static fn(array $row): array => [
            'id'           => (int) $row['id'],
            'action'       => $row['action'],
            'action_label' => $labels[$row['action']] ?? $row['action'],
            'qty'          => (int) $row['qty'],
            'before_total' => (int) $row['before_total'],
            'after_total'  => (int) $row['after_total'],
            'before_stock' => (int) $row['before_stock'],
            'after_stock'  => (int) $row['after_stock'],
            'remark'       => $row['remark'],
            'created_at'   => $row['created_at'],
        ],
        $stmt->fetchAll()
    );

    ok(['product' => $product, 'logs' => $logs]);
}

function log_action_labels(): array
{
    return ['in' => '增加', 'out' => '删减', 'edit' => '编辑总数', 'create' => '新建型号'];
}

function parse_date(mixed $value, string $label): ?string
{
    $text = is_scalar($value) ? trim((string) $value) : '';
    if ($text === '') {
        return null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
        throw new ApiError($label . '格式应为 YYYY-MM-DD');
    }

    return $text;
}

/** 全量库存流水：支持型号、操作类型、时间范围筛选与分页 */
function action_logs_all(): never
{
    $data = input();
    $pdo = db();

    $page = max(1, (int) field($data, 'page', 1));
    $pageSize = (int) field($data, 'page_size', 20);
    $pageSize = min(100, max(1, $pageSize));

    $where = [];
    $params = [];

    $productId = (int) field($data, 'product_id', 0);
    if ($productId > 0) {
        $where[] = 'l.product_id = ?';
        $params[] = $productId;
    }

    $action = (string) field($data, 'type', '');
    if ($action !== '') {
        if (!array_key_exists($action, log_action_labels())) {
            throw new ApiError('操作类型只能是 in / out / edit / create');
        }
        $where[] = 'l.action = ?';
        $params[] = $action;
    }

    $start = parse_date(field($data, 'start', ''), '开始日期');
    if ($start !== null) {
        $where[] = 'l.created_at >= ?';
        $params[] = $start . ' 00:00:00';
    }

    $end = parse_date(field($data, 'end', ''), '结束日期');
    if ($end !== null) {
        $where[] = 'l.created_at <= ?';
        $params[] = $end . ' 23:59:59';
    }

    $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM stock_logs l ' . $whereSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $offset = ($page - 1) * $pageSize;
    $stmt = $pdo->prepare(
        'SELECT l.id, l.product_id, p.name AS product_name, p.unit, l.action, l.qty,
                l.before_total, l.after_total, l.before_stock, l.after_stock, l.remark, l.created_at
         FROM stock_logs l
         JOIN products p ON p.id = l.product_id
         ' . $whereSql . '
         ORDER BY l.id DESC
         LIMIT ' . $pageSize . ' OFFSET ' . $offset
    );
    $stmt->execute($params);

    $labels = log_action_labels();
    $items = array_map(
        static fn(array $row): array => [
            'id'           => (int) $row['id'],
            'product_id'   => (int) $row['product_id'],
            'product_name' => $row['product_name'],
            'unit'         => $row['unit'],
            'action'       => $row['action'],
            'action_label' => $labels[$row['action']] ?? $row['action'],
            'qty'          => (int) $row['qty'],
            'before_total' => (int) $row['before_total'],
            'after_total'  => (int) $row['after_total'],
            'before_stock' => (int) $row['before_stock'],
            'after_stock'  => (int) $row['after_stock'],
            'remark'       => $row['remark'],
            'created_at'   => $row['created_at'],
        ],
        $stmt->fetchAll()
    );

    ok([
        'items'     => $items,
        'total'     => $total,
        'page'      => $page,
        'page_size' => $pageSize,
    ]);
}

/* ================= 系统设置 ================= */

function settings_defaults(): array
{
    return [
        'app_name'            => '仓储管理',
        'logo_text'           => '仓',
        'low_stock_threshold' => 20,
    ];
}

/** 首次访问时自动建表并写入默认值，已有库无需重新导入 SQL */
function ensure_settings(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `settings` (
            `name`       VARCHAR(64) NOT NULL,
            `value`      TEXT        NOT NULL,
            `updated_at` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`name`)
        ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = "系统设置"'
    );

    $stmt = $pdo->prepare('INSERT IGNORE INTO settings (name, value) VALUES (?, ?)');
    foreach (settings_defaults() as $name => $value) {
        $stmt->execute([$name, (string) $value]);
    }

    $ready = true;
}

function read_settings(PDO $pdo): array
{
    ensure_settings($pdo);

    $rows = $pdo->query('SELECT name, value FROM settings')->fetchAll();
    $stored = [];
    foreach ($rows as $row) {
        $stored[$row['name']] = $row['value'];
    }

    $settings = [];
    foreach (settings_defaults() as $name => $default) {
        $raw = $stored[$name] ?? null;
        $settings[$name] = $name === 'low_stock_threshold'
            ? (int) ($raw ?? $default)
            : (string) ($raw ?? $default);
    }

    return $settings;
}

/**
 * 数据指纹：任一写操作（增加/删减/编辑/新增/删除型号、保存设置）都会改变它。
 * 前端定时比对，只有变了才真正拉取列表，实现多端实时同步且开销极小。
 */
function action_version(): never
{
    $pdo = db();
    ensure_settings($pdo);

    $row = $pdo->query(
        "SELECT
            (SELECT COUNT(*) FROM products)                               AS product_count,
            (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM products) AS product_updated,
            (SELECT COALESCE(MAX(id), 0) FROM stock_logs)                  AS log_max_id,
            (SELECT COALESCE(MAX(id), 0) FROM categories)                  AS category_max_id,
            (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM settings) AS setting_updated"
    )->fetch();

    ok([
        'version'     => md5(implode('|', array_map(static fn($v): string => (string) $v, $row))),
        'server_time' => date('Y-m-d H:i:s'),
    ]);
}

function action_settings_get(): never
{
    ok(['settings' => read_settings(db())]);
}

function action_settings_save(): never
{
    $data = input();
    $pdo = db();
    ensure_settings($pdo);

    $current = read_settings($pdo);
    $updates = [];

    if (array_key_exists('app_name', $data)) {
        $name = parse_text($data['app_name'], '显示名称', 20, true);
        $updates['app_name'] = $name;
    }

    if (array_key_exists('logo_text', $data)) {
        $mark = parse_text($data['logo_text'], 'Logo 文字', 2, true);
        $updates['logo_text'] = $mark;
    }

    if (array_key_exists('low_stock_threshold', $data)) {
        $threshold = parse_int($data['low_stock_threshold'], '低库存阈值');
        if ($threshold > 100) {
            throw new ApiError('低库存阈值不能大于 100');
        }
        $updates['low_stock_threshold'] = (string) $threshold;
    }

    if ($updates === []) {
        throw new ApiError('没有需要保存的设置项');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO settings (name, value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE value = VALUES(value)'
    );
    $pdo->beginTransaction();
    try {
        foreach ($updates as $name => $value) {
            $stmt->execute([$name, $value]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    ok(['message' => '设置已保存', 'settings' => read_settings($pdo)]);
}

/* ================= 数据库概况 ================= */

function action_db_stats(): never
{
    $pdo = db();
    $config = config()['db'];
    $database = $config['name'];

    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION, DATA_LENGTH, INDEX_LENGTH
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ?
         ORDER BY TABLE_NAME'
    );
    $stmt->execute([$database]);

    $tables = [];
    $totalRows = 0;
    $totalBytes = 0;

    $counters = [];
    foreach ($stmt->fetchAll() as $row) {
        $name = (string) $row['TABLE_NAME'];
        if (!array_key_exists($name, $counters)) {
            $counters[$name] = 'SELECT COUNT(*) FROM `' . str_replace('`', '', $name) . '`';
        }

        $rows = (int) $pdo->query($counters[$name])->fetchColumn();
        $bytes = (int) $row['DATA_LENGTH'] + (int) $row['INDEX_LENGTH'];

        $totalRows += $rows;
        $totalBytes += $bytes;

        $tables[] = [
            'name'      => $name,
            'engine'    => $row['ENGINE'],
            'collation' => $row['TABLE_COLLATION'],
            'rows'      => $rows,
            'size'      => $bytes,
        ];
    }

    ok([
        'database'    => $database,
        'version'     => $version,
        'host'        => $config['host'] . ':' . $config['port'],
        'charset'     => $config['charset'],
        'tables'      => $tables,
        'total_rows'  => $totalRows,
        'total_bytes' => $totalBytes,
    ]);
}

/* ================= 数据导出（CSV，带 BOM 便于 Excel 打开） ================= */

function action_export(): never
{
    $data = input();
    $type = (string) field($data, 'type', 'products');
    if (!in_array($type, ['products', 'logs'], true)) {
        throw new ApiError('导出类型只能是 products 或 logs');
    }

    $pdo = db();
    $labels = log_action_labels();

    if ($type === 'products') {
        $rows = $pdo->query(products_sql() . ' ORDER BY p.category_id, p.id')->fetchAll();
        $header = ['型号名称', '所属分类', '单位', '总数', '余量', '已出库', '余量占比(%)', '备注', '更新时间'];
        $body = array_map(static function (array $row): array {
            $total = (int) $row['total_qty'];
            $stock = (int) $row['stock_qty'];

            return [
                $row['name'],
                $row['category_name'],
                $row['unit'],
                $total,
                $stock,
                max(0, $total - $stock),
                $total > 0 ? (int) round($stock * 100 / $total) : 0,
                $row['remark'] ?? '',
                $row['updated_at'],
            ];
        }, $rows);
        $filename = '型号库存';
    } else {
        $where = [];
        $params = [];

        $action = (string) field($data, 'action_type', '');
        if ($action !== '') {
            if (!array_key_exists($action, $labels)) {
                throw new ApiError('操作类型只能是 in / out / edit / create');
            }
            $where[] = 'l.action = ?';
            $params[] = $action;
        }
        $start = parse_date(field($data, 'start', ''), '开始日期');
        if ($start !== null) {
            $where[] = 'l.created_at >= ?';
            $params[] = $start . ' 00:00:00';
        }
        $end = parse_date(field($data, 'end', ''), '结束日期');
        if ($end !== null) {
            $where[] = 'l.created_at <= ?';
            $params[] = $end . ' 23:59:59';
        }

        $stmt = $pdo->prepare(
            'SELECT l.created_at, p.name AS product_name, p.unit, l.action, l.qty,
                    l.before_total, l.after_total, l.before_stock, l.after_stock, l.remark
             FROM stock_logs l
             JOIN products p ON p.id = l.product_id
             ' . ($where === [] ? '' : 'WHERE ' . implode(' AND ', $where)) . '
             ORDER BY l.id DESC'
        );
        $stmt->execute($params);

        $header = ['时间', '型号', '操作', '变动数量', '变动前总数', '变动后总数', '变动前余量', '变动后余量', '备注'];
        $body = array_map(static function (array $row) use ($labels): array {
            $action = (string) $row['action'];
            $qty = (int) $row['qty'];
            $change = match ($action) {
                'out' => -$qty,
                'in', 'create' => $qty,
                default => (int) $row['after_total'] - (int) $row['before_total'],
            };

            return [
                $row['created_at'],
                $row['product_name'],
                $labels[$action] ?? $action,
                $change,
                (int) $row['before_total'],
                (int) $row['after_total'],
                (int) $row['before_stock'],
                (int) $row['after_stock'],
                $row['remark'] ?? '',
            ];
        }, $stmt->fetchAll());
        $filename = '库存流水';
    }

    $filename .= '_' . date('Ymd_His') . '.csv';
    $asciiName = 'export_' . date('Ymd_His') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Cache-Control: no-store, no-cache');
    header('X-Content-Type-Options: nosniff');

    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'wb');
    fputcsv($out, $header, ',', '"', '\\');
    foreach ($body as $row) {
        fputcsv($out, $row, ',', '"', '\\');
    }
    fclose($out);
    exit;
}
