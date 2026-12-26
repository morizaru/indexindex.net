<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/kadocomi_update.php';

$pageTitle = 'カドコミURL取込テスト';
$input = is_string($_POST['kadocomi_url'] ?? null) ? $_POST['kadocomi_url'] : '';
$result = null; $fetch = null; $error = null; $existingId = null; $canRegister = false; $registrationWarnings = [];
$updateView = null;
$posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
// GET only prefills a validated URL; fetching remains behind POST + CSRF below.
if (!$posted && is_string($_GET['url'] ?? null)) {
    try {
        $input = \Biyori\kadocomi_normalize_url($_GET['url']);
    } catch (\Biyori\KadocomiError) {
        $input = '';
    }
}
$action = $posted ? ($_POST['action'] ?? 'fetch') : 'preview';
$ticket = $posted ? ($_POST['preview_ticket'] ?? null) : ($_GET['preview'] ?? null);
if ($posted && !\Biyori\csrf_valid($_POST['csrf_token'] ?? null)) {
    $error = 'CSRF確認失敗：ページを再読み込みして、もう一度送信してください。';
} elseif ($posted && $action === 'fetch') {
    try {
        $normalized = \Biyori\kadocomi_normalize_url($input);
        $fetch = \Biyori\kadocomi_fetch_page($normalized);
        $result = \Biyori\kadocomi_parse_work($fetch['html'], $normalized);
        $ticket = \Biyori\kadocomi_preview_store($result, $fetch);
        header('Location: ' . \Biyori\url('admin/kadocomi_import.php?preview=' . $ticket), true, 303);
        exit;
    } catch (\Biyori\KadocomiError | \Biyori\KadocomiRateLimited $exception) { $error = $exception->getMessage(); }
    catch (Throwable) { $error = '取得・解析処理を完了できませんでした。サーバー環境とページ構造を確認してください。'; }
} elseif (($posted && in_array($action, ['register', 'update'], true)) || (!$posted && $ticket !== null)) {
    try {
        $entry = \Biyori\kadocomi_preview_read($ticket);
        $result = $entry['result']; $fetch = $entry['fetch']; $input = $result['work']['url'];
        $existingId = $entry['work_id'];
        if ($posted && $action === 'update') {
            if (!isset($entry['update_baseline']) || ($entry['update_done'] ?? false) || $entry['work_id'] !== null) {
                throw new \Biyori\KadocomiError('更新用の取得候補を確認できません。再取得して確認してください。');
            }
            $existingId = (string) $entry['update_baseline']['work']['id'];
            $workId = \Biyori\kadocomi_update(\Biyori\db(), $ticket, $_POST['groups'] ?? []);
            header('Location: ' . \Biyori\url('admin/work_edit.php?work_id=' . $workId), true, 303);
            exit;
        }
        if ($posted) {
            // Validate the ticket before requesting a DB connection. Do not read posted metadata.
            if ($existingId !== null) { throw new \Biyori\KadocomiAlreadyRegistered($existingId); }
            $workId = \Biyori\kadocomi_register_preview(\Biyori\db(), $ticket);
            header('Location: ' . \Biyori\url('admin/work_edit.php?work_id=' . $workId), true, 303);
            exit;
        }
        if ($existingId === null) {
            $pdo = \Biyori\db();
            $serviceId = \Biyori\kadocomi_service_id($pdo);
            $existingId = \Biyori\kadocomi_existing_work($pdo, $serviceId, $result['work']['id']);
            if ($existingId === null) {
                $data = \Biyori\kadocomi_registration_data($result, $serviceId, \Biyori\registration_context($pdo));
                $registrationWarnings = $data['warnings'];
                $canRegister = true;
            }
        }
        if ($existingId !== null && $entry['work_id'] === null) {
            $updateView = \Biyori\kadocomi_update_preview(\Biyori\db(), $ticket);
        }
    } catch (\Biyori\KadocomiUpdateConflict $exception) { $error = $exception->getMessage(); }
    catch (\Biyori\KadocomiAlreadyRegistered $exception) { $existingId = $exception->workId; }
    catch (\Biyori\KadocomiError $exception) { $error = $exception->getMessage(); }
    catch (Throwable) { $error = '登録・更新に必要な情報の確認または保存に失敗しました。時間をおいて再度確認してください。'; }
} elseif ($posted) {
    $error = '送信操作を確認できません。ページを再読み込みしてください。';
}
function kadocomi_display(mixed $value): string
{
    if (is_array($value)) { $value = implode('、', $value); }
    if (is_bool($value)) { return $value ? 'はい' : 'いいえ'; }
    return \Biyori\e(is_string($value) && $value !== '' ? $value : '未取得');
}
require __DIR__ . '/includes/admin_header.php';
?>
<section class="panel kadocomi-panel">
    <h1><?= \Biyori\e($pageTitle) ?></h1>
    <p>作品URLを1件入力し、取得候補を確認して、新規登録または登録済み作品の差分更新を行います。</p>
    <p class="form-help">作品情報のみを取得します。利用規約上のメタ情報の取得・再利用許諾は未確認です。</p>
    <?php if ($error !== null): ?><div class="notice notice-error" role="alert"><p>処理を完了できませんでした。</p><p><?= \Biyori\e($error) ?></p></div><?php endif; ?>
    <form method="post" action="<?= \Biyori\e(\Biyori\url('admin/kadocomi_import.php')) ?>">
        <input type="hidden" name="action" value="fetch">
        <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
        <div class="form-field">
            <label for="kadocomi-url">カドコミ作品URL（必須）</label>
            <input id="kadocomi-url" name="kadocomi_url" type="url" required maxlength="2048" value="<?= \Biyori\e($input) ?>" placeholder="https://comic-walker.com/detail/KC_019793_S/" aria-describedby="kadocomi-help">
            <p class="form-help" id="kadocomi-help">comic-walker.comのみ対応。エピソードURLも作品URLに変換します。取得の間隔は30秒以上あけてください。</p>
        </div>
        <button type="submit" class="button">取得</button>
    </form>
