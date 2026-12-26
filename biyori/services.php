<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
$pageTitle = '掲載サービス';
$activePage = 'services';
$services = [];
$loadFailed = false;
try {
    $statement = \Biyori\db()->prepare(
        'SELECT id, name, base_url FROM services WHERE is_active = :is_active ORDER BY id ASC'
    );
    $statement->bindValue(':is_active', 1, PDO::PARAM_INT);
    $statement->execute();
    $services = $statement->fetchAll();
} catch (Throwable) {
    $loadFailed = true;
    // Record only a fixed event message; never log exception details or credentials.
    error_log('WEBまんが日和: 掲載サービス情報の取得に失敗しました。');
}
require __DIR__ . '/includes/header.php';
?>
<section class="panel">
    <h1>掲載サービス</h1>
    <?php if ($loadFailed): ?>
        <p class="empty-state">現在、掲載サービス情報を取得できません。</p>
    <?php elseif ($services === []): ?>
        <p class="empty-state">掲載サービスは準備中です</p>
    <?php else: ?>
        <div class="service-grid">
            <?php foreach ($services as $service): ?>
                <?php
                $officialUrl = trim((string) ($service['base_url'] ?? ''));
                $validUrl = filter_var($officialUrl, FILTER_VALIDATE_URL) !== false
                    && in_array(strtolower((string) parse_url($officialUrl, PHP_URL_SCHEME)), ['https', 'http'], true);
                ?>
                <article class="service-card">
                    <h2><?= \Biyori\e((string) $service['name']) ?></h2>
                    <?php if ($validUrl): ?>
                        <a class="button" href="<?= \Biyori\e($officialUrl) ?>" target="_blank" rel="noopener noreferrer">公式サイトを見る<span class="visually-hidden">（別タブで開きます）</span></a>
                    <?php else: ?>
                        <p class="service-link-unavailable">公式サイトURLは準備中です</p>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
