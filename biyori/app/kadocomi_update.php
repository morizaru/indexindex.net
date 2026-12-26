<?php
declare(strict_types=1);
namespace Biyori;
require_once __DIR__ . '/kadocomi_registration.php';
require_once __DIR__ . '/work_edit.php';

final class KadocomiUpdateConflict extends \RuntimeException
{
    public function __construct() { parent::__construct('この作品は別の操作で更新されています。再取得して確認してください。'); }
}

function kadocomi_update_load(\PDO $pdo, string $externalId, bool $lock = false): array
{
    $serviceId = kadocomi_service_id($pdo);
    $workId = kadocomi_existing_work($pdo, $serviceId, $externalId, $lock);
    if ($workId === null) { throw new KadocomiUpdateConflict(); }
    $loaded = edit_load($pdo, $workId, $lock);
    if ($loaded === null) { throw new KadocomiUpdateConflict(); }
    $sources = array_values(array_filter($loaded['sources'], static fn (array $s): bool => (string) $s['service_id'] === $serviceId && $s['external_work_id'] === $externalId));
    if (count($sources) !== 1) { throw new KadocomiUpdateConflict(); }
    $source = $sources[0];
    $tags = kadocomi_statement($pdo, 'SELECT wt.tag_id, t.name FROM work_tags wt INNER JOIN tags t ON t.id = wt.tag_id WHERE wt.work_id = :work_id ORDER BY wt.tag_id ASC' . ($lock ? ' FOR UPDATE' : ''), ['work_id' => $workId])->fetchAll();
    $roles = kadocomi_statement($pdo, 'SELECT id, name, sort_order FROM roles ORDER BY sort_order ASC, id ASC' . ($lock ? ' FOR UPDATE' : ''))->fetchAll();
    return ['work' => $loaded['work'], 'source' => $source, 'authors' => $loaded['authors'], 'tags' => $tags, 'roles' => $roles,
        'episodes' => array_values(array_filter($loaded['episodes'], static fn (array $e): bool => (string) $e['work_source_id'] === (string) $source['id']))];
}

