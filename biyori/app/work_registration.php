<?php
declare(strict_types=1);

namespace Biyori;

final class DuplicateWorkSource extends \RuntimeException {}

final class DuplicateAuthorCredit extends \RuntimeException {}

function registration_constraints(): array
{
    // Confirmed schema supplied by the site owner. No schema introspection or DDL.
    return [
        'limits' => [
            'work' => ['title' => 500, 'title_kana' => 500, 'search_title' => 500, 'synopsis' => 65535, 'status' => 30],
            'source' => ['external_work_id' => 150, 'official_url' => 1000, 'title' => 500, 'synopsis' => 65535, 'thumbnail_url' => 1000, 'label' => 255],
            'episode' => ['external_episode_id' => 200, 'title' => 500, 'number_label' => 100, 'official_url' => 1000],
        ],
        'byte_limits' => ['work' => ['synopsis' => 65535], 'source' => ['synopsis' => 65535]],
        'author_name_limit' => 255,
        'sort_order_max' => 4294967295,
    ];
}

function registration_context(\PDO $pdo): array
{
    $statement = $pdo->prepare('SELECT id, name, is_active FROM services ORDER BY id ASC');
    $statement->execute();
    $services = $statement->fetchAll();
    $statement = $pdo->prepare('SELECT id, name, sort_order FROM roles ORDER BY sort_order ASC, id ASC');
    $statement->execute();
    return registration_constraints() + ['services' => $services, 'roles' => $statement->fetchAll()];
}

function registration_fields(): array
{
    return [
        'work' => [
            'title' => ['label' => '作品名', 'type' => 'text', 'required' => true],
            'title_kana' => ['label' => '作品名かな', 'type' => 'text'],
            'search_title' => ['label' => '検索補助用作品名', 'type' => 'text'],
            'synopsis' => ['label' => 'あらすじ', 'type' => 'textarea'],
            'status' => ['label' => '連載状態', 'type' => 'select'],
        ],
        'source' => [
            'service_id' => ['label' => '掲載サービス', 'type' => 'select', 'required' => true],
            'external_work_id' => ['label' => '掲載元作品ID', 'type' => 'text', 'required' => true],
            'official_url' => ['label' => '公式作品URL', 'type' => 'url', 'required' => true],
            'title' => ['label' => '掲載元での作品名', 'type' => 'text'],
            'synopsis' => ['label' => '掲載元のあらすじ', 'type' => 'textarea'],
            'thumbnail_url' => ['label' => 'サムネイルURL', 'type' => 'url'],
            'label' => ['label' => '掲載レーベル', 'type' => 'text'],
            'next_update_date' => ['label' => '次回更新予定日', 'type' => 'date'],
            'last_published_at' => ['label' => '直近公開日時', 'type' => 'datetime-local'],
        ],
        'episode' => [
            'external_episode_id' => ['label' => '掲載元エピソードID', 'type' => 'text'],
            'title' => ['label' => '表示タイトル', 'type' => 'text'],
            'number_label' => ['label' => '話数表記', 'type' => 'text'],
            'official_url' => ['label' => '公式閲覧URL', 'type' => 'url'],
            'published_at' => ['label' => '公開日時', 'type' => 'datetime-local'],
            'expires_at' => ['label' => '公開終了予定日時', 'type' => 'datetime-local'],
            'is_free' => ['label' => '無料状態', 'type' => 'select'],
        ],
    ];
}

function registration_flags(): array
{
    return [
        'work' => ['is_visible' => '作品を公開する'],
        'source' => ['is_fetch_enabled' => '今後の取得対象にする', 'is_visible' => '掲載元を公開する'],
        'episode' => ['is_latest' => '最新話', 'is_first' => '第1話', 'is_visible' => 'エピソードを公開する'],
    ];
}

function field_options(string $group, string $key, array $services): array
{
    if ($group === 'work' && $key === 'status') {
        return statuses();
    }
    if ($group === 'source' && $key === 'service_id') {
        $options = ['' => '選択してください'];
        foreach ($services as $service) {
            $options[(string) $service['id']] = $service['name'] . ((int) $service['is_active'] === 1 ? '' : '（サービス無効・公開対象外）');
        }
        return $options;
    }
    return $group === 'episode' && $key === 'is_free' ? ['' => '未確認', '1' => '無料', '0' => '有料'] : [];
}

