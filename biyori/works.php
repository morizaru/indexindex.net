<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/app/works.php';
$pageTitle = '作品を探す';
$activePage = 'works';
$works = [];
$loadFailed = false;
try {
    $works = \Biyori\public_works(\Biyori\db());
} catch (Throwable) {
    $loadFailed = true;
    http_response_code(503);
    error_log('WEBまんが日和: 作品一覧の取得に失敗しました。');
}
require __DIR__ . '/includes/header.php';
?>
<section class="panel">
    <p class="eyebrow">作品一覧</p>
    <h1>作品を探す</h1>
    <?php if ($loadFailed): ?>
        <p class="empty-state">現在、作品情報を取得できません。</p>
    <?php elseif ($works === []): ?>
        <p class="empty-state">作品はただいま準備中です</p>
    <?php else: ?>
        <div class="work-grid">
            <?php foreach ($works as $work): ?>
                <article class="service-card work-card">
                    <h2><a href="<?= \Biyori\e(\Biyori\url('work.php?work_id=' . $work['id'])) ?>"><?= \Biyori\e($work['title']) ?></a></h2>
                    <span><?= \Biyori\e(\Biyori\status_label($work['status'])) ?></span>
                    <p><?php if ($work['authors'] === []): ?>作者情報は準備中です<?php else: ?><?php foreach ($work['authors'] as $author): ?><span class="author-credit"><?= \Biyori\e($author['name'] . '（' . $author['role_name'] . '）') ?></span> <?php endforeach; ?><?php endif; ?></p>
                    <?php foreach ($work['sources'] as $source): ?>
                        <dl class="work-meta">
                            <dt>掲載サービス</dt><dd><?= \Biyori\e($source['service_name']) ?></dd>
                        </dl>
                    <?php endforeach; ?>
                    <a class="button" href="<?= \Biyori\e(\Biyori\url('work.php?work_id=' . $work['id'])) ?>">作品詳細を見る</a>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
