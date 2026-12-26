<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/kadocomi_auto_import.php';
header('Content-Type: application/json; charset=UTF-8');

// Admin pages are protected by web-server authentication. Fail closed if absent.
$response = ['ok' => false, 'status' => 'error', 'message' => '処理を受け付けられませんでした。'];
// PHP_AUTH_USER alone can come from unverified Authorization credentials.
if (!is_string($_SERVER['REMOTE_USER'] ?? null) || $_SERVER['REMOTE_USER'] === '') {
    http_response_code(401);
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); http_response_code(405);
} elseif (!\Biyori\csrf_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
} else {
    try {
        $action = $_POST['action'] ?? null;
        if ($action === 'start') {
            $store = new \Biyori\KadocomiCandidateStore();
            $entries = $store->read();
            $matches = \Biyori\kadocomi_candidate_matches(\Biyori\db(), array_column($entries, 'url', 'external_work_id'));
            $ids = \Biyori\kadocomi_auto_candidate_ids($entries, $matches['unregistered']);
            // One run per session: starting another tab invalidates its predecessor.
            $run = bin2hex(random_bytes(24));
            $_SESSION['kadocomi_auto'] = ['run' => $run, 'ids' => $ids];
            $response = ['ok' => true, 'status' => 'started', 'run' => $run, 'ids' => $ids];
        } elseif (in_array($action, ['process', 'stop'], true)) {
            $run = $_POST['run'] ?? null;
            if (!is_string($run) || !hash_equals($_SESSION['kadocomi_auto']['run'] ?? '', $run) || $run === '') {
                throw new \RuntimeException();
            }
            if ($action === 'stop') {
                unset($_SESSION['kadocomi_auto']);
                $response = ['ok' => true, 'status' => 'stopped'];
            } else {
                $id = $_SESSION['kadocomi_auto']['ids'][0] ?? null;
                if ($id === null) { $response = ['ok' => true, 'status' => 'done']; }
                else {
                    $response = \Biyori\kadocomi_auto_process(\Biyori\db(), new \Biyori\KadocomiCandidateStore(), $id);
                    $response['ok'] = true;
                    if (!in_array($response['status'], ['rate_limited', 'busy'], true)) { array_shift($_SESSION['kadocomi_auto']['ids']); }
                }
            }
        } else { http_response_code(400); }
    } catch (Throwable) {
        http_response_code(503);
        $response = ['ok' => false, 'status' => 'error', 'message' => '処理状態を確認できませんでした。停止してページを再読み込みしてください。'];
    }
}
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
