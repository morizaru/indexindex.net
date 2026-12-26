<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/creator_management.php';
$pageTitle = '人物を編集';
$creatorId = \Biyori\positive_id($_GET['creator_id'] ?? null);
$posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$values = $posted ? $_POST : [];
$ticket = is_string($_POST['edit_ticket'] ?? null) ? $_POST['edit_ticket'] : '';
$errors = []; $duplicateId = null; $limits = null; $loaded = null; $roles = [];
$notFound = $creatorId === null; $failed = false; $message = null;
$formPath = 'admin/creator_edit.php?creator_id=' . $creatorId;
if (!$notFound) {
    try {
        if ($posted) {
            \Biyori\creator_save(\Biyori\db(), $creatorId, $_POST);
            unset($_SESSION['creator_edit_forms'][$ticket]);
            $_SESSION['creator_saved'] = ['creator_id' => $creatorId, 'message' => '人物情報を更新しました。'];
            header('Location: ' . \Biyori\url($formPath), true, 303);
            exit;
        }
    } catch (\Biyori\CreatorDuplicate $exception) { $errors[] = $exception->getMessage(); $duplicateId = $exception->creatorId; }
    catch (\Biyori\EditConflict) { http_response_code(409); $errors[] = 'この人物は別の操作で更新されています。ページを再読み込みして確認してください。'; }
    catch (\Biyori\EditNotFound) { $notFound = true; }
    catch (\Biyori\EditRejected $exception) { $errors = $exception->errors; }
    catch (Throwable) { $errors[] = '人物情報を更新できませんでした。時間をおいて再度お試しください。'; }
    if (!$notFound) {
        try {
            $loaded = \Biyori\creator_load(\Biyori\db(), $creatorId);
            $notFound = $loaded === null;
            if (!$notFound) {
                $roles = \Biyori\management_roles(\Biyori\db());
                $limits = \Biyori\management_text_limits(\Biyori\db(), 'creators', array_keys(\Biyori\creator_fields()));
                if (!$posted) { $values = $loaded['creator']; $ticket = \Biyori\creator_ticket_create($loaded); }
            }
        } catch (Throwable) { $failed = true; $errors[] = '現在、人物情報を取得できません。'; }
    }
}
if ($notFound) { http_response_code(404); $pageTitle = '人物が見つかりません'; }
elseif ($failed) { http_response_code(503); $limits = null; }
if (!$posted && !$notFound && !$failed && ($_SESSION['creator_saved']['creator_id'] ?? null) === $creatorId) {
    $message = $_SESSION['creator_saved']['message']; unset($_SESSION['creator_saved']);
}
require __DIR__ . '/includes/admin_header.php';
?>
<section class="panel"><h1><?= \Biyori\e($pageTitle) ?></h1>
    <?php if ($notFound): ?><p>指定された人物IDは無効か、人物が登録されていません。</p><?php else: ?>
        <p>人物ID：<?= \Biyori\e($creatorId) ?></p>
        <?php if ($message !== null): ?><div class="notice notice-success" role="status"><?= \Biyori\e($message) ?></div><?php endif; ?>
        <p><a href="<?= \Biyori\e(\Biyori\url($formPath)) ?>">保存済みの内容を再読み込み</a></p>
        <?php require __DIR__ . '/includes/creator_form.php'; ?>
    <?php endif; ?>
    <p><a href="<?= \Biyori\e(\Biyori\url('admin/creators.php')) ?>">登録済み人物一覧へ戻る</a></p>
</section>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
