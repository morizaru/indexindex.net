<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'ホーム';
$activePage = 'home';
require __DIR__ . '/includes/header.php';
?>
<section class="hero">
    <p class="eyebrow">WEBまんが日和</p>
    <h1>まんがに出会う、<br>今日もちょっといい日。</h1>
    <p class="status">ただいま準備中です</p>
    <p>Web漫画を探す楽しみを、もっと身近に。<br>公開まで、もうしばらくお待ちください。</p>
    <a class="button" href="<?= \Biyori\e(\Biyori\url('works.php')) ?>">作品を探す</a>
</section>
<section class="panel">
    <h2>これからの「WEBまんが日和」</h2>
    <p>作品情報や更新情報、掲載サービスを紹介していく予定です。</p>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
