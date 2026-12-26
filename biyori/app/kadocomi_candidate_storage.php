<?php
declare(strict_types=1);

namespace Biyori;

require_once __DIR__ . '/kadocomi_candidates.php';

final class KadocomiCandidateStorageError extends \RuntimeException {}

/** Local JSON storage only. The separate lock inode is never replaced or deleted. */
final class KadocomiCandidateStore
{
    private const MAX_JSON_BYTES = 32 * 1024 * 1024;
    private string $directory;

    public function __construct(?string $directory = null)
    {
        $resolved = realpath($directory ?? dirname(__DIR__) . '/storage');
        if ($resolved === false || !is_dir($resolved)) {
            throw new KadocomiCandidateStorageError('候補データの保存先を利用できませんでした。');
        }
        $this->directory = $resolved;
    }

    public function read(): array
    {
        return $this->locked(LOCK_SH, fn(): array => $this->readUnlocked());
    }

    public function add(\PDO $pdo, string $input): array
    {
        $url = kadocomi_normalize_url($input);
        $id = kadocomi_extract_work_id((string) parse_url($url, PHP_URL_PATH));
        return $this->locked(LOCK_EX, function () use ($pdo, $url, $id): array {
            $candidates = $this->readUnlocked();
            // Check the DB even for an existing JSON candidate. DB registration wins.
            $matches = kadocomi_candidate_matches($pdo, [$id => $url]);
            if ($matches['registered'] !== []) {
                return ['state' => 'registered', 'work_id' => $matches['registered'][0]['work_id']];
            }
            foreach ($candidates as $candidate) {
                if ($candidate['external_work_id'] === $id) {
                    return ['state' => 'duplicate'];
                }
            }
            if (count($candidates) >= KADOCOMI_CANDIDATE_LIMIT) {
                throw new KadocomiError('候補リストの上限に達しています。');
            }
            $candidates[] = ['external_work_id' => $id, 'url' => $url,
                'added_at' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s')];
            $this->writeUnlocked($candidates);
            return ['state' => 'added'];
        });
    }

    public function remove(string $id): bool
    {
        if (!preg_match('/\AKC_[0-9]+_S\z/', $id) || strlen($id) > 2048) {
            throw new KadocomiError('削除する候補を確認できませんでした。');
        }
        return $this->locked(LOCK_EX, function () use ($id): bool {
            $candidates = $this->readUnlocked();
            $remaining = array_values(array_filter($candidates, fn(array $entry): bool => $entry['external_work_id'] !== $id));
            if (count($remaining) === count($candidates)) {
                return false;
            }
            $this->writeUnlocked($remaining);
            return true;
        });
    }

    public function markReview(string $id, string $reason): void
    {
        if (!in_array($reason, ['作者名に「・」があります。', '作者名に括弧があります。',
            '作者情報が取得できませんでした。', '取得内容の検証に失敗しました。',
            '取得・解析に失敗しました。', '登録処理に失敗しました。'], true)) {
            throw new KadocomiCandidateStorageError('確認理由を保存できませんでした。');
        }
        $this->locked(LOCK_EX, function () use ($id, $reason): void {
            $entries = $this->readUnlocked();
            foreach ($entries as &$entry) {
                if ($entry['external_work_id'] !== $id) { continue; }
                $entry['review_required'] = true;
                $entry['review_reason'] = $reason;
                $entry['last_checked_at'] = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
            }
            unset($entry);
            $this->writeUnlocked($entries);
        });
    }

    /** One candidate per lock; never holds the candidate JSON lock during HTTP/DB work. */
    public function autoExclusive(callable $operation): array
    {
        $this->read(); // Validate storage and its access-denial configuration first.
        $path = $this->directory . '/kadocomi_auto_import.lock';
        if (is_link($path)) { throw new KadocomiCandidateStorageError('処理をロックできませんでした。'); }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) { throw new KadocomiCandidateStorageError('処理をロックできませんでした。'); }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) { return ['status' => 'busy', 'remaining_seconds' => 1]; }
            return $operation();
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }

    private function locked(int $mode, callable $operation): mixed
    {
        // Do not start storing data when the shipped access-denial file is missing.
        $deny = @file_get_contents($this->directory . '/.htaccess');
        if ($deny === false || !preg_match('/^Require all denied\s*$/m', $deny)) {
            throw new KadocomiCandidateStorageError('候補データの保存先を利用できませんでした。');
        }
        $lockPath = $this->directory . '/kadocomi_candidates.lock';
        if (is_link($lockPath)) {
            throw new KadocomiCandidateStorageError('候補データをロックできませんでした。');
        }
        $handle = @fopen($lockPath, 'c+b');
        if ($handle === false) {
            throw new KadocomiCandidateStorageError('候補データをロックできませんでした。');
        }
        try {
            if (!@flock($handle, $mode)) {
                throw new KadocomiCandidateStorageError('候補データをロックできませんでした。');
            }
            return $operation();
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Called only under the shared/exclusive sidecar lock. Never repairs input. */
    private function readUnlocked(): array
    {
        $path = $this->directory . '/kadocomi_candidates.json';
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new KadocomiCandidateStorageError('候補データを読み込めませんでした。');
        }
        if (!file_exists($path)) {
            return [];
        }
        // 5000 maximum-length URLs and IDs fit comfortably within 32 MiB.
        $json = is_file($path) ? @file_get_contents($path, false, null, 0, self::MAX_JSON_BYTES + 1) : false;
        if ($json === false || strlen($json) > self::MAX_JSON_BYTES) {
            throw new KadocomiCandidateStorageError('候補データを読み込めませんでした。');
        }
        if (trim($json) === '') {
            return [];
        }
        try {
            $data = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
            if (!$data instanceof \stdClass || ($data->version ?? null) !== 1
                || !isset($data->candidates) || !is_array($data->candidates)
                || count($data->candidates) > KADOCOMI_CANDIDATE_LIMIT) {
                throw new \UnexpectedValueException();
            }
            $ids = []; $candidates = [];
            foreach ($data->candidates as $entry) {
                if (!$entry instanceof \stdClass) { throw new \UnexpectedValueException(); }
                $entry = get_object_vars($entry);
                if (!is_string($entry['external_work_id'] ?? null)
                    || !is_string($entry['url'] ?? null) || !is_string($entry['added_at'] ?? null)) {
                    throw new \UnexpectedValueException();
                }
                $url = kadocomi_normalize_url($entry['url']);
                $id = kadocomi_extract_work_id((string) parse_url($url, PHP_URL_PATH));
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $entry['added_at'], new \DateTimeZone('Asia/Tokyo'));
                if ($url !== $entry['url'] || $id !== $entry['external_work_id'] || isset($ids[$id])
                    || !$date || $date->format('Y-m-d H:i:s') !== $entry['added_at']) {
                    throw new \UnexpectedValueException();
                }
                $ids[$id] = true;
                $candidates[] = $entry;
            }
            return $candidates;
        } catch (\Throwable) {
            throw new KadocomiCandidateStorageError('候補データを読み込めませんでした。');
        }
    }

    /** Encode before creating a temp file; never truncate/unlink the destination. */
    private function writeUnlocked(array $candidates): void
    {
        $temp = null; $handle = null;
        try {
            $json = json_encode(['version' => 1, 'candidates' => array_values($candidates)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
            if (strlen($json) > self::MAX_JSON_BYTES) { throw new \RuntimeException(); }
            $temp = @tempnam($this->directory, '.kadocomi-candidates-');
            if ($temp === false || realpath(dirname($temp)) !== $this->directory) {
                throw new \RuntimeException();
            }
            $handle = @fopen($temp, 'wb');
            if ($handle === false) { throw new \RuntimeException(); }
            for ($offset = 0, $length = strlen($json); $offset < $length; $offset += $written) {
                $written = @fwrite($handle, substr($json, $offset));
                if ($written === false || $written === 0) { throw new \RuntimeException(); }
            }
            if (!@fflush($handle) || !@fsync($handle)) { throw new \RuntimeException(); }
            if (!fclose($handle)) { throw new \RuntimeException(); }
            $handle = null;
            if (!@rename($temp, $this->directory . '/kadocomi_candidates.json')) {
                throw new \RuntimeException();
            }
            $temp = null;
        } catch (\Throwable) {
            throw new KadocomiCandidateStorageError('候補データを保存できませんでした。');
        } finally {
            if (is_resource($handle)) { fclose($handle); }
            if (is_string($temp) && is_file($temp)) { @unlink($temp); }
        }
    }
}
