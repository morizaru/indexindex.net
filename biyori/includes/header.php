<?php
declare(strict_types=1);
$pageTitle = $pageTitle ?? 'ホーム';
$activePage = $activePage ?? 'home';
$navigation = [
    ['home', '', 'ホーム'],
    ['works', 'works.php', '作品を探す'],
    ['updates', 'updates.php', '更新情報'],
    ['services', 'services.php', '掲載サービス'],
];
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= \Biyori\e($pageTitle . ' | WEBまんが日和') ?></title>
    <meta name="description" content="WEBまんが日和は、Web漫画との出会いをお届けする情報サイトです。ただいま公開に向けて準備中です。">
    <link rel="stylesheet" href="<?= \Biyori\e(\Biyori\url('assets/css/style.css')) ?>">
    <script src="<?= \Biyori\e(\Biyori\url('assets/js/main.js')) ?>" defer></script>
</head>
<body>
<a class="skip-link" href="#main">本文へ移動</a>
<header class="site-header">
    <div class="container">
        <a class="brand" href="<?= \Biyori\e(\Biyori\url()) ?>">WEBまんが日和<span>まんがと出会う、日々の楽しみ。</span></a>
        <nav aria-label="メインナビゲーション">
            <?php foreach ($navigation as [$key, $path, $label]): ?>
                <a href="<?= \Biyori\e(\Biyori\url($path)) ?>"<?= $activePage === $key ? ' aria-current="page"' : '' ?>><?= \Biyori\e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
</header>
<main id="main" class="container main-content">