function registration_values(array $input, bool $submitted = false): array
{
    $values = ['_invalid' => false];
    foreach (registration_fields() as $group => $fields) {
        $raw = $input[$group] ?? [];
        if (!is_array($raw)) {
            $values['_invalid'] = true;
            $raw = [];
        }
        foreach ($fields as $key => $field) {
            $value = $raw[$key] ?? '';
            if (!is_string($value) || preg_match('//u', $value) !== 1) {
                $values['_invalid'] = true;
            }
            $values[$group][$key] = trimmed($value);
        }
        foreach (registration_flags()[$group] as $key => $label) {
            $values[$group][$key] = ($raw[$key] ?? null) === '1' ? 1 : 0;
        }
    }
    $authors = $input['authors'] ?? [['name' => '', 'role_id' => '', 'sort_order' => '1']];
    if (!is_array($authors) || count($authors) > 50) {
        $values['_invalid'] = true;
    }
    $values['authors'] = [];
    foreach (is_array($authors) ? $authors : [] as $author) {
        if (!is_array($author)) {
            $values['_invalid'] = true;
            continue;
        }
        $row = [];
        foreach (['name', 'role_id', 'sort_order'] as $key) {
            $value = $author[$key] ?? '';
            if (!is_string($value) || preg_match('//u', $value) !== 1) {
                $values['_invalid'] = true;
            }
            $row[$key] = $key === 'name' ? (normalize_creator_name($value) ?? '') : trimmed($value);
            if ($key === 'name' && $value !== '' && $row[$key] === '') { $row['_name_empty'] = true; }
        }
        $values['authors'][] = $row;
    }
    if ($values['authors'] === []) {
        $values['authors'][] = ['name' => '', 'role_id' => '', 'sort_order' => '1'];
    }
    if (!$submitted) {
        $values['work']['status'] = 'unknown';
        $values['work']['is_visible'] = 1;
        $values['source']['is_visible'] = 1;
    }
    return $values;
}

function validate_registration(array $values, array $context): array
{
    $data = $values;
    $errors = [];
    if ($values['_invalid']) {
        $errors['_input'] = '入力形式を確認してください。作者は50行以内で入力してください。';
    }
    $hasEpisode = false;
    foreach ($values['episode'] as $value) {
        if ($value !== '' && $value !== 0) {
            $hasEpisode = true;
        }
    }
    foreach (registration_fields() as $group => $fields) {
        foreach ($fields as $key => $field) {
            $value = $values[$group][$key];
            $errorKey = $group . '.' . $key;
            $required = !empty($field['required']) || ($group === 'episode' && $hasEpisode && in_array($key, ['external_episode_id', 'title', 'official_url'], true));
            if ($required && $value === '') {
                $errors[$errorKey] = $field['label'] . 'を入力してください。';
                continue;
            }
            $limit = $context['limits'][$group][$key] ?? null;
            $byteLimit = $context['byte_limits'][$group][$key] ?? null;
            $count = preg_match_all('/./us', $value);
            if ($count === false || ($limit !== null && $count > $limit) || ($byteLimit !== null && strlen($value) > $byteLimit)) {
                $errors[$errorKey] = $field['label'] . 'が保存できる長さを超えています。' . ($limit !== null ? '上限は' . $limit . '文字です。' : '');
            }
            if ($field['type'] === 'url' && $value !== '' && !http_url($value)) {
                $errors[$errorKey] = $field['label'] . 'はhttpまたはhttpsの有効なURLで入力してください。';
            }
            if (in_array($field['type'], ['date', 'datetime-local'], true)) {
                $parsed = $value === '' ? null : parsed_date($value, $field['type'] === 'datetime-local');
                if ($value !== '' && $parsed === null) {
                    $errors[$errorKey] = $field['label'] . 'を正しい日付・日時で入力してください。';
                }
                $data[$group][$key] = $parsed;
            }
        }
    }
    if (!array_key_exists($values['work']['status'], statuses())) {
        $errors['work.status'] = '連載状態を選択してください。';
    }
    $serviceId = positive_id($values['source']['service_id']);
    if ($serviceId === null || !in_array($serviceId, array_map('strval', array_column($context['services'], 'id')), true)) {
        $errors['source.service_id'] = '登録済みの掲載サービスを選択してください。';
    }
    $data['source']['service_id'] = $serviceId;
    if (!in_array($values['episode']['is_free'], ['', '0', '1'], true)) {
        $errors['episode.is_free'] = '無料状態を選択してください。';
    }
    $data['episode']['is_free'] = $values['episode']['is_free'] === '' ? null : (int) $values['episode']['is_free'];
    if ($data['episode']['published_at'] !== null && $data['episode']['expires_at'] !== null
        && $data['episode']['expires_at'] < $data['episode']['published_at']) {
        $errors['episode.expires_at'] = '公開終了予定日時は公開日時以降にしてください。';
    }
    $data['has_episode'] = $hasEpisode;
    $data['authors'] = [];
    $seen = [];
    foreach ($values['authors'] as $index => $author) {
        $rawName = $author['name'];
        $author['name'] = normalize_creator_name($rawName);
        if ($author['name'] === null || ($author['name'] === '' && ($rawName !== '' || !empty($author['_name_empty'])))) {
            $errors['authors.' . $index . '.name'] = '作者名を空白以外の有効な文字で入力してください。';
            continue;
        }
        if ($author['name'] === '') { continue; }
        if (preg_match_all('/./us', $author['name']) > $context['author_name_limit']) {
            $errors['authors.' . $index . '.name'] = '作者名は' . $context['author_name_limit'] . '文字以内で入力してください。';
        }
        $roleId = positive_id($author['role_id']);
        if ($roleId === null || !in_array($roleId, array_map('strval', array_column($context['roles'], 'id')), true)) {
            $errors['authors.' . $index . '.role_id'] = '登録済みの役割を選択してください。';
        }
        $order = filter_var($author['sort_order'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $context['sort_order_max']]]);
        if (!preg_match('/\A[0-9]+\z/', $author['sort_order']) || $order === false) {
            $errors['authors.' . $index . '.sort_order'] = '表示順は0〜' . $context['sort_order_max'] . 'の整数で入力してください。';
        }
        $identity = $author['name'] . "\0" . $roleId;
        if (isset($seen[$identity])) {
            $errors['authors.' . $index . '.name'] = '同じ作者と役割が重複しています。';
        }
        $seen[$identity] = true;
        $data['authors'][] = ['name' => $author['name'], 'role_id' => $roleId, 'sort_order' => $order];
    }
    return [$data, $errors];
}