/** Each row displays the DB value, fetched candidate and the permitted change. Null never erases data. */
function kadocomi_update_plan(array $current, array $result): array
{
    $forValidation = $result;
    foreach ($forValidation['episodes'] as &$episode) { $episode['available_until'] = null; }
    unset($episode);
    $context = registration_constraints() + ['services' => [['id' => $current['source']['service_id']]], 'roles' => $current['roles']];
    $data = kadocomi_registration_data($forValidation, (string) $current['source']['service_id'], $context);
    $plan = ['rows' => [], 'changes' => ['work' => [], 'source' => [], 'authors' => [], 'tags' => [], 'episodes' => []],
        'detected' => [], 'defaults' => ['work' => true, 'source' => true, 'authors' => true, 'tags' => true, 'episodes' => true], 'warnings' => []];
    $add = static function (string $group, string $label, mixed $old, mixed $new, bool $allowed = true) use (&$plan): bool {
        if (is_bool($old)) { $old = (int) $old; }
        if (is_bool($new)) { $new = (int) $new; }
        $old = $old === null ? null : (string) $old;
        $new = $new === null || $new === '' ? null : (string) $new;
        $changed = $new !== null && $new !== $old;
        $status = !$allowed ? '更新対象外（既存値を維持）' : ($new === null ? '未取得（既存値を維持）' : ($changed ? '変更あり' : '変更なし'));
        $plan['rows'][$group][] = ['label' => $label, 'current' => $old, 'candidate' => $new, 'status' => $status];
        return $allowed && $changed;
    };
    foreach (['title' => ['作品名', $data['work']['title']], 'description' => ['あらすじ', $data['work']['synopsis']]] as $field => [$label, $new]) {
        if ($add('work', $label, $current['work'][$field], $new)) { $plan['changes']['work'][$field] = $new; }
    }
    foreach (['source_url' => ['公式作品URL', $data['source']['official_url']], 'source_title' => ['掲載元作品名', $data['source']['title']],
        'source_description' => ['掲載元あらすじ', $data['source']['synopsis']], 'thumbnail_url' => ['サムネイルURL', $data['source']['thumbnail_url']],
        'label_name' => ['レーベル', $data['source']['label']], 'next_update_date' => ['次回更新予定日', $data['source']['next_update_date']]] as $field => [$label, $new]) {
        if ($add('source', $label, $current['source'][$field], $new)) { $plan['changes']['source'][$field] = $new; }
    }
    $plan['rows']['source'][] = ['label' => 'last_fetched_at（取得確認日時）', 'current' => $current['source']['last_fetched_at'], 'candidate' => '更新実行時の現在時刻', 'status' => '更新ボタン押下時に記録'];
    $roleNames = array_column($current['roles'], 'name', 'id');
    $existingAuthors = [];
    foreach ($current['authors'] as $author) { $existingAuthors[$author['name'] . "\0" . $author['role_id']] = $author; }
    $candidateAuthors = [];
    foreach ($data['authors'] as $author) {
        $key = $author['name'] . "\0" . ($author['role_id'] ?? 'new:' . $author['role_name']);
        $candidateAuthors[$key] = true;
        $label = ($author['role_name'] ?? $roleNames[$author['role_id']] ?? '未取得') . ' ' . $author['name'];
        if (isset($existingAuthors[$key])) { $add('authors', '作者', $label, $label); continue; }
        $sameName = array_filter($current['authors'], static fn (array $a): bool => $a['name'] === $author['name']);
        if ($sameName !== []) {
            $plan['warnings'][] = '作者「' . $author['name'] . '」の役割が異なります。役割変更・関連追加は自動適用せず、編集画面で確認してください。';
            $add('authors', '役割の相違', implode('、', array_map(static fn (array $a): string => ($roleNames[$a['role_id']] ?? '未取得') . ' ' . $a['name'], $sameName)), $label, false);
        } else {
            $plan['changes']['authors'][] = $author;
            $add('authors', '作者追加', null, $label);
            $plan['rows']['authors'][array_key_last($plan['rows']['authors'])]['status'] = '追加あり';
        }
    }
    foreach ($existingAuthors as $key => $author) {
        if (!isset($candidateAuthors[$key])) {
            $label = ($author['role_name'] ?? $roleNames[$author['role_id']] ?? '未取得') . ' ' . $author['name'];
            $plan['warnings'][] = '取得元に存在しない既存作者：' . $label . '（関連を維持します）。';
            $add('authors', '既存作者を維持', $label, null, false);
        }
    }
    foreach ($data['warnings'] as $warning) {
        if (str_contains($warning, '役割')) { $plan['defaults']['authors'] = false; }
        $plan['warnings'][] = str_replace('NULLで登録します', '既存値を維持します', $warning);
    }
    $existingTags = array_column($current['tags'], 'name');
    foreach ($data['tags'] as $tag) {
        $exists = in_array($tag, $existingTags, true);
        $add('tags', 'タグ', $exists ? $tag : null, $tag);
        if (!$exists) { $plan['changes']['tags'][] = $tag; $plan['rows']['tags'][array_key_last($plan['rows']['tags'])]['status'] = '追加あり'; }
    }
    foreach ($existingTags as $tag) {
        if (!in_array($tag, $data['tags'], true)) { $add('tags', '既存タグを維持', $tag, null, false); $plan['warnings'][] = '取得元に存在しない既存タグ：' . $tag . '（維持します）。'; }
    }
    $existingEpisodes = array_column($current['episodes'], null, 'external_episode_id');
    $rawEpisodes = [];
    foreach ($result['episodes'] as $raw) { $rawEpisodes[$raw['id']] ??= $raw; }
    foreach ($data['episodes'] as $episode) {
        $code = $episode['external_episode_id']; $raw = $rawEpisodes[$code];
        $old = $existingEpisodes[$code] ?? null;
        $fields = ['title' => $episode['title'], 'episode_number' => $episode['number_label'], 'episode_url' => $episode['official_url'],
            'is_first' => is_bool($raw['is_first'] ?? null) ? (int) $raw['is_first'] : null];
        $publication = $episode['published_at'];
        if ($old === null) {
            $fields['published_at'] = $publication;
            $plan['changes']['episodes'][$code] = ['new' => true, 'fields' => $fields];
            $add('episodes', $code . ' 新規エピソード', null, $episode['title']);
            $plan['rows']['episodes'][array_key_last($plan['rows']['episodes'])]['status'] = '追加あり（公開日は有効な候補を保存、終了日時・無料判定はNULL、最新話は0）';
            foreach ($fields as $field => $value) { $add('episodes', $code . ' / ' . ($field === 'published_at' ? '公開日' : $field), null, $value); }
        } else {
            $plan['detected'][] = (string) $old['id'];
            $plan['rows']['episodes'][] = ['label' => $code . ' / last_detected_at', 'current' => $old['last_detected_at'], 'candidate' => '更新実行時の現在時刻', 'status' => '今回の検出を記録'];
            $changes = [];
            foreach ($fields as $field => $new) {
                if ($add('episodes', $code . ' / ' . $field, $old[$field], $new)) { $changes[$field] = $new; }
            }
            if ($add('episodes', $code . ' / 公開日', $old['published_at'], $publication, $old['published_at'] === null)) {
                $changes['published_at'] = $publication;
                $plan['rows']['episodes'][array_key_last($plan['rows']['episodes'])]['status'] = '追加候補';
            }
            if ($changes !== []) { $plan['changes']['episodes'][$code] = ['new' => false, 'id' => (string) $old['id'], 'fields' => $changes]; }
        }
        foreach (['available_until', 'is_free', 'is_latest', 'is_visible'] as $field) {
            $add('episodes', $code . ' / ' . $field, $old[$field] ?? null, $raw[$field] ?? null, false);
        }
    }
    foreach ($existingEpisodes as $code => $episode) {
        if (!isset($rawEpisodes[$code])) { $add('episodes', $code . ' 取得元に見えない既存エピソード', $episode['title'], null, false); }
    }
    $plan['has_changes'] = count(array_filter($plan['changes'], static fn (array $changes): bool => $changes !== [])) > 0;
    return $plan;
}

