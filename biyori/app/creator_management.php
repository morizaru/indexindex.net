<?php
declare(strict_types=1);
namespace Biyori;
require_once __DIR__ . '/role_management.php';

final class CreatorDuplicate extends \RuntimeException
{
    public function __construct(public readonly string $creatorId) { parent::__construct('同名の人物がすでに登録されています。'); }
}

function creator_fields(): array
{
    return ['name' => '人物名', 'name_kana' => '人物名かな', 'name_search' => '検索補助名'];
}

function creator_validate(array $input, array $limits): array
{
    $data = []; $errors = [];
    foreach (creator_fields() as $field => $label) {
        $raw = $input[$field] ?? '';
        $value = $field === 'name' ? normalize_creator_name($raw) : trimmed($raw);
        if ($value === null || !is_string($raw) || preg_match('//u', $raw) !== 1 || preg_match('/\p{Cc}/u', $value) === 1) { $errors[$field] = $label . 'の入力形式を確認してください。'; }
        elseif ($field === 'name' && $value === '') { $errors[$field] = '人物名を入力してください。'; }
        elseif (preg_match_all('/./us', $value) > $limits[$field]) { $errors[$field] = $label . 'は' . $limits[$field] . '文字以内で入力してください。'; }
        $data[$field] = $value === '' && $field !== 'name' ? null : $value;
    }
    if ($errors !== []) { throw new EditRejected($errors); }
    return $data;
}

function creator_load(\PDO $pdo, string $id, bool $lock = false): ?array
{
    if (positive_id($id) === null) { return null; }
    $suffix = $lock ? ' FOR UPDATE' : '';
    $creator = edit_statement($pdo, 'SELECT id, name, name_kana, name_search, created_at, updated_at FROM creators WHERE id = :creator_id' . $suffix, ['creator_id' => $id])->fetch();
    if ($creator === false) { return null; }
    $credits = edit_statement($pdo, 'SELECT wc.id, wc.work_id, wc.creator_id, wc.role_id, wc.sort_order, wc.created_at, w.title, r.name AS role_name FROM work_creators wc INNER JOIN works w ON w.id = wc.work_id INNER JOIN roles r ON r.id = wc.role_id WHERE wc.creator_id = :creator_id ORDER BY wc.id ASC' . $suffix, ['creator_id' => $id])->fetchAll();
    return ['creator' => $creator, 'credits' => $credits];
}

function creator_ticket_create(array $loaded): string
{
    $ticket = bin2hex(random_bytes(32));
    $_SESSION['creator_edit_forms'] ??= [];
    foreach ($_SESSION['creator_edit_forms'] as $key => $form) { if ($form['expires'] <= time()) { unset($_SESSION['creator_edit_forms'][$key]); } }
    while (count($_SESSION['creator_edit_forms']) >= 20) { array_shift($_SESSION['creator_edit_forms']); }
    $_SESSION['creator_edit_forms'][$ticket] = ['creator_id' => (string) $loaded['creator']['id'], 'updated_at' => $loaded['creator']['updated_at'], 'digest' => edit_digest($loaded), 'expires' => time() + 3600];
    return $ticket;
}

function creator_ticket_read(mixed $ticket, string $id): ?array
{
    if (!is_string($ticket) || !preg_match('/\A[a-f0-9]{64}\z/', $ticket)) { return null; }
    $entry = $_SESSION['creator_edit_forms'][$ticket] ?? null;
    return is_array($entry) && $entry['creator_id'] === $id && $entry['expires'] > time() ? $entry : null;
}

/** All associations must be present. Only role IDs are editable; orders and ownership come from DB. */
function creator_credit_changes(mixed $posted, array $credits, array $roles): array
{
    if (!is_array($posted)) { throw new EditRejected(['credits' => '作品と役割の入力形式を確認してください。']); }
    $expected = array_map('strval', array_column($credits, 'id'));
    $received = array_map('strval', array_keys($posted));
    sort($expected, SORT_STRING); sort($received, SORT_STRING);
    if ($expected !== $received) { throw new EditRejected(['credits' => '作品との関連が不足しているか不正です。ページを再読み込みしてください。']); }
    $roleIds = array_map('strval', array_column($roles, 'id'));
    $occupied = []; $desired = []; $changes = [];
    foreach ($credits as $row) { $occupied[$row['work_id'] . ':' . $row['role_id']] = (string) $row['id']; }
    foreach ($credits as $row) {
        $id = (string) $row['id'];
        $roleId = positive_id($posted[$id] ?? null);
        if ($roleId === null || !in_array($roleId, $roleIds, true)) { throw new EditRejected(['credits' => '登録済みの役割を選択してください。']); }
        if (filter_var((string) $row['sort_order'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]) === false) { throw new EditRejected(['credits' => '作品の表示順を確認してください。']); }
        $key = $row['work_id'] . ':' . $roleId;
        if (isset($desired[$key]) || (isset($occupied[$key]) && $occupied[$key] !== $id)) {
            throw new EditRejected(['credits' => '同じ作品・人物・役割の組み合わせがすでに存在します。']);
        }
        $desired[$key] = true;
        if ($roleId !== (string) $row['role_id']) { $changes[$id] = $roleId; }
    }
    return $changes;
}

