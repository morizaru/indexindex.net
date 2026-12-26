<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/app/kadocomi_registration.php';

$checks = 0;
function verify(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    $checks++;
}
function rejected(callable $action, string $label): void
{
    try { $action(); } catch (Biyori\KadocomiError) { verify(true, $label); return; }
    verify(false, $label);
}
// No constructor invokes PDO, no config.php, no network access.
class ImportPDO extends PDO
{
    public array $tables = ['works' => [], 'work_sources' => [], 'creators' => [], 'work_creators' => [], 'tags' => [], 'work_tags' => [], 'episodes' => []];
    public array $roles = [['id' => '2', 'name' => '漫画', 'sort_order' => 10], ['id' => '3', 'name' => 'その他', 'sort_order' => 20]];
    public array $calls = [];
    public ?string $failTable = null;
    public bool $race = false;
    public bool $lockAvailable = true;
    public bool $missingService = false;
    public bool $failCommit = false;
    public int $commits = 0;
    public int $rollbacks = 0;
    public bool $released = false;
    private bool $active = false;
    private array $snapshot = [];
    private array $roleSnapshot = [];
    private int $sequence = 100;
    private string $lastId = '0';
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new ImportStatement($this, $query); }
    public function beginTransaction(): bool { $this->snapshot = $this->tables; $this->roleSnapshot = $this->roles; $this->active = true; return true; }
    public function inTransaction(): bool { return $this->active; }
    public function commit(): bool { if ($this->failCommit) { throw new PDOException('SECRET_SENTINEL'); } $this->commits++; $this->active = false; return true; }
    public function rollBack(): bool
    {
        $this->tables = $this->snapshot; $this->roles = $this->roleSnapshot; $this->active = false; $this->rollbacks++;
        if ($this->race) { $this->tables['work_sources'][] = ['service_id' => '1', 'external_work_id' => 'KC_019793_S', 'work_id' => '900']; }
        return true;
    }
    public function lastInsertId(?string $name = null): string|false { return $this->lastId; }
    public function run(string $sql, array $params): array
    {
        $this->calls[] = [$sql, $params];
        preg_match_all('/:([a-z_]+)/', $sql, $matches);
        $names = $matches[1]; $actual = array_keys($params); sort($names); sort($actual);
        verify($names === $actual && count($names) === count(array_unique($names)), 'bound placeholders');
        if (str_starts_with($sql, 'SELECT GET_LOCK')) {
            verify($params['lock_name'] === 'biyori:zq4vi_manga_biyori:manual_registration', 'shares manual/edit lock');
            return [[$this->lockAvailable ? 1 : 0]];
        }
        if (str_starts_with($sql, 'SELECT RELEASE_LOCK')) { $this->released = true; return [[1]]; }
        if (str_starts_with($sql, 'SELECT id FROM services')) {
            verify($params['slug'] === 'kadocomi', 'service resolved by slug');
            return $this->missingService ? [] : [['id' => '1']];
        }
        if (str_starts_with($sql, 'SELECT id, name, is_active FROM services')) { return [['id' => '1', 'name' => 'カドコミ', 'is_active' => 1]]; }
        if (str_starts_with($sql, 'SELECT id, name, sort_order FROM roles')) { return $this->roles; }
        if (str_starts_with($sql, 'SELECT COLUMN_NAME,')) {
            return array_map(static fn ($name) => ['COLUMN_NAME' => $name, 'CHARACTER_MAXIMUM_LENGTH' => $params['table_name'] === 'roles' ? 100 : 255], $params['table_name'] === 'roles' ? ['name'] : ['name', 'name_kana', 'name_search']);
        }
        if (str_starts_with($sql, 'SELECT id FROM roles WHERE')) {
            foreach ($this->roles as $row) { if ($row['name'] === $params['name']) { return [['id' => $row['id']]]; } }
            return [];
        }
        if (str_starts_with($sql, 'SELECT work_id FROM work_sources')) {
            foreach ($this->tables['work_sources'] as $row) {
                if ($row['service_id'] === $params['service_id'] && $row['external_work_id'] === $params['external_work_id']) { return [['work_id' => $row['work_id']]]; }
            }
            return [];
        }
        if (preg_match('/\ASELECT id FROM (creators|tags) /', $sql, $m)) {
            verify(str_contains($sql, 'CAST(name AS BINARY) = CAST(:name AS BINARY)'), 'exact name comparison');
            foreach ($this->tables[$m[1]] as $row) { if ($row['name'] === $params['name']) { return [['id' => $row['id']]]; } }
            return [];
        }
        if (preg_match('/\AINSERT INTO ([a-z_]+) \(([^)]+)\) VALUES/', $sql, $m)) {
            verify($this->active, 'all inserts in transaction');
            $columns = array_map('trim', explode(',', $m[2])); sort($columns);
            verify($columns === $actual, 'insert column mapping');
            $table = $m[1];
            if ($this->race && $table === 'work_sources') {
                $e = new PDOException('SECRET_SENTINEL'); $e->errorInfo = ['23000', 1062, 'SECRET_SENTINEL']; throw $e;
            }
            if ($this->failTable === $table) { throw new PDOException('SECRET_SENTINEL'); }
            $this->lastId = (string) ++$this->sequence;
            if ($table === 'roles') { $this->roles[] = ['id' => $this->lastId] + $params; }
            else { $this->tables[$table][] = ['id' => $this->lastId] + $params; }
            return [];
        }
        throw new RuntimeException('Unexpected test SQL');
    }
}
class ImportStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private ImportPDO $pdo, private string $sql) {}
    public function execute(?array $params = null): bool { $this->rows = $this->pdo->run($this->sql, $params ?? []); return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed { $row = array_shift($this->rows); return $row === null ? false : array_values($row)[$column]; }
}

