<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/work_registration.php';

$pageTitle = '作品を登録';
$context = null;
$errors = [];
$values = \Biyori\registration_values($_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [], $_SERVER['REQUEST_METHOD'] === 'POST');
try {
    $context = \Biyori\registration_context(\Biyori\db());
} catch (Throwable) {
    $errors['_form'] = '現在、登録に必要な情報を取得できません。時間をおいて再度お試しください。';
    error_log('WEBまんが日和: 登録フォームの準備に失敗しました。');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['form_complete'] ?? null) !== '1') {
        $errors['_input'] = '入力をすべて受信できませんでした。入力件数・文字数を減らして再度送信してください。';
    }
    if (!\Biyori\csrf_valid($_POST['csrf_token'] ?? null)) {
        $errors['_csrf'] = '送信内容を確認できませんでした。入力内容を確認して、もう一度登録してください。';
    }
    if ($context !== null) {
        [$data, $validationErrors] = \Biyori\validate_registration($values, $context);
        $errors += $validationErrors;
        if ($errors === []) {
            try {
                $workId = \Biyori\register_work(\Biyori\db(), $data);
                $_SESSION['work_registered'] = $workId;
                unset($_SESSION['csrf_token']);
                header('Location: ' . \Biyori\url('work.php?work_id=' . $workId), true, 303);
                exit;
            } catch (\Biyori\DuplicateWorkSource) {
                $errors['source.external_work_id'] = 'この掲載サービスと掲載元作品IDは既に登録されています。';
            } catch (\Biyori\DuplicateAuthorCredit) {
                $errors['_authors'] = '同じ作者と役割が重複しています。作者情報を確認してください。';
            } catch (Throwable) {
                $errors['_form'] = '登録できませんでした。入力内容を確認し、時間をおいて再度お試しください。';
                error_log('WEBまんが日和: 作品の手動登録に失敗しました。');
            }
        }
    }
}

require_once __DIR__ . '/includes/work_form.php';

require __DIR__ . '/includes/admin_header.php';
?>
<section class="panel">
    <h1>作品を登録</h1>
    <p>作品と掲載元を1件ずつ登録します。日付・日時は日本時間で入力してください。</p>
    <p class="form-help">非公開で登録した場合、移動先の公開詳細画面には作品が表示されません。</p>
    <?php if ($errors !== []): ?>
        <div class="notice notice-error" role="alert">
            <p>登録は完了していません。以下の内容をご確認ください。</p>
            <ul><?php foreach ($errors as $message): ?><li><?= \Biyori\e($message) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <form method="post" action="<?= \Biyori\e(\Biyori\url('admin/work_add.php')) ?>" novalidate>
        <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
        <?php foreach (['work' => '作品情報', 'source' => '掲載元情報'] as $group => $heading): ?>
            <fieldset class="form-section">
                <legend><?= \Biyori\e($heading) ?></legend>
                <div class="form-grid">
                    <?php foreach (\Biyori\registration_fields()[$group] as $key => $field): ?>
                        <?php render_field($group, $key, $field, $values, $errors, \Biyori\field_options($group, $key, $context['services'] ?? []), $context['limits'][$group][$key] ?? null); ?>
                    <?php endforeach; ?>
                </div>
                <?php foreach (\Biyori\registration_flags()[$group] as $key => $label): ?>
                    <label class="checkbox-label"><input type="checkbox" name="<?= \Biyori\e($group . '[' . $key . ']') ?>" value="1"<?= $values[$group][$key] === 1 ? ' checked' : '' ?>><?= \Biyori\e($label) ?></label>
                <?php endforeach; ?>
                <?php if ($group === 'source'): ?><p class="form-help">サムネイルURLは保存のみ行い、画像は表示しません。</p><?php endif; ?>
            </fieldset>
        <?php endforeach; ?>
        <fieldset class="form-section">
            <legend>作者情報</legend>
            <p class="form-help">作者名が空の行は登録しません。作者は最大50行まで追加できます。</p>
            <div data-author-rows data-next-index="<?= \Biyori\e((string) count($values['authors'])) ?>">
                <?php foreach ($values['authors'] as $index => $author): ?>
                    <?php render_author((string) $index, $author, $context['roles'] ?? [], $errors, $context['author_name_limit'] ?? null); ?>
                <?php endforeach; ?>
            </div>
            <button type="button" class="button" data-add-author hidden>作者を追加</button>
            <template id="author-row-template"><?php render_author('__INDEX__', ['name' => '', 'role_id' => '', 'sort_order' => '0'], $context['roles'] ?? [], [], $context['author_name_limit'] ?? null); ?></template>
        </fieldset>
        <fieldset class="form-section">
            <legend>最初のエピソード（任意）</legend>
            <p class="form-help">登録する場合は掲載元エピソードID・表示タイトル・公式閲覧URLが必須です。チェックを含め、すべて未入力なら登録しません。</p>
            <div class="form-grid">
                <?php foreach (\Biyori\registration_fields()['episode'] as $key => $field): ?>
                    <?php render_field('episode', $key, $field, $values, $errors, \Biyori\field_options('episode', $key, []), $context['limits']['episode'][$key] ?? null); ?>
                <?php endforeach; ?>
            </div>
            <?php foreach (\Biyori\registration_flags()['episode'] as $key => $label): ?>
                <label class="checkbox-label"><input type="checkbox" name="<?= \Biyori\e('episode[' . $key . ']') ?>" value="1"<?= $values['episode'][$key] === 1 ? ' checked' : '' ?>><?= \Biyori\e($label) ?></label>
            <?php endforeach; ?>
        </fieldset>
        <input type="hidden" name="form_complete" value="1">
        <button class="button" type="submit"<?= $context === null ? ' disabled' : '' ?>>作品を登録する</button>
    </form>
</section>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
