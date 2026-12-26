<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
ob_start();
require_once __DIR__ . '/kadocomi_registration_test.php';
require_once dirname(__DIR__) . '/app/creator_management.php';
$previousChecks = $checks;

function creator_rejected(callable $action, string $type, string $label): Throwable
{
    try { $action(); } catch (Throwable $e) { verify($e instanceof $type, $label . ' exception type'); return $e; }
    throw new RuntimeException('FAIL: ' . $label);
}

class CreatorPDO extends ImportPDO
{
    public int $creditUpdates = 0;
    public int $failCreditAt = 0;
    public bool $duplicateCredit = false;
    public function prepare(string $query, array $options = []): PDOStatement|false { return new CreatorStatement($this, $query); }
    public function run(string $sql, array $params): array
    {
        $handled = str_starts_with($sql, 'SELECT id, name, name_kana,') || str_starts_with($sql, 'SELECT wc.id,')
            || str_starts_with($sql, 'UPDATE ') || str_contains($sql, 'COUNT(') || (str_starts_with($sql, 'SELECT id FROM creators') && isset($params['creator_id']));
        if (!$handled) { return parent::run($sql, $params); }
        $this->calls[] = [$sql, $params];
        preg_match_all('/:([a-z_]+)/', $sql, $matches); $names = $matches[1]; $actual = array_keys($params); sort($names); sort($actual);
        verify($names === $actual && count($names) === count(array_unique($names)), 'creator bound parameters');
        if (str_starts_with($sql, 'SELECT id, name, name_kana,')) {
            return array_values(array_filter($this->tables['creators'], fn ($r) => $r['id'] === $params['creator_id']));
        }
        if (str_starts_with($sql, 'SELECT wc.id,')) {
            $rows = [];
            foreach ($this->tables['work_creators'] as $row) {
                if ($row['creator_id'] !== $params['creator_id']) { continue; }
                $work = array_values(array_filter($this->tables['works'], fn ($w) => $w['id'] === $row['work_id']))[0];
                $role = array_values(array_filter($this->roles, fn ($r) => $r['id'] === $row['role_id']))[0];
                $rows[] = $row + ['title' => $work['title'], 'role_name' => $role['name']];
            }
            return $rows;
        }
        if (str_starts_with($sql, 'SELECT id FROM creators')) {
            verify(str_contains($sql, 'CAST(name AS BINARY)'), 'creator exact byte equality');
            foreach ($this->tables['creators'] as $row) {
                if ($row['name'] === $params['name'] && $row['id'] !== $params['creator_id']) { return [['id' => $row['id']]]; }
            }
            return [];
        }
        if (str_starts_with($sql, 'UPDATE ')) {
            verify($this->inTransaction(), 'creator update transaction');
            if (str_starts_with($sql, 'UPDATE creators ')) {
                if ($this->failTable === 'creators') { throw new PDOException('SECRET_SENTINEL'); }
                foreach ($this->tables['creators'] as &$row) {
                    if ($row['id'] === $params['creator_id']) { $copy = $params; unset($copy['creator_id']); $row = array_replace($row, $copy); }
                }
                unset($row); return [];
            }
            verify(str_starts_with($sql, 'UPDATE work_creators SET role_id ='), 'only association role is updated');
            if (++$this->creditUpdates === $this->failCreditAt) { throw new PDOException('SECRET_SENTINEL'); }
            if ($this->duplicateCredit) { $e = new PDOException('SECRET_SENTINEL'); $e->errorInfo = ['23000', 1062]; throw $e; }
            foreach ($this->tables['work_creators'] as &$row) {
                if ($row['id'] === $params['credit_id'] && $row['creator_id'] === $params['creator_id']) { $row['role_id'] = $params['role_id']; }
            }
            unset($row); return [];
        }
        $rows = $this->tables['creators'];
        if ($params !== []) {
            verify($params['name'] === $params['kana'] && $params['name'] === $params['search'], 'three independent LIKE parameters');
            $literal = strtr(substr($params['name'], 1, -1), ['!!' => '!', '!%' => '%', '!_' => '_']);
            $rows = array_values(array_filter($rows, fn ($r) => str_contains($r['name'], $literal) || str_contains($r['name_kana'] ?? '', $literal) || str_contains($r['name_search'] ?? '', $literal)));
        }
        if (str_contains($sql, 'NOT EXISTS (SELECT 1 FROM work_creators zero_wc')) {
            $rows = array_values(array_filter($rows, fn ($r) => !in_array($r['id'], array_column($this->tables['work_creators'], 'creator_id'), true)));
        }
        if (str_starts_with($sql, 'SELECT COUNT(*)')) { return [[count($rows)]]; }
        verify(str_contains($sql, 'COUNT(DISTINCT wc.work_id)') && str_contains($sql, 'ORDER BY c.id DESC LIMIT 50 OFFSET'), 'distinct works and bounded pagination');
        usort($rows, fn ($a, $b) => (int) $b['id'] <=> (int) $a['id']);
        preg_match('/OFFSET ([0-9]+)$/', $sql, $m);
        $rows = array_slice($rows, (int) $m[1], 50);
        foreach ($rows as &$row) {
            $row['work_count'] = count(array_unique(array_column(array_filter($this->tables['work_creators'], fn ($c) => $c['creator_id'] === $row['id']), 'work_id')));
        }
        unset($row); return $rows;
    }
}
class CreatorStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private CreatorPDO $pdo, private string $sql) {}
    public function execute(?array $params = null): bool { $this->rows = $this->pdo->run($this->sql, $params ?? []); return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed { $row = array_shift($this->rows); return $row === null ? false : array_values($row)[$column]; }
}
function creator_fixture(): array
{
    $pdo = new CreatorPDO(); $_SESSION = [];
    $now = '2026-09-01 00:00:00';
    $pdo->tables['creators'] = [['id' => '1', 'name' => 'Q.B.B.', 'name_kana' => 'かな', 'name_search' => '検索補助', 'created_at' => $now, 'updated_at' => $now], ['id' => '2', 'name' => '別人', 'name_kana' => null, 'name_search' => null, 'created_at' => $now, 'updated_at' => $now]];
    $pdo->tables['works'] = [['id' => '10', 'title' => '<作品A>'], ['id' => '11', 'title' => '作品B']];
    $pdo->tables['work_creators'] = [
        ['id' => '20', 'work_id' => '10', 'creator_id' => '1', 'role_id' => '2', 'sort_order' => 1, 'created_at' => $now],
        ['id' => '21', 'work_id' => '11', 'creator_id' => '1', 'role_id' => '2', 'sort_order' => 2, 'created_at' => $now],
    ];
    $loaded = Biyori\creator_load($pdo, '1');
    $input = ['creator_id' => '1', 'name' => ' Q.B.B.　', 'name_kana' => '更新かな', 'name_search' => '補助', 'credits' => ['20' => '3', '21' => '3'],
        'csrf_token' => Biyori\csrf_token(), 'form_complete' => '1', 'edit_ticket' => Biyori\creator_ticket_create($loaded)];
    return [$pdo, $input, $loaded];
}
[$pdo, $input, $loaded] = creator_fixture();
verify(count($loaded['credits']) === 2 && $loaded['credits'][0]['role_name'] === '漫画', 'joined credits');
$before = $pdo->tables;
verify(Biyori\creator_save($pdo, '1', $input) === '1', 'edit ID');
verify($pdo->commits === 1 && $pdo->rollbacks === 0 && $pdo->released, 'edit commit and unlock');
verify(array_column($pdo->tables['work_creators'], 'role_id') === ['3', '3'], 'batch roles saved');
verify(array_column($pdo->tables['work_creators'], 'sort_order') === [1, 2] && $pdo->roles[1]['name'] === 'その他', 'orders and role master unchanged');
verify($pdo->tables['creators'][0]['name'] === 'Q.B.B.' && $pdo->tables['creators'][0]['name_kana'] === '更新かな', 'basic information saved and trimmed');
verify($pdo->tables['creators'][1] === $before['creators'][1], 'other creator untouched');
creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), Biyori\EditConflict::class, 'stale version rejected');

