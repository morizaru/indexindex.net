<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/app/works.php';
$pageTitle = '作品詳細';
$activePage = 'works';
$workId = \Biyori\positive_id($_GET['work_id'] ?? null);
$work = null;
$loadFailed = false;
$registered = false;
if (isset($_COOKIE['biyori_session'])) {
    \Biyori\start_session();
    $registered = $workId !== null && ($_SESSION['work_registered'] ?? null) === $workId;
    if ($registered) {
        unset($_SESSION['work_registered']);
    }
    session_write_close();
    header('Cache-Control: no-store');
}
if ($workId !== null) {
    try {
        $work = \Biyori\public_work(\Biyori\db(), $workId);
    } catch (Throwable) {
        $loadFailed = true;
        http_response_code(503);
        error_log('WEBまんが日和: 作品詳細の取得に失敗しました。');
    }
}
if (!$loadFailed && $work === null) {
    http_response_code(404);
    $pageTitle = '作品が見つかりません';
} elseif ($work !== null) {
    $pageTitle = $work['title'];
}
require __DIR__ . '/includes/header.php';
?>
<?php if ($registered): ?><div class="notice notice-success" role="status">作品を登録しました。非公開の作品や、掲載元が非公開・サービスが無効の場合は公開画面に表示されません。</div><?php endif; ?>
<section class="panel">
    <?php if ($loadFailed): ?>
        <h1>作品詳細</h1>
        <p class="empty-state">現在、作品情報を取得できません。</p>
    <?php elseif ($work === null): ?>
        <p class="eyebrow">404</p>
        <h1>作品が見つかりません</h1>
        <p>指定された作品は存在しないか、現在公開されていません。</p>
    <?php else: ?>
        <h1><?= \Biyori\e($work['title']) ?></h1>
        <p><span class="badge"><?= \Biyori\e(\Biyori\status_label($work['status'])) ?></span></p>
        <h2>作者</h2>
        <?php if ($work['authors'] === []): ?><p>作者情報は準備中です</p><?php else: ?>
            <ul><?php foreach ($work['authors'] as $author): ?><li><?= \Biyori\e($author['name'] . '（' . $author['role_name'] . '）') ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
        <p>作品の最新情報・あらすじ・公開話は公式サイトでご確認ください。</p>
        <h2>掲載サービス</h2>
        <?php foreach ($work['sources'] as $source): ?>
            <section class="source-section">
                <h3><?= \Biyori\e($source['service_name']) ?></h3>
                <?php if (\Biyori\http_url($source['official_url'])): ?><a class="button" href="<?= \Biyori\e($source['official_url']) ?>" target="_blank" rel="noopener noreferrer">公式作品ページを見る<span class="visually-hidden">（別タブで開きます）</span></a><?php endif; ?>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
    <a href="<?= \Biyori\e(\Biyori\url('works.php')) ?>">作品一覧へ戻る</a>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
