<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/kadocomi_candidate_storage.php';

$pageTitle = 'カドコミ未登録候補';
$input = is_string($_POST['kadocomi_url'] ?? null) ? $_POST['kadocomi_url'] : '';
$errors = []; $notice = null; $existingId = null; $result = null; $candidates = [];
try {
    $store = new \Biyori\KadocomiCandidateStore();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!\Biyori\csrf_valid($_POST['csrf_token'] ?? null)) {
            throw new \Biyori\KadocomiError('CSRF確認失敗：ページを再読み込みして、もう一度送信してください。');
        }
        $action = $_POST['action'] ?? null;
        if ($action === 'add') {
            // Reject invalid input before connecting to the DB.
            $url = \Biyori\kadocomi_normalize_url($input);
            $added = $store->add(\Biyori\db(), $url);
            if ($added['state'] === 'registered') {
                $notice = 'この作品はすでにDBへ登録されています。';
                $existingId = $added['work_id'];
            } elseif ($added['state'] === 'duplicate') {
                $notice = 'この作品はすでに候補リストにあります。';
            } else {
                $notice = '候補に追加しました。';
                $input = '';
            }
        } elseif ($action === 'remove') {
            $id = is_string($_POST['external_work_id'] ?? null) ? $_POST['external_work_id'] : '';
            $notice = $store->remove($id) ? '候補から削除しました。' : '指定された候補は候補リストにありません。';
        } else {
            throw new \Biyori\KadocomiError('送信操作を確認できません。ページを再読み込みしてください。');
        }
    }
} catch (\Biyori\KadocomiError | \Biyori\KadocomiCandidateStorageError $exception) {
    $errors[] = $exception->getMessage();
} catch (Throwable) {
    http_response_code(503);
    $errors[] = '候補の操作を完了できませんでした。時間をおいて再度確認してください。';
    error_log('WEBまんが日和: カドコミ候補の操作に失敗しました。');
}
// Every page view checks the DB anew. Registration never removes JSON history.
if (isset($store)) {
    try {
        $candidates = $store->read();
        $candidateById = array_column($candidates, null, 'external_work_id');
        $works = array_column($candidates, 'url', 'external_work_id');
        $result = $works === [] ? ['registered' => [], 'unregistered' => []]
            : \Biyori\kadocomi_candidate_matches(\Biyori\db(), $works);
    } catch (\Biyori\KadocomiError | \Biyori\KadocomiCandidateStorageError $exception) {
        $errors[] = $exception->getMessage();
    } catch (Throwable) {
        http_response_code(503);
        $errors[] = '登録状態を確認できませんでした。時間をおいて再度確認してください。';
        error_log('WEBまんが日和: カドコミ候補の一覧取得に失敗しました。');
    }
}
require __DIR__ . '/includes/admin_header.php';
?>
<section class="panel kadocomi-panel">
    <h1><?= \Biyori\e($pageTitle) ?></h1>
    <p>カドコミ作品URLを候補として保存し、DB未登録作品を取込画面へ送ります。</p>
    <?php foreach (array_unique($errors) as $error): ?><div class="notice notice-error" role="alert"><?= \Biyori\e($error) ?></div><?php endforeach; ?>
    <?php if ($notice !== null): ?><div class="notice notice-success" role="status"><?= \Biyori\e($notice) ?>
        <?php if ($existingId !== null): ?><a href="<?= \Biyori\e(\Biyori\url('admin/work_edit.php?' . http_build_query(['work_id' => $existingId], '', '&', PHP_QUERY_RFC3986))) ?>">登録済み作品を編集</a><?php endif; ?>
    </div><?php endif; ?>
    <form method="post" action="<?= \Biyori\e(\Biyori\url('admin/kadocomi_candidates.php')) ?>">
        <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-field">
            <label for="kadocomi-url">カドコミ作品URL</label>
            <input id="kadocomi-url" name="kadocomi_url" type="url" required maxlength="2048" value="<?= \Biyori\e($input) ?>" aria-describedby="candidate-help">
            <p class="form-help" id="candidate-help">1回に1URL。エピソードURLも作品URLに変換します。候補は最大<?= \Biyori\KADOCOMI_CANDIDATE_LIMIT ?>件まで保存できます。ここでは作品情報を取得しません。</p>
        </div>
        <button type="submit" class="button">候補に追加</button>
    </form>
</section>
<?php if ($result !== null):
    $autoCandidateCount = count(\Biyori\kadocomi_auto_candidate_ids($candidates, $result['unregistered']));
