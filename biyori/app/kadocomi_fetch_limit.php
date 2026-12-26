<?php
declare(strict_types=1);
namespace Biyori;

final class KadocomiRateLimited extends \RuntimeException
{
    public function __construct(public readonly int $remainingSeconds)
    {
        parent::__construct('連続取得を制限しています。あと' . $remainingSeconds . '秒お待ちください。');
    }
}

/** Shared by manual and automatic fetches, independent of PHP sessions. */
final class KadocomiFetchLimit
{
    public function __construct(private ?string $directory = null) {}

    public function check(bool $reserve = false, ?float $now = null): array
    {
        $directory = $this->directory ?? dirname(__DIR__) . '/storage';
        $deny = @file_get_contents($directory . '/.htaccess');
        $path = $directory . '/kadocomi_fetch.lock';
        if ($deny === false || !preg_match('/^Require all denied\s*$/m', $deny) || is_link($path)) {
            throw new \RuntimeException('取得制限を確認できませんでした。');
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) { throw new \RuntimeException('取得制限を確認できませんでした。'); }
        try {
            if (!flock($handle, LOCK_EX)) { throw new \RuntimeException(); }
            $raw = stream_get_contents($handle);
            if ($raw === false || ($raw !== '' && !is_numeric($raw))) { throw new \RuntimeException(); }
            $now ??= microtime(true);
            $next = $raw === '' ? 0.0 : (float) $raw + 30;
            $remaining = max(0, (int) ceil($next - $now));
            if ($reserve) {
                if ($remaining > 0) { throw new KadocomiRateLimited($remaining); }
                $value = sprintf('%.6F', $now);
                rewind($handle);
                if (fwrite($handle, $value) !== strlen($value) || !ftruncate($handle, strlen($value))
                    || !fflush($handle) || !fsync($handle)) { throw new \RuntimeException(); }
                $next = $now + 30; $remaining = 30;
            }
            return ['next_allowed_at' => $next, 'remaining_seconds' => $remaining];
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }
}
