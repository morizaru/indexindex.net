<?php
declare(strict_types=1);

namespace Biyori;

function db(): \PDO
{
    static $connection = null;
    if ($connection instanceof \PDO) {
        return $connection;
    }

    // Suppress PHP diagnostics before loading local secrets. Never expose the
    // original exception, its trace, or a previous exception to callers.
    ini_set('display_errors', '0');
    ini_set('zend.exception_ignore_args', '1');
    try {
        $path = __DIR__ . '/config.php';
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException();
        }
        $config = require $path;
        if (!is_array($config)) {
            throw new \RuntimeException();
        }
        foreach (['host', 'username', 'password'] as $key) {
            if (!isset($config[$key]) || !is_string($config[$key]) || $config[$key] === '') {
                throw new \RuntimeException();
            }
        }
        if (($config['database'] ?? null) !== 'zq4vi_manga_biyori'
            || preg_match('/[;\x00-\x20]/', $config['host'])
            || !is_int($config['port'] ?? null)
            || $config['port'] < 1 || $config['port'] > 65535) {
            throw new \RuntimeException();
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=zq4vi_manga_biyori;charset=utf8mb4', $config['host'], $config['port']);
        $connection = new \PDO($dsn, $config['username'], $config['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        return $connection;
    } catch (\Throwable) {
        throw new \RuntimeException('DB接続を利用できません。専用設定と実行環境を確認してください。');
    }
}