?>
<section class="panel kadocomi-panel" data-kadocomi-auto
    data-auto-target="<?= $autoCandidateCount ?>"
    data-endpoint="<?= \Biyori\e(\Biyori\url('admin/kadocomi_candidate_auto.php')) ?>"
    data-csrf="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
    <h2>連続自動取込</h2>
    <p>保存済みの未登録候補を1件ずつ取り込みます。要確認候補は手動取込をご利用ください。再読み込みでは自動再開しません。</p>
    <button type="button" class="button" data-auto-start<?= $autoCandidateCount === 0 ? ' disabled' : '' ?>>連続取込開始</button>
    <button type="button" class="button button-secondary" data-auto-stop disabled>停止</button>
    <noscript><p>連続取込にはJavaScriptが必要です。</p></noscript>
    <p role="status" data-auto-status>待機中</p>
    <dl class="work-meta">
        <?php foreach (['target' => '対象候補数', 'processed' => '処理済み', 'registered' => '自動登録成功', 'review' => '要確認', 'skipped' => 'スキップ', 'errors' => 'エラー'] as $key => $label): ?>
        <dt><?= \Biyori\e($label) ?></dt><dd><span data-auto-count="<?= \Biyori\e($key) ?>"><?= $key === 'target' ? $autoCandidateCount : 0 ?></span>件</dd>
        <?php endforeach; ?>
        <dt>現在処理中の作品ID</dt><dd data-auto-current>—</dd>
        <dt>次の取得まで</dt><dd><span data-auto-remaining>0</span>秒</dd>
    </dl>
    <p>一覧の件数はページ表示時の値です。完了後は再読み込みで最新の登録状態を確認できます。</p>
    <ol data-auto-log aria-label="取込結果"></ol>
</section>
<section class="panel kadocomi-panel" aria-labelledby="candidate-result">
    <h2 id="candidate-result">候補一覧</h2>
    <p class="notice notice-success status" role="status">未登録候補：<?= count($result['unregistered']) ?>件</p>
    <dl class="work-meta">
        <dt>候補JSON総件数</dt><dd><?= count($candidates) ?>件</dd>
        <dt>DB登録済みのため非表示</dt><dd><?= count($result['registered']) ?>件</dd>
        <dt>未登録候補</dt><dd><?= count($result['unregistered']) ?>件</dd>
        <dt>要確認</dt><dd><?= count(array_filter($result['unregistered'], static fn(array $entry): bool => ($candidateById[$entry['id']]['review_required'] ?? false) === true)) ?>件</dd>
    </dl>
    <p class="form-help">登録済みの作品は一覧から除外します。保存した候補は、登録後も候補JSONに残ります。追加日時は日本時間です。</p>
    <?php if ($result['unregistered'] === []): ?><p>未登録候補はありません。</p><?php else: ?>
    <div class="kadocomi-table-wrap" tabindex="0" role="region" aria-label="未登録候補の表（横スクロール可能）">
        <table class="kadocomi-table"><thead><tr><th scope="col">No.</th><th scope="col">作品ID</th><th scope="col">作品URL</th><th scope="col">追加日時</th><th scope="col">状態</th><th scope="col">取込</th><th scope="col">削除</th></tr></thead><tbody>
        <?php foreach ($result['unregistered'] as $index => $entry): ?>
            <tr data-candidate-id="<?= \Biyori\e($entry['id']) ?>">
                <td><?= $index + 1 ?></td><td><?= \Biyori\e($entry['id']) ?></td><td><?= \Biyori\e($entry['url']) ?></td>
                <td><?= \Biyori\e($candidateById[$entry['id']]['added_at']) ?></td><td data-candidate-status><?php if (($candidateById[$entry['id']]['review_required'] ?? false) === true): ?>要確認：<?= \Biyori\e(is_string($candidateById[$entry['id']]['review_reason'] ?? null) ? $candidateById[$entry['id']]['review_reason'] : '手動で確認してください。') ?><?php else: ?>未登録<?php endif; ?></td>
                <td><a class="button" href="<?= \Biyori\e(\Biyori\url('admin/kadocomi_import.php?' . http_build_query(['url' => $entry['url']], '', '&', PHP_QUERY_RFC3986))) ?>">手動取込</a></td>
                <td><form method="post" action="<?= \Biyori\e(\Biyori\url('admin/kadocomi_candidates.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
                    <input type="hidden" name="action" value="remove">
                    <input type="hidden" name="external_work_id" value="<?= \Biyori\e($entry['id']) ?>">
                    <button type="submit" class="button button-secondary">候補から削除</button>
                </form></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
