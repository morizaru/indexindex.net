<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
$pageTitle = '作品検索';
$activePage = 'works';
require __DIR__ . '/includes/header.php';
?>
<section class="panel">
    <h1>作品検索</h1>
    <p class="empty-state">作品検索は準備中です。公開後は、気になる作品をここから探せます。</p>
    <a href="<?= \Biyori\e(\Biyori\url('works.php')) ?>">作品一覧へ戻る</a>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
