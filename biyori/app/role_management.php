<?php
declare(strict_types=1);
namespace Biyori;

require_once __DIR__ . '/work_edit.php';

/** Read column limits without changing the schema or loading connection settings here. */
function management_text_limits(\PDO $pdo, string $table, array $columns): array
{
    if (!in_array($table, ['creators', 'roles'], true)) { throw new \RuntimeException(); }
    $rows = edit_statement($pdo, 'SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name', ['table_name' => $table])->fetchAll();
    $limits = [];
    foreach ($rows as $row) {
        if (in_array($row['COLUMN_NAME'], $columns, true) && (int) $row['CHARACTER_MAXIMUM_LENGTH'] > 0) {
            $limits[$row['COLUMN_NAME']] = (int) $row['CHARACTER_MAXIMUM_LENGTH'];
        }
    }
    if (count($limits) !== count($columns)) { throw new \RuntimeException('入力項目の保存条件を確認できません。'); }
    return $limits;
}

function management_roles(\PDO $pdo, bool $lock = false): array
{
    return edit_statement($pdo, 'SELECT id, name, sort_order FROM roles ORDER BY sort_order ASC, id ASC' . ($lock ? ' FOR UPDATE' : ''))->fetchAll();
}

/** Preserve spelling, punctuation, width and case. Only surrounding whitespace is removed. */
function imported_role_name(mixed $value): ?string
{
    if (!is_string($value) || preg_match('//u', $value) !== 1) { return null; }
    $name = trimmed($value);
    return $name === '' || preg_match('/\p{Cc}/u', $name) === 1 ? null : $name;
}

function role_next_order(array $roles): int
{
    $orders = [];
    foreach ($roles as $role) {
        $value = (string) $role['sort_order'];
        if (!preg_match('/\A[0-9]+\z/', $value) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]) === false) { throw new \RuntimeException(); }
        $orders[] = (int) $value;
    }
    $max = $orders === [] ? 0 : max($orders);
    // Continue tens-based masters in tens; otherwise append by one. Never wrap UINT.
    $step = $orders === [] || count(array_filter($orders, static fn (int $n): bool => $n % 10 !== 0)) === 0 ? 10 : 1;
    if ($max > 4294967295 - $step) { throw new \RuntimeException('役割の表示順が保存上限を超えています。'); }
    return $max + $step;
}

/** Caller owns the shared registration lock and transaction. No commit occurs here. */
function resolve_imported_role(\PDO $pdo, mixed $raw, string $now): string
{
    if (!$pdo->inTransaction()) { throw new \RuntimeException(); }
    $name = imported_role_name($raw);
    $fallback = $name === null;
    $name ??= 'その他';
    $find = static fn () => edit_statement($pdo, 'SELECT id FROM roles WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) LIMIT 1 FOR UPDATE', ['name' => $name])->fetchColumn();
    $id = $find();
    if ($id !== false) { return (string) $id; }
    if ($fallback) { throw new \RuntimeException('未取得の役割に使用する「その他」が登録されていません。'); }
    $limits = management_text_limits($pdo, 'roles', ['name']);
    if (preg_match_all('/./us', $name) > $limits['name']) { throw new \RuntimeException('役割名が保存できる長さを超えています。'); }
    $order = role_next_order(management_roles($pdo, true));
    $id = $find(); // Recheck immediately before INSERT, including other writers.
    if ($id !== false) { return (string) $id; }
    try {
        edit_statement($pdo, 'INSERT INTO roles (name, sort_order, created_at, updated_at) VALUES (:name, :sort_order, :created_at, :updated_at)',
            ['name' => $name, 'sort_order' => $order, 'created_at' => $now, 'updated_at' => $now]);
        return (string) $pdo->lastInsertId();
    } catch (\PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
            $id = $find(); // Locking read sees the winning committed insert under REPEATABLE READ.
            if ($id !== false) { return (string) $id; }
        }
        // A collation-only collision must not silently merge different spellings.
        throw new \RuntimeException('役割を登録できませんでした。役割名の一意制約を確認してください。');
    }
}
