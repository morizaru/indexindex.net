<?php
declare(strict_types=1);

namespace Biyori;

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return '/biyori/' . ltrim($path, '/');
}

function statuses(): array
{
    return ['unknown' => '不明', 'ongoing' => '連載中', 'completed' => '完結', 'hiatus' => '休載中'];
}

function status_label(string $status): string
{
    return statuses()[$status] ?? '不明';
}

function http_url(string $value): bool
{
    return filter_var($value, FILTER_VALIDATE_URL) !== false
        && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true);
}

function positive_id(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/\A[1-9][0-9]*\z/', $value)) {
        return null;
    }
    // Keep BIGINT UNSIGNED identifiers as strings to avoid signed-integer overflow.
    return strlen($value) < 20 || (strlen($value) === 20 && strcmp($value, '18446744073709551615') <= 0)
        ? $value : null;
}

function trimmed(mixed $value): string
{
    return is_string($value) ? (preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value) ?? '') : '';
}

/** Normalize only creator display names; null signals invalid UTF-8/type. */
function normalize_creator_name(mixed $value): ?string
{
    if (!is_string($value) || preg_match('//u', $value) !== 1) { return null; }
    static $map = null;
    $map ??= array_combine(
        preg_split('//u', 'ＡＢＣＤＥＦＧＨＩＪＫＬＭＮＯＰＱＲＳＴＵＶＷＸＹＺａｂｃｄｅｆｇｈｉｊｋｌｍｎｏｐｑｒｓｔｕｖｗｘｙｚ０１２３４５６７８９', -1, PREG_SPLIT_NO_EMPTY),
        str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789')
    );
    // Unicode White_Space: separators, TAB through CR, and NEXT LINE.
    // Do not normalize punctuation, kana, compatibility ideographs, case or format characters.
    $name = strtr($value, $map);
    $separator = preg_match('/[A-Za-z]/', $name) === 1 ? ' ' : '';
    $name = preg_replace('/[\p{Z}\x{0009}-\x{000D}\x{0085}]+/u', $separator, $name);
    return $name === null ? null : trim($name, ' ');
}

function parsed_date(string $value, bool $withTime = false): ?string
{
    if (!preg_match($withTime ? '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(?::[0-9]{2})?\z/' : '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
        return null;
    }
    $format = $withTime ? (strlen($value) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i') : 'Y-m-d';
    $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('Asia/Tokyo'));
    if (!$date || $date->format($format) !== $value || $date->format('Y') < '1000') {
        return null;
    }
    return $date->format($withTime ? 'Y-m-d H:i:s' : 'Y-m-d');
}

function date_label(?string $value, bool $withTime = false): string
{
    if ($value === null || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}(?: [0-9]{2}:[0-9]{2}:[0-9]{2})?\z/', $value)) {
        return '未定';
    }
    $format = strlen($value) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s';
    $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('Asia/Tokyo'));
    return $date && $date->format($format) === $value
        ? $date->format($withTime ? 'Y年n月j日 H:i' : 'Y年n月j日') : '未定';
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('biyori_session');
    $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (!session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'cookie_httponly' => true,
        'cookie_secure' => $secure,
        'cookie_samesite' => 'Lax',
        'cookie_path' => '/biyori/',
    ])) {
        throw new \RuntimeException('セッションを開始できません。');
    }
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_valid(mixed $token): bool
{
    return is_string($token) && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}