$url = 'https://comic-walker.com/detail/KC_019793_S';
$episode = ['id' => 'KC_0197930000100011_E', 'title' => '第1話①', 'number' => '第1話①', 'url' => $url . '/episodes/KC_0197930000100011_E',
    'published_at' => '2026-09-10T02:00:00Z', 'available_until' => '9999-12-31T14:59:59Z', 'is_free' => true, 'is_first' => true, 'is_latest' => null];
$episode2 = $episode; $episode2['id'] = 'KC_0197930000100021_E'; $episode2['url'] = $url . '/episodes/' . $episode2['id'];
$episode2['available_until'] = '2026-09-30T15:00:00Z'; $episode2['is_latest'] = true;
$result = ['work' => ['id' => 'KC_019793_S', 'url' => $url, 'title' => '作品名', 'description' => 'あらすじ', 'next_update' => '2026/09/16', 'tags' => [' タグ　', 'タグ', '', '別タグ']],
    'creators' => [['name' => ' Q.B.B.　', 'role' => '漫画'], ['name' => 'Q.B.B.', 'role' => '漫画'], ['name' => 'ＱＢＢ', 'role' => '新役割'], ['name' => 'QBB', 'role' => null]],
    'episodes' => [$episode, $episode, $episode2], 'warnings' => [], 'sources' => [], 'details' => []];
$pdo = new ImportPDO();
$context = Biyori\registration_context($pdo);
$data = Biyori\kadocomi_registration_data($result, '1', $context);
verify($data['work']['status'] === 'unknown' && $data['work']['title_kana'] === '' && $data['work']['search_title'] === '', 'work defaults');
verify($data['source']['next_update_date'] === '2026-09-16' && $data['source']['last_published_at'] === null, 'source dates');
verify(count($data['authors']) === 3 && $data['authors'][1]['role_id'] === null && $data['authors'][1]['role_name'] === '新役割' && $data['authors'][2]['role_id'] === '3', 'author dedupe and deferred new role');
verify(array_column($data['authors'], 'sort_order') === [1, 3, 4], 'source author order retained');
verify(count($data['tags']) === 2 && count($data['episodes']) === 2, 'tag and episode dedupe');
verify($data['episodes'][0]['published_at'] === '2026-09-10 11:00:00' && $data['episodes'][0]['is_free'] === null, 'updateDate converted to JST; free remains unknown');
verify($data['episodes'][0]['expires_at'] === null && $data['episodes'][1]['expires_at'] === '2026-10-01 00:00:00', 'special expiry and JST');
verify(array_sum(array_column($data['episodes'], 'is_first')) === 2 && array_sum(array_column($data['episodes'], 'is_latest')) === 1, 'multiple first episodes and single latest');
verify(count($data['warnings']) === 2, 'role and expiry warnings');
$bad = $result; $bad['work']['title'] = str_repeat('漫', 501);
rejected(fn() => Biyori\kadocomi_registration_data($bad, '1', $context), 'title overflow');
$bad = $result; $bad['work']['id'] = 'KC_111111_S';
rejected(fn() => Biyori\kadocomi_registration_data($bad, '1', $context), 'mismatching ID');
$bad = $result; $bad['episodes'][0]['url'] = 'https://example.com/';
rejected(fn() => Biyori\kadocomi_registration_data($bad, '1', $context), 'foreign episode URL');
$bad = $result; $bad['work']['next_update'] = '近日';
verify(Biyori\kadocomi_registration_data($bad, '1', $context)['source']['next_update_date'] === null, 'unknown next update');
$bad = $result; $bad['episodes'] = [$episode, $episode2]; $bad['episodes'][0]['is_latest'] = true;
verify(array_sum(array_column(Biyori\kadocomi_registration_data($bad, '1', $context)['episodes'], 'is_latest')) === 0, 'ambiguous latest not guessed');
$noOther = $context; $noOther['roles'] = [$context['roles'][0]];
rejected(fn() => Biyori\kadocomi_registration_data($result, '1', $noOther), 'missing fallback role');
foreach (['2026-02-30T00:00:00Z', '9999-01-01T00:00:00Z', 'tomorrow', '2026-09-10T00:00:00+99:99', '', null] as $date) { verify(Biyori\kadocomi_import_expiry($date) === null, 'invalid expiry'); }

