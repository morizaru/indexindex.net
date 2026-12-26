<?php
declare(strict_types=1);

namespace Biyori {
    // Fault injection affects storage only; all normal operations use real local files.
    function rename(string $from, string $to): bool {
        return !($GLOBALS['failCandidateRename'] ?? false) && \rename($from, $to);
    }
    function fwrite($stream, string $data): int|false {
        if ($GLOBALS['failCandidateWrite'] ?? false) { return false; }
        return \fwrite($stream, $data, ($GLOBALS['shortCandidateWrite'] ?? false) ? 7 : strlen($data));
    }
    function json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false {
        if ($GLOBALS['failCandidateEncode'] ?? false) { throw new \JsonException('ENCODE_SENTINEL'); }
        return \json_encode($value, $flags, $depth);
    }
    function file_get_contents(string $path, bool $include = false, $context = null, int $offset = 0, ?int $length = null): string|false {
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $path)) {
            $GLOBALS['httpCalls']++; throw new \RuntimeException('NETWORK_FORBIDDEN');
        }
        return \file_get_contents($path, $include, $context, $offset, $length);
    }
    function curl_init(?string $url = null): never {
        $GLOBALS['httpCalls']++; throw new \RuntimeException('NETWORK_FORBIDDEN');
    }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    require __DIR__ . '/kadocomi_candidates_test.php';
    require_once dirname(__DIR__) . '/app/kadocomi_candidate_storage.php';
    $storageChecksStart = $checks;
    $httpCalls = 0;
    $candidateTestDir = sys_get_temp_dir() . '/biyori-candidates-' . bin2hex(random_bytes(8));
    if (!mkdir($candidateTestDir, 0700)) { throw new RuntimeException('Cannot create isolated test directory'); }
    copy(dirname(__DIR__) . '/storage/.htaccess', $candidateTestDir . '/.htaccess');
    $path = $candidateTestDir . '/kadocomi_candidates.json';
    $store = new \Biyori\KadocomiCandidateStore($candidateTestDir);
    function storage_error(callable $operation, string $message): void {
        try { $operation(); candidate_check(false, $message); }
        catch (\Biyori\KadocomiCandidateStorageError $error) {
            candidate_check(!str_contains($error->getMessage(), 'SENTINEL'), $message);
        }
    }
    try {
        $fixturePDO = new CandidatePDO();
        candidate_check($store->read() === [] && !file_exists($path), 'missing JSON reads empty without creating JSON');
        $_POST = []; $_GET = []; $_SERVER['REQUEST_METHOD'] = 'GET';
        $beforeDbCalls = $dbCalls;
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, '未登録候補：0件') && !file_exists($path) && $dbCalls === $beforeDbCalls, 'missing JSON page shows empty list without DB or JSON creation');
        candidate_check($store->add($fixturePDO, $first)['state'] === 'registered' && !file_exists($path), 'registered DB work never added');
        $shortCandidateWrite = true;
        candidate_check($store->add($fixturePDO, $second . '/episodes/ABC')['state'] === 'added', 'unregistered episode URL added through short writes');
        $shortCandidateWrite = false;
        $saved = file_get_contents($path);
        $json = json_decode($saved, true, 32, JSON_THROW_ON_ERROR);
        candidate_check($json['version'] === 1 && $json['candidates'][0]['external_work_id'] === 'KC_019979_S' && $json['candidates'][0]['url'] === $second, 'versioned JSON contains normalized URL and ID');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $json['candidates'][0]['added_at'], new DateTimeZone('Asia/Tokyo'));
        candidate_check($date !== false && abs($date->getTimestamp() - time()) < 5, 'added_at uses Japan time');
        candidate_check($store->add($fixturePDO, 'http://comic-walker.com/detail/KC_019979_S/')['state'] === 'duplicate' && file_get_contents($path) === $saved, 'same external ID not duplicated or timestamp rewritten');
        foreach (['https://example.com/detail/KC_1_S', 'javascript:alert(1)', "$first\n$second"] as $bad) {
            try { $store->add($fixturePDO, $bad); candidate_check(false, 'invalid add rejected'); }
            catch (\Biyori\KadocomiError) { candidate_check(file_get_contents($path) === $saved, 'invalid add leaves JSON unchanged'); }
        }
        foreach (['failCandidateEncode', 'failCandidateWrite', 'failCandidateRename'] as $flag) {
            $GLOBALS[$flag] = true;
            storage_error(fn() => $store->add($fixturePDO, $base . 'KC_222_S'), $flag . ' rejected');
            $GLOBALS[$flag] = false;
            candidate_check(file_get_contents($path) === $saved && glob($candidateTestDir . '/.kadocomi-candidates-*') === [], $flag . ' preserves old file and removes only temp files');
        }
        $failCandidateRename = true;
        storage_error(fn() => $store->remove('KC_019979_S'), 'failed removal replacement rejected');
        $failCandidateRename = false;
        candidate_check(file_get_contents($path) === $saved, 'failed removal preserves original');
        $invalidEntry = $json['candidates'][0]; $invalidEntry['url'] = 'https://example.com/';
        $invalidId = $json['candidates'][0]; $invalidId['external_work_id'] = 'KC_123_S';
        $invalidDate = $json['candidates'][0]; $invalidDate['added_at'] = '2026-02-30 12:00:00';
        $corruptions = ['{broken', 'null', '{}', '{"version":2,"candidates":[]}', '{"version":1,"candidates":{}}',
            json_encode(['version' => 1, 'candidates' => [$invalidEntry]]), json_encode(['version' => 1, 'candidates' => [$invalidId]]),
            json_encode(['version' => 1, 'candidates' => [$invalidDate]]), json_encode(['version' => 1, 'candidates' => [$json['candidates'][0], $json['candidates'][0]]])];
        foreach ($corruptions as $corrupt) {
            file_put_contents($path, $corrupt);
            storage_error(fn() => $store->read(), 'corrupt/schema-invalid JSON not read');
            storage_error(fn() => $store->add($fixturePDO, $second), 'corrupt JSON blocks add');
            storage_error(fn() => $store->remove('KC_019979_S'), 'corrupt JSON blocks remove');
            candidate_check(file_get_contents($path) === $corrupt, 'corrupt bytes preserved');
        }
        file_put_contents($path, " \r\n");
        candidate_check($store->read() === [], 'empty file reads empty');
        candidate_check($store->add($fixturePDO, $second)['state'] === 'added', 'empty file accepts first candidate');
        candidate_check($store->remove('KC_019979_S') && $store->read() === [], 'single candidate removed');
        candidate_check(!$store->remove('KC_019979_S'), 'missing candidate removal is idempotent');
        $full = [];
        for ($i = 1; $i <= \Biyori\KADOCOMI_CANDIDATE_LIMIT; $i++) {
            $full[] = ['external_work_id' => 'KC_' . $i . '_S', 'url' => $base . 'KC_' . $i . '_S', 'added_at' => '2026-09-11 16:30:00'];
        }
        file_put_contents($path, json_encode(['version' => 1, 'candidates' => $full]));
        $before = file_get_contents($path);
        try { $store->add($fixturePDO, $second); candidate_check(false, '5001st candidate rejected'); }
        catch (\Biyori\KadocomiError $error) { candidate_check($error->getMessage() === '候補リストの上限に達しています。' && file_get_contents($path) === $before, 'capacity error without changes'); }
        $pdo = new CandidatePDO();
        $matches = \Biyori\kadocomi_candidate_matches($pdo, array_column($store->read(), 'url', 'external_work_id'));
        candidate_check(count($pdo->queries) === 11 && count($matches['unregistered']) === 5000, '5000 candidates use service query plus ten batches');
        candidate_check($store->remove('KC_5000_S') && $store->add($fixturePDO, $second)['state'] === 'added' && count($store->read()) === 5000, 'freed capacity reusable');

        file_put_contents($path, $saved);
        $_SESSION = ['csrf_token' => str_repeat('a', 64)]; $_POST = []; $_GET = []; $_SERVER['REQUEST_METHOD'] = 'GET';
        foreach ([500, 499, 0] as $eligibleCount) {
            $batch = array_slice($full, 0, 500);
            foreach ($batch as $i => &$candidate) {
                if ($i >= $eligibleCount) { $candidate['review_required'] = true; }
            }
            unset($candidate);
            file_put_contents($path, json_encode(['version' => 1, 'candidates' => $batch]));
            [$batchHtml] = candidate_render('kadocomi_candidates.php');
            candidate_check(str_contains($batchHtml, 'data-auto-count="target">' . $eligibleCount . '</span>'), 'initial eligible count ' . $eligibleCount);
            candidate_check(str_contains($batchHtml, 'data-auto-start' . ($eligibleCount === 0 ? ' disabled' : '') . '>'), 'initial start availability ' . $eligibleCount);
            candidate_check(substr_count($batchHtml, 'data-candidate-status>未登録</td>') === $eligibleCount, 'normal list rows equal auto target');
            candidate_check(str_contains($batchHtml, 'data-auto-stop disabled>'), 'stop initially disabled');
        }
        file_put_contents($path, $saved);
        $legacy = $store->read();
        $legacyMatches = \Biyori\kadocomi_candidate_matches($fixturePDO, array_column($legacy, 'url', 'external_work_id'));
        candidate_check(\Biyori\kadocomi_auto_candidate_ids($legacy, $legacyMatches['unregistered']) === ['KC_019979_S'], 'missing review flag eligible');
        $legacy[0]['review_required'] = false;
        candidate_check(\Biyori\kadocomi_auto_candidate_ids($legacy, $legacyMatches['unregistered']) === ['KC_019979_S'], 'false review flag eligible');
        $legacy[0]['review_required'] = true;
        candidate_check(\Biyori\kadocomi_auto_candidate_ids($legacy, $legacyMatches['unregistered']) === [], 'true review flag excluded');
        candidate_check(\Biyori\kadocomi_auto_candidate_ids($store->read(), []) === [], 'registered candidate excluded without review flag');
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, '未登録候補：1件') && str_contains($html, '<dt>候補JSON総件数</dt><dd>1件') && str_contains($html, '<dt>DB登録済みのため非表示</dt><dd>0件'), 'GET renders saved candidate counts');
        candidate_check(str_contains($html, 'kadocomi_import.php?url=' . rawurlencode($second)) && str_contains($html, '>手動取込</a>') && str_contains($html, '候補から削除') && str_contains($html, $json['candidates'][0]['added_at']), 'list contains encoded import link, removal, timestamp');
        $store->markReview('KC_019979_S', '作者名に「・」があります。');
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, '要確認：作者名に「・」があります。') && str_contains($html, '<dt>要確認</dt><dd>1件') && str_contains($html, '>手動取込</a>'), 'persisted review has reason, count and manual link');
        file_put_contents($path, $saved);
        candidate_check(str_contains($html, '<meta name="robots" content="noindex, nofollow">'), 'admin meta policy retained');
        $fixturePDO->sources[] = ['service_id' => '8', 'external_work_id' => 'KC_019979_S', 'work_id' => '99'];
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, '未登録候補：0件') && str_contains($html, '<dt>DB登録済みのため非表示</dt><dd>1件') && !str_contains($html, '>手動取込</a>'), 'next GET hides newly registered work');
        candidate_check(file_get_contents($path) === $saved, 'DB registration does not remove JSON history');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'add', 'kadocomi_url' => $second, 'csrf_token' => $_SESSION['csrf_token']];
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, 'この作品はすでにDBへ登録されています。') && str_contains($html, 'work_edit.php?work_id=99') && file_get_contents($path) === $saved, 'registered POST supplies edit link without storage change');
        $fixturePDO = new CandidatePDO();
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, 'この作品はすでに候補リストにあります。') && file_get_contents($path) === $saved, 'duplicate notice');
        foreach (['add', 'remove'] as $action) {
            $_POST = ['action' => $action, 'kadocomi_url' => $base . 'KC_222_S', 'external_work_id' => 'KC_019979_S', 'csrf_token' => 'bad'];
            [$html] = candidate_render('kadocomi_candidates.php');
            candidate_check(str_contains($html, 'CSRF確認失敗') && file_get_contents($path) === $saved, 'bad CSRF blocks ' . $action);
        }
        $_POST = ['action' => 'add', 'kadocomi_url' => '"><script>BAD</script>', 'csrf_token' => $_SESSION['csrf_token']];
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(!str_contains($html, '<script>BAD') && str_contains($html, '&lt;script&gt;BAD') && file_get_contents($path) === $saved, 'bad URL escaped and not stored');
        $_POST['kadocomi_url'] = $base . 'KC_222_S/episodes/ABC';
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, '候補に追加しました。') && count($store->read()) === 2, 'valid POST persists candidate');
        $_POST = ['action' => 'remove', 'external_work_id' => 'KC_222_S', 'csrf_token' => $_SESSION['csrf_token']];
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, '候補から削除しました。') && count($store->read()) === 1, 'valid POST removes only selected candidate');
        $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['action' => 'remove', 'external_work_id' => 'KC_019979_S']; $_POST = [];
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(count($store->read()) === 1, 'GET cannot remove');
        $before = file_get_contents($path); $fixturePDO->fail = true;
        [$html, $status] = candidate_render('kadocomi_candidates.php');
        candidate_check($status === 503 && !str_contains($html, 'SECRET_DB_SENTINEL') && !str_contains($html, '未登録候補：') && file_get_contents($path) === $before, 'DB failure hides unknown results without deleting history');
        $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'add', 'kadocomi_url' => $base . 'KC_222_S', 'csrf_token' => $_SESSION['csrf_token']];
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(file_get_contents($path) === $before, 'DB check failure prevents adding');
        file_put_contents($path, '{broken');
        [$html] = candidate_render('kadocomi_candidates.php');
        candidate_check(str_contains($html, '候補データを読み込めませんでした。') && file_get_contents($path) === '{broken', 'corrupt JSON page does not repair or clear');
        candidate_check($httpCalls === 0, 'all candidate GET/add/remove operations made zero HTTP calls');

        // Separate PHP processes exercise the actual flock/rename path, not mocks.
        file_put_contents($path, '{"version":1,"candidates":[]}');
        $worker = <<<'PHP'
