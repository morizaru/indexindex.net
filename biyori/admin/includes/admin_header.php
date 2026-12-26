<?php
declare(strict_types=1);
$pageTitle = $pageTitle ?? '管理メニュー';
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= \Biyori\e($pageTitle . ' | WEBまんが日和 管理画面') ?></title>
    <link rel="stylesheet" href="<?= \Biyori\e(\Biyori\url('assets/css/style.css')) ?>">
    <script src="<?= \Biyori\e(\Biyori\url('assets/js/main.js?v=' . filemtime(dirname(__DIR__, 2) . '/assets/js/main.js'))) ?>" defer></script>
</head>
<body class="admin-body">
<a class="skip-link" href="#main">本文へ移動</a>
<header class="site-header admin-header">
    <div class="container">
        <a class="brand" href="<?= \Biyori\e(\Biyori\url('admin/')) ?>">WEBまんが日和<span>管理画面</span></a>
        <nav aria-label="管理ナビゲーション">
            <a href="<?= \Biyori\e(\Biyori\url('admin/')) ?>">管理メニュー</a>
            <a href="<?= \Biyori\e(\Biyori\url()) ?>">公開画面へ戻る</a>
        </nav>
    </div>
</header>
<main id="main" class="container main-content">