$pdo->tables['creators'][] = ['id' => '20', 'name' => 'Q.B.B.'];
$pdo->tables['creators'][] = ['id' => '21', 'name' => 'qbb'];
$pdo->tables['tags'][] = ['id' => '30', 'name' => 'タグ'];
$saved = Biyori\kadocomi_register($pdo, $result);
verify($pdo->commits === 1 && $pdo->rollbacks === 0 && $pdo->released, 'commit/release');
verify(count($pdo->tables['creators']) === 3 && count($pdo->tables['tags']) === 2, 'reuse normalized names; preserve case and punctuation');
verify(count($pdo->tables['work_creators']) === 3 && count($pdo->tables['work_tags']) === 2 && count($pdo->tables['episodes']) === 2, 'all relations stored once');
$w = $pdo->tables['works'][0]; $s = $pdo->tables['work_sources'][0];
verify($w['title_kana'] === null && $w['title_search'] === null && $w['status'] === 'unknown' && $w['is_visible'] === 1, 'stored work defaults');
verify($s['last_published_at'] === null && $s['last_fetched_at'] === $w['created_at'] && $s['fetch_enabled'] === 1 && $s['is_visible'] === 1, 'stored source defaults');
foreach ($pdo->tables['episodes'] as $e) {
    verify($e['published_at'] === '2026-09-10 11:00:00' && $e['is_free'] === null && $e['is_visible'] === 1, 'stored episode publication and unknown free');
    verify($e['first_detected_at'] === $w['created_at'] && $e['last_detected_at'] === $w['created_at'], 'same registration timestamp');
}
verify($pdo->tables['tags'][1]['slug'] === null, 'no generated slug');
$before = $pdo->tables;
try { Biyori\kadocomi_register($pdo, $result); verify(false, 'duplicate should stop'); }
catch (Biyori\KadocomiAlreadyRegistered $e) { verify($e->workId === $saved['work_id'], 'duplicate returns existing edit ID'); }
verify($pdo->tables === $before && $pdo->commits === 1 && $pdo->rollbacks === 1, 'duplicate no writes');
foreach (array_merge(array_keys((new ImportPDO())->tables), ['roles']) as $table) {
    $failure = new ImportPDO(); $failure->failTable = $table;
    try { Biyori\kadocomi_register($failure, $result); verify(false, 'failure injected'); }
    catch (Biyori\KadocomiError $e) { verify(!str_contains($e->getMessage(), 'SECRET_SENTINEL') && $e->getPrevious() === null, 'exception redacted'); }
    verify(array_sum(array_map('count', $failure->tables)) === 0 && $failure->rollbacks === 1 && $failure->commits === 0 && $failure->released && count($failure->roles) === 2, 'rollback at ' . $table);
}
$failure = new ImportPDO(); $failure->failCommit = true;
rejected(fn() => Biyori\kadocomi_register($failure, $result), 'commit failure');
verify($failure->rollbacks === 1 && array_sum(array_map('count', $failure->tables)) === 0, 'commit failure rollback');
$race = new ImportPDO(); $race->race = true;
try { Biyori\kadocomi_register($race, $result); verify(false, 'race should stop'); }
catch (Biyori\KadocomiAlreadyRegistered $e) { verify($e->workId === '900' && $race->tables['works'] === [] && $race->rollbacks === 1, 'unique race rollback and existing ID'); }
$failure = new ImportPDO(); $failure->missingService = true;
rejected(fn() => Biyori\kadocomi_register($failure, $result), 'missing service');
verify($failure->commits === 0 && $failure->tables['works'] === [], 'missing service no writes');
$failure = new ImportPDO(); $failure->lockAvailable = false;
rejected(fn() => Biyori\kadocomi_register($failure, $result), 'lock unavailable');
verify($failure->commits === 0 && $failure->rollbacks === 0, 'no transaction if lock unavailable');

