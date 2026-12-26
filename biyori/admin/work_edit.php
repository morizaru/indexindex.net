<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/work_edit.php';
require_once __DIR__ . '/includes/work_form.php';

$pageTitle = '作品を編集';
$workId = \Biyori\positive_id($_GET['work_id'] ?? null);
$posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$loaded = null; $context = null; $errors = []; $failed = false; $notFound = $workId === null;
$values = $posted ? \Biyori\edit_values($_POST) : null;
$ticket = is_string($_POST['edit_ticket'] ?? null) ? $_POST['edit_ticket'] : '';
$originalUpdatedAt = is_string($_POST['original_updated_at'] ?? null) ? $_POST['original_updated_at'] : '';
$conflictMessage = 'この作品は別の操作で更新されています。ページを再読み込みして確認してください。';
$kadocomiFlash = !$posted && $workId !== null && ($_SESSION['kadocomi_registered']['work_id'] ?? null) === $workId
    ? $_SESSION['kadocomi_registered'] : null;
if ($kadocomiFlash !== null) { unset($_SESSION['kadocomi_registered']); }
$kadocomiUpdated = !$posted && $workId !== null && ($_SESSION['kadocomi_updated']['work_id'] ?? null) === $workId;
if ($kadocomiUpdated) { unset($_SESSION['kadocomi_updated']); }
$success = $workId !== null && ($_SESSION['work_edited'] ?? null) === $workId;
if ($success) { unset($_SESSION['work_edited']); }
if ($workId !== null) {
    try {
        $loaded = \Biyori\edit_load(\Biyori\db(), $workId);
        $notFound = $loaded === null;
        if ($loaded !== null) {
            $context = \Biyori\edit_context(\Biyori\db());
            if (!$posted) {
                $values = \Biyori\edit_initial_values($loaded);
                $ticket = \Biyori\edit_ticket_create($loaded);
                $originalUpdatedAt = (string) $loaded['work']['updated_at'];
            }
        }
    } catch (Throwable) {
        $failed = true;
        $errors['_form'] = '現在、作品情報を取得できません。時間をおいて再度お試しください。';
        error_log('WEBまんが日和: 編集画面の情報取得に失敗しました。');
    }
}
$multipleSources = $loaded !== null && count($loaded['sources']) > 1;
if ($multipleSources) { $errors['_sources'] = '掲載元が複数ある作品は、この画面では更新できません。掲載元を個別に編集する機能への対応が必要です。'; }
if ($posted && !$notFound && !$failed && !$multipleSources) {
    if (!\Biyori\csrf_valid($_POST['csrf_token'] ?? null)) { $errors['_csrf'] = '送信内容を確認できませんでした。入力内容を確認して再送信してください。'; }
    if (($_POST['form_complete'] ?? null) !== '1') { $errors['_input'] = '入力をすべて受信できませんでした。ページを再読み込みしてください。エピソードが多い場合はサーバーの入力上限も確認してください。'; }
    $baseline = \Biyori\edit_ticket_read($ticket, $workId, $_POST['original_updated_at'] ?? null);
    if ($baseline === null) { $errors['_conflict'] = $conflictMessage; }
    [$data, $validationErrors] = \Biyori\validate_edit($values, $context);
    $errors += $validationErrors;
    if ($errors === []) {
        try {
            \Biyori\save_work_edit(\Biyori\db(), $workId, $values, $baseline);
            unset($_SESSION['work_edit_forms'][$ticket]);
            $_SESSION['work_edited'] = $workId;
            header('Location: ' . \Biyori\url('admin/work_edit.php?work_id=' . $workId), true, 303);
            exit;
        } catch (\Biyori\EditConflict) { $errors['_conflict'] = $conflictMessage; }
        catch (\Biyori\EditNotFound) { $notFound = true; }
        catch (\Biyori\EditRejected $exception) { $errors += $exception->errors; }
        catch (Throwable) {
            $errors['_form'] = '作品情報を更新できませんでした。入力内容を確認し、時間をおいて再度お試しください。';
            error_log('WEBまんが日和: 作品情報の更新に失敗しました。');
        }
    }
}
if ($notFound) { http_response_code(404); $pageTitle = '作品が見つかりません'; }
elseif ($failed) { http_response_code(503); }
elseif (isset($errors['_conflict']) || $multipleSources) { http_response_code(409); }
require __DIR__ . '/includes/admin_header.php';
?>
<section class="panel">
    <h1><?= \Biyori\e($pageTitle) ?></h1>
    <?php if ($notFound): ?>
        <p>指定された作品IDは無効か、作品が登録されていません。</p>
    <?php else: ?>
        <?php if ($kadocomiUpdated): ?><div class="notice notice-success" role="status">カドコミの取得内容から作品情報を更新しました。</div><?php endif; ?>
        <?php if ($kadocomiFlash !== null): ?>
            <div class="notice notice-success" role="status">カドコミから作品を登録しました。</div>
            <?php if ($kadocomiFlash['warnings'] !== []): ?><div class="notice"><ul><?php foreach ($kadocomiFlash['warnings'] as $warning): ?><li><?= \Biyori\e($warning) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php endif; ?>
        <?php if ($success): ?><div class="notice notice-success" role="status">作品情報を更新しました。</div><?php endif; ?>
        <div class="form-actions">
            <a href="<?= \Biyori\e(\Biyori\url('work.php?work_id=' . $workId)) ?>" target="_blank" rel="noopener noreferrer">公開ページを確認（別タブ）</a>
            <a href="<?= \Biyori\e(\Biyori\url('admin/work_edit.php?work_id=' . $workId)) ?>">保存済みの内容を再読み込み</a>
        </div>
        <p class="form-help">非公開の作品・掲載元は公開画面に表示されません。日時は日本時間です。画像URLは保存のみ行います。</p>
        <?php if ($errors !== []): ?><div class="notice notice-error" role="alert"><p>更新は完了していません。</p><ul><?php foreach ($errors as $message): ?><li><?= \Biyori\e($message) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php if ($multipleSources): ?>
            <h2><?= \Biyori\e($loaded['work']['title']) ?> の掲載元</h2>
            <?php foreach ($loaded['sources'] as $source): ?><div class="source-section"><p><?= \Biyori\e('掲載元ID: ' . $source['id'] . ' ／ サービスID: ' . $source['service_id']) ?></p><p><?= \Biyori\e($source['external_work_id']) ?></p><p><?= \Biyori\e($source['source_url']) ?></p></div><?php endforeach; ?>
        <?php elseif ($values !== null): ?>
            <form method="post" action="<?= \Biyori\e(\Biyori\url('admin/work_edit.php?work_id=' . $workId)) ?>" novalidate>
                <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
                <input type="hidden" name="edit_ticket" value="<?= \Biyori\e($ticket) ?>">
                <input type="hidden" name="original_updated_at" value="<?= \Biyori\e($originalUpdatedAt) ?>">
                <input type="hidden" name="source_id" value="<?= \Biyori\e($values['source_id']) ?>">
                <?php foreach (['work' => '作品情報', 'source' => '掲載元情報'] as $group => $heading): ?>
                    <fieldset class="form-section"><legend><?= \Biyori\e($heading) ?></legend>
                        <?php if ($group === 'source' && $values['source_id'] === ''): ?><p>掲載元が未登録のため、新しく1件追加します。</p><?php endif; ?>
                        <?php if ($group === 'source' && isset($errors['source.id'])): ?><p class="field-error"><?= \Biyori\e($errors['source.id']) ?></p><?php endif; ?>
                        <div class="form-grid">
                            <?php foreach (\Biyori\registration_fields()[$group] as $key => $field): ?>
                                <?php render_field($group, $key, $field, $values, $errors, \Biyori\field_options($group, $key, $context['services'] ?? []), \Biyori\registration_constraints()['limits'][$group][$key] ?? null); ?>
                            <?php endforeach; ?>
                        </div>
                        <?php foreach (\Biyori\registration_flags()[$group] as $key => $label): ?><label class="checkbox-label"><input type="checkbox" name="<?= \Biyori\e($group . '[' . $key . ']') ?>" value="1"<?= $values[$group][$key] === 1 ? ' checked' : '' ?>><?= \Biyori\e($label) ?></label><?php endforeach; ?>
                    </fieldset>
                <?php endforeach; ?>
                <fieldset class="form-section"><legend>作者</legend>
                    <?php if ($loaded['authors'] !== []): ?><p>人物情報を管理：<?php foreach ($loaded['authors'] as $credit): ?> <a href="<?= \Biyori\e(\Biyori\url('admin/creator_edit.php?creator_id=' . $credit['creator_id'])) ?>"><?= \Biyori\e($credit['name']) ?></a><?php endforeach; ?></p><?php endif; ?>
                    <p class="form-help">使用する作者だけチェックしてください。解除しても作者本体は削除しません。作者名を変えると、変更後の名前の作者に関連付けます。</p>
                    <div data-author-rows data-next-index="<?= \Biyori\e((string) count($values['authors'])) ?>">
                        <?php foreach ($values['authors'] as $index => $author): ?><?php render_author((string) $index, $author, $context['roles'] ?? [], $errors, 255, true); ?><?php endforeach; ?>
                    </div>
                    <button type="button" class="button" data-add-author hidden>作者を追加</button>
                    <template id="author-row-template"><?php render_author('__INDEX__', ['name' => '', 'role_id' => '', 'sort_order' => '1', 'use' => 1], $context['roles'] ?? [], [], 255, true); ?></template>
                </fieldset>
                <fieldset class="form-section"><legend>エピソード</legend>
                    <p class="form-help">既存行は削除できません。掲載対象から外す場合は公開チェックを外してください。最新話は1件、第1話は複数選べます。新規行の一部を入力した場合はID・タイトル・URLが必須です。</p>
                    <div data-episode-rows data-next-index="<?= \Biyori\e((string) count($values['episodes'])) ?>">
                        <?php foreach ($values['episodes'] as $index => $episode): ?><?php render_edit_episode((string) $index, $episode, $errors); ?><?php endforeach; ?>
                    </div>
                    <button type="button" class="button" data-add-episode hidden>エピソードを追加</button>
                    <template id="episode-row-template"><?php render_edit_episode('__INDEX__', ['id' => ''] + \Biyori\registration_values([], true)['episode'], []); ?></template>
                </fieldset>
                <input type="hidden" name="form_complete" value="1">
                <div class="form-actions"><button class="button" type="submit"<?= $failed || $context === null ? ' disabled' : '' ?>>変更を保存する</button></div>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <p><a href="<?= \Biyori\e(\Biyori\url('admin/works.php')) ?>">登録済み作品一覧へ戻る</a></p>
</section>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