/** Persist validated data only. All statements use application-owned SQL. */
function register_work(\PDO $pdo, array $data): string
{
    $lockName = 'biyori:zq4vi_manga_biyori:manual_registration';
    $locked = false;
    $started = false;
    try {
        // creators.name has no UNIQUE constraint. Serialize manual registrations
        // so two requests cannot create the same previously absent author.
        $statement = $pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $statement->execute(['lock_name' => $lockName]);
        $locked = (int) $statement->fetchColumn() === 1;
        if (!$locked) {
            throw new \RuntimeException();
        }
        $pdo->beginTransaction();
        $started = true;
        $source = $data['source'];
        $statement = $pdo->prepare('SELECT id FROM work_sources WHERE service_id = :service_id AND external_work_id = :external_work_id LIMIT 1 FOR UPDATE');
        $statement->execute(['service_id' => $source['service_id'], 'external_work_id' => $source['external_work_id']]);
        if ($statement->fetchColumn() !== false) {
            throw new DuplicateWorkSource();
        }
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
        $nullable = static fn (string $value): ?string => $value === '' ? null : $value;
        $work = $data['work'];
        $statement = $pdo->prepare('INSERT INTO works (title, title_kana, title_search, description, status, is_visible, created_at, updated_at) VALUES (:title, :title_kana, :title_search, :description, :status, :is_visible, :created_at, :updated_at)');
        $statement->execute([
            'title' => $work['title'], 'title_kana' => $nullable($work['title_kana']),
            'title_search' => $nullable($work['search_title']), 'description' => $nullable($work['synopsis']),
            'status' => $work['status'], 'is_visible' => $work['is_visible'], 'created_at' => $now, 'updated_at' => $now,
        ]);
        $workId = $pdo->lastInsertId();
        $statement = $pdo->prepare('INSERT INTO work_sources (work_id, service_id, external_work_id, source_url, source_title, source_description, thumbnail_url, label_name, next_update_date, last_published_at, last_fetched_at, fetch_enabled, is_visible, created_at, updated_at) VALUES (:work_id, :service_id, :external_work_id, :source_url, :source_title, :source_description, :thumbnail_url, :label_name, :next_update_date, :last_published_at, :last_fetched_at, :fetch_enabled, :is_visible, :created_at, :updated_at)');
        try {
            $statement->execute([
                'work_id' => $workId, 'service_id' => $source['service_id'], 'external_work_id' => $source['external_work_id'],
                'source_url' => $source['official_url'], 'source_title' => $nullable($source['title']),
                'source_description' => $nullable($source['synopsis']), 'thumbnail_url' => $nullable($source['thumbnail_url']),
                'label_name' => $nullable($source['label']), 'next_update_date' => $source['next_update_date'],
                'last_published_at' => $source['last_published_at'], 'last_fetched_at' => null,
                'fetch_enabled' => $source['is_fetch_enabled'], 'is_visible' => $source['is_visible'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DuplicateWorkSource();
            }
            throw new \RuntimeException();
        }
        $sourceId = $pdo->lastInsertId();
        $findCreator = $pdo->prepare('SELECT id FROM creators WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) ORDER BY id ASC LIMIT 1 FOR UPDATE');
        $addCreator = $pdo->prepare('INSERT INTO creators (name, name_kana, name_search, created_at, updated_at) VALUES (:name, :name_kana, :name_search, :created_at, :updated_at)');
        $addCredit = $pdo->prepare('INSERT INTO work_creators (work_id, creator_id, role_id, sort_order, created_at) VALUES (:work_id, :creator_id, :role_id, :sort_order, :created_at)');
        $seenCredits = [];
        foreach ($data['authors'] as $author) {
            $name = normalize_creator_name($author['name']);
            if ($name === null || $name === '' || preg_match_all('/./us', $name) > registration_constraints()['author_name_limit']) { throw new \RuntimeException(); }
            $findCreator->execute(['name' => $name]);
            $creatorId = $findCreator->fetchColumn();
            if ($creatorId === false) {
                $addCreator->execute(['name' => $name, 'name_kana' => null, 'name_search' => null, 'created_at' => $now, 'updated_at' => $now]);
                $creatorId = $pdo->lastInsertId();
            }
            $creditKey = $creatorId . ':' . $author['role_id'];
            if (isset($seenCredits[$creditKey])) {
                throw new DuplicateAuthorCredit();
            }
            $seenCredits[$creditKey] = true;
            $addCredit->execute(['work_id' => $workId, 'creator_id' => $creatorId, 'role_id' => $author['role_id'], 'sort_order' => $author['sort_order'], 'created_at' => $now]);
        }
        if ($data['has_episode']) {
            $episode = $data['episode'];
            $statement = $pdo->prepare('INSERT INTO episodes (work_source_id, external_episode_id, title, episode_number, episode_url, published_at, available_until, is_free, is_latest, is_first, is_visible, first_detected_at, last_detected_at, created_at, updated_at) VALUES (:work_source_id, :external_episode_id, :title, :episode_number, :episode_url, :published_at, :available_until, :is_free, :is_latest, :is_first, :is_visible, :first_detected_at, :last_detected_at, :created_at, :updated_at)');
            $statement->execute([
                'work_source_id' => $sourceId, 'external_episode_id' => $episode['external_episode_id'], 'title' => $episode['title'],
                'episode_number' => $nullable($episode['number_label']), 'episode_url' => $episode['official_url'],
                'published_at' => $episode['published_at'], 'available_until' => $episode['expires_at'],
                'is_free' => $episode['is_free'], 'is_latest' => $episode['is_latest'], 'is_first' => $episode['is_first'], 'is_visible' => $episode['is_visible'],
                'first_detected_at' => $now, 'last_detected_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $pdo->commit();
        $started = false;
        return $workId;
    } catch (\Throwable $exception) {
        if ($started && $pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (\Throwable) {
                error_log('WEBまんが日和: 登録取消処理に失敗しました。');
            }
        }
        if ($exception instanceof DuplicateWorkSource || $exception instanceof DuplicateAuthorCredit) {
            throw $exception;
        }
        // Do not retain the original exception, connection details, or trace.
        throw new \RuntimeException('作品を登録できませんでした。');
    } finally {
        if ($locked) {
            try {
                $statement = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $statement->execute(['lock_name' => $lockName]);
            } catch (\Throwable) {
                error_log('WEBまんが日和: 登録用ロックの解放に失敗しました。');
            }
        }
    }
}
