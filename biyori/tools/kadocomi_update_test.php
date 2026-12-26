<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
// Reuse the connection-free PDO harness and run the registration regression suite first.
require_once __DIR__ . '/kadocomi_registration_test.php';
require_once dirname(__DIR__) . '/app/kadocomi_update.php';
$previousChecks = $checks;

class UpdatePDO extends ImportPDO
{
    public ?string $failUpdate = null;
    public function prepare(string $query, array $options = []): PDOStatement|false { return new UpdateStatement($this, $query); }
    public function run(string $sql, array $params): array
    {
        $handled = str_starts_with($sql, 'SELECT * FROM ') || str_starts_with($sql, 'SELECT wc.id,') || str_starts_with($sql, 'SELECT ep.*') || str_starts_with($sql, 'SELECT wt.tag_id,') || str_starts_with($sql, 'UPDATE ');
        if (!$handled) { return parent::run($sql, $params); }
        $this->calls[] = [$sql, $params];
        preg_match_all('/:([a-z_]+)/', $sql, $matches); $names = $matches[1]; $actual = array_keys($params); sort($names); sort($actual);
        verify($names === $actual && count($names) === count(array_unique($names)), 'update placeholders');
        if (str_starts_with($sql, 'SELECT * FROM works ')) { return array_values(array_filter($this->tables['works'], fn($r) => $r['id'] === $params['work_id'])); }
        if (str_starts_with($sql, 'SELECT * FROM work_sources ')) { return array_values(array_filter($this->tables['work_sources'], fn($r) => $r['work_id'] === $params['work_id'])); }
        if (str_starts_with($sql, 'SELECT wc.id,')) {
            $rows = [];
            foreach ($this->tables['work_creators'] as $r) {
                if ($r['work_id'] !== $params['work_id']) { continue; }
                foreach ($this->tables['creators'] as $c) { if ($c['id'] === $r['creator_id']) { $rows[] = ['id' => $r['id'], 'creator_id' => $r['creator_id'], 'role_id' => $r['role_id'], 'sort_order' => $r['sort_order'], 'name' => $c['name']]; } }
            }
            return $rows;
        }
        if (str_starts_with($sql, 'SELECT ep.*')) {
            $ids = array_column(array_filter($this->tables['work_sources'], fn($s) => $s['work_id'] === $params['work_id']), 'id');
            return array_values(array_filter($this->tables['episodes'], fn($e) => in_array($e['work_source_id'], $ids, true)));
        }
        if (str_starts_with($sql, 'SELECT wt.tag_id,')) {
            $rows = [];
            foreach ($this->tables['work_tags'] as $r) {
                if ($r['work_id'] !== $params['work_id']) { continue; }
                foreach ($this->tables['tags'] as $tag) { if ($tag['id'] === $r['tag_id']) { $rows[] = ['tag_id' => $tag['id'], 'name' => $tag['name']]; } }
            }
            return $rows;
        }
        if (preg_match('/\AUPDATE ([a-z_]+) SET (.+) WHERE id = :id\z/', $sql, $m)) {
            verify($this->inTransaction(), 'update inside transaction');
            if ($this->failUpdate === $m[1]) { throw new PDOException('SECRET_SENTINEL'); }
            verify(!preg_match('/\b(status|is_visible|is_latest|is_free|available_until|title_kana|title_search|external_work_id|service_id|work_id) = /', $m[2]), 'protected columns excluded from UPDATE');
            $found = false;
            foreach ($this->tables[$m[1]] as &$row) { if ($row['id'] === $params['id']) { $values = $params; unset($values['id']); if (array_key_exists('published_at', $values)) {
                    verify(str_contains($sql, 'published_at = COALESCE(published_at, :published_at)'), 'publication SQL preserves existing values');
                    if ($row['published_at'] !== null) { unset($values['published_at']); }
                }
                $row = array_replace($row, $values); $found = true; } }
            unset($row); verify($found, 'updates a real fixture row'); return [];
        }
        throw new RuntimeException('Unhandled update SQL');
    }
}
class UpdateStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private UpdatePDO $pdo, private string $sql) {}
    public function execute(?array $params = null): bool { $this->rows = $this->pdo->run($this->sql, $params ?? []); return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed { $row = array_shift($this->rows); return $row === null ? false : array_values($row)[$column]; }
}
function update_fixture(): array
{
    $pdo = new UpdatePDO();
    $url = 'https://comic-walker.com/detail/KC_019793_S';
    $ep = ['id' => 'KC_0197930000100011_E', 'title' => '旧第1話', 'number' => '第1話', 'url' => $url . '/episodes/KC_0197930000100011_E', 'is_first' => true, 'is_latest' => true, 'published_at' => null, 'available_until' => null, 'is_free' => null];
    $gone = $ep; $gone['id'] = 'KC_0197930000200011_E'; $gone['url'] = $url . '/episodes/' . $gone['id']; $gone['is_latest'] = false;
    $old = ['work' => ['id' => 'KC_019793_S', 'url' => $url, 'title' => '旧作品', 'description' => '手動あらすじ', 'label' => '旧レーベル', 'thumbnail_url' => 'https://example.com/cover.jpg', 'next_update' => '2026/09/01', 'tags' => ['旧タグ']],
        'creators' => [['name' => '既存作者', 'role' => '漫画'], ['name' => '消えた作者', 'role' => '漫画']], 'episodes' => [$ep, $gone], 'warnings' => [], 'sources' => [], 'details' => []];
    Biyori\kadocomi_register($pdo, $old);
    $pdo->tables['works'][0]['status'] = 'hiatus'; $pdo->tables['works'][0]['is_visible'] = 0; $pdo->tables['works'][0]['title_search'] = 'manual search';
    $pdo->tables['work_sources'][0]['is_visible'] = 0; $pdo->tables['work_sources'][0]['fetch_enabled'] = 0; $pdo->tables['work_sources'][0]['last_published_at'] = '2020-01-01 00:00:00';
    foreach ($pdo->tables['episodes'] as &$row) {
        $row['published_at'] = '2020-01-01 00:00:00'; $row['available_until'] = '2030-01-01 00:00:00'; $row['is_free'] = 0; $row['is_visible'] = 0; $row['last_detected_at'] = '2020-01-01 00:00:00';
    }
    unset($row);
    // A second source of the same work must remain untouched.
    $other = $pdo->tables['work_sources'][0]; $other['id'] = '800'; $other['service_id'] = '99'; $pdo->tables['work_sources'][] = $other;
    $otherEp = $pdo->tables['episodes'][0]; $otherEp['id'] = '801'; $otherEp['work_source_id'] = '800'; $pdo->tables['episodes'][] = $otherEp;
    $candidate = $old; $candidate['work']['title'] = '<script>新作品</script>'; $candidate['work']['description'] = null; $candidate['work']['thumbnail_url'] = null;
    $candidate['work']['label'] = '新レーベル'; $candidate['work']['next_update'] = '2026/09/22'; $candidate['work']['tags'] = ['追加タグ'];
    $candidate['creators'] = [['name' => '既存作者', 'role' => 'その他'], ['name' => '追加作者', 'role' => '未登録役割']];
    $ep['title'] = '新第1話'; $ep['number'] = null; $ep['is_first'] = null;
    $new = $gone; $new['id'] = 'KC_0197930000300011_E'; $new['url'] = $url . '/episodes/' . $new['id']; $new['is_latest'] = true; $new['available_until'] = '2030-12-01T00:00:00Z'; $new['published_at'] = '2026-09-01T00:00:00Z'; $new['is_free'] = true;
    $candidate['episodes'] = [$ep, $ep, $new];
    $_SESSION = [];
    $fetch = ['url' => $url, 'fetched_at' => '2026-09-11 00:00:00 JST', 'status' => 200, 'bytes' => 100, 'redirects' => 0];
    $ticket = Biyori\kadocomi_preview_store($candidate, $fetch);
    $view = Biyori\kadocomi_update_preview($pdo, $ticket);
    $pdo->commits = 0; $pdo->rollbacks = 0; $pdo->calls = [];
    return [$pdo, $ticket, $view, $candidate, $old];
}
[$pdo, $ticket, $view] = update_fixture();
$plan = $view['plan'];
verify(array_keys($plan['changes']['work']) === ['title'], 'missing description never clears value');
verify(!isset($plan['changes']['source']['thumbnail_url']), 'missing thumbnail preserved');
verify(count($plan['changes']['authors']) === 1 && $plan['defaults']['authors'] === true, 'role change skipped; unknown-role addition default on');
verify(count($plan['detected']) === 1 && count($plan['changes']['episodes']) === 2, 'episode ID dedupe and target source only');
verify(str_contains(implode(' ', $plan['warnings']), '取得元に存在しない既存作者') && str_contains(implode(' ', $plan['warnings']), '取得元に存在しない既存タグ'), 'missing association warnings');
$before = $pdo->tables;
$_POST = ['work' => ['title' => 'TAMPERED'], 'updated_at' => 'forged'];
$id = Biyori\kadocomi_update($pdo, $ticket, ['work', 'source', 'authors', 'tags', 'episodes']);
verify($pdo->commits === 1 && $pdo->rollbacks === 0 && $_SESSION['kadocomi_updated']['work_id'] === $id, 'commit and flash');
verify(count($pdo->roles) === 3 && $pdo->roles[2]['name'] === '未登録役割' && $pdo->tables['work_creators'][2]['role_id'] === $pdo->roles[2]['id'], 'update creates and references unknown role');
verify($pdo->tables['works'][0]['title'] === '<script>新作品</script>' && $pdo->tables['works'][0]['description'] === '手動あらすじ', 'trusted title and null guard');
foreach (['title_kana', 'title_search', 'status', 'is_visible'] as $field) { verify($pdo->tables['works'][0][$field] === $before['works'][0][$field], 'work protected ' . $field); }
foreach (['external_work_id', 'service_id', 'work_id', 'last_published_at', 'fetch_enabled', 'is_visible'] as $field) { verify($pdo->tables['work_sources'][0][$field] === $before['work_sources'][0][$field], 'source protected ' . $field); }
verify($pdo->tables['work_sources'][1] === $before['work_sources'][1] && $pdo->tables['episodes'][2] === $before['episodes'][2], 'other source/episodes unchanged');
verify(array_slice($pdo->tables['work_creators'], 0, 2) === $before['work_creators'] && count($pdo->tables['work_creators']) === 3, 'preserve original authors and append only');
verify($pdo->tables['work_tags'][0] === $before['work_tags'][0] && count($pdo->tables['work_tags']) === 2, 'retain missing tag and append');
verify($pdo->tables['episodes'][0]['title'] === '新第1話' && $pdo->tables['episodes'][0]['episode_number'] === '第1話' && $pdo->tables['episodes'][0]['is_first'] === 1, 'safe existing episode update/null preservation');
foreach (['published_at', 'available_until', 'is_free', 'is_latest', 'is_visible', 'first_detected_at'] as $field) { verify($pdo->tables['episodes'][0][$field] === $before['episodes'][0][$field], 'episode protected ' . $field); }
verify($pdo->tables['episodes'][1] === $before['episodes'][1], 'missing episode entirely untouched');
$new = $pdo->tables['episodes'][3];
verify($new['published_at'] === '2026-09-01 09:00:00' && $new['available_until'] === null && $new['is_free'] === null && $new['is_latest'] === 0 && $new['is_visible'] === 1, 'new episode conservative defaults');
verify($pdo->tables['episodes'][0]['last_detected_at'] !== '2020-01-01 00:00:00', 'confirmed episode detection refreshed');
verify($pdo->tables['works'][0]['updated_at'] > $before['works'][0]['updated_at'], 'version advances even same second');
$calls = count($pdo->calls); rejected(fn() => Biyori\kadocomi_update($pdo, $ticket, []), 'replay rejected'); verify(count($pdo->calls) === $calls, 'replay no SQL');

