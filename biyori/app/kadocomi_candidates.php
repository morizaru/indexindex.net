<?php
declare(strict_types=1);

namespace Biyori;

require_once dirname(__DIR__) . '/includes/kadocomi.php';

const KADOCOMI_CANDIDATE_LIMIT = 5000;
const KADOCOMI_CANDIDATE_QUERY_BATCH = 500;

/** Use the same DB-filtered list for the page count and the start POST queue. */
function kadocomi_auto_candidate_ids(array $candidates, array $unregistered): array
{
    $byId = array_column($candidates, null, 'external_work_id');
    $ids = [];
    foreach ($unregistered as $entry) {
        $candidate = $byId[$entry['id']] ?? null;
        if ($candidate !== null && ($candidate['review_required'] ?? false) !== true) {
            $ids[] = $entry['id'];
        }
    }
    return $ids;
}

/** Parse strings only: no HTTP, HTML parsing, or database access. */
function kadocomi_candidate_urls(string $input): array
{
    $lines = preg_split('/\r\n|\n|\r/', $input);
    $nonempty = [];
    foreach ($lines as $index => $line) {
        if (trim($line) !== '') {
            $nonempty[] = ['line' => $index + 1, 'url' => $line];
        }
    }
    // Count before normalization/deduplication, including invalid URLs.
    if (count($nonempty) > 500) {
        throw new KadocomiError('一度に確認できるURLは500件までです。');
    }
    if ($nonempty === []) {
        throw new KadocomiError('カドコミ作品URLを1行に1件入力してください。');
    }
    $works = []; $invalid = [];
    foreach ($nonempty as $entry) {
        try {
            $url = kadocomi_normalize_url($entry['url']);
            $id = kadocomi_extract_work_id((string) parse_url($url, PHP_URL_PATH));
            $works[$id] = $url;
        } catch (KadocomiError) {
            $invalid[] = $entry;
        }
    }
    return ['works' => $works, 'invalid' => $invalid];
}

/** Match every registered source, including hidden works and inactive services. */
function kadocomi_candidate_matches(\PDO $pdo, array $works): array
{
    if ($works === []) {
        return ['registered' => [], 'unregistered' => []];
    }
    if (count($works) > KADOCOMI_CANDIDATE_LIMIT) {
        throw new KadocomiError('候補リストの上限に達しています。');
    }
    $statement = $pdo->prepare('SELECT id FROM services WHERE slug = :slug LIMIT 2');
    $statement->execute(['slug' => 'kadocomi']);
    $services = $statement->fetchAll(\PDO::FETCH_ASSOC);
    if (count($services) !== 1) {
        throw new KadocomiError('カドコミのサービス設定を確認できません。管理者が登録状態を確認してください。');
    }
    $registeredIds = [];
    foreach (array_chunk(array_keys($works), KADOCOMI_CANDIDATE_QUERY_BATCH) as $ids) {
        $params = ['service_id' => $services[0]['id']];
        $placeholders = [];
        foreach ($ids as $index => $id) {
            $key = 'external_id_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }
        $statement = $pdo->prepare('SELECT external_work_id, work_id FROM work_sources WHERE service_id = :service_id AND external_work_id IN (' . implode(', ', $placeholders) . ') ORDER BY id ASC');
        $statement->execute($params);
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $registeredIds[$row['external_work_id']] = (string) $row['work_id'];
        }
    }
    $registered = []; $unregistered = [];
    foreach ($works as $id => $url) {
        $entry = ['id' => $id, 'url' => $url];
        if (isset($registeredIds[$id])) {
            $entry['work_id'] = $registeredIds[$id];
            $registered[] = $entry;
        } else {
            $unregistered[] = $entry;
        }
    }
    return ['registered' => $registered, 'unregistered' => $unregistered];
}
