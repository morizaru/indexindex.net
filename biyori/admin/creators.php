<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/creator_management.php';
$pageTitle = '登録済み人物を管理';
$query = ''; $listing = null; $errors = [];
$posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$relatedZero = ($_GET['related_zero'] ?? null) === '1';
$message = null;
$listPath = 'admin/creators.php';
try {
    $query = \Biyori\creator_search_value($_GET['q'] ?? '');
    $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]]);
    $page = $page === false ? 1 : $page;
    $listPath .= '?' . http_build_query(['q' => $query, 'related_zero' => $relatedZero ? '1' : '0', 'page' => $page], '', '&', PHP_QUERY_RFC3986);
    if ($posted) {
        try {
            if (($_POST['action'] ?? null) !== 'delete_creator') { throw new \Biyori\EditRejected(['action' => '送信操作を確認できません。']); }
            if (!\Biyori\csrf_valid($_POST['csrf_token'] ?? null)) { throw new \Biyori\EditRejected(['csrf' => '送信内容を確認できませんでした。ページを再読み込みしてください。']); }
            \Biyori\creator_delete(\Biyori\db(), $_POST);
            $_SESSION['creator_deleted'] = true;
            header('Location: ' . \Biyori\url($listPath), true, 303);
            exit;
        } catch (\Biyori\EditNotFound) { http_response_code(404); $errors[] = '対象の人物が見つかりません。'; }
        catch (\Biyori\EditRejected $exception) { $errors += $exception->errors; }
        catch (Throwable) { $errors[] = 'この人物は削除できませんでした。'; }
    }
    $listing = \Biyori\creator_list(\Biyori\db(), $query, $page, $relatedZero);
    // A deletion may have removed the last row on the requested page.
    $listPath = 'admin/creators.php?' . http_build_query(['q' => $query, 'related_zero' => $relatedZero ? '1' : '0', 'page' => $listing['page']], '', '&', PHP_QUERY_RFC3986);
    if (!$posted && ($_SESSION['creator_deleted'] ?? false) === true) { $message = '人物を削除しました。'; unset($_SESSION['creator_deleted']); }
} catch (\Biyori\EditRejected $exception) { http_response_code(400); $errors = $exception->errors; }
catch (Throwable) { http_response_code(503); $errors[] = '現在、人物一覧を取得できません。時間をおいて再度お試しください。'; }
require __DIR__ . '/includes/admin_header.php';
?>
<section class="panel"><h1>登録済み人物を管理</h1>
    <p><a class="button" href="<?= \Biyori\e(\Biyori\url('admin/creator_add.php')) ?>">人物を登録</a></p>
    <form method="get" action="<?= \Biyori\e(\Biyori\url('admin/creators.php')) ?>">
        <div class="form-field"><label for="creator-search">人物名・人物名かな・検索補助名</label><input type="search" id="creator-search" name="q" maxlength="255" value="<?= \Biyori\e($query) ?>"></div>
        <label class="checkbox-label"><input type="checkbox" name="related_zero" value="1"<?= $relatedZero ? ' checked' : '' ?>>関連作品数が0件のみ</label>
        <button class="button" type="submit">検索</button> <a href="<?= \Biyori\e(\Biyori\url('admin/creators.php')) ?>">全件表示</a>
    </form>
    <?php if ($message !== null): ?><p class="notice notice-success" role="status"><?= \Biyori\e($message) ?></p><?php endif; ?>
    <?php foreach ($errors as $error): ?><p class="notice notice-error" role="alert"><?= \Biyori\e($error) ?></p><?php endforeach; ?>
    <?php if ($listing !== null): ?>
        <p>登録済み人物：<?= (int) $listing['total'] ?>件<?php if ($query !== '' || $relatedZero): ?> ／ 該当人物：<?= (int) $listing['count'] ?>件<?php endif; ?></p>
        <?php if ($listing['rows'] === []): ?><p>該当する人物はありません。</p><?php else: ?>
        <div class="kadocomi-table-wrap" tabindex="0" role="region" aria-label="登録済み人物（横スクロール可能）"><table class="kadocomi-table">
            <thead><tr><th>人物ID</th><th>人物名</th><th>人物名かな</th><th>検索補助名</th><th>関連作品数</th><th>編集／管理</th><th>削除</th></tr></thead><tbody>
            <?php foreach ($listing['rows'] as $row): ?><tr>
                <?php foreach (['id', 'name', 'name_kana', 'name_search', 'work_count'] as $field): ?><td><?= \Biyori\e((string) ($row[$field] ?? '')) ?></td><?php endforeach; ?>
                <td><a href="<?= \Biyori\e(\Biyori\url('admin/creator_edit.php?creator_id=' . $row['id'])) ?>">編集／管理</a></td>
                <td><?php if ((int) $row['work_count'] === 0): ?>
                    <form method="post" action="<?= \Biyori\e(\Biyori\url($listPath)) ?>" data-confirm-creator-delete>
                        <input type="hidden" name="action" value="delete_creator">
                        <input type="hidden" name="creator_id" value="<?= \Biyori\e((string) $row['id']) ?>">
                        <input type="hidden" name="csrf_token" value="<?= \Biyori\e(\Biyori\csrf_token()) ?>">
                        <button class="button" type="submit" aria-label="<?= \Biyori\e($row['name'] . 'を削除') ?>">削除</button>
                    </form>
                <?php endif; ?></td>
            </tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        <nav aria-label="人物一覧のページ"><p><?= (int) $listing['page'] ?> / <?= (int) $listing['pages'] ?>ページ（1ページ50件）</p>
            <?php foreach ([-1 => '前へ', 1 => '次へ'] as $delta => $label): ?>
                <?php $target = $listing['page'] + $delta; if ($target < 1 || $target > $listing['pages']) { continue; } ?>
                <a href="<?= \Biyori\e(\Biyori\url('admin/creators.php?' . http_build_query(['q' => $query, 'related_zero' => $relatedZero ? '1' : '0', 'page' => $target], '', '&', PHP_QUERY_RFC3986))) ?>"><?= \Biyori\e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
