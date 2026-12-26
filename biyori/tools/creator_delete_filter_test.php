<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
ob_start();
require __DIR__ . '/creator_management_test.php';
$previousChecks = $checks;

class DeleteCreatorPDO extends CreatorPDO
{
    public int $affected = 0;
    public bool $denyDelete = false;
    public bool $lateCredit = false;
    public function prepare(string $query, array $options = []): PDOStatement|false { return new DeleteCreatorStatement($this, $query); }
    public function run(string $sql, array $params): array
    {
        $this->affected = 0;
        if (!str_starts_with($sql, 'SELECT id FROM creators WHERE id =') && !str_starts_with($sql, 'SELECT id FROM work_creators WHERE') && !str_starts_with($sql, 'DELETE ')) { return parent::run($sql, $params); }
        $this->calls[] = [$sql, $params];
        verify($this->inTransaction(), 'delete reads and write are transactional');
        preg_match_all('/:([a-z_]+)/', $sql, $matches); $names = $matches[1]; $actual = array_keys($params); sort($names); sort($actual);
        verify($names === $actual && count($names) === count(array_unique($names)), 'delete values bound once');
        if (str_starts_with($sql, 'SELECT id FROM creators')) {
            verify(str_ends_with($sql, 'FOR UPDATE'), 'creator locked');
            return array_values(array_filter($this->tables['creators'], fn ($r) => $r['id'] === $params['creator_id']));
        }
        if (str_starts_with($sql, 'SELECT id FROM work_creators')) {
            verify(str_ends_with($sql, 'FOR UPDATE') && !str_contains($sql, 'works '), 'current relation check without visibility filter');
            return array_values(array_filter($this->tables['work_creators'], fn ($r) => $r['creator_id'] === $params['creator_id']));
        }
        verify($sql === 'DELETE FROM creators WHERE id = :creator_id AND NOT EXISTS (SELECT 1 FROM work_creators WHERE creator_id = :related_creator_id)', 'only guarded creator delete allowed');
        verify($params['creator_id'] === $params['related_creator_id'], 'guard same creator');
        if ($this->denyDelete) { $e = new PDOException('SECRET_DB_FOREIGN_KEY'); $e->errorInfo = ['23000', 1451]; throw $e; }
        if ($this->lateCredit || in_array($params['creator_id'], array_column($this->tables['work_creators'], 'creator_id'), true)) { return []; }
        $before = count($this->tables['creators']);
        $this->tables['creators'] = array_values(array_filter($this->tables['creators'], fn ($r) => $r['id'] !== $params['creator_id']));
        $this->affected = $before - count($this->tables['creators']);
        return [];
    }
}
class DeleteCreatorStatement extends PDOStatement
{
    private array $rows = [];
    private int $affected = 0;
    public function __construct(private DeleteCreatorPDO $pdo, private string $sql) {}
    public function execute(?array $params = null): bool { $this->rows = $this->pdo->run($this->sql, $params ?? []); $this->affected = $this->pdo->affected; return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed { $row = array_shift($this->rows); return $row === null ? false : array_values($row)[$column]; }
    public function rowCount(): int { return $this->affected; }
}
function delete_fixture(): array
{
    [$base] = creator_fixture();
    $pdo = new DeleteCreatorPDO(); $pdo->tables = $base->tables; $pdo->roles = $base->roles;
    $GLOBALS['import_test_pdo'] = $pdo;
    $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = []; $_POST = [];
    return [$pdo, ['action' => 'delete_creator', 'creator_id' => '2', 'csrf_token' => Biyori\csrf_token()]];
}
[$pdo, $input] = delete_fixture();
[$html] = render_creator_page('creators');
verify(str_contains($html, 'name="creator_id" value="2"') && !str_contains($html, 'name="creator_id" value="1"'), 'delete buttons only for zero works');
verify(str_contains($html, 'data-confirm-creator-delete') && str_contains($html, 'method="post"'), 'confirmation hook and POST form');
$before = $pdo->tables; Biyori\creator_delete($pdo, $input);
verify(array_column($pdo->tables['creators'], 'id') === ['1'] && $pdo->commits === 1 && $pdo->released, 'zero-related creator deleted and committed');
unset($before['creators']); $after = $pdo->tables; unset($after['creators']);
verify($after === $before, 'all noncreator data preserved');

foreach (['related', 'late_added', 'missing', 'bad_id', 'array_id', 'overflow_id', 'csrf', 'fk', 'commit', 'lock', 'delete_guard'] as $kind) {
    [$pdo, $input] = delete_fixture();
    $type = RuntimeException::class;
    switch ($kind) {
        case 'related': $input['creator_id'] = '1'; $pdo->tables['works'][0]['is_visible'] = 0; $type = Biyori\EditRejected::class; break;
        case 'late_added':
            verify(Biyori\creator_list($pdo, '', 1, true)['rows'][0]['id'] === '2', 'unreferenced at display time');
            $pdo->tables['work_creators'][] = array_replace($pdo->tables['work_creators'][0], ['id' => '99', 'creator_id' => '2']);
            $type = Biyori\EditRejected::class; break;
        case 'missing': $input['creator_id'] = '999'; $type = Biyori\EditNotFound::class; break;
        case 'bad_id': $input['creator_id'] = '-1'; $type = Biyori\EditNotFound::class; break;
        case 'array_id': $input['creator_id'] = []; $type = Biyori\EditNotFound::class; break;
        case 'overflow_id': $input['creator_id'] = '18446744073709551616'; $type = Biyori\EditNotFound::class; break;
        case 'csrf': $input['csrf_token'] = 'bad'; $type = Biyori\EditRejected::class; break;
        case 'fk': $pdo->denyDelete = true; break;
        case 'commit': $pdo->failCommit = true; break;
        case 'lock': $pdo->lockAvailable = false; break;
        case 'delete_guard': $pdo->lateCredit = true; $type = Biyori\EditRejected::class; break;
    }
    $before = $pdo->tables;
    $e = creator_rejected(fn () => Biyori\creator_delete($pdo, $input), $type, $kind);
    verify($pdo->tables === $before && $pdo->commits === 0, 'failure preserves tables ' . $kind);
    if (in_array($kind, ['related', 'late_added', 'missing', 'fk', 'commit', 'delete_guard'], true)) { verify($pdo->rollbacks === 1 && $pdo->released, 'rollback and release ' . $kind); }
    if (in_array($kind, ['csrf', 'bad_id', 'array_id', 'overflow_id'], true)) { verify($pdo->calls === [], 'invalid request no SQL'); }
    if ($kind === 'fk') { verify($e->getMessage() === 'この人物は削除できませんでした。' && $e->getPrevious() === null, 'foreign key error redacted'); }
    if ($kind === 'related' || $kind === 'late_added') { verify($e->errors['delete'] === 'この人物には関連作品があるため削除できません。', 'related error message'); }
}
[$pdo] = delete_fixture();
$list = Biyori\creator_list($pdo, '', 1, true);
verify($list['total'] === 2 && $list['count'] === 1 && array_column($list['rows'], 'id') === ['2'], 'filter counts and rows');
foreach (['name', 'name_kana', 'name_search'] as $field) {
    $pdo->tables['creators'][1][$field] = '山田';
    $list = Biyori\creator_list($pdo, '山田', 1, true);
    verify($list['count'] === 1 && $list['rows'][0]['id'] === '2', 'combined search ' . $field);
}
verify(Biyori\creator_list($pdo, 'Q.B.B.', 1, true)['count'] === 0, 'name match with relations excluded');
for ($i = 3; $i <= 55; $i++) { $pdo->tables['creators'][] = array_replace($pdo->tables['creators'][1], ['id' => (string) $i]); }
$pdo->calls = [];
$list = Biyori\creator_list($pdo, '山田', 2, true);
verify($list['page'] === 2 && count($list['rows']) === 4 && count($pdo->calls) === 3, 'pagination bounded to three queries');
$_GET = ['q' => '山田', 'related_zero' => '1']; [$html] = render_creator_page('creators');
verify(str_contains($html, 'name="related_zero" value="1" checked') && str_contains($html, 'related_zero=1&amp;page=2') && str_contains($html, 'q=%E5%B1%B1%E7%94%B0'), 'checkbox search and pagination preserved');
verify(str_contains($html, '登録済み人物：55件') && str_contains($html, '該当人物：54件'), 'filtered and total display');

[$pdo, $input] = delete_fixture(); $_GET = $input;
$before = $pdo->tables; render_creator_page('creators'); verify($pdo->tables === $before && $pdo->commits === 0, 'GET cannot delete');
$_SERVER['REQUEST_METHOD'] = 'POST'; $_GET = ['q' => '別人', 'related_zero' => '1', 'page' => '2']; $_POST = $input;
[, , $redirect] = render_creator_page('creators');
verify($redirect === ['Location: /biyori/admin/creators.php?q=%E5%88%A5%E4%BA%BA&related_zero=1&page=2', 303], 'PRG retains validated query and filter');
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = []; [$html] = render_creator_page('creators');
verify(str_contains($html, '人物を削除しました。') && str_contains($html, '該当人物：0件') && str_contains($html, '1 / 1ページ'), 'flash and final-page clamping');
[$html] = render_creator_page('creators'); verify(!str_contains($html, '人物を削除しました。'), 'flash consumed once');
$_GET = ['creator_id' => '2']; [, $status] = render_creator_page('creator_edit'); verify($status === 404, 'deleted creator edit 404');
foreach (['csrf', 'fk', 'missing', 'related', 'unknown_action'] as $kind) {
    [$pdo, $input] = delete_fixture(); $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $input;
    if ($kind === 'csrf') { $_POST['csrf_token'] = 'bad'; }
    if ($kind === 'fk') { $pdo->denyDelete = true; }
    if ($kind === 'missing') { $_POST['creator_id'] = '999'; }
    if ($kind === 'related') { $_POST['creator_id'] = '1'; }
    if ($kind === 'unknown_action') { $_POST['action'] = 'delete_all'; }
    $before = $pdo->tables; [$html, $status, $redirect] = render_creator_page('creators');
    verify($before === $pdo->tables && $redirect === null && !str_contains($html, 'SECRET_DB'), 'controller failure no deletion or details ' . $kind);
    if ($kind === 'fk') { verify(str_contains($html, 'この人物は削除できませんでした。'), 'fixed page error'); }
    if ($kind === 'missing') { verify($status === 404, 'missing delete target 404'); }
}
printf("PASS: %d creator delete/filter checks (no DB/HTTP access).\n", $checks - $previousChecks);
ob_end_flush();