/** Freeze baseline at first display. Reloading an old preview never renews its baseline. */
function kadocomi_update_preview(\PDO $pdo, string $ticket): array
{
    $entry = kadocomi_preview_read($ticket);
    if (($entry['update_done'] ?? false) || $entry['work_id'] !== null) { throw new KadocomiError('この取得候補は処理済みです。更新する場合は再取得してください。'); }
    if (!isset($entry['update_baseline'])) {
        $current = kadocomi_update_load($pdo, $entry['result']['work']['id']);
        $plan = kadocomi_update_plan($current, $entry['result']);
        $_SESSION['kadocomi_previews'][$ticket]['update_baseline'] = $current;
        $_SESSION['kadocomi_previews'][$ticket]['update_plan'] = $plan;
    }
    $entry = kadocomi_preview_read($ticket);
    return ['current' => $entry['update_baseline'], 'plan' => $entry['update_plan']];
}

function kadocomi_update_selection(mixed $groups, array $plan): array
{
    if (!is_array($groups) || count($groups) > 5) { throw new KadocomiError('更新対象の選択を確認してください。'); }
    $selected = [];
    foreach ($groups as $group) {
        if (!is_string($group) || !array_key_exists($group, $plan['changes']) || $plan['changes'][$group] === [] || isset($selected[$group])) {
            throw new KadocomiError('選択できない更新対象が含まれています。差分を確認してください。');
        }
        $selected[$group] = true;
    }
    return $selected;
}