</section>
<?php if ($result !== null): ?>
<section class="panel kadocomi-panel">
    <h2>1. 作品情報</h2>
    <dl class="work-meta">
        <?php foreach (['title' => '作品名', 'id' => '作品ID', 'url' => '作品URL', 'description' => 'あらすじ', 'label' => 'レーベル', 'next_update' => '次回更新予定日', 'thumbnail_url' => 'サムネイルURL', 'tags' => 'タグ'] as $key => $label): ?>
            <dt><?= \Biyori\e($label) ?></dt><dd class="preserve-lines"><?= kadocomi_display($result['work'][$key]) ?></dd>
        <?php endforeach; ?>
    </dl>
    <p class="form-help">サムネイルはURL表示のみで、画像を読み込みません。</p>
</section>
<section class="panel kadocomi-panel">
    <h2>2. 作者情報</h2>
    <?php if ($result['creators'] === []): ?><p>未取得</p><?php else: ?>
    <div class="kadocomi-table-wrap" tabindex="0" role="region" aria-label="作者情報の表（横スクロール可能）">
        <table class="kadocomi-table"><thead><tr><th scope="col">役割</th><th scope="col">作者名</th></tr></thead><tbody>
        <?php foreach ($result['creators'] as $creator): ?><tr><td><?= kadocomi_display($creator['role']) ?></td><td><?= kadocomi_display($creator['name']) ?></td></tr><?php endforeach; ?>
        </tbody></table>
    </div>
    <?php endif; ?>