$_SESSION = [];
$ticket = Biyori\kadocomi_preview_store($result, ['html' => 'SECRET_HTML', 'url' => $url]);
verify(!isset(Biyori\kadocomi_preview_read($ticket)['fetch']['html']), 'raw HTML excluded from session');
$_POST = ['title' => 'TAMPERED', 'work' => ['title' => 'TAMPERED'], 'episodes' => [], 'tags' => ['TAMPERED']];
$pdo = new ImportPDO();
$id = Biyori\kadocomi_register_preview($pdo, $ticket);
verify($pdo->tables['works'][0]['title'] === '作品名' && count($pdo->tables['episodes']) === 2, 'POST tampering ignored');
verify($_SESSION['kadocomi_registered']['work_id'] === $id, 'success flash ID');
$calls = count($pdo->calls);
try { Biyori\kadocomi_register_preview($pdo, $ticket); verify(false, 'ticket replay'); }
catch (Biyori\KadocomiAlreadyRegistered $e) { verify($e->workId === $id && count($pdo->calls) === $calls, 'replay no DB calls'); }
rejected(fn() => Biyori\kadocomi_preview_read(str_repeat('a', 64)), 'unknown ticket');
rejected(fn() => Biyori\kadocomi_preview_read([]), 'array ticket');
$_SESSION['kadocomi_previews'][$ticket]['expires'] = time() - 1;
rejected(fn() => Biyori\kadocomi_preview_read($ticket), 'expired ticket');
for ($i = 0; $i < 4; $i++) { Biyori\kadocomi_preview_store($result, []); }
verify(count($_SESSION['kadocomi_previews']) === 3, 'bounded previews');
$csrf = Biyori\csrf_token();
verify(Biyori\csrf_valid($csrf) && !Biyori\csrf_valid('bad') && !Biyori\csrf_valid([]), 'CSRF helper');


