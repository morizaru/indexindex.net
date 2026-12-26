<?php
declare(strict_types=1);
// Shared by creator_add.php and creator_edit.php after controller validation.
?>
<?php if ($errors !== []): ?><div class="notice notice-error" role="alert"><ul><?php foreach ($errors as $message): ?><li><?= \Biyori\e($message) ?></li><?php endforeach; ?></ul>
    <?php if ($duplicateId !== null): ?><p><a href="<?= \Biyori\e(\Biyori\url('admin/creator_edit.php?creator_id=' . $duplicateId)) ?>">既存人物の管理画面へ</a></p><?php endif; ?>
</div><?php endif; ?>
<?php if ($limits !== null): ?>
<form method="post" action="<?= \Biyori\e(\Biyori\url($formPath)) ?>" novalidate>
    <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
    <?php if ($creatorId !== null): ?>
        <input type="hidden" name="creator_id" value="<?= \Biyori\e($creatorId) ?>">
        <input type="hidden" name="edit_ticket" value="<?= \Biyori\e($ticket) ?>">
    <?php endif; ?>
    <fieldset class="form-section"><legend>人物基本情報</legend><div class="form-grid">
        <?php foreach (\Biyori\creator_fields() as $field => $label): ?>
            <div class="form-field"><label for="creator-<?= \Biyori\e($field) ?>"><?= \Biyori\e($label . ($field === 'name' ? '（必須）' : '（任意）')) ?></label>
                <input type="text" id="creator-<?= \Biyori\e($field) ?>" name="<?= \Biyori\e($field) ?>" maxlength="<?= (int) $limits[$field] ?>" value="<?= \Biyori\e(is_string($values[$field] ?? null) ? $values[$field] : '') ?>"<?= $field === 'name' ? ' required' : '' ?>>
            </div>
        <?php endforeach; ?>
    </div></fieldset>
    <?php if ($loaded !== null): ?>
        <fieldset class="form-section"><legend>担当作品と役割</legend>
            <p class="form-help">各作品での役割を選択し、人物基本情報とまとめて保存できます。表示順は作品編集画面で変更できます。</p>
            <?php if ($loaded['credits'] === []): ?><p>関連作品はありません。</p><?php else: ?>
            <div class="kadocomi-table-wrap" tabindex="0" role="region" aria-label="担当作品と役割（横スクロール可能）">
                <table class="kadocomi-table"><thead><tr><th>作品ID</th><th>作品名</th><th>現在の役割</th><th>表示順</th><th>役割変更</th><th>作品編集</th></tr></thead><tbody>
                <?php foreach ($loaded['credits'] as $credit): ?>
                    <?php $selectedRole = $posted ? (is_array($values['credits'] ?? null) && is_string($values['credits'][$credit['id']] ?? null) ? $values['credits'][$credit['id']] : '') : (string) $credit['role_id']; ?>
                    <tr><td><?= \Biyori\e((string) $credit['work_id']) ?></td><td><?= \Biyori\e($credit['title']) ?></td><td><?= \Biyori\e($credit['role_name']) ?></td><td><?= \Biyori\e((string) $credit['sort_order']) ?></td>
                    <td><label class="form-help" for="credit-<?= \Biyori\e((string) $credit['id']) ?>"><?= \Biyori\e($credit['title'] . 'の役割') ?></label>
                        <select id="credit-<?= \Biyori\e((string) $credit['id']) ?>" name="credits[<?= \Biyori\e((string) $credit['id']) ?>]">
                            <?php if (!in_array($selectedRole, array_map('strval', array_column($roles, 'id')), true)): ?><option value="" selected>選択してください</option><?php endif; ?>
                            <?php foreach ($roles as $role): ?><option value="<?= \Biyori\e((string) $role['id']) ?>"<?= (string) $role['id'] === $selectedRole ? ' selected' : '' ?>><?= \Biyori\e($role['name']) ?></option><?php endforeach; ?>
                        </select>
                    </td><td><a href="<?= \Biyori\e(\Biyori\url('admin/work_edit.php?work_id=' . $credit['work_id'])) ?>">作品を編集</a></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </div><?php endif; ?>
        </fieldset>
    <?php endif; ?>
    <input type="hidden" name="form_complete" value="1">
    <button type="submit" class="button"><?= $creatorId === null ? '人物を登録する' : '変更を保存' ?></button>
</form>
<?php endif; ?>
