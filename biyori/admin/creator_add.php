<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/creator_management.php';
$pageTitle = '人物を登録';
$posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$values = $posted ? $_POST : [];
$errors = []; $duplicateId = null; $limits = null; $creatorId = null; $loaded = null;
$formPath = 'admin/creator_add.php';
try {
    if ($posted) {
        $newId = \Biyori\creator_save(\Biyori\db(), null, $_POST);
        $_SESSION['creator_saved'] = ['creator_id' => $newId, 'message' => '人物を登録しました。'];
        header('Location: ' . \Biyori\url('admin/creator_edit.php?creator_id=' . $newId), true, 303);
        exit;
    }
} catch (\Biyori\CreatorDuplicate $exception) { $errors[] = $exception->getMessage(); $duplicateId = $exception->creatorId; }
catch (\Biyori\EditRejected $exception) { $errors = $exception->errors; }
catch (Throwable) { $errors[] = '人物を登録できませんでした。時間をおいて再度お試しください。'; }
try { $limits = \Biyori\management_text_limits(\Biyori\db(), 'creators', array_keys(\Biyori\creator_fields())); }
catch (Throwable) { http_response_code(503); $errors[] = '現在、登録に必要な情報を取得できません。'; }
require __DIR__ . '/includes/admin_header.php';
?>
<section class="panel"><h1>人物を登録</h1><p>作者・原作者などの人物情報を登録します。</p>
    <?php require __DIR__ . '/includes/creator_form.php'; ?>
    <p><a href="<?= \Biyori\e(\Biyori\url('admin/creators.php')) ?>">登録済み人物を管理</a></p>
</section>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
