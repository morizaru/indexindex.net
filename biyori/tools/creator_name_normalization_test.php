<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
ob_start();
require __DIR__ . '/creator_management_test.php';
require __DIR__ . '/kadocomi_update_test.php';
$previousChecks = $checks;
class ManualNamePDO extends ImportPDO
{
    public function run(string $sql, array $params): array
    {
        if (str_starts_with($sql, 'SELECT id FROM work_sources ')) {
            return array_values(array_filter($this->tables['work_sources'], fn ($r) => $r['service_id'] === $params['service_id'] && $r['external_work_id'] === $params['external_work_id']));
        }
        return parent::run($sql, $params);
    }
}

$cases = [
    '佐藤 花子' => '佐藤花子', 'John Smith' => 'John Smith', 'Ｊｏｈｎ Ｓｍｉｔｈ' => 'John Smith',
    'John　Smith' => 'John Smith', 'John   Smith' => 'John Smith', 'John　　Smith' => 'John Smith',
    '  John Smith  ' => 'John Smith', 'J. K. Rowling' => 'J. K. Rowling', 'J.  K.  Rowling' => 'J. K. Rowling',
    'ABC 123' => 'ABC 123', '山田 TARO' => '山田 TARO', '山田 ＴＡＲＯ' => '山田 TARO', '髙橋' => '髙橋',
    "\u{00A0}John\t\u{2009}\u{202F}Smith\u{3000}" => 'John Smith',
    '１２３　４５６' => '123456', 'é　é' => 'éé',
    '山田 太郎' => '山田太郎', '山田　太郎' => '山田太郎', 'ＡＢＣ' => 'ABC', 'ａｂｃ' => 'abc', '１２３' => '123',
    'ＡＢＣ １２３' => 'ABC 123', 'ＴＡＲＯ１２３' => 'TARO123', '山田 ＴＡＲＯ１２３' => '山田 TARO123',
    '藤子・F・不二雄' => '藤子・F・不二雄', 'Q.B.B.' => 'Q.B.B.', 'ヤマダ' => 'ヤマダ', '髙橋﨑山渡邊' => '髙橋﨑山渡邊',
    'CLAMP' => 'CLAMP', 'Ａ－Ｂ＿Ｃ．！・' => 'A－B＿C．！・', 'Ａ-B_C.!' => 'A-B_C.!', 'ﾔﾏﾀﾞ' => 'ﾔﾏﾀﾞ',
    "山\u{00A0}田\u{2009}太\u{202F}郎" => '山田太郎', " A\tB\r\nC\u{0085}\u{2028}\u{2029}" => 'A B C',
    "A\u{200B}B\u{200D}C" => "A\u{200B}B\u{200D}C", '　  　' => '',
];
foreach ($cases as $raw => $expected) {
    verify(Biyori\normalize_creator_name($raw) === $expected, 'normalization ' . $raw);
    verify(Biyori\normalize_creator_name($expected) === $expected, 'idempotent');
}
verify(Biyori\normalize_creator_name("\xFF") === null && Biyori\normalize_creator_name([]) === null, 'invalid UTF-8 and type rejected');
$full = 'ＡＢＣＤＥＦＧＨＩＪＫＬＭＮＯＰＱＲＳＴＵＶＷＸＹＺａｂｃｄｅｆｇｈｉｊｋｌｍｎｏｐｑｒｓｔｕｖｗｘｙｚ０１２３４５６７８９';
verify(Biyori\normalize_creator_name($full) === 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', 'all 62 mappings');
$limits = ['name' => 255, 'name_kana' => 255, 'name_search' => 255];
$data = Biyori\creator_validate(['name' => 'ＡＢＣ 太郎', 'name_kana' => '　ヤマダ タロウ　', 'name_search' => '　ＡＢＣ 太郎 １２３　'], $limits);
verify($data === ['name' => 'ABC 太郎', 'name_kana' => 'ヤマダ タロウ', 'name_search' => 'ＡＢＣ 太郎 １２３'], 'only name normalized');
verify(strlen(Biyori\creator_validate(['name' => str_repeat('Ａ', 255) . '　 '], $limits)['name']) === 255, 'length checked after normalization');
creator_rejected(fn () => Biyori\creator_validate(['name' => str_repeat('Ａ', 256)], $limits), Biyori\EditRejected::class, 'normalized length overflow');
foreach (['　  　', "\t\n\u{00A0}", "\xFF"] as $invalid) {
    creator_rejected(fn () => Biyori\creator_validate(['name' => $invalid], $limits), Biyori\EditRejected::class, 'empty or invalid creator');
}
creator_rejected(fn () => Biyori\creator_validate(['name' => str_repeat('Ａ ', 129)], $limits), Biyori\EditRejected::class, 'retained spaces count toward length limit');
foreach (['山田 太郎' => '山田太郎', 'ＡＢＣ' => 'ABC', 'Ｊｏｈｎ　Ｓｍｉｔｈ' => 'John Smith', 'John   Smith' => 'John Smith', 'John　Smith' => 'John Smith'] as $raw => $existing) {
    [$pdo, $input] = creator_fixture(); $pdo->tables['creators'][0]['name'] = $existing; $input['name'] = $raw;
    $before = $pdo->tables;
    creator_rejected(fn () => Biyori\creator_save($pdo, null, $input), Biyori\CreatorDuplicate::class, 'normalized duplicate registration');
    verify($pdo->tables === $before, 'duplicate no changes');
    $input['edit_ticket'] = Biyori\creator_ticket_create(Biyori\creator_load($pdo, '1'));
    Biyori\creator_save($pdo, '1', $input);
    verify($pdo->tables['creators'][0]['name'] === $existing, 'edit normalizes and excludes self');
}
foreach (['JohnSmith' => 'Ｊｏｈｎ　 Ｓｍｉｔｈ', 'John Smith' => 'JohnSmith'] as $existing => $raw) {
    [$pdo, $input] = creator_fixture(); $pdo->tables['creators'][0]['name'] = $existing; $input['name'] = $raw;
    Biyori\creator_save($pdo, null, $input);
    verify(count($pdo->tables['creators']) === 3 && $pdo->tables['creators'][2]['name'] === Biyori\normalize_creator_name($raw), 'spaced and unspaced names are distinct on registration');
    verify($pdo->tables['creators'][0]['name'] === $existing, 'existing name remains unchanged');
}
[$pdo, $input] = creator_fixture(); $input['name'] = 'ＡＢＣ 太郎'; $input['name_search'] = 'ＡＢＣ 太郎';
Biyori\creator_save($pdo, '1', $input);
verify($pdo->tables['creators'][0]['name'] === 'ABC 太郎' && $pdo->tables['creators'][0]['name_search'] === 'ＡＢＣ 太郎', 'edit save name only');
[$pdo, $input] = creator_fixture(); $pdo->tables['creators'][1]['name'] = 'John Smith'; $input['name'] = 'Ｊｏｈｎ　 Ｓｍｉｔｈ';
creator_rejected(fn () => Biyori\creator_save($pdo, '1', $input), Biyori\CreatorDuplicate::class, 'rename normalized collision');
[$pdo, $input] = creator_fixture(); $pdo->tables['creators'][1]['name'] = 'ＡＢＣ'; $input['name'] = 'ABC';
Biyori\creator_save($pdo, null, $input);
verify($pdo->tables['creators'][1]['name'] === 'ＡＢＣ' && count($pdo->tables['creators']) === 3, 'legacy stored spelling not rewritten or merged');

$manual = ['work' => ['title' => '作品', 'status' => 'unknown'], 'source' => ['service_id' => '1', 'external_work_id' => 'manual1', 'official_url' => 'https://example.com/work'],
    'authors' => [['name' => 'ＡＢＣ 太郎', 'role_id' => '2', 'sort_order' => '1']]];
$pdo = new ManualNamePDO(); $context = Biyori\registration_context($pdo);
[$data, $errors] = Biyori\validate_registration(Biyori\registration_values($manual, true), $context);
verify($errors === [] && $data['authors'][0]['name'] === 'ABC 太郎', 'manual validation normalizes');
Biyori\register_work($pdo, $data);
verify($pdo->tables['creators'][0]['name'] === 'ABC 太郎', 'manual INSERT normalized');
$pdo = new ManualNamePDO(); $pdo->tables['creators'][] = ['id' => '90', 'name' => 'ABC 太郎'];
Biyori\register_work($pdo, $data);
verify(count($pdo->tables['creators']) === 1 && $pdo->tables['work_creators'][0]['creator_id'] === '90', 'manual normalized lookup reuses ID');
$bad = $manual; $bad['authors'][0]['name'] = '　  　';
[, $errors] = Biyori\validate_registration(Biyori\registration_values($bad, true), $context);
verify(isset($errors['authors.0.name']), 'manual whitespace input rejected');
$bad = $manual; $bad['authors'][] = ['name' => 'ABC 太郎', 'role_id' => '2', 'sort_order' => '2'];
[, $errors] = Biyori\validate_registration(Biyori\registration_values($bad, true), $context);
verify(isset($errors['authors.1.name']), 'manual duplicate normalized credit');

// Exercise the real manual work save with an existing source and no episodes.
class NameWorkPDO extends UpdatePDO
{
    public function run(string $sql, array $params): array
    {
        if (str_starts_with($sql, 'SELECT id FROM work_sources ')) {
            return array_values(array_filter($this->tables['work_sources'], fn ($r) => $r['service_id'] === $params['service_id'] && $r['external_work_id'] === $params['external_work_id'] && $r['id'] !== ($params['source_id'] ?? '0')));
        }
        if (str_starts_with($sql, 'UPDATE ') || str_starts_with($sql, 'DELETE FROM work_creators ')) {
            verify($this->inTransaction(), 'work edit writes inside transaction');
            $this->calls[] = [$sql, $params];
            preg_match_all('/:([a-z_]+)/', $sql, $m); $expected = $m[1]; $actual = array_keys($params); sort($expected); sort($actual);
            verify($expected === $actual, 'manual edit binds parameters');
            if (str_starts_with($sql, 'DELETE ')) {
                $this->tables['work_creators'] = array_values(array_filter($this->tables['work_creators'], fn ($r) => $r['id'] !== $params['credit_id'] || $r['work_id'] !== $params['work_id'])); return [];
            }
            preg_match('/UPDATE ([a-z_]+) SET (.+) WHERE/', $sql, $m); $table = $m[1];
            $id = $params[match ($table) { 'works' => 'work_id', 'work_sources' => 'source_id', 'work_creators' => 'credit_id' }];
            preg_match_all('/([a-z_]+) = :([a-z_]+)/', $m[2], $sets, PREG_SET_ORDER);
            foreach ($this->tables[$table] as &$row) { if ($row['id'] === $id) { foreach ($sets as $set) { $row[$set[1]] = $params[$set[2]]; } } }
            unset($row); return [];
        }
        return parent::run($sql, $params);
    }
}
foreach ([false, true] as $reuse) {
    $pdo = new NameWorkPDO();
    $incoming = $fixtureResult; $incoming['creators'] = [['name' => '旧作者', 'role' => '漫画']]; $incoming['episodes'] = [];
    $saved = Biyori\kadocomi_register($pdo, $incoming);
    if ($reuse) { $pdo->tables['creators'][] = ['id' => '900', 'name' => 'ABC 太郎']; }
    $loaded = Biyori\edit_load($pdo, $saved['work_id']);
    $values = Biyori\edit_initial_values($loaded);
    $values['authors'][0]['name'] = 'ＡＢＣ 太郎';
    $baseline = ['work_id' => $saved['work_id'], 'updated_at' => $loaded['work']['updated_at'], 'digest' => Biyori\edit_digest($loaded)];
    Biyori\save_work_edit($pdo, $saved['work_id'], $values, $baseline);
    $credit = $pdo->tables['work_creators'][0];
    $creator = array_values(array_filter($pdo->tables['creators'], fn ($c) => $c['id'] === $credit['creator_id']))[0];
    verify($creator['name'] === 'ABC 太郎' && count($pdo->tables['creators']) === 2, 'work edit normalization new/reuse');
    if ($reuse) { verify($credit['creator_id'] === '900', 'work edit normalized match'); }
    verify($pdo->tables['creators'][0]['name'] === '旧作者', 'work edit does not rename old creator');
}

$pdo = new ManualNamePDO(); $incoming = $fixtureResult;
$incoming['creators'] = [['name' => 'ＡＢＣ 太郎', 'role' => '漫画'], ['name' => 'ABC 太郎', 'role' => '漫画']];
$pdo->tables['creators'][] = ['id' => '90', 'name' => 'ABC 太郎'];
Biyori\kadocomi_register($pdo, $incoming);
verify(count($pdo->tables['creators']) === 1 && count($pdo->tables['work_creators']) === 1 && $pdo->tables['work_creators'][0]['creator_id'] === '90', 'import dedupes normalized names and reuses ID');
verify($incoming['creators'][0]['name'] === 'ＡＢＣ 太郎', 'fetched metadata untouched');
$pdo = new ManualNamePDO(); Biyori\kadocomi_register($pdo, $incoming);
verify($pdo->tables['creators'][0]['name'] === 'ABC 太郎', 'import new creator normalized');
$incoming['creators'][0]['name'] = '　　';
rejected(fn () => Biyori\kadocomi_register(new ManualNamePDO(), $incoming), 'import empty normalized name rejected');

foreach ([false, true] as $reuse) {
    [$pdo, , , $candidate] = update_fixture();
    $candidate['creators'] = [['name' => 'ＡＢＣ 太郎', 'role' => '作画協力'], ['name' => 'ABC 太郎', 'role' => '作画協力']];
    if ($reuse) { $pdo->tables['creators'][] = ['id' => '900', 'name' => 'ABC 太郎']; }
    $ticket = Biyori\kadocomi_preview_store($candidate, ['url' => $candidate['work']['url']]);
    $view = Biyori\kadocomi_update_preview($pdo, $ticket);
    verify(count($view['plan']['changes']['authors']) === 1 && $view['plan']['changes']['authors'][0]['name'] === 'ABC 太郎', 'update plan normalized and deduped');
    Biyori\kadocomi_update($pdo, $ticket, ['authors']);
    $credit = $pdo->tables['work_creators'][2];
    $creator = array_values(array_filter($pdo->tables['creators'], fn ($c) => $c['id'] === $credit['creator_id']))[0];
    verify($creator['name'] === 'ABC 太郎' && count($pdo->tables['creators']) === 3, 'update new/reused normalized creator');
    verify($pdo->roles[2]['name'] === '作画協力', 'unknown role still registered');
    if ($reuse) { verify($credit['creator_id'] === '900', 'update lookup normalized'); }
}
[$pdo, $ticket] = update_fixture();
$_SESSION['kadocomi_previews'][$ticket]['update_plan']['changes']['authors'][0]['name'] = 'ＡＢＣ 太郎';
$before = $pdo->tables;
rejected(fn () => Biyori\kadocomi_update($pdo, $ticket, ['authors']), 'stale unnormalized plan rejected');
verify($pdo->tables === $before && $pdo->rollbacks === 1, 'stale plan no writes');
printf("PASS: %d creator name normalization checks (no DB/HTTP access).\n", $checks - $previousChecks);
ob_end_flush();
