<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/kadocomi_registration_test.php';
$previousChecks = $checks;
$now = '2026-09-12 12:00:00';
function role_rejected(callable $action): RuntimeException
{
    try { $action(); } catch (RuntimeException $e) { return $e; }
    throw new LogicException('FAIL: role operation was not rejected');
}
foreach ([' 作画協力　' => '作画協力', '漫画' => '漫画', '漫画担当' => '漫画担当', '構成協力' => '構成協力', 'ネーム' => 'ネーム', 'Ａa.!　B' => 'Ａa.!　B'] as $raw => $expected) {
    verify(Biyori\imported_role_name($raw) === $expected, 'role spelling preserved');
}
foreach ([null, '', '　 ', [], 123, "\xFF", "role\0name"] as $invalid) { verify(Biyori\imported_role_name($invalid) === null, 'invalid role detected'); }
verify(Biyori\role_next_order([['sort_order' => 10], ['sort_order' => 20], ['sort_order' => 30]]) === 40, 'tens sequence');
verify(Biyori\role_next_order([['sort_order' => 1], ['sort_order' => 2]]) === 3, 'unit sequence');
verify(Biyori\role_next_order([]) === 10, 'empty sequence');
$parsedAuthors = Biyori\kadocomi_parse_creators([['name' => '作者', 'role' => "\0作画協力"]]);
verify(Biyori\imported_role_name($parsedAuthors[0]['role']) === null, 'parser preserves invalid controls for fallback validation');
$parsedAuthors = Biyori\kadocomi_parse_creators([['name' => '作者', 'role' => '　Ａa.! B　']]);
verify($parsedAuthors[0]['role'] === 'Ａa.! B', 'parser only trims surrounding whitespace');
verify(Biyori\role_next_order([['sort_order' => 4294967294]]) === 4294967295, 'UINT final slot');
foreach ([4294967295, 4294967290, -1, 'bad'] as $order) {
    role_rejected(fn () => Biyori\role_next_order([['sort_order' => $order]]));
    verify(true, 'order overflow refused');
}
$pdo = new ImportPDO(); $pdo->beginTransaction();
verify(Biyori\resolve_imported_role($pdo, ' 漫画 ', $now) === '2' && count($pdo->roles) === 2, 'existing role reused');
foreach ([null, '', [], "\xFF", "a\0b"] as $raw) { verify(Biyori\resolve_imported_role($pdo, $raw, $now) === '3', 'fallback only invalid role'); }
$id = Biyori\resolve_imported_role($pdo, ' 作画協力　', $now);
verify($pdo->roles[2] === ['id' => $id, 'name' => '作画協力', 'sort_order' => 30, 'created_at' => $now, 'updated_at' => $now], 'new role row and timestamps');
verify(Biyori\resolve_imported_role($pdo, '作画協力', $now) === $id && count($pdo->roles) === 3, 'new role reused');
$pdo->rollBack(); verify(count($pdo->roles) === 2, 'role included in caller rollback');
$pdo = new ImportPDO();
role_rejected(fn () => Biyori\resolve_imported_role($pdo, '新役割', $now));
verify($pdo->roles === (new ImportPDO())->roles, 'no role outside transaction');
$pdo->beginTransaction();
role_rejected(fn () => Biyori\resolve_imported_role($pdo, str_repeat('長', 101), $now));
verify(count($pdo->roles) === 2, 'actual column limit applied');
$pdo->rollBack();
$pdo = new ImportPDO(); $pdo->roles = [$pdo->roles[0]]; $pdo->beginTransaction();
role_rejected(fn () => Biyori\resolve_imported_role($pdo, null, $now));
verify(count($pdo->roles) === 1, 'missing fallback not inserted');
$pdo->rollBack();

class RoleRacePDO extends ImportPDO
{
    public bool $collationCollision = false;
    public int $attempts = 0;
    public int $roleReads = 0;
    public bool $appearsBeforeInsert = false;
    public function run(string $sql, array $params): array
    {
        if (str_starts_with($sql, 'SELECT id FROM roles WHERE')) {
            $this->roleReads++;
            if ($this->appearsBeforeInsert && $this->roleReads === 2) { $this->roles[] = ['id' => '901', 'name' => $params['name'], 'sort_order' => 30]; }
        }
        if (str_starts_with($sql, 'INSERT INTO roles ')) {
            $this->attempts++;
            $this->roles[] = ['id' => '900', 'name' => $this->collationCollision ? 'ROLE' : $params['name'], 'sort_order' => 30];
            $e = new PDOException('SECRET_SENTINEL'); $e->errorInfo = ['23000', 1062]; throw $e;
        }
        return parent::run($sql, $params);
    }
}
$pdo = new RoleRacePDO(); $pdo->beginTransaction();
verify(Biyori\resolve_imported_role($pdo, '新役割', $now) === '900' && $pdo->attempts === 1 && $pdo->roleReads === 3, '1062 reselect uses winning ID');
$pdo->commit(); verify(count($pdo->roles) === 3, 'race only one new role');
$pdo = new RoleRacePDO(); $pdo->appearsBeforeInsert = true; $pdo->beginTransaction();
verify(Biyori\resolve_imported_role($pdo, '新役割', $now) === '901' && $pdo->attempts === 0, 'immediate preinsert recheck');
$pdo->commit();
$pdo = new RoleRacePDO(); $pdo->collationCollision = true; $pdo->beginTransaction();
$e = role_rejected(fn () => Biyori\resolve_imported_role($pdo, 'role', $now));
verify(!str_contains($e->getMessage(), 'SECRET_SENTINEL') && $pdo->roleReads === 3, 'different spelling never silently merged');
$pdo->rollBack();

$pdo = new ImportPDO();
$incoming = $fixtureResult; $incoming['creators'] = [['name' => '作者A', 'role' => '作画協力']]; $incoming['episodes'] = [];
$beforeRoles = $pdo->roles;
$preview = Biyori\kadocomi_registration_data($incoming, '1', Biyori\registration_context($pdo));
verify($pdo->roles === $beforeRoles && $preview['authors'][0]['role_id'] === null && !str_contains(implode(' ', $preview['warnings']), 'その他'), 'preview does not write or replace unknown role');
Biyori\kadocomi_register($pdo, $incoming);
$roleId = $pdo->roles[2]['id'];
verify($pdo->tables['work_creators'][0]['role_id'] === $roleId, 'new work references created role');
$incoming['work']['id'] = 'KC_019794_S'; $incoming['work']['url'] = 'https://comic-walker.com/detail/KC_019794_S';
Biyori\kadocomi_register($pdo, $incoming);
verify(count($pdo->roles) === 3 && $pdo->tables['work_creators'][1]['role_id'] === $roleId, 'another import reuses newly registered role');
printf("PASS: %d role management checks (no DB or HTTP connection).\n", $checks - $previousChecks);
