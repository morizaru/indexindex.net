<?php
declare(strict_types=1);
namespace Biyori;

require_once __DIR__ . '/work_registration.php';
require_once __DIR__ . '/role_management.php';
require_once dirname(__DIR__) . '/includes/kadocomi.php';

final class KadocomiAlreadyRegistered extends \RuntimeException
{
    public function __construct(public readonly string $workId)
    {
        parent::__construct('このカドコミ作品はすでに登録されています。');
    }
}

function kadocomi_statement(\PDO $pdo, string $sql, array $parameters = []): \PDOStatement
{
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

function kadocomi_service_id(\PDO $pdo): string
{
    $rows = kadocomi_statement($pdo, 'SELECT id FROM services WHERE slug = :slug ORDER BY id ASC LIMIT 2', ['slug' => 'kadocomi'])->fetchAll();
    if (count($rows) !== 1 || positive_id((string) $rows[0]['id']) === null) {
        throw new KadocomiError('登録に必要なカドコミの掲載サービスを一意に確認できません。servicesを確認してください。');
    }
    return (string) $rows[0]['id'];
}

function kadocomi_existing_work(\PDO $pdo, string $serviceId, string $externalId, bool $lock = false): ?string
{
    $id = kadocomi_statement($pdo, 'SELECT work_id FROM work_sources WHERE service_id = :service_id AND external_work_id = :external_work_id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
        ['service_id' => $serviceId, 'external_work_id' => $externalId])->fetchColumn();
    return $id === false ? null : positive_id((string) $id);
}

/** Store the fetched server-side result, never posted work metadata. Three tabs, 30 minutes. */
function kadocomi_preview_store(array $result, array $fetch): string
{
    foreach ($_SESSION['kadocomi_previews'] ?? [] as $key => $entry) {
        if (($entry['expires'] ?? 0) <= time()) { unset($_SESSION['kadocomi_previews'][$key]); }
    }
    while (count($_SESSION['kadocomi_previews'] ?? []) >= 3) {
        unset($_SESSION['kadocomi_previews'][array_key_first($_SESSION['kadocomi_previews'])]);
    }
    unset($fetch['html']);
    $ticket = bin2hex(random_bytes(32));
    $_SESSION['kadocomi_previews'][$ticket] = ['result' => $result, 'fetch' => $fetch, 'expires' => time() + 1800, 'work_id' => null];
    return $ticket;
}

function kadocomi_preview_read(mixed $ticket): array
{
    if (!is_string($ticket) || !preg_match('/\A[a-f0-9]{64}\z/', $ticket)) {
        throw new KadocomiError('取得候補を確認できません。作品URLから取得し直してください。');
    }
    $entry = $_SESSION['kadocomi_previews'][$ticket] ?? null;
    if (!is_array($entry) || ($entry['expires'] ?? 0) <= time()) {
        unset($_SESSION['kadocomi_previews'][$ticket]);
        throw new KadocomiError('取得候補の有効期限が切れました。作品URLから取得し直してください。');
    }
    return $entry;
}

/** Only exact ISO timestamps with explicit timezone are accepted; no relative dates. */
function kadocomi_import_expiry(mixed $value): ?string
{
    $value = trimmed($value);
    if (!preg_match('/\A([0-9]{4})-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})\z/', $value, $match)
        || (int) $match[1] < 1000 || (int) $match[1] >= 9999) { return null; }
    if (preg_match('/[+-]([0-9]{2}):([0-9]{2})\z/', $value, $offset) && ((int) $offset[1] > 14 || (int) $offset[2] > 59 || ((int) $offset[1] === 14 && (int) $offset[2] !== 0))) { return null; }
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', str_replace('Z', '+00:00', $value));
    $errors = \DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) { return null; }
    $local = $date->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y-m-d\TH:i:s');
    return substr($local, 0, 4) < '9999' ? parsed_date($local, true) : null;
}