// Exercise the real page controller/template with only DB/bootstrap/redirect boundaries replaced.
class ImportRedirect extends RuntimeException {}
$GLOBALS['import_test_db_calls'] = 0;
function import_test_db(): PDO { $GLOBALS['import_test_db_calls']++; return $GLOBALS['import_test_pdo']; }
function import_test_header(string $header, bool $replace = true, int $code = 0): void { $GLOBALS['import_test_redirect'] = [$header, $code]; }
function render_import_page(): array
{
    static $renderNumber = 0;
    $source = file_get_contents(dirname(__DIR__) . '/admin/kadocomi_import.php');
    $source = str_replace("require __DIR__ . '/includes/bootstrap.php';", '', $source);
    $source = str_replace('__DIR__', var_export(dirname(__DIR__) . '/admin', true), $source);
    $source = str_replace('\\Biyori\\db()', '\\import_test_db()', $source);
    $source = str_replace('header(', 'import_test_header(', $source);
    $source = str_replace('exit;', 'throw new \\ImportRedirect();', $source);
    $source = str_replace('catch (Throwable)', 'catch (\\ImportRedirect $redirect) { throw $redirect; } catch (Throwable)', $source);
    $source = str_replace('kadocomi_display', 'kadocomi_display_test_' . ++$renderNumber, $source);
    $GLOBALS['import_test_redirect'] = null;
    ob_start();
    try { eval(substr($source, 5)); } catch (ImportRedirect) {}
    $html = ob_get_clean();
    return [$html, $GLOBALS['import_test_redirect']];
}
$_SESSION = []; $_GET = []; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
$GLOBALS['import_test_pdo'] = new ImportPDO();
[$html] = render_import_page();
verify(!str_contains($html, 'この内容で登録') && $GLOBALS['import_test_db_calls'] === 0, 'initial GET no DB or register button');
verify(str_contains($html, 'name="robots" content="noindex, nofollow"'), 'robots maintained');
$fixtureResult = $result;
$fixtureResult['work'] += ['label' => null, 'thumbnail_url' => null];
$fixtureResult['work']['title'] = '<script>alert(1)</script>';
$fixtureFetch = ['url' => $url, 'fetched_at' => '2026-09-10 12:00:00 JST', 'status' => 200, 'bytes' => 100, 'redirects' => 0];
$ticket = Biyori\kadocomi_preview_store($fixtureResult, $fixtureFetch);
$_GET = ['preview' => $ticket];
[$html] = render_import_page();
verify(str_contains($html, 'この内容で登録') && str_contains($html, '登録前に取得内容を確認してください。'), 'valid preview button');
verify(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html, '<script>alert(1)</script>'), 'metadata escaped in page');
verify(str_contains($html, '新役割') && str_contains($html, 'その他'), 'role warning before registration');
verify(!preg_match('/type="hidden"[^>]+name="(?:title|authors|tags|episodes)"/', $html), 'no hidden metadata');
$GLOBALS['import_test_pdo']->tables['work_sources'][] = ['service_id' => '1', 'external_work_id' => 'KC_019793_S', 'work_id' => '77'];
[$html] = render_import_page();
verify(!str_contains($html, 'この内容で登録') && str_contains($html, 'このカドコミ作品はすでに登録されています。') && str_contains($html, 'work_edit.php?work_id=77'), 'duplicate button hidden and correct edit link');
$GLOBALS['import_test_pdo'] = new ImportPDO();
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'register', 'preview_ticket' => $ticket, 'csrf_token' => 'bad'];
$calls = $GLOBALS['import_test_db_calls'];
[$html, $redirect] = render_import_page();
verify(str_contains($html, 'CSRF確認失敗') && $redirect === null && $GLOBALS['import_test_db_calls'] === $calls, 'registration CSRF blocks DB');
$_POST['action'] = 'fetch'; $_POST['kadocomi_url'] = $url;
[$html] = render_import_page();
verify(str_contains($html, 'CSRF確認失敗') && !isset($_SESSION['kadocomi_last_fetch']), 'fetch CSRF blocks HTTP');
$_POST = ['action' => 'register', 'preview_ticket' => $ticket, 'csrf_token' => Biyori\csrf_token(), 'work' => ['title' => 'TAMPERED']];
[$html, $redirect] = render_import_page();
verify($redirect === ['Location: /biyori/admin/work_edit.php?work_id=101', 303], 'registration PRG to edit');
verify($GLOBALS['import_test_pdo']->tables['works'][0]['title'] === $fixtureResult['work']['title'], 'controller ignores posted work');
$calls = $GLOBALS['import_test_db_calls'];
[$html, $redirect] = render_import_page();
verify(str_contains($html, '登録済み作品を編集') && $redirect === null && $GLOBALS['import_test_db_calls'] === $calls, 'double submission no second connection');
$_POST['preview_ticket'] = 'bad';
[$html] = render_import_page();
verify(str_contains($html, '取得候補を確認できません') && $GLOBALS['import_test_db_calls'] === $calls, 'bad ticket rejected before DB');

$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
$noTitle = $fixtureResult; $noTitle['work']['title'] = '';
$_GET['preview'] = Biyori\kadocomi_preview_store($noTitle, $fixtureFetch);
$GLOBALS['import_test_pdo'] = new ImportPDO();
[$html] = render_import_page();
verify(!str_contains($html, 'この内容で登録'), 'missing title hides registration');
$failureTicket = Biyori\kadocomi_preview_store($fixtureResult, $fixtureFetch);
$GLOBALS['import_test_pdo']->failTable = 'tags';
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'register', 'preview_ticket' => $failureTicket, 'csrf_token' => Biyori\csrf_token()];
[$html, $redirect] = render_import_page();
verify($redirect === null && !str_contains($html, 'SECRET_SENTINEL') && str_contains($html, '作品を登録できませんでした'), 'DB error safe page');
verify(Biyori\kadocomi_preview_read($failureTicket)['work_id'] === null, 'failed transaction ticket retained for retry');
echo "PASS: $checks checks (no DB connection or HTTP access).\n";