foreach (['QBB', 'ＱＢＢ', 'q.b.b.', 'Q.B.B.!'] as $name) {
    [$pdo, $input] = creator_fixture(); $input['name'] = $name;
    $id = Biyori\creator_save($pdo, null, $input);
    verify($id !== '1' && count($pdo->tables['creators']) === 3 && count($pdo->tables['work_creators']) === 2, 'distinct standalone creator ' . $name);
}
[$pdo, $input] = creator_fixture();
$e = creator_rejected(fn () => Biyori\creator_save($pdo, null, $input), Biyori\CreatorDuplicate::class, 'duplicate name registration');
verify($e->creatorId === '1' && $e->getMessage() === '同名の人物がすでに登録されています。', 'duplicate ID and message');
$input['name'] = '別人';
creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), Biyori\CreatorDuplicate::class, 'rename collision');

foreach (['csrf', 'incomplete', 'wrong_id', 'ticket', 'name_empty', 'name_array', 'utf8', 'long', 'role', 'role_array', 'missing_credit', 'foreign_credit'] as $kind) {
    [$pdo, $input] = creator_fixture(); $before = $pdo->tables; $type = Biyori\EditRejected::class;
    switch ($kind) {
        case 'csrf': $input['csrf_token'] = 'bad'; break;
        case 'incomplete': unset($input['form_complete']); break;
        case 'wrong_id': $input['creator_id'] = '2'; $type = Biyori\EditNotFound::class; break;
        case 'ticket': $input['edit_ticket'] = []; $type = Biyori\EditConflict::class; break;
        case 'name_empty': $input['name'] = '　'; break;
        case 'name_array': $input['name'] = []; break;
        case 'utf8': $input['name_kana'] = "\xFF"; break;
        case 'long': $input['name_search'] = str_repeat('漫', 256); break;
        case 'role': $input['credits']['20'] = '999'; break;
        case 'role_array': $input['credits']['20'] = []; break;
        case 'missing_credit': unset($input['credits']['20']); break;
        case 'foreign_credit': $input['credits']['99'] = '2'; break;
    }
    creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), $type, $kind);
    verify($pdo->tables === $before && $pdo->commits === 0, 'no writes ' . $kind);
}
foreach (['timestamp', 'same_second_name', 'credit_role', 'credit_order', 'credit_added', 'credit_removed'] as $kind) {
    [$pdo, $input] = creator_fixture();
    if ($kind === 'timestamp') { $pdo->tables['creators'][0]['updated_at'] = '2099-01-01 00:00:00'; }
    if ($kind === 'same_second_name') { $pdo->tables['creators'][0]['name_search'] = '他の編集'; }
    if ($kind === 'credit_role') { $pdo->tables['work_creators'][0]['role_id'] = '3'; }
    if ($kind === 'credit_order') { $pdo->tables['work_creators'][0]['sort_order'] = 3; }
    if ($kind === 'credit_added') { $pdo->tables['work_creators'][] = array_replace($pdo->tables['work_creators'][0], ['id' => '22', 'role_id' => '3']); }
    if ($kind === 'credit_removed') { array_pop($pdo->tables['work_creators']); }
    $before = $pdo->tables;
    creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), Biyori\EditConflict::class, $kind);
    verify($pdo->tables === $before && $pdo->rollbacks === 1 && $pdo->released, 'conflict rollback ' . $kind);
}
foreach (['creator', 'second_credit', 'unique', 'commit'] as $stage) {
    [$pdo, $input] = creator_fixture(); $before = $pdo->tables;
    if ($stage === 'creator') { $pdo->failTable = 'creators'; }
    if ($stage === 'second_credit') { $pdo->failCreditAt = 2; }
    if ($stage === 'unique') { $pdo->duplicateCredit = true; }
    if ($stage === 'commit') { $pdo->failCommit = true; }
    $e = creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), RuntimeException::class, 'failure ' . $stage);
    verify($pdo->tables === $before && $pdo->rollbacks === 1 && $pdo->commits === 0 && $pdo->released, 'atomic rollback ' . $stage);
    verify(!str_contains($e->getMessage(), 'SECRET_SENTINEL'), 'redacted error');
}
[$pdo, $input] = creator_fixture();
$pdo->tables['work_creators'][1]['work_id'] = '10'; $pdo->tables['work_creators'][1]['role_id'] = '3';
$input['edit_ticket'] = Biyori\creator_ticket_create(Biyori\creator_load($pdo, '1'));
$e = creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), Biyori\EditRejected::class, 'duplicate credit blocked');
verify(in_array('同じ作品・人物・役割の組み合わせがすでに存在します。', $e->errors, true) && $pdo->creditUpdates === 0, 'duplicate message and no update');
$input['credits'] = ['20' => '3', '21' => '2'];
creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), Biyori\EditRejected::class, 'swap into occupied role blocked');