/** SQL identifiers are constrained here, even though plans are stored server-side. */
function kadocomi_update_fields(\PDO $pdo, string $table, string $id, array $fields): void
{
    $allowed = [
        'works' => ['title', 'description', 'updated_at'],
        'work_sources' => ['source_url', 'source_title', 'source_description', 'thumbnail_url', 'label_name', 'next_update_date', 'last_fetched_at', 'updated_at'],
        'episodes' => ['title', 'episode_number', 'episode_url', 'published_at', 'is_first', 'last_detected_at', 'updated_at'],
    ];
    if (!isset($allowed[$table]) || $fields === [] || array_diff(array_keys($fields), $allowed[$table]) !== []) { throw new \RuntimeException(); }
    $sets = [];
    foreach ($fields as $key => $value) {
        $sets[] = $table === 'episodes' && $key === 'published_at'
            ? 'published_at = COALESCE(published_at, :published_at)' : $key . ' = :' . $key;
    }
    kadocomi_statement($pdo, 'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE id = :id', $fields + ['id' => $id]);
}

function kadocomi_update(\PDO $pdo, string $ticket, mixed $groups): string
{
    $entry = kadocomi_preview_read($ticket);
    if (($entry['update_done'] ?? false) || $entry['work_id'] !== null || !isset($entry['update_baseline'], $entry['update_plan'])) {
        throw new KadocomiError('更新用の取得候補を確認できません。再取得して確認してください。');
    }
    $baseline = $entry['update_baseline'];
    $plan = $entry['update_plan'];
    $selected = kadocomi_update_selection($groups, $plan);
    $locked = false; $started = false;
    $lockName = 'biyori:zq4vi_manga_biyori:manual_registration';
    try {
        if ($pdo->inTransaction()) { throw new \RuntimeException(); }
        $locked = (int) kadocomi_statement($pdo, 'SELECT GET_LOCK(:lock_name, 5)', ['lock_name' => $lockName])->fetchColumn() === 1;
        if (!$locked) { throw new KadocomiError('他の登録・更新処理が実行中です。少し待ってから更新してください。'); }
        $pdo->beginTransaction(); $started = true;
        $current = kadocomi_update_load($pdo, $entry['result']['work']['id'], true);
        // Full snapshot also catches same-second edits and relation/episode-only changes.
        if (!hash_equals(edit_digest($baseline), edit_digest($current))) { throw new KadocomiUpdateConflict(); }
        // Refuse cached plans made before normalization rules changed; never silently apply a new plan.
        if (!hash_equals(edit_digest($plan), edit_digest(kadocomi_update_plan($current, $entry['result'])))) {
            throw new KadocomiError('登録予定の内容が変わりました。再取得して確認してください。');
        }
        $workId = (string) $current['work']['id']; $sourceId = (string) $current['source']['id'];
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
        $version = edit_next_timestamp(max($current['work']['updated_at'], $current['source']['updated_at']));
        $workChanges = isset($selected['work']) ? $plan['changes']['work'] : [];
        kadocomi_update_fields($pdo, 'works', $workId, $workChanges + ['updated_at' => $version]);
        $sourceChanges = isset($selected['source']) ? $plan['changes']['source'] : [];
        kadocomi_update_fields($pdo, 'work_sources', $sourceId, $sourceChanges + ['last_fetched_at' => $now, 'updated_at' => $version]);
        if (isset($selected['authors'])) {
            $order = max(array_merge([0], array_map('intval', array_column($current['authors'], 'sort_order'))));
            foreach ($plan['changes']['authors'] as $author) {
                if (!array_key_exists('role_name', $author)) { throw new KadocomiError('役割の登録仕様が更新されました。再取得して確認してください。'); }
                $author['role_id'] = resolve_imported_role($pdo, ($author['role_fallback'] ?? false) ? null : $author['role_name'], $now);
                if (++$order > 4294967295) { throw new KadocomiError('作者の表示順が保存上限を超えるため更新を中止しました。'); }
                $creatorId = kadocomi_statement($pdo, 'SELECT id FROM creators WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) ORDER BY id ASC LIMIT 1 FOR UPDATE', ['name' => $author['name']])->fetchColumn();
                if ($creatorId === false) {
                    kadocomi_statement($pdo, 'INSERT INTO creators (name, name_kana, name_search, created_at, updated_at) VALUES (:name, :name_kana, :name_search, :created_at, :updated_at)',
                        ['name' => $author['name'], 'name_kana' => null, 'name_search' => null, 'created_at' => $now, 'updated_at' => $now]);
                    $creatorId = $pdo->lastInsertId();
                }
                kadocomi_statement($pdo, 'INSERT INTO work_creators (work_id, creator_id, role_id, sort_order, created_at) VALUES (:work_id, :creator_id, :role_id, :sort_order, :created_at)',
                    ['work_id' => $workId, 'creator_id' => $creatorId, 'role_id' => $author['role_id'], 'sort_order' => $order, 'created_at' => $now]);
            }
        }
        if (isset($selected['tags'])) {
            foreach ($plan['changes']['tags'] as $name) {
                $tagId = kadocomi_statement($pdo, 'SELECT id FROM tags WHERE CAST(name AS BINARY) = CAST(:name AS BINARY) ORDER BY id ASC LIMIT 1 FOR UPDATE', ['name' => $name])->fetchColumn();
                if ($tagId === false) {
                    kadocomi_statement($pdo, 'INSERT INTO tags (name, slug) VALUES (:name, :slug)', ['name' => $name, 'slug' => null]);
                    $tagId = $pdo->lastInsertId();
                }
                kadocomi_statement($pdo, 'INSERT INTO work_tags (work_id, tag_id) VALUES (:work_id, :tag_id)', ['work_id' => $workId, 'tag_id' => $tagId]);
            }
        }
        // Detection timestamps are independent of selecting metadata changes.
        $episodeChanges = isset($selected['episodes']) ? $plan['changes']['episodes'] : [];
        foreach ($current['episodes'] as $episode) {
            if (!in_array((string) $episode['id'], $plan['detected'], true)) { continue; }
            $change = $episodeChanges[$episode['external_episode_id']] ?? null;
            $fields = $change !== null && !$change['new'] ? $change['fields'] : [];
            kadocomi_update_fields($pdo, 'episodes', (string) $episode['id'], $fields + ['last_detected_at' => $now, 'updated_at' => $version]);
        }
        foreach ($episodeChanges as $code => $change) {
            if (!$change['new']) { continue; }
            $fields = $change['fields'];
            kadocomi_statement($pdo, 'INSERT INTO episodes (work_source_id, external_episode_id, title, episode_number, episode_url, published_at, available_until, is_free, is_latest, is_first, is_visible, first_detected_at, last_detected_at, created_at, updated_at) VALUES (:work_source_id, :external_episode_id, :title, :episode_number, :episode_url, :published_at, :available_until, :is_free, :is_latest, :is_first, :is_visible, :first_detected_at, :last_detected_at, :created_at, :updated_at)', [
                'work_source_id' => $sourceId, 'external_episode_id' => $code, 'title' => $fields['title'], 'episode_number' => $fields['episode_number'] === '' ? null : $fields['episode_number'],
                'episode_url' => $fields['episode_url'], 'published_at' => $fields['published_at'] ?? null, 'available_until' => null, 'is_free' => null,
                'is_latest' => 0, 'is_first' => $fields['is_first'] ?? 0, 'is_visible' => 1,
                'first_detected_at' => $now, 'last_detected_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $pdo->commit(); $started = false;
        $_SESSION['kadocomi_previews'][$ticket]['update_done'] = true;
        $_SESSION['kadocomi_updated'] = ['work_id' => $workId];
        return $workId;
    } catch (\Throwable $exception) {
        if ($started && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (\Throwable) { throw new KadocomiError('更新の取消を確認できませんでした。DBの状態を確認してください。'); }
        }
        if ($exception instanceof KadocomiUpdateConflict || $exception instanceof KadocomiError) { throw $exception; }
        throw new KadocomiError('更新できませんでした。保存条件・DBの状態を確認してください。');
    } finally {
        if ($locked) { try { kadocomi_statement($pdo, 'SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName]); } catch (\Throwable) { error_log('WEBまんが日和: カドコミ更新用ロックの解放に失敗しました。'); } }
    }
}