/** CSRF and request completeness are also checked here so every save entry is protected. */
function creator_save(\PDO $pdo, ?string $id, array $input): string
{
    if (!csrf_valid($input['csrf_token'] ?? null)) { throw new EditRejected(['csrf' => '送信内容を確認できませんでした。ページを再読み込みしてください。']); }
    if (($input['form_complete'] ?? null) !== '1') { throw new EditRejected(['input' => '入力をすべて受信できませんでした。ページを再読み込みしてください。']); }
    $baseline = null;
    if ($id !== null) {
        if (positive_id($id) === null || positive_id($input['creator_id'] ?? null) !== $id) { throw new EditNotFound(); }
        $baseline = creator_ticket_read($input['edit_ticket'] ?? null, $id);
        if ($baseline === null) { throw new EditConflict(); }
    }
    $data = creator_validate($input, management_text_limits($pdo, 'creators', array_keys(creator_fields())));
    $lockName = 'biyori:zq4vi_manga_biyori:manual_registration';
    $locked = false; $started = false;
    try {
        if ($pdo->inTransaction()) { throw new \RuntimeException(); }
        $locked = (int) edit_statement($pdo, 'SELECT GET_LOCK(:lock_name, 5)', ['lock_name' => $lockName])->fetchColumn() === 1;
        if (!$locked) { throw new \RuntimeException(); }
        $pdo->beginTransaction(); $started = true;
        $current = $id === null ? null : creator_load($pdo, $id, true);
        if ($id !== null) {
            if ($current === null) { throw new EditNotFound(); }
            if ($current['creator']['updated_at'] !== $baseline['updated_at'] || !hash_equals($baseline['digest'], edit_digest($current))) { throw new EditConflict(); }
        }
        $duplicate = edit_statement($pdo, 'SELECT id FROM creators WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) AND id <> :creator_id ORDER BY id ASC LIMIT 1 FOR UPDATE', ['name' => $data['name'], 'creator_id' => $id ?? '0'])->fetchColumn();
        if ($duplicate !== false) { throw new CreatorDuplicate((string) $duplicate); }
        $changes = $current === null ? [] : creator_credit_changes($input['credits'] ?? [], $current['credits'], management_roles($pdo, true));
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
        if ($id === null) {
            edit_statement($pdo, 'INSERT INTO creators (name, name_kana, name_search, created_at, updated_at) VALUES (:name, :name_kana, :name_search, :created_at, :updated_at)', $data + ['created_at' => $now, 'updated_at' => $now]);
            $id = (string) $pdo->lastInsertId();
        } else {
            edit_statement($pdo, 'UPDATE creators SET name = :name, name_kana = :name_kana, name_search = :name_search, updated_at = :updated_at WHERE id = :creator_id', $data + ['updated_at' => edit_next_timestamp($current['creator']['updated_at']), 'creator_id' => $id]);
            foreach ($changes as $creditId => $roleId) {
                try {
                    edit_statement($pdo, 'UPDATE work_creators SET role_id = :role_id WHERE id = :credit_id AND creator_id = :creator_id', ['role_id' => $roleId, 'credit_id' => (string) $creditId, 'creator_id' => $id]);
                } catch (\PDOException $exception) {
                    if ((int) ($exception->errorInfo[1] ?? 0) === 1062) { throw new EditRejected(['credits' => '同じ作品・人物・役割の組み合わせがすでに存在します。']); }
                    throw $exception;
                }
            }
        }
        $pdo->commit(); $started = false;
        return $id;
    } catch (\Throwable $exception) {
        if ($started && $pdo->inTransaction()) { $pdo->rollBack(); }
        if ($exception instanceof CreatorDuplicate || $exception instanceof EditRejected || $exception instanceof EditConflict || $exception instanceof EditNotFound) { throw $exception; }
        throw new \RuntimeException('人物情報を保存できませんでした。');
    } finally {
        if ($locked) {
            try { edit_statement($pdo, 'SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName]); }
            catch (\Throwable) { error_log('WEBまんが日和: 人物管理用ロックの解放に失敗しました。'); }
        }
    }
}

function creator_search_value(mixed $raw): string
{
    if (!is_string($raw) || preg_match('//u', $raw) !== 1 || preg_match_all('/./us', $raw) > 255) { throw new EditRejected(['search' => '検索文字列は255文字以内の文字列で入力してください。']); }
    return trimmed($raw);
}

function creator_list(\PDO $pdo, string $query, int $page, bool $relatedZero = false): array
{
    $query = creator_search_value($query);
    $where = ''; $params = [];
    if ($query !== '') {
        $where = " WHERE (c.name LIKE :name ESCAPE '!' OR c.name_kana LIKE :kana ESCAPE '!' OR c.name_search LIKE :search ESCAPE '!')";
        $like = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $params = ['name' => $like, 'kana' => $like, 'search' => $like];
    }
    if ($relatedZero) {
        $where .= ($where === '' ? ' WHERE ' : ' AND ') . 'NOT EXISTS (SELECT 1 FROM work_creators zero_wc WHERE zero_wc.creator_id = c.id)';
    }
    $total = (int) edit_statement($pdo, 'SELECT COUNT(*) FROM creators')->fetchColumn();
    $count = $where === '' ? $total : (int) edit_statement($pdo, 'SELECT COUNT(*) FROM creators c' . $where, $params)->fetchColumn();
    $pages = max(1, (int) ceil($count / 50)); $page = min(max(1, $page), $pages);
    // Only bounded server-computed integers are SQL literals, never request strings.
    $rows = edit_statement($pdo, 'SELECT c.id, c.name, c.name_kana, c.name_search, (SELECT COUNT(DISTINCT wc.work_id) FROM work_creators wc WHERE wc.creator_id = c.id) AS work_count FROM creators c' . $where . ' ORDER BY c.id DESC LIMIT 50 OFFSET ' . (($page - 1) * 50), $params)->fetchAll();
    return ['rows' => $rows, 'total' => $total, 'count' => $count, 'page' => $page, 'pages' => $pages];
}


/** Delete only an unreferenced creator. The caller must dispatch POST requests only. */
function creator_delete(\PDO $pdo, array $input): void
{
    if (!csrf_valid($input['csrf_token'] ?? null)) { throw new EditRejected(['csrf' => '送信内容を確認できませんでした。ページを再読み込みしてください。']); }
    $id = positive_id($input['creator_id'] ?? null);
    if ($id === null) { throw new EditNotFound(); }
    $lockName = 'biyori:zq4vi_manga_biyori:manual_registration';
    $locked = false; $started = false;
    try {
        if ($pdo->inTransaction()) { throw new \RuntimeException(); }
        $locked = (int) edit_statement($pdo, 'SELECT GET_LOCK(:lock_name, 5)', ['lock_name' => $lockName])->fetchColumn() === 1;
        if (!$locked) { throw new \RuntimeException(); }
        $pdo->beginTransaction(); $started = true;
        $creator = edit_statement($pdo, 'SELECT id FROM creators WHERE id = :creator_id FOR UPDATE', ['creator_id' => $id])->fetchColumn();
        if ($creator === false) { throw new EditNotFound(); }
        // Locking read checks the current relations, including unpublished works.
        $credit = edit_statement($pdo, 'SELECT id FROM work_creators WHERE creator_id = :creator_id LIMIT 1 FOR UPDATE', ['creator_id' => $id])->fetchColumn();
        if ($credit !== false) { throw new EditRejected(['delete' => 'この人物には関連作品があるため削除できません。']); }
        $deleted = edit_statement($pdo, 'DELETE FROM creators WHERE id = :creator_id AND NOT EXISTS (SELECT 1 FROM work_creators WHERE creator_id = :related_creator_id)', ['creator_id' => $id, 'related_creator_id' => $id]);
        if ($deleted->rowCount() !== 1) { throw new EditRejected(['delete' => 'この人物には関連作品があるため削除できません。']); }
        $pdo->commit(); $started = false;
    } catch (\Throwable $exception) {
        if ($started && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (\Throwable) { throw new \RuntimeException('この人物は削除できませんでした。'); }
        }
        if ($exception instanceof EditNotFound || $exception instanceof EditRejected) { throw $exception; }
        // Never remove dependent rows or expose foreign-key/connection diagnostics.
        throw new \RuntimeException('この人物は削除できませんでした。');
    } finally {
        if ($locked) {
            try { edit_statement($pdo, 'SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName]); }
            catch (\Throwable) { error_log('WEBまんが日和: 人物削除用ロックの解放に失敗しました。'); }
        }
    }
}