</section>
<section class="panel kadocomi-panel">
    <h2>3. エピソード情報</h2>
    <?php if ($result['episodes'] === []): ?><p>未取得</p><?php else: ?>
    <p class="form-help">取得候補 <?= count($result['episodes']) ?> 件。表は横にスクロールできます。</p>
    <div class="kadocomi-table-wrap" tabindex="0" role="region" aria-label="エピソード情報の表（横スクロール可能）">
        <table class="kadocomi-table kadocomi-episodes"><thead><tr>
            <?php foreach (['エピソードID', 'タイトル', '話数', '公開日（候補）', '公開終了日時', '無料判定', '最新話', '第1話', 'URL'] as $label): ?><th scope="col"><?= \Biyori\e($label) ?></th><?php endforeach; ?>
        </tr></thead><tbody>
        <?php foreach ($result['episodes'] as $episode): ?><tr>
            <?php foreach (['id', 'title', 'number', 'published_at', 'available_until', 'is_free', 'is_latest', 'is_first', 'url'] as $key): ?><td><?= kadocomi_display($episode[$key]) ?></td><?php endforeach; ?>
        </tr><?php endforeach; ?>
        </tbody></table>
    </div>
    <?php endif; ?>
</section>
<section class="panel kadocomi-panel">
    <h2>4. 取得情報</h2>
    <dl class="work-meta">
        <dt>取得日時（日本時間）</dt><dd><?= \Biyori\e($fetch['fetched_at']) ?></dd>
        <dt>取得URL</dt><dd><?= \Biyori\e($fetch['url']) ?></dd>
        <dt>HTTPステータス / HTMLサイズ / リダイレクト回数</dt><dd><?= (int) $fetch['status'] ?> / <?= (int) $fetch['bytes'] ?> bytes / <?= (int) $fetch['redirects'] ?> 回</dd>
        <dt>確認した取得元</dt><dd><?= kadocomi_display($result['sources']) ?></dd>
    </dl>
    <details><summary>取得データ詳細</summary>
        <p class="form-help">構造化データから許可したメタ情報項目のみを抜粋しています。HTML全文は表示しません。</p>
        <pre class="kadocomi-json"><?= \Biyori\e((string) json_encode($result['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre>
    </details>
</section>
<section class="panel kadocomi-panel">
    <h2>5. 警告</h2>
    <ul><?php foreach ($result['warnings'] as $warning): ?><li><?= \Biyori\e($warning) ?></li><?php endforeach; ?></ul>
</section>
<section class="panel kadocomi-panel">
    <h2>登録</h2>
    <?php if ($existingId !== null): ?>
        <p class="notice">このカドコミ作品はすでに登録されています。</p>
        <a class="button" href="<?= \Biyori\e(\Biyori\url('admin/work_edit.php?work_id=' . $existingId)) ?>">登録済み作品を編集</a>
    <?php else: ?>
        <p>登録前に取得内容を確認してください。</p>
        <p class="form-help">作品・掲載元・エピソードを公開状態で登録します。連載状態は「不明」、公開日時は取得元のupdateDateを日本時間に変換して登録します（未取得・不正値はNULL）。直近公開日時・無料判定はNULLです。取得候補の有効期限は30分です。</p>
        <?php if ($registrationWarnings !== []): ?><ul><?php foreach ($registrationWarnings as $warning): ?><li><?= \Biyori\e($warning) ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if ($canRegister): ?>
        <form method="post" action="<?= \Biyori\e(\Biyori\url('admin/kadocomi_import.php')) ?>">
            <input type="hidden" name="action" value="register">
            <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
            <input type="hidden" name="preview_ticket" value="<?= \Biyori\e($ticket) ?>">
            <button type="submit" class="button">この内容で登録</button>
        </form>
        <?php else: ?>
            <p>登録条件を確認できなかったため、登録ボタンを表示していません。</p>
            <a href="<?= \Biyori\e(\Biyori\url('admin/kadocomi_import.php?preview=' . $ticket)) ?>">保存済みの取得候補を再確認</a>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($updateView !== null): ?><?php require __DIR__ . '/includes/kadocomi_diff.php'; ?><?php endif; ?>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