[$pdo, $ticket] = update_fixture(); $before = $pdo->tables;
Biyori\kadocomi_update($pdo, $ticket, ['tags']);
verify($pdo->tables['works'][0]['title'] === $before['works'][0]['title'] && $pdo->tables['work_sources'][0]['label_name'] === '旧レーベル', 'unchecked scalar groups preserved');
verify($pdo->tables['work_creators'] === $before['work_creators'] && count($pdo->tables['episodes']) === 3 && $pdo->tables['episodes'][0]['title'] === '旧第1話', 'unchecked relation/episode changes preserved');
verify($pdo->tables['episodes'][0]['last_detected_at'] !== $before['episodes'][0]['last_detected_at'], 'detection tracking independent of episode checkbox');
foreach (['updated_at', 'title', 'episode', 'tags', 'roles', 'source_identity'] as $kind) {
    [$pdo, $ticket, $view] = update_fixture();
    if ($kind === 'updated_at') { $pdo->tables['works'][0]['updated_at'] = '2099-01-01 00:00:00'; }
    if ($kind === 'title') { $pdo->tables['works'][0]['title'] = 'parallel edit'; }
    if ($kind === 'episode') { $pdo->tables['episodes'][0]['title'] = 'parallel episode'; }
    if ($kind === 'tags') { $pdo->tables['tags'][0]['name'] = 'parallel tag'; }
    if ($kind === 'roles') { $pdo->roles[0]['name'] = 'parallel role'; }
    if ($kind === 'source_identity') { $pdo->tables['work_sources'][0]['external_work_id'] = 'KC_000001_S'; }
    $before = $pdo->tables;
    verify(Biyori\kadocomi_update_preview($pdo, $ticket) === $view, 'reload preserves original baseline');
    try { Biyori\kadocomi_update($pdo, $ticket, ['work']); verify(false, 'conflict required'); }
    catch (Biyori\KadocomiUpdateConflict $e) { verify($e->getMessage() === 'この作品は別の操作で更新されています。再取得して確認してください。', 'conflict message'); }
    verify($pdo->tables === $before && $pdo->rollbacks === 1 && $pdo->commits === 0, 'conflict zero changes ' . $kind);
}
foreach (['roles', 'works', 'work_sources', 'episodes', 'creators', 'work_creators', 'tags', 'work_tags', 'new_episode', 'commit'] as $stage) {
    [$pdo, $ticket] = update_fixture(); $before = $pdo->tables; $beforeRoles = $pdo->roles;
    if (in_array($stage, ['works', 'work_sources', 'episodes'], true)) { $pdo->failUpdate = $stage; }
    elseif ($stage === 'commit') { $pdo->failCommit = true; }
    else { $pdo->failTable = $stage === 'new_episode' ? 'episodes' : $stage; }
    try { Biyori\kadocomi_update($pdo, $ticket, ['work', 'source', 'authors', 'tags', 'episodes']); verify(false, 'injected failure'); }
    catch (Biyori\KadocomiError $e) { verify(!str_contains($e->getMessage(), 'SECRET_SENTINEL'), 'safe failure message'); }
    verify($pdo->tables === $before && $pdo->roles === $beforeRoles && $pdo->rollbacks === 1 && $pdo->commits === 0 && $pdo->released, 'all writes rolled back ' . $stage);
    verify(!isset($_SESSION['kadocomi_previews'][$ticket]['update_done']), 'failed ticket not consumed');
}
[$pdo, $ticket, $view, $candidate, $old] = update_fixture();
foreach ([['status'], ['work', 'work'], 'work', [['work']]] as $groups) { rejected(fn() => Biyori\kadocomi_update($pdo, $ticket, $groups), 'invalid selection'); }
$pdo->lockAvailable = false; rejected(fn() => Biyori\kadocomi_update($pdo, $ticket, []), 'unavailable lock');
verify($pdo->commits === 0 && $pdo->rollbacks === 0, 'unavailable lock no transaction');
$noDiff = Biyori\kadocomi_update_plan($view['current'], $old);
verify(!$noDiff['has_changes'], 'no metadata differences');
verify(count($noDiff['detected']) === 2, 'no-diff detection list');

