<?php
declare(strict_types=1);
// Included only after the controller loads the trusted session baseline and plan.
$plan = $updateView['plan'];
?>
<section class="panel kadocomi-panel">
    <h2>登録内容と取得候補の差分</h2>
    <p>現在のDB登録内容と、今回取得した最新候補を比較しています。未取得の項目で既存値を空にすることはありません。</p>
    <p class="form-help">比較元の作品更新日時：<?= \Biyori\e($updateView['current']['work']['updated_at']) ?> ／ 掲載元更新日時：<?= \Biyori\e($updateView['current']['source']['updated_at']) ?></p>
    <?php if (!$plan['has_changes']): ?><p class="notice">登録内容に変更はありません。</p><?php endif; ?>
    <form method="post" action="<?= \Biyori\e(\Biyori\url('admin/kadocomi_import.php')) ?>">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
        <input type="hidden" name="preview_ticket" value="<?= \Biyori\e($ticket) ?>">
        <?php foreach (['work' => '作品基本情報', 'source' => '掲載元情報', 'authors' => '作者情報', 'tags' => 'タグ', 'episodes' => 'エピソード'] as $group => $label): ?>
            <fieldset class="form-section">
                <legend><?= \Biyori\e($label) ?></legend>
                <?php if ($plan['changes'][$group] !== []): ?>
                    <?php $checked = $posted && $action === 'update' ? (is_array($_POST['groups'] ?? null) && in_array($group, $_POST['groups'], true)) : $plan['defaults'][$group]; ?>
                    <label class="checkbox-label"><input type="checkbox" name="groups[]" value="<?= \Biyori\e($group) ?>"<?= $checked ? ' checked' : '' ?>><?= \Biyori\e($label) ?>の変更・追加候補を適用</label>
                <?php else: ?><p class="form-help">適用できる変更・追加候補はありません。</p><?php endif; ?>
                <?php if (($plan['rows'][$group] ?? []) === []): ?><p>比較対象はありません。</p><?php else: ?>
                <div class="kadocomi-table-wrap" tabindex="0" role="region" aria-label="<?= \Biyori\e($label . 'の差分表（横スクロール可能）') ?>">
                    <table class="kadocomi-table"><thead><tr><th scope="col">項目</th><th scope="col">現在のDB登録内容</th><th scope="col">今回取得した最新候補</th><th scope="col">差分・更新対象</th></tr></thead><tbody>
                        <?php foreach ($plan['rows'][$group] as $row): ?><tr>
                            <th scope="row"><?= \Biyori\e($row['label']) ?></th>
                            <td class="preserve-lines"><?= \Biyori\e($row['current'] ?? '未登録') ?></td>
                            <td class="preserve-lines"><?= \Biyori\e($row['candidate'] ?? '未取得') ?></td>
                            <td><?= \Biyori\e($row['status']) ?></td>
                        </tr><?php endforeach; ?>
                    </tbody></table>
                </div>
                <?php endif; ?>
            </fieldset>
        <?php endforeach; ?>
        <div class="notice">
            <ul>
                <li>取得元から消えた作者・タグは自動削除せず、既存の関連を維持します。作者の役割変更は編集画面で確認してください。</li>
                <li>取得元から見えなくなったエピソードも削除・非公開化しません。</li>
                <li>公開日は取得元のupdateDateを日本時間へ変換し、未登録の場合だけ有効な候補を保存します。登録済みの公開日は維持します。updateDateが初回公開日時かは未確認です。</li>
                <li>既存エピソードの公開終了日時・最新話・公開状態は維持します。新規エピソードの公開日は有効な候補があれば保存し、不正・未取得ならNULLです。終了日時・無料判定はNULL、最新話は0です。</li>
                <li>全エピソード取得は保証しません。HTML構造変更で取得できなくなる可能性があります。</li>
                <li>チェックしたグループでも、変更・追加候補だけを適用します。未取得値は更新対象外です。未知の役割を「その他」にする作者追加は初期OFFです。</li>
            </ul>
            <?php if ($plan['warnings'] !== []): ?><ul><?php foreach ($plan['warnings'] as $warning): ?><li><?= \Biyori\e($warning) ?></li><?php endforeach; ?></ul><?php endif; ?>
        </div>
        <p>更新前に差分と更新対象を確認してください。</p>
        <p class="form-help">更新ボタンを押すと、選択内容に加えて掲載元の取得確認日時と、今回検出した既存エピソード<?= count($plan['detected']) ?>件の検出日時を記録します。すべてのチェックを外すと確認日時だけを更新します。再取得は行いません。</p>
        <button type="submit" class="button"><?= $plan['has_changes'] ? '選択した内容で更新' : '取得確認日時のみ更新' ?></button>
    </form>
</section>
