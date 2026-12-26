<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
ob_start();
require __DIR__ . '/kadocomi_update_test.php';
$previousChecks = $checks;
$valid = [
    '2026-08-25T02:00:00Z' => '2026-08-25 11:00:00',
    '2026-08-25T11:00:00+09:00' => '2026-08-25 11:00:00',
    '2026-08-25T02:00:00+00:00' => '2026-08-25 11:00:00',
    '2026-08-25T02:00:00-05:00' => '2026-08-25 16:00:00',
    '2026-12-31T20:00:00Z' => '2027-01-01 05:00:00',
    '2024-02-29T15:00:00Z' => '2024-03-01 00:00:00',
    '2026-01-01T00:00:00+14:00' => '2025-12-31 19:00:00',
];
$invalid = [null, '', [], 123, '2026-08-25', '2026-08-25T02:00:00', '2026-08-25 02:00:00Z',
    'tomorrow', '2026-02-29T00:00:00Z', '2026-02-30T00:00:00Z', '2026-08-25T25:00:00Z',
    '2026-08-25T02:60:00Z', '2026-08-25T02:00:60Z', '2026-08-25T02:00:00+99:99',
    '2026-08-25T02:00:00+14:01', '2026-08-25T02:00:00-00:00', '2026-08-25T02:00:00.123Z',
    '2026-08-25T02:00:00UTC', '2026-08-25T02:00:00Z junk', '0000-01-01T00:00:00Z',
    '0999-12-31T00:00:00Z', '9999-01-01T00:00:00Z', '9998-12-31T23:59:59Z', "\xFF"];
$defaultZone = date_default_timezone_get();
try {
    foreach (['UTC', 'America/New_York', 'Asia/Tokyo'] as $zone) {
        date_default_timezone_set($zone);
        foreach ($valid as $raw => $expected) { verify(Biyori\kadocomi_import_publication($raw) === $expected, 'explicit JST conversion'); }
        foreach ($invalid as $raw) { verify(Biyori\kadocomi_import_publication($raw) === null, 'invalid publication remains NULL'); }
    }
} finally { date_default_timezone_set($defaultZone); }

$parsed = Biyori\kadocomi_parse_episodes(['firstEpisodes' => ['result' => [['code' => 'KC_123_E', 'title' => '第1話', 'updateDate' => '2026-08-25T02:00:00Z']]]], 'KC_123_S', null);
verify($parsed[0]['published_at'] === '2026-08-25T02:00:00Z', 'source is existing updateDate field');
$incoming = $fixtureResult; $incoming['episodes'] = [$incoming['episodes'][0]];
foreach (['2026-08-25T02:00:00Z', null, '', 'bad', '2026-08-25T02:00:00'] as $raw) {
    $incoming['episodes'][0]['published_at'] = $raw;
    $pdo = new ImportPDO(); Biyori\kadocomi_register($pdo, $incoming);
    $ep = $pdo->tables['episodes'][0];
    verify($ep['published_at'] === ($raw === '2026-08-25T02:00:00Z' ? '2026-08-25 11:00:00' : null), 'new registration stores only valid date');
    verify($ep['available_until'] === null && $ep['is_free'] === null && $ep['is_latest'] === 0, 'new registration other defaults preserved');
}
// Adding updateDate must not change the existing expiry's acceptance or value.
$incoming['episodes'][0]['published_at'] = '2026-08-25T02:00:00Z';
$incoming['episodes'][0]['available_until'] = '2026-01-01T00:00:00Z';
$pdo = new ImportPDO(); Biyori\kadocomi_register($pdo, $incoming);
verify($pdo->tables['episodes'][0]['available_until'] === '2026-01-01 09:00:00', 'expiry untouched even when earlier than source candidate');

function publication_fixture(?string $currentDate, mixed $candidateDate): array
{
    [$pdo, , , $candidate] = update_fixture();
    $pdo->tables['episodes'][0]['published_at'] = $currentDate;
    // Keep a single existing episode and one new episode, avoiding duplicate candidate IDs.
    $candidate['episodes'] = [$candidate['episodes'][0], $candidate['episodes'][2]];
    $candidate['episodes'][0]['published_at'] = $candidateDate;
    $candidate['episodes'][1]['published_at'] = $candidateDate;
    // Match the fetch metadata retained by kadocomi_preview_store for page rendering.
    $fetch = ['url' => $candidate['work']['url'], 'fetched_at' => '2026-09-13 00:00:00 JST', 'status' => 200, 'bytes' => 100, 'redirects' => 0];
    $ticket = Biyori\kadocomi_preview_store($candidate, $fetch);
    $view = Biyori\kadocomi_update_preview($pdo, $ticket);
    return [$pdo, $ticket, $view, $candidate];
}
[$pdo, $ticket, $view, $candidate] = publication_fixture(null, '2026-08-25T02:00:00Z');
$code = $candidate['episodes'][0]['id'];
verify($view['plan']['changes']['episodes'][$code]['fields']['published_at'] === '2026-08-25 11:00:00', 'NULL existing episode has fill candidate');
$row = array_values(array_filter($view['plan']['rows']['episodes'], fn ($r) => $r['label'] === $code . ' / 公開日'))[0];
verify($row['current'] === null && $row['candidate'] === '2026-08-25 11:00:00' && $row['status'] === '追加候補', 'date diff row Japanese label and status');
$before = $pdo->tables;
Biyori\kadocomi_update($pdo, $ticket, ['episodes']);
verify($pdo->tables['episodes'][0]['published_at'] === '2026-08-25 11:00:00', 'fill existing NULL date');
verify($pdo->tables['episodes'][3]['published_at'] === '2026-08-25 11:00:00', 'new episode on existing work gets date');
foreach (['available_until', 'is_free', 'is_latest', 'is_visible'] as $field) { verify($pdo->tables['episodes'][0][$field] === $before['episodes'][0][$field], 'existing protected field ' . $field); }
verify($pdo->tables['episodes'][3]['available_until'] === null && $pdo->tables['episodes'][3]['is_free'] === null && $pdo->tables['episodes'][3]['is_latest'] === 0, 'new update episode other defaults');
verify($pdo->tables['episodes'][1] === $before['episodes'][1] && $pdo->tables['episodes'][2] === $before['episodes'][2], 'undetected and other-source episodes preserved');

