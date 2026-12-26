<?php
declare(strict_types=1);

// Reject every web SAPI before loading configuration or connecting to MySQL.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('このツールはPHP CLI専用です。');
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$expectedTables = [
    'creators', 'episodes', 'fetch_logs', 'roles', 'services',
    'tags', 'work_creators', 'work_sources', 'work_tags', 'works',
];
try {
    $pdo = \Biyori\db();
    $statement = $pdo->prepare('SELECT DATABASE() AS db_name, @@character_set_client AS client_charset, @@character_set_connection AS connection_charset, @@character_set_results AS results_charset, @@character_set_database AS database_charset');
    $statement->execute();
    $info = $statement->fetch();
    if (!is_array($info)) {
        throw new RuntimeException();
    }
    // Buffer the report: a failed query must not leave a misleading success report.
    $lines = ['DB接続: OK'];
    $ok = $info['db_name'] === 'zq4vi_manga_biyori';
    $lines[] = '現在のDB名: ' . ($ok ? 'zq4vi_manga_biyori (OK)' : '想定と異なります (NG)');
    foreach (['client_charset', 'connection_charset', 'results_charset', 'database_charset'] as $key) {
        $charset = (string) $info[$key];
        $valid = $charset === 'utf8mb4';
        $ok = $ok && $valid;
        $lines[] = $key . ': ' . (preg_match('/\A[a-zA-Z0-9_]+\z/', $charset) ? $charset : '不明') . ($valid ? ' (OK)' : ' (NG)');
    }
    $statement = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_TYPE = :type');
    $statement->execute(['schema' => 'zq4vi_manga_biyori', 'type' => 'BASE TABLE']);
    $actualTables = $statement->fetchAll(PDO::FETCH_COLUMN);
    foreach ($expectedTables as $table) {
        $exists = in_array($table, $actualTables, true);
        $ok = $ok && $exists;
        $lines[] = $table . ': ' . ($exists ? 'OK' : 'NG (存在しません)');
    }
    $lines[] = $ok ? '確認結果: OK' : '確認結果: NG';
    fwrite(STDOUT, implode(PHP_EOL, $lines) . PHP_EOL);
    exit($ok ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, 'DB確認に失敗しました。専用設定、pdo_mysql、接続先と参照権限を確認してください。認証情報や例外詳細は出力しません。' . PHP_EOL);
    exit(1);
}