[$pdo] = creator_fixture();
foreach (['Q.B.B.', 'かな', '検索補助'] as $query) { $list = Biyori\creator_list($pdo, $query, 1); verify($list['count'] === 1 && $list['rows'][0]['id'] === '1', 'search field ' . $query); }
verify(Biyori\creator_list($pdo, 'missing', 1)['rows'] === [], 'empty search result');
verify(Biyori\creator_list($pdo, '', 1)['rows'][0]['id'] === '2', 'initial descending IDs');
verify(Biyori\creator_list($pdo, '%_!', 1)['count'] === 0, 'LIKE wildcard escaping');
$pdo->tables['work_creators'][] = array_replace($pdo->tables['work_creators'][0], ['id' => '22', 'role_id' => '3']);
verify(Biyori\creator_list($pdo, 'Q.B.B.', 1)['rows'][0]['work_count'] === 2, 'distinct work count for multiple roles');
for ($i = 3; $i <= 61; $i++) { $pdo->tables['creators'][] = array_replace($pdo->tables['creators'][0], ['id' => (string) $i]); }
$list = Biyori\creator_list($pdo, '', 1); verify(count($list['rows']) === 50 && $list['total'] === 61 && $list['pages'] === 2, 'first page 50');
$list = Biyori\creator_list($pdo, '', PHP_INT_MAX); verify(count($list['rows']) === 11 && $list['page'] === 2, 'clamp to last page');