/** Adapt trusted metadata to the existing validated registration format. */
function kadocomi_registration_data(array $result, string $serviceId, array $context): array
{
    $work = $result['work'] ?? [];
    $id = trimmed($work['id'] ?? null);
    $url = kadocomi_normalize_url(trimmed($work['url'] ?? null));
    if ($id !== kadocomi_extract_work_id((string) parse_url($url, PHP_URL_PATH)) || trimmed($work['title'] ?? null) === '') {
        throw new KadocomiError('登録に必要な作品名・作品ID・公式作品URLが一致しません。');
    }
    $warnings = [];
    $nextRaw = trimmed($work['next_update'] ?? null);
    $next = parsed_date(str_replace('/', '-', $nextRaw));
    if ($nextRaw !== '' && $next === null) { $warnings[] = '次回更新予定日を日付として確定できないためNULLで登録します。'; }
    $roleIds = [];
    foreach ($context['roles'] as $role) { $roleIds[$role['name']] = (string) $role['id']; }
    $authors = []; $seen = [];
    foreach (($result['creators'] ?? []) as $index => $author) {
        $name = normalize_creator_name($author['name'] ?? null);
        if ($name === null || $name === '' || preg_match_all('/./us', $name) > $context['author_name_limit']) {
            throw new KadocomiError('作者名を空白以外の有効な文字で、保存できる文字数以内で入力してください。');
        }
        $role = imported_role_name($author['role'] ?? null);
        if ($role === null && !isset($roleIds['その他'])) { throw new KadocomiError('未取得の役割に使用する「その他」がrolesにありません。'); }
        if ($role === null) { $warnings[] = '作者「' . $name . '」の役割が未取得または不正なため「その他」で登録します。'; }
        $roleName = $role ?? 'その他';
        $roleId = $roleIds[$roleName] ?? null;
        $key = $name . "\0" . $roleName;
        if (isset($seen[$key])) { continue; }
        $seen[$key] = true;
        if (count($authors) >= 50 || $index + 1 > $context['sort_order_max']) { throw new KadocomiError('作者の件数・表示順が保存上限を超えています。'); }
        $authors[] = ['name' => $name, 'role_id' => $roleId, 'role_name' => $roleName, 'role_fallback' => $role === null, 'sort_order' => $index + 1];
    }
    $input = [
        'work' => ['title' => $work['title'], 'synopsis' => $work['description'] ?? '', 'status' => 'unknown', 'is_visible' => '1'],
        'source' => ['service_id' => $serviceId, 'external_work_id' => $id, 'official_url' => $url,
            'title' => $work['title'], 'synopsis' => $work['description'] ?? '', 'thumbnail_url' => $work['thumbnail_url'] ?? '',
            'label' => $work['label'] ?? '', 'next_update_date' => $next ?? '', 'is_fetch_enabled' => '1', 'is_visible' => '1'],
        // Roles without IDs are validated and resolved separately when saving.
        'authors' => [],
    ];
    [$data, $errors] = validate_registration(registration_values($input, true), $context);
    if ($errors !== []) { throw new KadocomiError('取得候補を登録できません。' . implode(' ', array_unique($errors))); }
    $data['authors'] = $authors;
    $data['episodes'] = []; $seen = [];
    foreach (($result['episodes'] ?? []) as $episode) {
        $episodeId = trimmed($episode['id'] ?? null);
        if (!preg_match('/\AKC_[0-9]+_E\z/', $episodeId)
            || ($episode['url'] ?? null) !== $url . '/episodes/' . $episodeId) {
            throw new KadocomiError('エピソードIDまたは公式エピソードURLを確認できません。登録は中止しました。');
        }
        if (isset($seen[$episodeId])) { continue; }
        $seen[$episodeId] = true;
        $expiry = kadocomi_import_expiry($episode['available_until'] ?? null);
        if (trimmed($episode['available_until'] ?? null) !== '' && $expiry === null) { $warnings[] = 'エピソード「' . $episodeId . '」の公開終了日時は未確定または特別値のためNULLで登録します。'; }
        $episodeInput = $input;
        $episodeInput['episode'] = [
            'external_episode_id' => $episodeId, 'title' => $episode['title'] ?? '', 'number_label' => $episode['number'] ?? '',
            'official_url' => $episode['url'], 'expires_at' => $expiry === null ? '' : str_replace(' ', 'T', $expiry),
            'published_at' => ($published = kadocomi_import_expiry($episode['published_at'] ?? null)) === null ? '' : str_replace(' ', 'T', $published),
            // is_free remains unknown.
            'is_latest' => ($episode['is_latest'] ?? null) === true ? '1' : '0',
            'is_first' => ($episode['is_first'] ?? null) === true ? '1' : '0', 'is_visible' => '1',
        ];
        [$validated, $errors] = validate_registration(registration_values($episodeInput, true), $context);
        if ($errors !== []) { throw new KadocomiError('エピソードを登録できません。' . implode(' ', array_unique($errors))); }
        $data['episodes'][] = $validated['episode'];
    }
    if (count(array_filter($data['episodes'], static fn (array $e): bool => $e['is_latest'] === 1)) > 1) {
        foreach ($data['episodes'] as &$episode) { $episode['is_latest'] = 0; }
        unset($episode);
        $warnings[] = '最新話候補が複数あるため、最新話はすべて0で登録します。';
    }
    $data['tags'] = [];
    foreach (($work['tags'] ?? []) as $tag) {
        if (!is_string($tag) || preg_match('//u', $tag) !== 1) { throw new KadocomiError('タグの形式が不正です。登録は中止しました。'); }
        $tag = trimmed($tag);
        if ($tag === '') { continue; }
        if (preg_match_all('/./us', $tag) > 255) { throw new KadocomiError('タグ名が255文字を超えています。登録は中止しました。'); }
        if (!in_array($tag, $data['tags'], true)) { $data['tags'][] = $tag; }
    }
    $data['warnings'] = $warnings;
    return $data;
}

