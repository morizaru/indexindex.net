<?php
declare(strict_types=1);
namespace Biyori;
require_once __DIR__ . '/kadocomi_candidate_storage.php';
require_once __DIR__ . '/kadocomi_registration.php';

/** Inspect source spelling before registration normalizes creator names. */
function kadocomi_auto_review_reason(array $result): ?string
{
    if (empty($result['creators'])) { return '作者情報が取得できませんでした。'; }
    foreach ($result['creators'] as $creator) {
        $name = $creator['name'] ?? null;
        if (!is_string($name) || trim($name) === '') { return '作者情報が取得できませんでした。'; }
        if (str_contains($name, '・')) { return '作者名に「・」があります。'; }
        if (preg_match('/[（）()]/u', $name)) { return '作者名に括弧があります。'; }
    }
    return null;
}

/** The optional loader is a test seam, never populated from an HTTP request. */
function kadocomi_auto_process(\PDO $pdo, KadocomiCandidateStore $store, string $id,
    ?callable $loader = null, ?KadocomiFetchLimit $limit = null): array
{
    $limit ??= new KadocomiFetchLimit();
    return $store->autoExclusive(function () use ($pdo, $store, $id, $loader, $limit): array {
        $entries = array_column($store->read(), null, 'external_work_id');
        $candidate = $entries[$id] ?? null;
        $reply = static fn(string $status, string $message): array =>
            ['status' => $status, 'external_work_id' => $id, 'message' => $message] + $limit->check();
        if ($candidate === null) { return $reply('skipped', '候補が削除されているためスキップしました。'); }
        $serviceId = kadocomi_service_id($pdo);
        if (kadocomi_existing_work($pdo, $serviceId, $id) !== null) {
            return $reply('skipped', '登録済みのためスキップしました。');
        }
        if (($candidate['review_required'] ?? false) === true) {
            return $reply('skipped', '要確認のため手動取込をご利用ください。');
        }
        $timing = $limit->check();
        if ($timing['remaining_seconds'] > 0) { return ['status' => 'rate_limited'] + $timing; }
        $reason = null; $status = 'review_required';
        try {
            if ($loader !== null) { $result = $loader($candidate['url']); }
            else {
                $fetch = kadocomi_fetch_page($candidate['url']);
                $result = kadocomi_parse_work($fetch['html'], $candidate['url']);
            }
        } catch (KadocomiRateLimited $exception) {
            return ['status' => 'rate_limited', 'remaining_seconds' => $exception->remainingSeconds];
        } catch (\Throwable) { $reason = '取得・解析に失敗しました。'; $status = 'error'; }
        if ($reason === null) {
            $reason = kadocomi_auto_review_reason($result);
            if ($reason === null) {
                try {
                    if (($result['work']['id'] ?? null) !== $id || ($result['work']['url'] ?? null) !== $candidate['url']) {
                        throw new \RuntimeException();
                    }
                    kadocomi_registration_data($result, $serviceId, registration_context($pdo));
                } catch (\Throwable) { $reason = '取得内容の検証に失敗しました。'; }
            }
        }
        if ($reason === null) {
            try { kadocomi_register($pdo, $result); }
            catch (KadocomiAlreadyRegistered) { return $reply('skipped', '登録済みのためスキップしました。'); }
            catch (\Throwable) { $reason = '登録処理に失敗しました。'; $status = 'error'; }
        }
        if ($reason !== null) {
            $store->markReview($id, $reason);
            return $reply($status, $reason);
        }
        return $reply('registered', '自動登録しました。');
    });
}