// Render actual page controllers with only connection/bootstrap/redirect boundaries substituted.
function render_creator_page(string $page): array
{
    $source = file_get_contents(dirname(__DIR__) . '/admin/' . $page . '.php');
    $source = str_replace("require __DIR__ . '/includes/bootstrap.php';", '', $source);
    $source = str_replace('__DIR__', var_export(dirname(__DIR__) . '/admin', true), $source);
    $source = str_replace('\\Biyori\\db()', '\\import_test_db()', $source);
    $source = str_replace('header(', 'import_test_header(', $source);
    $source = str_replace('exit;', 'throw new \\ImportRedirect();', $source);
    $source = str_replace('catch (Throwable)', 'catch (\\ImportRedirect $redirect) { throw $redirect; } catch (Throwable)', $source);
    $GLOBALS['import_test_redirect'] = null; http_response_code(200); ob_start();
    try { eval(substr($source, 5)); } catch (ImportRedirect) {}
    return [ob_get_clean(), http_response_code(), $GLOBALS['import_test_redirect']];
}
[$pdo, $input] = creator_fixture(); $GLOBALS['import_test_pdo'] = $pdo;
$_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = []; $_POST = [];
[$html] = render_creator_page('creator_add');
verify(str_contains($html, 'name="name_kana"') && str_contains($html, 'name="name_search"'), 'add optional fields');
[$html] = render_creator_page('creators');
verify(str_contains($html, '登録済み人物：2件') && str_contains($html, 'creator_edit.php?creator_id=1'), 'list count and edit link');
foreach (['0', '-1', '01', 'abc', '18446744073709551616', [], '999'] as $badId) {
    $_GET = ['creator_id' => $badId]; [$html, $status] = render_creator_page('creator_edit');
    verify($status === 404 && !str_contains($html, 'name="credits['), 'invalid/missing creator 404');
}
$_GET = ['creator_id' => '1']; [$html] = render_creator_page('creator_edit');
verify(str_contains($html, '&lt;作品A&gt;') && !str_contains($html, '<作品A>'), 'HTML escaping');
verify(str_contains($html, 'value="2" selected') && str_contains($html, 'value="3"'), 'all roles and current selection');
verify(str_contains($html, 'work_edit.php?work_id=10') && str_contains($html, 'admin/creators.php'), 'work and list navigation');
verify(str_contains($html, 'name="robots" content="noindex, nofollow"'), 'meta robots');
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $input; $_POST['csrf_token'] = 'bad'; $before = $pdo->tables;
[$html, , $redirect] = render_creator_page('creator_edit');
verify($pdo->tables === $before && $redirect === null && str_contains($html, '送信内容を確認できません'), 'page CSRF rejected');
$_POST = $input; [$html, , $redirect] = render_creator_page('creator_edit');
verify($redirect === ['Location: /biyori/admin/creator_edit.php?creator_id=1', 303], 'edit PRG 303');
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = []; [$html] = render_creator_page('creator_edit');
verify(str_contains($html, '人物情報を更新しました。'), 'edit flash');
[$html] = render_creator_page('creator_edit'); verify(!str_contains($html, '人物情報を更新しました。'), 'flash once');
[$pdo, $input] = creator_fixture(); $GLOBALS['import_test_pdo'] = $pdo;
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $input;
[$html, , $redirect] = render_creator_page('creator_add');
verify($redirect === null && str_contains($html, '同名の人物がすでに登録されています。') && str_contains($html, 'creator_edit.php?creator_id=1'), 'duplicate page links existing creator');
$_POST['name'] = '<新人物>'; $_POST['name_kana'] = ''; $_POST['name_search'] = '';
[$html, , $redirect] = render_creator_page('creator_add');
$newId = $pdo->lastInsertId();
verify($redirect === ['Location: /biyori/admin/creator_edit.php?creator_id=' . $newId, 303], 'add PRG 303');
verify($pdo->tables['creators'][2]['name_kana'] === null, 'optional empty stores NULL');
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = []; $_GET = ['creator_id' => $newId]; [$html] = render_creator_page('creator_edit');
verify(str_contains($html, '人物を登録しました。') && str_contains($html, '&lt;新人物&gt;') && str_contains($html, '関連作品はありません。'), 'add flash and standalone edit');

printf("PASS: %d creator management checks (no DB or HTTP connection).\n", $checks - $previousChecks);

ob_end_flush();