foreach ([null, '', 'bad', '2026-02-30T00:00:00Z', '2026-08-25T02:00:00'] as $raw) {
    [$pdo, $ticket, $view, $candidate] = publication_fixture(null, $raw);
    verify(!array_key_exists('published_at', $view['plan']['changes']['episodes'][$candidate['episodes'][0]['id']]['fields']), 'invalid date not offered for fill');
    Biyori\kadocomi_update($pdo, $ticket, ['episodes']);
    verify($pdo->tables['episodes'][0]['published_at'] === null && $pdo->tables['episodes'][3]['published_at'] === null, 'invalid dates never stored in update');
}
[$pdo, $ticket, $view, $candidate] = publication_fixture('2020-01-01 00:00:00', '2026-08-25T02:00:00Z');
verify(!isset($view['plan']['changes']['episodes'][$candidate['episodes'][0]['id']]['fields']['published_at']), 'existing nonNULL excluded from plan');
Biyori\kadocomi_update($pdo, $ticket, ['episodes']);
verify($pdo->tables['episodes'][0]['published_at'] === '2020-01-01 00:00:00', 'existing date never overwritten');
// SQL itself protects a value even if a caller supplies published_at directly.
$pdo->beginTransaction();
Biyori\kadocomi_update_fields($pdo, 'episodes', $pdo->tables['episodes'][0]['id'], ['published_at' => '2030-01-01 00:00:00']);
verify($pdo->tables['episodes'][0]['published_at'] === '2020-01-01 00:00:00', 'COALESCE secondary guard');
$pdo->rollBack();
[$pdo, $ticket] = publication_fixture(null, '2026-08-25T02:00:00Z');
Biyori\kadocomi_update($pdo, $ticket, []);
verify($pdo->tables['episodes'][0]['published_at'] === null && count($pdo->tables['episodes']) === 3, 'unchecked episode group no fill or insert');
[$pdo, $ticket] = publication_fixture(null, '2026-08-25T02:00:00Z');
$pdo->tables['episodes'][0]['published_at'] = '2021-01-01 00:00:00'; $before = $pdo->tables;
try { Biyori\kadocomi_update($pdo, $ticket, ['episodes']); verify(false, 'parallel manual date must conflict'); }
catch (Biyori\KadocomiUpdateConflict) { verify($pdo->tables === $before, 'concurrent manual date preserved'); }
foreach (['episodes', 'commit'] as $stage) {
    [$pdo, $ticket] = publication_fixture(null, '2026-08-25T02:00:00Z'); $before = $pdo->tables;
    if ($stage === 'episodes') { $pdo->failTable = 'episodes'; } else { $pdo->failCommit = true; }
    rejected(fn () => Biyori\kadocomi_update($pdo, $ticket, ['episodes']), 'publication failure rollback');
    verify($pdo->tables === $before && $pdo->rollbacks === 1, 'NULL fill rolled back with remaining operations');
}
[$pdo, $ticket, $view] = publication_fixture(null, '2026-08-25T02:00:00Z');
$GLOBALS['import_test_pdo'] = $pdo; $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['preview' => $ticket]; $_POST = [];
[$html] = render_import_page();
verify(str_contains($html, '公開日（候補）') && str_contains($html, '取得元のupdateDate') && str_contains($html, '日本時間へ変換して保存'), 'import note explains new behavior');
verify(str_contains($html, ' / 公開日') && str_contains($html, '2026-08-25 11:00:00') && str_contains($html, '追加候補'), 'rendered converted date diff');
verify(!str_contains($html, '公開日は未確定のため更新しません') && !str_contains($html, '公開日時・直近公開日時・無料判定はNULL'), 'old notes removed');
verify(str_contains($html, '初回公開日時') && str_contains($html, '未確認') && str_contains($html, '登録済みの公開日は維持'), 'meaning not asserted; existing values protected');
printf("PASS: %d published_at checks (no DB/HTTP access).\n", $checks - $previousChecks);
ob_end_flush();
