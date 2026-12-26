<?php
declare(strict_types=1);

namespace Biyori;

require_once __DIR__ . '/work_registration.php';

final class EditConflict extends \RuntimeException {}
final class EditNotFound extends \RuntimeException {}
final class EditRejected extends \RuntimeException
{
    public function __construct(public readonly array $errors) { parent::__construct('更新内容を確認してください。'); }
}

function edit_statement(\PDO $pdo, string $sql, array $parameters = []): \PDOStatement
{
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

function admin_works(\PDO $pdo): array
{
    $rows = edit_statement($pdo, 'SELECT w.id, w.title, w.status, w.is_visible, w.updated_at, ws.id AS source_id, ws.external_work_id, ws.is_visible AS source_visible, s.name AS service_name FROM works w LEFT JOIN work_sources ws ON ws.work_id = w.id LEFT JOIN services s ON s.id = ws.service_id ORDER BY w.id DESC, ws.id ASC')->fetchAll();
    $works = [];
    foreach ($rows as $row) {
        $id = (string) $row['id'];
        if (!isset($works[$id])) {
            $works[$id] = ['id' => $id, 'title' => $row['title'], 'status' => $row['status'], 'is_visible' => $row['is_visible'], 'updated_at' => $row['updated_at'], 'sources' => [], 'authors' => []];
        }
        if ($row['source_id'] !== null) {
            $works[$id]['sources'][] = ['id' => (string) $row['source_id'], 'external_work_id' => $row['external_work_id'], 'is_visible' => $row['source_visible'], 'service_name' => $row['service_name'] ?? 'サービス未登録'];
        }
    }
    if ($works !== []) {
        $authors = edit_statement($pdo, 'SELECT wc.work_id, c.name, r.name AS role_name FROM work_creators wc INNER JOIN creators c ON c.id = wc.creator_id INNER JOIN roles r ON r.id = wc.role_id ORDER BY wc.work_id ASC, wc.sort_order ASC, r.sort_order ASC, wc.id ASC')->fetchAll();
        foreach ($authors as $author) {
            if (isset($works[$author['work_id']])) {
                $works[$author['work_id']]['authors'][] = $author;
            }
        }
    }
    return array_values($works);
}

function edit_load(\PDO $pdo, string $workId, bool $lock = false): ?array
{
    // Only this application-owned suffix is appended; values are always bound.
    $suffix = $lock ? ' FOR UPDATE' : '';
    $work = edit_statement($pdo, 'SELECT * FROM works WHERE id = :work_id' . $suffix, ['work_id' => $workId])->fetch();
    if ($work === false) { return null; }
    $sources = edit_statement($pdo, 'SELECT * FROM work_sources WHERE work_id = :work_id ORDER BY id ASC' . $suffix, ['work_id' => $workId])->fetchAll();
    $authors = edit_statement($pdo, 'SELECT wc.id, wc.creator_id, wc.role_id, wc.sort_order, c.name FROM work_creators wc INNER JOIN creators c ON c.id = wc.creator_id WHERE wc.work_id = :work_id ORDER BY wc.id ASC' . $suffix, ['work_id' => $workId])->fetchAll();
    $episodes = edit_statement($pdo, 'SELECT ep.* FROM episodes ep INNER JOIN work_sources ws ON ws.id = ep.work_source_id WHERE ws.work_id = :work_id ORDER BY ep.id ASC' . $suffix, ['work_id' => $workId])->fetchAll();
    return ['work' => $work, 'sources' => $sources, 'authors' => $authors, 'episodes' => $episodes];
}

function edit_context(\PDO $pdo, bool $lock = false): array
{
    $suffix = $lock ? ' FOR UPDATE' : '';
    $services = edit_statement($pdo, 'SELECT id, name, is_active FROM services WHERE is_active = :active ORDER BY id ASC' . $suffix, ['active' => 1])->fetchAll();
    $roles = edit_statement($pdo, 'SELECT id, name, sort_order FROM roles ORDER BY sort_order ASC, id ASC' . $suffix)->fetchAll();
    return registration_constraints() + ['services' => $services, 'roles' => $roles];
}

function edit_digest(array $loaded): string
{
    return hash('sha256', json_encode($loaded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

function edit_ticket_create(array $loaded): string
{
    $token = bin2hex(random_bytes(32));
    $_SESSION['work_edit_forms'] ??= [];
    // Preserve independent baselines for multiple tabs, with a bounded session size.
    while (count($_SESSION['work_edit_forms']) >= 20) { array_shift($_SESSION['work_edit_forms']); }
    $_SESSION['work_edit_forms'][$token] = ['work_id' => (string) $loaded['work']['id'], 'updated_at' => $loaded['work']['updated_at'], 'digest' => edit_digest($loaded)];
    return $token;
}

function edit_ticket_read(mixed $token, string $workId, mixed $updatedAt): ?array
{
    if (!is_string($token) || !is_string($updatedAt)) { return null; }
    $baseline = $_SESSION['work_edit_forms'][$token] ?? null;
    return is_array($baseline) && $baseline['work_id'] === $workId && (string) $baseline['updated_at'] === $updatedAt ? $baseline : null;
}

function edit_initial_values(array $loaded): array
{
    $w = $loaded['work'];
    $s = count($loaded['sources']) === 1 ? $loaded['sources'][0] : [];
    $time = static fn (?string $value): string => str_replace(' ', 'T', $value ?? '');
    $input = [
        'work' => ['title' => $w['title'], 'title_kana' => $w['title_kana'] ?? '', 'search_title' => $w['title_search'] ?? '', 'synopsis' => $w['description'] ?? '', 'status' => $w['status'], 'is_visible' => (string) $w['is_visible']],
        'source' => ['service_id' => (string) ($s['service_id'] ?? ''), 'external_work_id' => $s['external_work_id'] ?? '', 'official_url' => $s['source_url'] ?? '', 'title' => $s['source_title'] ?? '', 'synopsis' => $s['source_description'] ?? '', 'thumbnail_url' => $s['thumbnail_url'] ?? '', 'label' => $s['label_name'] ?? '', 'next_update_date' => $s['next_update_date'] ?? '', 'last_published_at' => $time($s['last_published_at'] ?? null), 'is_fetch_enabled' => (string) ($s['fetch_enabled'] ?? 0), 'is_visible' => (string) ($s['is_visible'] ?? 1)],
        'source_id' => (string) ($s['id'] ?? ''), 'authors' => [], 'episodes' => [],
    ];
    foreach ($loaded['authors'] as $author) {
        $input['authors'][] = ['name' => $author['name'], 'role_id' => (string) $author['role_id'], 'sort_order' => (string) $author['sort_order'], 'use' => '1'];
    }
    if ($input['authors'] === []) { $input['authors'][] = ['name' => '', 'role_id' => '', 'sort_order' => '1', 'use' => '1']; }
    foreach ($loaded['episodes'] as $ep) {
        $input['episodes'][] = ['id' => (string) $ep['id'], 'external_episode_id' => $ep['external_episode_id'], 'title' => $ep['title'], 'number_label' => $ep['episode_number'] ?? '', 'official_url' => $ep['episode_url'], 'published_at' => $time($ep['published_at']), 'expires_at' => $time($ep['available_until']), 'is_free' => $ep['is_free'] === null ? '' : (string) $ep['is_free'], 'is_latest' => (string) $ep['is_latest'], 'is_first' => (string) $ep['is_first'], 'is_visible' => (string) $ep['is_visible']];
    }
    // One empty new row is usable even without JavaScript.
    $input['episodes'][] = [];
    return edit_values($input);
}

function edit_values(array $input): array
{
    $values = registration_values($input, true);
    $values['source_id'] = is_string($input['source_id'] ?? null) ? $input['source_id'] : '';
    if (isset($input['source_id']) && !is_string($input['source_id'])) { $values['_invalid'] = true; }
    $authors = is_array($input['authors'] ?? null) ? array_values($input['authors']) : [];
    foreach ($values['authors'] as $index => &$author) { $author['use'] = ($authors[$index]['use'] ?? null) === '1' ? 1 : 0; }
    unset($author);
    $values['episodes'] = [];
    if (!is_array($input['episodes'] ?? [])) { $values['_invalid'] = true; }
    foreach (is_array($input['episodes'] ?? null) ? $input['episodes'] : [] as $row) {
        if (!is_array($row)) { $values['_invalid'] = true; continue; }
        $normalized = registration_values(['episode' => $row], true);
        $values['_invalid'] = $values['_invalid'] || $normalized['_invalid'] || !is_string($row['id'] ?? '');
        $values['episodes'][] = ['id' => is_string($row['id'] ?? null) ? $row['id'] : ''] + $normalized['episode'];
    }
    return $values;
}

function validate_edit(array $values, array $context): array
{
    $base = $values;
    foreach ($base['authors'] as &$author) { if ($author['use'] !== 1) { $author['name'] = ''; unset($author['_name_empty']); } }
    unset($author);
    [$data, $errors] = validate_registration($base, $context);
    unset($data['episode'], $data['has_episode']);
    $data['source_id'] = $values['source_id'];
    if ($values['source_id'] !== '' && positive_id($values['source_id']) === null) { $errors['source.id'] = '掲載元IDが不正です。ページを再読み込みしてください。'; }
    $data['episodes'] = [];
    $seenIds = []; $seenExternal = []; $latest = [];
    foreach ($values['episodes'] as $index => $row) {
        $base['episode'] = $row;
        [$episodeData, $episodeErrors] = validate_registration($base, $context);
        foreach ($episodeErrors as $key => $message) {
            if (str_starts_with($key, 'episode.')) { $errors['episodes.' . $index . '.' . substr($key, 8)] = $message; }
        }
        if ($row['id'] !== '') {
            if (positive_id($row['id']) === null || isset($seenIds[$row['id']])) { $errors['episodes.' . $index . '.id'] = 'エピソードIDが不正または重複しています。'; }
            $seenIds[$row['id']] = true;
            foreach (['external_episode_id', 'title', 'official_url'] as $key) {
                if ($row[$key] === '') { $errors['episodes.' . $index . '.' . $key] = registration_fields()['episode'][$key]['label'] . 'を入力してください。'; }
            }
        }
        if ($row['id'] === '' && !$episodeData['has_episode']) { continue; }
        $key = 'external:' . $row['external_episode_id'];
        if (isset($seenExternal[$key])) { $errors['episodes.' . $index . '.external_episode_id'] = '掲載元エピソードIDが入力内で重複しています。'; }
        $seenExternal[$key] = true;
        if ($row['is_latest'] === 1) { $latest[] = $index; }
        $data['episodes'][] = ['id' => $row['id'], 'form_index' => $index] + $episodeData['episode'];
    }
    if (count($latest) > 1) {
        foreach ($latest as $index) { $errors['episodes.' . $index . '.is_latest'] = '最新話は同じ掲載元で1件だけ選択してください。'; }
    }
    return [$data, $errors];
}

function edit_next_timestamp(?string $previous): string
{
    $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    if ($previous !== null && strcmp($previous, $now) >= 0) {
        $next = (new \DateTimeImmutable($previous, new \DateTimeZone('Asia/Tokyo')))->modify('+1 second')->format('Y-m-d H:i:s');
        if (strlen($next) !== 19) { throw new \RuntimeException(); }
        return $next;
    }
    return $now;
}

/** Shared update entry point: caller supplies normalized values and a trusted baseline. */
function save_work_edit(\PDO $pdo, string $workId, array $values, array $baseline): void
{
    $locked = false; $started = false;
    $lockName = 'biyori:zq4vi_manga_biyori:manual_registration';
    try {
        if (positive_id($workId) === null || ($baseline['work_id'] ?? null) !== $workId) { throw new EditConflict(); }
        $locked = (int) edit_statement($pdo, 'SELECT GET_LOCK(:lock_name, 5)', ['lock_name' => $lockName])->fetchColumn() === 1;
        if (!$locked) { throw new \RuntimeException(); }
        $pdo->beginTransaction(); $started = true;
        $current = edit_load($pdo, $workId, true);
        if ($current === null) { throw new EditNotFound(); }
        if (count($current['sources']) > 1) { throw new EditRejected(['_form' => '掲載元が複数ある作品は、この画面では更新できません。掲載元を個別に編集する機能への対応が必要です。']); }
        if ($current['work']['updated_at'] !== ($baseline['updated_at'] ?? null) || !hash_equals((string) ($baseline['digest'] ?? ''), edit_digest($current))) { throw new EditConflict(); }
        $sourceId = (string) ($current['sources'][0]['id'] ?? '');
        if ($values['source_id'] !== $sourceId) { throw new EditRejected(['source.id' => '掲載元が対象作品に属していません。ページを再読み込みしてください。']); }
        [$data, $errors] = validate_edit($values, edit_context($pdo, true));
        if ($errors !== []) { throw new EditRejected($errors); }
        $expectedIds = array_map('strval', array_column($current['episodes'], 'id'));
        $submittedIds = [];
        foreach ($data['episodes'] as $episode) {
            if ($episode['id'] !== '') {
                if (!in_array($episode['id'], $expectedIds, true)) { throw new EditRejected(['episodes.' . $episode['form_index'] . '.id' => 'このエピソードは対象作品の掲載元に属していません。']); }
                $submittedIds[] = $episode['id'];
            }
        }
        sort($expectedIds, SORT_STRING); sort($submittedIds, SORT_STRING);
        if ($expectedIds !== $submittedIds) { throw new EditRejected(['_episodes' => '既存エピソードの入力が不足しています。ページを再読み込みしてください。']); }
        $source = $data['source'];
        $duplicate = edit_statement($pdo, 'SELECT id FROM work_sources WHERE service_id = :service_id AND external_work_id = :external_work_id AND id <> :source_id LIMIT 1 FOR UPDATE', ['service_id' => $source['service_id'], 'external_work_id' => $source['external_work_id'], 'source_id' => $sourceId === '' ? '0' : $sourceId])->fetchColumn();
        if ($duplicate !== false) { throw new EditRejected(['source.external_work_id' => 'このサービスと掲載元作品IDは別の掲載元で使用されています。']); }
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
        $version = edit_next_timestamp($current['work']['updated_at']);
        $nullable = static fn (string $value): ?string => $value === '' ? null : $value;
        $w = $data['work'];
        edit_statement($pdo, 'UPDATE works SET title = :title, title_kana = :title_kana, title_search = :title_search, description = :description, status = :status, is_visible = :is_visible, updated_at = :updated_at WHERE id = :work_id', ['title' => $w['title'], 'title_kana' => $nullable($w['title_kana']), 'title_search' => $nullable($w['search_title']), 'description' => $nullable($w['synopsis']), 'status' => $w['status'], 'is_visible' => $w['is_visible'], 'updated_at' => $version, 'work_id' => $workId]);
        $sourceParams = ['service_id' => $source['service_id'], 'external_work_id' => $source['external_work_id'], 'source_url' => $source['official_url'], 'source_title' => $nullable($source['title']), 'source_description' => $nullable($source['synopsis']), 'thumbnail_url' => $nullable($source['thumbnail_url']), 'label_name' => $nullable($source['label']), 'next_update_date' => $source['next_update_date'], 'last_published_at' => $source['last_published_at'], 'fetch_enabled' => $source['is_fetch_enabled'], 'is_visible' => $source['is_visible'], 'updated_at' => $now, 'work_id' => $workId];
        try {
            if ($sourceId === '') {
                edit_statement($pdo, 'INSERT INTO work_sources (work_id, service_id, external_work_id, source_url, source_title, source_description, thumbnail_url, label_name, next_update_date, last_published_at, fetch_enabled, is_visible, created_at, updated_at, last_fetched_at) VALUES (:work_id, :service_id, :external_work_id, :source_url, :source_title, :source_description, :thumbnail_url, :label_name, :next_update_date, :last_published_at, :fetch_enabled, :is_visible, :created_at, :updated_at, :last_fetched_at)', $sourceParams + ['created_at' => $now, 'last_fetched_at' => null]);
                $sourceId = (string) $pdo->lastInsertId();
            } else {
                edit_statement($pdo, 'UPDATE work_sources SET service_id = :service_id, external_work_id = :external_work_id, source_url = :source_url, source_title = :source_title, source_description = :source_description, thumbnail_url = :thumbnail_url, label_name = :label_name, next_update_date = :next_update_date, last_published_at = :last_published_at, fetch_enabled = :fetch_enabled, is_visible = :is_visible, updated_at = :updated_at WHERE id = :source_id AND work_id = :work_id', $sourceParams + ['source_id' => $sourceId]);
            }
        } catch (\PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) { throw new EditRejected(['source.external_work_id' => 'このサービスと掲載元作品IDは別の掲載元で使用されています。']); }
            throw new \RuntimeException();
        }
        $desired = [];
        foreach ($data['authors'] as $author) {
            $creatorId = edit_statement($pdo, 'SELECT id FROM creators WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) ORDER BY id ASC LIMIT 1 FOR UPDATE', ['name' => $author['name']])->fetchColumn();
            if ($creatorId === false) {
                edit_statement($pdo, 'INSERT INTO creators (name, name_kana, name_search, created_at, updated_at) VALUES (:name, :name_kana, :name_search, :created_at, :updated_at)', ['name' => $author['name'], 'name_kana' => null, 'name_search' => null, 'created_at' => $now, 'updated_at' => $now]);
                $creatorId = $pdo->lastInsertId();
            }
            $key = $creatorId . ':' . $author['role_id'];
            if (isset($desired[$key])) { throw new EditRejected(['_authors' => '同じ作者と役割が重複しています。']); }
            $desired[$key] = ['creator_id' => (string) $creatorId, 'role_id' => $author['role_id'], 'sort_order' => $author['sort_order']];
        }
        foreach ($current['authors'] as $credit) {
            $key = $credit['creator_id'] . ':' . $credit['role_id'];
            if (isset($desired[$key])) {
                edit_statement($pdo, 'UPDATE work_creators SET sort_order = :sort_order WHERE id = :credit_id AND work_id = :work_id', ['sort_order' => $desired[$key]['sort_order'], 'credit_id' => $credit['id'], 'work_id' => $workId]);
                unset($desired[$key]);
            } else {
                // Only the association is removed; creator/work/source/episode rows stay.
                edit_statement($pdo, 'DELETE FROM work_creators WHERE id = :credit_id AND work_id = :work_id', ['credit_id' => $credit['id'], 'work_id' => $workId]);
            }
        }
        foreach ($desired as $credit) {
            edit_statement($pdo, 'INSERT INTO work_creators (work_id, creator_id, role_id, sort_order, created_at) VALUES (:work_id, :creator_id, :role_id, :sort_order, :created_at)', $credit + ['work_id' => $workId, 'created_at' => $now]);
        }
        foreach ($data['episodes'] as $ep) {
            $duplicate = edit_statement($pdo, 'SELECT id FROM episodes WHERE work_source_id = :source_id AND external_episode_id = :external_episode_id AND id <> :episode_id LIMIT 1 FOR UPDATE', ['source_id' => $sourceId, 'external_episode_id' => $ep['external_episode_id'], 'episode_id' => $ep['id'] === '' ? '0' : $ep['id']])->fetchColumn();
            if ($duplicate !== false) { throw new EditRejected(['episodes.' . $ep['form_index'] . '.external_episode_id' => 'この掲載元エピソードIDは既に使用されています。']); }
            $params = ['work_source_id' => $sourceId, 'external_episode_id' => $ep['external_episode_id'], 'title' => $ep['title'], 'episode_number' => $nullable($ep['number_label']), 'episode_url' => $ep['official_url'], 'published_at' => $ep['published_at'], 'available_until' => $ep['expires_at'], 'is_free' => $ep['is_free'], 'is_latest' => $ep['is_latest'], 'is_first' => $ep['is_first'], 'is_visible' => $ep['is_visible'], 'updated_at' => $now];
            try {
                if ($ep['id'] === '') {
                    edit_statement($pdo, 'INSERT INTO episodes (work_source_id, external_episode_id, title, episode_number, episode_url, published_at, available_until, is_free, is_latest, is_first, is_visible, updated_at, created_at, first_detected_at, last_detected_at) VALUES (:work_source_id, :external_episode_id, :title, :episode_number, :episode_url, :published_at, :available_until, :is_free, :is_latest, :is_first, :is_visible, :updated_at, :created_at, :first_detected_at, :last_detected_at)', $params + ['created_at' => $now, 'first_detected_at' => $now, 'last_detected_at' => $now]);
                } else {
                    edit_statement($pdo, 'UPDATE episodes SET external_episode_id = :external_episode_id, title = :title, episode_number = :episode_number, episode_url = :episode_url, published_at = :published_at, available_until = :available_until, is_free = :is_free, is_latest = :is_latest, is_first = :is_first, is_visible = :is_visible, updated_at = :updated_at WHERE id = :episode_id AND work_source_id = :work_source_id', $params + ['episode_id' => $ep['id']]);
                }
            } catch (\PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) { throw new EditRejected(['episodes.' . $ep['form_index'] . '.external_episode_id' => 'この掲載元エピソードIDは既に使用されています。']); }
                throw new \RuntimeException();
            }
        }
        $pdo->commit(); $started = false;
    } catch (\Throwable $exception) {
        if ($started && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (\Throwable) { error_log('WEBまんが日和: 編集の取消処理に失敗しました。'); }
        }
        if ($exception instanceof EditConflict || $exception instanceof EditNotFound || $exception instanceof EditRejected) { throw $exception; }
        throw new \RuntimeException('作品情報を更新できませんでした。');
    } finally {
        if ($locked) {
            try { edit_statement($pdo, 'SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName]); } catch (\Throwable) { error_log('WEBまんが日和: 編集用ロックの解放に失敗しました。'); }
        }
    }
}