/** Caller passes only its server-side preview; all writes belong to one transaction. */
function kadocomi_register(\PDO $pdo, array $result): array
{
    $locked = false; $started = false; $sourceConflict = false; $serviceId = null;
    $externalId = trimmed($result['work']['id'] ?? null);
    $lockName = 'biyori:zq4vi_manga_biyori:manual_registration';
    try {
        if ($pdo->inTransaction()) { throw new \RuntimeException(); }
        $locked = (int) kadocomi_statement($pdo, 'SELECT GET_LOCK(:lock_name, 5)', ['lock_name' => $lockName])->fetchColumn() === 1;
        if (!$locked) { throw new KadocomiError('他の登録処理が実行中です。少し待ってから登録してください。'); }
        $pdo->beginTransaction(); $started = true;
        $serviceId = kadocomi_service_id($pdo);
        $existing = kadocomi_existing_work($pdo, $serviceId, $externalId, true);
        if ($existing !== null) { throw new KadocomiAlreadyRegistered($existing); }
        $data = kadocomi_registration_data($result, $serviceId, registration_context($pdo));
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
        $nullable = static fn (string $v): ?string => $v === '' ? null : $v;
        $source = $data['source']; $work = $data['work'];
        kadocomi_statement($pdo, 'INSERT INTO works (title, title_kana, title_search, description, status, is_visible, created_at, updated_at) VALUES (:title, :title_kana, :title_search, :description, :status, :is_visible, :created_at, :updated_at)', [
            'title' => $work['title'], 'title_kana' => null, 'title_search' => null, 'description' => $nullable($work['synopsis']),
            'status' => 'unknown', 'is_visible' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $workId = (string) $pdo->lastInsertId();
        try {
            kadocomi_statement($pdo, 'INSERT INTO work_sources (work_id, service_id, external_work_id, source_url, source_title, source_description, thumbnail_url, label_name, next_update_date, last_published_at, last_fetched_at, fetch_enabled, is_visible, created_at, updated_at) VALUES (:work_id, :service_id, :external_work_id, :source_url, :source_title, :source_description, :thumbnail_url, :label_name, :next_update_date, :last_published_at, :last_fetched_at, :fetch_enabled, :is_visible, :created_at, :updated_at)', [
                'work_id' => $workId, 'service_id' => $serviceId, 'external_work_id' => $externalId, 'source_url' => $source['official_url'],
                'source_title' => $source['title'], 'source_description' => $nullable($source['synopsis']),
                'thumbnail_url' => $nullable($source['thumbnail_url']), 'label_name' => $nullable($source['label']),
                'next_update_date' => $source['next_update_date'], 'last_published_at' => null, 'last_fetched_at' => $now,
                'fetch_enabled' => 1, 'is_visible' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\PDOException $exception) {
            $sourceConflict = (int) ($exception->errorInfo[1] ?? 0) === 1062;
            throw $exception;
        }
        $sourceId = (string) $pdo->lastInsertId();
        $credits = [];
        foreach ($data['authors'] as $author) {
            $author['role_id'] = resolve_imported_role($pdo, $author['role_fallback'] ? null : $author['role_name'], $now);
            // Byte equality avoids width/case/accent folding by a database collation.
            $creatorId = kadocomi_statement($pdo, 'SELECT id FROM creators WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) ORDER BY id ASC LIMIT 1 FOR UPDATE', ['name' => $author['name']])->fetchColumn();
            if ($creatorId === false) {
                kadocomi_statement($pdo, 'INSERT INTO creators (name, name_kana, name_search, created_at, updated_at) VALUES (:name, :name_kana, :name_search, :created_at, :updated_at)',
                    ['name' => $author['name'], 'name_kana' => null, 'name_search' => null, 'created_at' => $now, 'updated_at' => $now]);
                $creatorId = $pdo->lastInsertId();
            }
            $key = $creatorId . ':' . $author['role_id'];
            if (isset($credits[$key])) { continue; }
            $credits[$key] = true;
            kadocomi_statement($pdo, 'INSERT INTO work_creators (work_id, creator_id, role_id, sort_order, created_at) VALUES (:work_id, :creator_id, :role_id, :sort_order, :created_at)',
                ['work_id' => $workId, 'creator_id' => $creatorId, 'role_id' => $author['role_id'], 'sort_order' => $author['sort_order'], 'created_at' => $now]);
        }
        $tags = [];
        foreach ($data['tags'] as $name) {
            $tagId = kadocomi_statement($pdo, 'SELECT id FROM tags WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) ORDER BY id ASC LIMIT 1 FOR UPDATE', ['name' => $name])->fetchColumn();
            if ($tagId === false) {
                kadocomi_statement($pdo, 'INSERT INTO tags (name, slug) VALUES (:name, :slug)', ['name' => $name, 'slug' => null]);
                $tagId = $pdo->lastInsertId();
            }
            if (isset($tags[(string) $tagId])) { continue; }
            $tags[(string) $tagId] = true;
            kadocomi_statement($pdo, 'INSERT INTO work_tags (work_id, tag_id) VALUES (:work_id, :tag_id)', ['work_id' => $workId, 'tag_id' => $tagId]);
        }
        foreach ($data['episodes'] as $episode) {
            kadocomi_statement($pdo, 'INSERT INTO episodes (work_source_id, external_episode_id, title, episode_number, episode_url, published_at, available_until, is_free, is_latest, is_first, is_visible, first_detected_at, last_detected_at, created_at, updated_at) VALUES (:work_source_id, :external_episode_id, :title, :episode_number, :episode_url, :published_at, :available_until, :is_free, :is_latest, :is_first, :is_visible, :first_detected_at, :last_detected_at, :created_at, :updated_at)', [
                'work_source_id' => $sourceId, 'external_episode_id' => $episode['external_episode_id'], 'title' => $episode['title'],
                'episode_number' => $nullable($episode['number_label']), 'episode_url' => $episode['official_url'],
                'published_at' => $episode['published_at'], 'available_until' => $episode['expires_at'], 'is_free' => null,
                'is_latest' => $episode['is_latest'], 'is_first' => $episode['is_first'], 'is_visible' => 1,
                'first_detected_at' => $now, 'last_detected_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $pdo->commit(); $started = false;
        return ['work_id' => $workId, 'warnings' => $data['warnings']];
    } catch (\Throwable $exception) {
        if ($started && $pdo->inTransaction()) {
            try { $pdo->rollBack(); }
            catch (\Throwable) { throw new KadocomiError('登録の取消を確認できませんでした。再登録前にDBの状態を確認してください。'); }
        }
        if ($exception instanceof KadocomiAlreadyRegistered || $exception instanceof KadocomiError) { throw $exception; }
        if ($sourceConflict && $serviceId !== null) {
            try { $existing = kadocomi_existing_work($pdo, $serviceId, $externalId); }
            catch (\Throwable) { $existing = null; }
            if ($existing !== null) { throw new KadocomiAlreadyRegistered($existing); }
        }
        throw new KadocomiError('作品を登録できませんでした。保存条件・DBの状態を確認してください。');
    } finally {
        if ($locked) {
            try { kadocomi_statement($pdo, 'SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName]); }
            catch (\Throwable) { error_log('WEBまんが日和: カドコミ登録用ロックの解放に失敗しました。'); }
        }
    }
}

/** Single-use registration ticket; metadata is read exclusively from this session. */
function kadocomi_register_preview(\PDO $pdo, mixed $ticket): string
{
    $entry = kadocomi_preview_read($ticket);
    if ($entry['work_id'] !== null) { throw new KadocomiAlreadyRegistered($entry['work_id']); }
    try { $saved = kadocomi_register($pdo, $entry['result']); }
    catch (KadocomiAlreadyRegistered $exception) {
        $_SESSION['kadocomi_previews'][$ticket]['work_id'] = $exception->workId;
        throw $exception;
    }
    $_SESSION['kadocomi_previews'][$ticket]['work_id'] = $saved['work_id'];
    $_SESSION['kadocomi_registered'] = $saved;
    return $saved['work_id'];
}