require $argv[1] . '/app/kadocomi_candidate_storage.php';
class WorkerPDO extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new WorkerStatement(str_contains($query, 'FROM services')); }
}
class WorkerStatement extends PDOStatement {
    public function __construct(private bool $service) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->service ? [['id' => '8']] : []; }
}
$store = new Biyori\KadocomiCandidateStore($argv[2]);
for ($i = 0; $i < 12; $i++) { $store->add(new WorkerPDO(), 'https://comic-walker.com/detail/KC_' . ($argv[3] * 100 + $i) . '_S'); }
$store->add(new WorkerPDO(), 'https://comic-walker.com/detail/KC_99999_S');
PHP;
        $workers = [];
        for ($n = 1; $n <= 3; $n++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker, dirname(__DIR__), $candidateTestDir, (string) $n], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) { throw new RuntimeException('Cannot start concurrency test'); }
            fclose($pipes[0]); $workers[] = [$process, $pipes];
        }
        foreach ($workers as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            candidate_check(proc_close($process) === 0 && $stderr === '', 'concurrent worker succeeds: ' . $output . $stderr);
        }
        candidate_check(count($store->read()) === 37, 'concurrent adds lose no updates and deduplicate common ID');
        unlink($candidateTestDir . '/.htaccess');
        storage_error(fn() => $store->read(), 'missing denial file blocks storage use');
        echo 'PASS: ' . ($checks - $storageChecksStart) . ' storage checks (isolated files; no DB/HTTP access)' . PHP_EOL;
    } finally {
        // Only files in the randomly generated test directory are removed.
        foreach (new DirectoryIterator($candidateTestDir) as $file) {
            if (!$file->isDot() && $file->isFile()) { unlink($file->getPathname()); }
        }
        rmdir($candidateTestDir);
    }
}
