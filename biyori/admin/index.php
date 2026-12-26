<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = '管理メニュー';
require __DIR__ . '/includes/admin_header.php';
?>
<h1>管理メニュー</h1>
<div class="service-grid">
    <?php foreach ([['admin/creator_add.php', '人物を登録', '作者・原作者などの人物情報を登録します。'], ['admin/creators.php', '登録済み人物を管理', '登録済み人物と担当作品・役割を確認・編集します。'], ['admin/kadocomi_candidates.php', 'カドコミ未登録候補', 'カドコミ作品URLを候補として保存し、DB未登録作品を取込画面へ送ります。'], ['admin/kadocomi_import.php', 'カドコミURL取込テスト', 'カドコミ作品URLから取得候補を確認し、新規登録・登録済み作品の差分更新を行います。'], ['admin/work_add.php', '作品を登録', '作品・掲載元・作者・最初のエピソードを登録します。'], ['admin/works.php', '登録済み作品を管理', '公開・非公開の作品を確認し、登録内容を編集します。'], ['works.php', '公開作品一覧を見る', '公開されている作品を確認します。'], ['services.php', '掲載サービス一覧を見る', '掲載サービスを確認します。']] as [$path, $label, $description]): ?>
        <section class="service-card">
            <h2><?= \Biyori\e($label) ?></h2>
            <p><?= \Biyori\e($description) ?></p>
            <a class="button" href="<?= \Biyori\e(\Biyori\url($path)) ?>"><?= \Biyori\e($label) ?></a>
        </section>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
