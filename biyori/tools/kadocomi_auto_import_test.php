<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if (($argv[1] ?? '') === '--reserve') {
    require_once dirname(__DIR__) . '/app/kadocomi_fetch_limit.php';
    try { (new Biyori\KadocomiFetchLimit($argv[2]))->check(true, 1000.25); echo 'allowed'; }
    catch (Biyori\KadocomiRateLimited) { echo 'limited'; }
    exit;
}
// Reuse the existing transactional PDO substitute and manual-flow regression suite.
ob_start();
require __DIR__ . '/kadocomi_registration_test.php';
$manualReport = ob_get_clean();
require_once dirname(__DIR__) . '/app/kadocomi_auto_import.php';

class AutoPDO extends ImportPDO
{
    public function run(string $sql, array $params): array
    {
        if (str_starts_with($sql, 'SELECT external_work_id, work_id FROM work_sources')) {
            return array_values(array_filter($this->tables['work_sources'], static fn(array $row): bool =>
                $row['service_id'] === $params['service_id'] && in_array($row['external_work_id'], $params, true)));
        }
        return parent::run($sql, $params);
    }
}

$directory = sys_get_temp_dir() . '/biyori-auto-' . bin2hex(random_bytes(8));
mkdir($directory);
file_put_contents($directory . '/.htaccess', "Require all denied\n");
$store = new Biyori\KadocomiCandidateStore($directory);
$limit = new Biyori\KadocomiFetchLimit($directory);
$base = $result;
$base['creators'] = [['name' => '山田太郎', 'role' => '新役割']];
$id = $base['work']['id'];
$candidate = ['external_work_id' => $id, 'url' => $base['work']['url'], 'added_at' => '2026-09-14 10:00:00'];
$reset = function () use ($directory, $candidate): void {
    file_put_contents($directory . '/kadocomi_candidates.json', json_encode(['version' => 1, 'candidates' => [$candidate]], JSON_UNESCAPED_UNICODE));
    file_put_contents($directory . '/kadocomi_fetch.lock', '');
};
$loads = 0;
$load = function (array $metadata) use (&$loads, $limit): Closure {
    return function (string $url) use ($metadata, &$loads, $limit): array {
        verify($url === $metadata['work']['url'], 'loader only receives stored URL');
        $limit->check(true); $loads++;
        return $metadata;
    };
};
try {
    foreach ([['山田太郎'], ['ABC'], ['山田太郎', '佐藤花子'], ['山田太郎／佐藤花子'], ['ＡＢＣ 太郎']] as $names) {
        $reset(); $pdo = new ImportPDO(); $metadata = $base;
        $metadata['creators'] = array_map(fn($name) => ['name' => $name, 'role' => '新役割'], $names);
        $reply = Biyori\kadocomi_auto_process($pdo, $store, $id, $load($metadata), $limit);
        verify($reply['status'] === 'registered' && $pdo->commits === 1, 'safe authors automatically registered');
        verify(count($store->read()) === 1 && !isset($store->read()[0]['review_required']), 'success preserves legacy candidate');
        verify(in_array('新役割', array_column($pdo->roles, 'name'), true), 'unknown role created');
        verify($pdo->tables['episodes'][0]['published_at'] === '2026-09-10 11:00:00', 'automatic date equals manual date');
        if ($names === ['ＡＢＣ 太郎']) verify($pdo->tables['creators'][0]['name'] === 'ABC 太郎', 'normalization preserved');
        $before = $loads;
        verify(Biyori\kadocomi_auto_process($pdo, $store, $id, $load($metadata), $limit)['status'] === 'skipped' && $loads === $before, 'registered rechecked without HTTP');
    }
    foreach ([['山田太郎・佐藤花子'], ['○○（角川文庫）'], ['ABC(編集部)'], ['ABC）'], ['ABC)'], ['ABC（'], ['ABC('], [], ['山田太郎', '佐藤花子・鈴木一郎']] as $names) {
        $reset(); $pdo = new ImportPDO(); $metadata = $base;
        $metadata['creators'] = array_map(fn($name) => ['name' => $name, 'role' => '漫画'], $names);
        $reply = Biyori\kadocomi_auto_process($pdo, $store, $id, $load($metadata), $limit);
        verify($reply['status'] === 'review_required' && $pdo->commits === 0 && $pdo->tables['works'] === [], 'unsafe or absent author no writes');
        $stored = (new Biyori\KadocomiCandidateStore($directory))->read()[0];
        verify($stored['review_required'] && $stored['review_reason'] === $reply['message'] && isset($stored['last_checked_at']), 'review persists after reread');
        $before = $loads;
        verify(Biyori\kadocomi_auto_process($pdo, $store, $id, $load($metadata), $limit)['status'] === 'skipped' && $loads === $before, 'review not automatically retried');
    }
    $reset(); $pdo = new ImportPDO(); $metadata = $base; $metadata['work']['title'] = '';
    $reply = Biyori\kadocomi_auto_process($pdo, $store, $id, $load($metadata), $limit);
    verify($reply['message'] === '取得内容の検証に失敗しました。' && $pdo->tables['works'] === [], 'registration preflight validation');
    $reset(); $pdo = new ImportPDO();
    $reply = Biyori\kadocomi_auto_process($pdo, $store, $id, function () use ($limit): array {
        $limit->check(true); throw new RuntimeException('SECRET_SENTINEL');
    }, $limit);
    verify($reply['status'] === 'error' && $limit->check()['remaining_seconds'] > 0 && count($store->read()) === 1, 'fetch error preserves candidate and interval');
    verify(!str_contains(json_encode($reply) . file_get_contents($directory . '/kadocomi_candidates.json'), 'SECRET_SENTINEL'), 'no private exception in reply/storage');
    $reset(); $pdo = new ImportPDO(); $pdo->failTable = 'episodes';
    $reply = Biyori\kadocomi_auto_process($pdo, $store, $id, $load($base), $limit);
    verify($reply['message'] === '登録処理に失敗しました。' && $pdo->rollbacks === 1 && $pdo->tables['works'] === [] && count($store->read()) === 1, 'registration error rollback and retention');
    $reset(); $pdo = new ImportPDO(); $limit->check(true); $before = $loads;
    $reply = Biyori\kadocomi_auto_process($pdo, $store, $id, $load($base), $limit);
    verify($reply['status'] === 'rate_limited' && $reply['remaining_seconds'] > 0 && $loads === $before, 'early process no HTTP');
    $otherLimit = new Biyori\KadocomiFetchLimit($directory);
    try { $otherLimit->check(true); verify(false, 'second session must wait'); }
    catch (Biyori\KadocomiRateLimited $e) { verify($e->remainingSeconds > 0, 'shared across independent instances'); }
    file_put_contents($directory . '/kadocomi_fetch.lock', (string) (microtime(true) - 31));
    verify(Biyori\kadocomi_auto_process($pdo, $store, $id, $load($base), $limit)['status'] === 'registered', 'after 30 seconds allowed');
    $reset(); $limit->check(true, 1000.25);
    verify($otherLimit->check(false, 1030.24)['remaining_seconds'] === 1, 'fractional boundary blocks before 30 seconds');
    verify($otherLimit->check(true, 1030.25)['remaining_seconds'] === 30, 'exact 30 seconds permits reservation');
    $reset(); $workers = [];
    for ($i = 0; $i < 2; $i++) {
        $process = proc_open([PHP_BINARY, '-n', __FILE__, '--reserve', $directory],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) { throw new RuntimeException('Cannot start concurrency test'); }
        fclose($pipes[0]); $workers[] = [$process, $pipes];
    }
    $outcomes = [];
    foreach ($workers as [$process, $pipes]) {
        $outcomes[] = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        verify(proc_close($process) === 0 && $stderr === '', 'concurrent limiter worker succeeded');
    }
    sort($outcomes);
    verify($outcomes === ['allowed', 'limited'], 'two simultaneous PHP processes reserve only one fetch');
    $locked = $store->autoExclusive(fn() => (new Biyori\KadocomiCandidateStore($directory))->autoExclusive(fn() => ['status' => 'incorrect']));
    verify($locked['status'] === 'busy', 'concurrent candidate lock nonblocking');
    $reset(); $before = $loads;
    verify(Biyori\kadocomi_auto_process(new ImportPDO(), $store, 'KC_999_S', $load($base), $limit)['status'] === 'skipped' && $loads === $before, 'cannot process URL absent from storage');

    // Run the real controller with substituted bootstrap/db; no config.php or network.
    $source = file_get_contents(dirname(__DIR__) . '/admin/kadocomi_candidate_auto.php');
    $source = str_replace("require __DIR__ . '/includes/bootstrap.php';", '', $source);
    $source = str_replace("dirname(__DIR__)", var_export(dirname(__DIR__), true), $source);
    $source = str_replace('\\Biyori\\db()', '\\import_test_db()', $source);
    $source = str_replace('new \\Biyori\\KadocomiCandidateStore()', 'new \\Biyori\\KadocomiCandidateStore(' . var_export($directory, true) . ')', $source);
    $controller = function () use ($source): array { ob_start(); eval(substr($source, 5)); return json_decode(ob_get_clean(), true); };
    $_SERVER['REMOTE_USER'] = 'test-admin'; $_SERVER['REQUEST_METHOD'] = 'GET';
    $before = $GLOBALS['import_test_db_calls'];
    verify($controller()['ok'] === false && http_response_code() === 405, 'GET rejected');
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'process', 'csrf_token' => 'bad'];
    verify($controller()['ok'] === false && http_response_code() === 403, 'CSRF rejected');
    unset($_SERVER['REMOTE_USER'], $_SERVER['PHP_AUTH_USER']);
    verify($controller()['ok'] === false && http_response_code() === 401, 'authentication required');
    $_SERVER['PHP_AUTH_USER'] = 'unverified';
    verify($controller()['ok'] === false && http_response_code() === 401, 'unverified authorization username is not authentication');
    unset($_SERVER['PHP_AUTH_USER']);
    $_SERVER['REMOTE_USER'] = 'test-admin'; $_POST = ['action' => 'stop', 'csrf_token' => Biyori\csrf_token(), 'run' => 'run-token'];
    $_SESSION['kadocomi_auto'] = ['run' => 'run-token', 'ids' => [$id]];
    verify($controller()['status'] === 'stopped' && !isset($_SESSION['kadocomi_auto']), 'stop clears server queue');
    $_POST['action'] = 'process';
    verify($controller()['ok'] === false && $GLOBALS['import_test_db_calls'] === $before, 'stopped run cannot process');
    $reset();
    $registeredCandidate = $candidate; $registeredCandidate['external_work_id'] = 'KC_2_S'; $registeredCandidate['url'] = 'https://comic-walker.com/detail/KC_2_S';
    $reviewCandidate = $candidate; $reviewCandidate['external_work_id'] = 'KC_3_S'; $reviewCandidate['url'] = 'https://comic-walker.com/detail/KC_3_S'; $reviewCandidate['review_required'] = true;
    file_put_contents($directory . '/kadocomi_candidates.json', json_encode(['version' => 1, 'candidates' => [$candidate, $registeredCandidate, $reviewCandidate]]));
    $GLOBALS['import_test_pdo'] = new AutoPDO();
    $GLOBALS['import_test_pdo']->tables['work_sources'][] = ['service_id' => '1', 'external_work_id' => 'KC_2_S', 'work_id' => '9'];
    $_POST = ['action' => 'start', 'csrf_token' => Biyori\csrf_token()];
    $started = $controller();
    verify($started['status'] === 'started' && $started['ids'] === [$id], 'start includes only stored unregistered nonreview candidates');
    $secondStart = $controller();
    verify($secondStart['run'] !== $started['run'], 'another tab invalidates earlier run');
    $_POST += ['run' => $started['run']]; $_POST['action'] = 'process';
    verify($controller()['ok'] === false, 'superseded tab rejected');
    $_POST['run'] = $secondStart['run'];
    $GLOBALS['import_test_pdo']->tables['work_sources'][] = ['service_id' => '1', 'external_work_id' => $id, 'work_id' => '10'];
    verify($controller()['status'] === 'skipped', 'registration between start and process skips HTTP');
    verify($controller()['status'] === 'done', 'processed queue advances and ends');
    echo $manualReport . "PASS: automatic import; $checks cumulative checks (no real DB or HTTP).\n";
} finally {
    foreach (glob($directory . '/*') as $path) { unlink($path); }
    unlink($directory . '/.htaccess'); rmdir($directory);
}