// Real template/controller tests using the registration harness boundaries.
[$pdo, $ticket] = update_fixture();
$GLOBALS['import_test_pdo'] = $pdo; $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['preview' => $ticket]; $_POST = [];
[$html] = render_import_page();
verify(str_contains($html, '現在のDB登録内容') && str_contains($html, '今回取得した最新候補') && str_contains($html, '選択した内容で更新'), 'comparison form visible');
verify(str_contains($html, '&lt;script&gt;新作品&lt;/script&gt;') && !str_contains($html, '<script>新作品</script>'), 'diff escaped');
verify(preg_match('/value="authors" checked/', $html) === 1 && str_contains($html, 'value="work" checked'), 'safe defaults in form');
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'update', 'csrf_token' => 'bad', 'preview_ticket' => $ticket, 'groups' => ['work']];
$calls = $GLOBALS['import_test_db_calls'];
[$html, $redirect] = render_import_page();
verify(str_contains($html, 'CSRF確認失敗') && $redirect === null && $GLOBALS['import_test_db_calls'] === $calls, 'update CSRF before DB');
$_POST['csrf_token'] = Biyori\csrf_token(); $_POST['work_id'] = '999'; $_POST['title'] = 'TAMPERED';
[$html, $redirect] = render_import_page();
verify($redirect === ['Location: /biyori/admin/work_edit.php?work_id=101', 303] && $pdo->tables['works'][0]['title'] === '<script>新作品</script>', 'update PRG and POST protection');
[$html, $redirect] = render_import_page();
verify($redirect === null && str_contains($html, '再取得して確認してください'), 'controller rejects replay');
[$pdo, $ticket, $view, $candidate, $old] = update_fixture();
$ticket = Biyori\kadocomi_preview_store($old, ['url' => $old['work']['url'], 'fetched_at' => '2026-09-11 00:00:00 JST', 'status' => 200, 'bytes' => 100, 'redirects' => 0]);
$view = Biyori\kadocomi_update_preview($pdo, $ticket);
$GLOBALS['import_test_pdo'] = $pdo; $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['preview' => $ticket]; $_POST = [];
[$html] = render_import_page();
verify(str_contains($html, '登録内容に変更はありません。') && str_contains($html, '取得確認日時のみ更新') && !str_contains($html, 'name="groups[]"'), 'no-diff UI with tracking-only action');
$before = $pdo->tables;
Biyori\kadocomi_update($pdo, $ticket, []);
verify($pdo->tables['works'][0]['title'] === $before['works'][0]['title'] && count($pdo->tables['episodes']) === count($before['episodes']), 'tracking-only leaves content unchanged');
verify($pdo->tables['episodes'][0]['last_detected_at'] !== $before['episodes'][0]['last_detected_at'] && $pdo->tables['episodes'][1]['last_detected_at'] !== $before['episodes'][1]['last_detected_at'], 'tracking-only updates confirmed IDs');
[$pdo, $ticket] = update_fixture();
$_SESSION['kadocomi_previews'][$ticket]['expires'] = time() - 1;
$calls = count($pdo->calls); rejected(fn() => Biyori\kadocomi_update($pdo, $ticket, []), 'expired update');
verify(count($pdo->calls) === $calls, 'expired update has no SQL');
[$pdo, $ticket] = update_fixture();
// A new creator already exists globally: append its relation, preserving exact identity.
$pdo->tables['creators'][] = ['id' => '999', 'name' => '追加作者'];
$pdo->tables['tags'][] = ['id' => '998', 'name' => '追加タグ'];
$creatorCount = count($pdo->tables['creators']); $tagCount = count($pdo->tables['tags']);
Biyori\kadocomi_update($pdo, $ticket, ['authors', 'tags']);
verify(count($pdo->tables['creators']) === $creatorCount && count($pdo->tables['tags']) === $tagCount, 'reuse existing global creator/tag');
verify(end($pdo->tables['work_creators'])['creator_id'] === '999' && end($pdo->tables['work_tags'])['tag_id'] === '998', 'link exact existing IDs');
echo 'PASS: ' . ($checks - $previousChecks) . " update checks (no DB or HTTP connection).\n";
