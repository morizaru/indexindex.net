<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/app/work_edit.php';
$pageTitle = '登録済み作品を管理';
$works = [];
$failed = false;
try { $works = \Biyori\admin_works(\Biyori\db()); }
catch (Throwable) {
    $failed = true;
    http_response_code(503);
    error_log('WEBまんが日和: 管理作品一覧を取得できませんでした。');
}
require __DIR__ . '/includes/admin_header.php';
?>
<h1>登録済み作品を管理</h1>
<p>公開・非公開を含むすべての作品を、新しい作品ID順に表示します。</p>
<p><a class="button" href="<?= \Biyori\e(\Biyori\url('admin/work_add.php')) ?>">作品を登録</a></p>
<?php if ($failed): ?>
    <div class="notice notice-error">現在、登録済み作品を取得できません。</div>
<?php elseif ($works === []): ?>
    <p class="panel">登録済みの作品はありません</p>
<?php else: ?>
    <div class="work-grid">
        <?php foreach ($works as $work): ?>
            <article class="panel work-card">
                <p class="eyebrow">作品ID: <?= \Biyori\e($work['id']) ?></p>
                <h2><?= \Biyori\e($work['title']) ?></h2>
                <dl class="work-meta">
                    <dt>作者・役割</dt><dd><?php if ($work['authors'] === []): ?>未登録<?php else: ?><?php foreach ($work['authors'] as $author): ?><div><?= \Biyori\e($author['name'] . '（' . $author['role_name'] . '）') ?></div><?php endforeach; ?><?php endif; ?></dd>
                    <dt>連載状態</dt><dd><?= \Biyori\e(\Biyori\status_label($work['status'])) ?></dd>
                    <dt>作品の公開状態</dt><dd><?= (int) $work['is_visible'] === 1 ? '公開' : '非公開' ?></dd>
                    <dt>更新日時</dt><dd><?= \Biyori\e($work['updated_at'] ?? '未記録') ?></dd>
                </dl>
                <?php if ($work['sources'] === []): ?><p>掲載元は未登録です。編集画面で追加できます。</p><?php endif; ?>
                <?php foreach ($work['sources'] as $source): ?>
                    <dl class="work-meta source-section">
                        <dt>掲載サービス</dt><dd><?= \Biyori\e($source['service_name']) ?></dd>
                        <dt>掲載元作品ID</dt><dd><?= \Biyori\e($source['external_work_id']) ?></dd>
                        <dt>掲載元の公開状態</dt><dd><?= (int) $source['is_visible'] === 1 ? '公開' : '非公開' ?></dd>
                    </dl>
                <?php endforeach; ?>
                <div class="form-actions">
                    <a class="button" href="<?= \Biyori\e(\Biyori\url('admin/work_edit.php?work_id=' . $work['id'])) ?>">編集</a>
                    <a class="button button-secondary" href="<?= \Biyori\e(\Biyori\url('work.php?work_id=' . $work['id'])) ?>" target="_blank" rel="noopener noreferrer">公開ページ確認<span class="visually-hidden">（別タブで開きます）</span></a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/includes/admin_footer.php'; ?>
