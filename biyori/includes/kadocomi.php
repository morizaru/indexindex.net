<?php
declare(strict_types=1);

namespace Biyori;

require_once dirname(__DIR__) . '/app/kadocomi_fetch_limit.php';

final class KadocomiError extends \RuntimeException {}

function kadocomi_normalize_url(string $input): string
{
    $input = trim($input);
    if ($input === '' || strlen($input) > 2048 || preg_match('/[\x00-\x20\\\\]/', $input)
        || filter_var($input, FILTER_VALIDATE_URL) === false) {
        throw new KadocomiError('URL形式エラー：http / httpsの作品URLを入力してください。');
    }
    $parts = parse_url($input);
    if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        throw new KadocomiError('URL形式エラー：認証情報・ポート指定のないhttp / https URLを入力してください。');
    }
    // The observed canonical host has no www. Do not accept unverified subdomains.
    if (strtolower($parts['host'] ?? '') !== 'comic-walker.com') {
        throw new KadocomiError('対象外ドメイン：comic-walker.comのみ取得できます（www・サブドメイン不可）。');
    }
    $id = kadocomi_extract_work_id($parts['path'] ?? '');
    return 'https://comic-walker.com/detail/' . $id;
}

function kadocomi_extract_work_id(string $path): string
{
    if (!preg_match('~\A/detail/(KC_[0-9]+_S)(?:/episodes/[A-Za-z0-9_-]+)?/?\z~', $path, $match)) {
        throw new KadocomiError('作品ID取得失敗：/detail/KC_数字_S の作品URLを入力してください。');
    }
    return $match[1];
}

function kadocomi_public_ipv4(string $ip): bool
{
    // Only IPv4 is used for transport; every IPv6 address is rejected, including local/mapped IPv6.
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    $n = unpack('N', inet_pton($ip))[1];
    foreach (['0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'] as $cidr) {
        [$base, $bits] = explode('/', $cidr);
        $mask = (0xffffffff << (32 - (int) $bits)) & 0xffffffff;
        if (($n & $mask) === (unpack('N', inet_pton($base))[1] & $mask)) { return false; }
    }
    return true;
}

function kadocomi_redirect_url(string $location, string $canonical): string
{
    if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
        $location = 'https://comic-walker.com' . $location;
    }
    if (kadocomi_normalize_url($location) !== $canonical
        || !in_array($location, [$canonical, $canonical . '/'], true)) {
        throw new KadocomiError('HTTP接続失敗：リダイレクト先が同じ作品の公式HTTPS URLではありません。');
    }
    return $location;
}

function kadocomi_fetch_page(string $input): array
{
    $canonical = kadocomi_normalize_url($input);
    if (!function_exists('curl_init')) { throw new KadocomiError('HTTP接続失敗：サーバーのPHP cURL拡張が必要です。'); }
    $deadline = microtime(true) + 15;
    $url = $canonical;
    for ($redirects = 0; $redirects <= 2; $redirects++) {
        $addresses = @gethostbynamel('comic-walker.com');
        if (!$addresses) { throw new KadocomiError('HTTP接続失敗：公式ホストの名前解決に失敗しました。'); }
        foreach ($addresses as $ip) {
            if (!kadocomi_public_ipv4($ip)) { throw new KadocomiError('HTTP接続失敗：安全でない接続先IPを拒否しました。'); }
        }
        $remaining = (int) (($deadline - microtime(true)) * 1000);
        if ($remaining <= 0) { throw new KadocomiError('タイムアウト：取得の制限時間を超えました。'); }
        $body = ''; $location = ''; $tooLarge = false;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $remaining), CURLOPT_TIMEOUT_MS => $remaining,
            CURLOPT_USERAGENT => 'WEB-Manga-Biyori/0.1',
            CURLOPT_HTTPHEADER => ['Accept: text/html'], CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '', CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            // Pin the checked address, avoiding a second DNS lookup / DNS rebinding.
            CURLOPT_RESOLVE => ['comic-walker.com:443:' . $addresses[0]],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) { $location = trim(substr($line, 9)); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > 2 * 1024 * 1024) { $tooLarge = true; return 0; }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        // Reserve immediately before the initial HTTP request, under a shared file lock.
        if ($redirects === 0) {
            try { (new KadocomiFetchLimit())->check(true); }
            catch (\Throwable $exception) { curl_close($curl); throw $exception; }
        }
        $ok = curl_exec($curl);
        $errno = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        curl_close($curl);
        if ($tooLarge) { throw new KadocomiError('HTTP接続失敗：HTMLが取得上限（2 MiB）を超えました。'); }
        if ($errno === CURLE_OPERATION_TIMEDOUT) { throw new KadocomiError('タイムアウト：取得の制限時間を超えました。'); }
        if ($ok === false) { throw new KadocomiError('HTTP接続失敗：通信またはTLS証明書の確認に失敗しました。'); }
        if ($status === 404) { throw new KadocomiError('HTTP 404：作品ページが見つかりません。'); }
        if ($status === 403) { throw new KadocomiError('HTTP 403：対象サイトからアクセスを拒否されました。再試行はしていません。'); }
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            if ($redirects === 2) { throw new KadocomiError('HTTP接続失敗：リダイレクト上限（2回）を超えました。'); }
            $url = kadocomi_redirect_url($location, $canonical);
            continue;
        }
        if ($status !== 200) { throw new KadocomiError('HTTP接続失敗：HTTP ' . $status . ' が返されました。'); }
        if (!preg_match('~\Atext/html(?:;|$)~i', $type)) { throw new KadocomiError('HTML解析失敗：HTML以外の応答でした。'); }
        return ['html' => $body, 'url' => $url, 'status' => $status, 'bytes' => strlen($body), 'redirects' => $redirects,
            'fetched_at' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s T')];
    }
    throw new KadocomiError('HTTP接続失敗：取得を完了できませんでした。');
}

function kadocomi_text(mixed $value): ?string
{
    return is_string($value) && trim($value) !== '' ? trim($value) : null;
}

function kadocomi_parse_creators(array $authors): array
{
    $result = [];
    foreach ($authors as $author) {
        if (is_array($author) && ($name = kadocomi_text($author['name'] ?? null)) !== null) {
            $result[] = ['role' => is_string($author['role'] ?? null) ? trimmed($author['role']) : null, 'name' => $name];
        }
    }
    return $result;
}

function kadocomi_parse_episodes(array $data, string $workId, ?string $firstId): array
{
    $result = [];
    foreach (['firstEpisodes', 'latestEpisodes'] as $group) {
        foreach (($data[$group]['result'] ?? []) as $episode) {
            if (!is_array($episode)) { continue; }
            $code = kadocomi_text($episode['code'] ?? null);
            if ($code === null || !preg_match('/\AKC_[0-9]+_E\z/', $code)) { continue; }
            $id = kadocomi_text($episode['id'] ?? null);
            $title = kadocomi_text($episode['title'] ?? null);
            $subtitle = kadocomi_text($episode['subTitle'] ?? null);
            $end = kadocomi_text($episode['deliveryPeriod'] ?? null);
            $result[$code] = [
                'id' => $code, 'title' => $title === null ? $subtitle : $title . ($subtitle === null ? '' : ' ' . $subtitle),
                // title is the displayed episode notation; internal.episodeNo is only a sequence number.
                'number' => $title, 'published_at' => kadocomi_text($episode['updateDate'] ?? null),
                'available_until' => $end !== null && !str_starts_with($end, '9999-') ? $end : null,
                'is_free' => null,
                'is_latest' => $id !== null && is_string($data['latestEpisodeId'] ?? null) ? $id === $data['latestEpisodeId'] : null,
                'is_first' => $id !== null && $firstId !== null ? $id === $firstId : null,
                'url' => 'https://comic-walker.com/detail/' . $workId . '/episodes/' . $code,
            ];
        }
    }
    return array_values($result);
}

function kadocomi_parse_work(string $html, string $url): array
{
    $canonical = kadocomi_normalize_url($url);
    $id = kadocomi_extract_work_id((string) parse_url($canonical, PHP_URL_PATH));
    if ($html === '' || strlen($html) > 2 * 1024 * 1024 || !class_exists('DOMDocument')) {
        throw new KadocomiError('HTML解析失敗：HTMLが空・上限超過、またはPHP DOM拡張がありません。');
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $dom = new \DOMDocument();
        if (!$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new KadocomiError('HTML解析失敗：ページを読み取れませんでした。');
        }
    } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    $xpath = new \DOMXPath($dom);
    $warnings = []; $ld = []; $next = []; $sources = [];
    foreach ($xpath->query('//script[@type="application/ld+json" or @id="__NEXT_DATA__"]') as $script) {
        try { $json = json_decode($script->textContent, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { $warnings[] = 'ページ内JSONの一部を解析できませんでした。'; continue; }
        if (!is_array($json)) { continue; }
        if ($script->getAttribute('id') === '__NEXT_DATA__') { $next = $json; continue; }
        $nodes = isset($json['@graph']) && is_array($json['@graph']) ? $json['@graph'] : (array_is_list($json) ? $json : [$json]);
        foreach ($nodes as $node) {
            if (!is_array($node) || !in_array($node['@type'] ?? null, ['ComicSeries', 'Book', 'CreativeWorkSeries'], true)) { continue; }
            // Never pick an unrelated recommendation or a generic WebSite node.
            try { $matches = kadocomi_normalize_url((string) ($node['url'] ?? '')) === $canonical; }
            catch (KadocomiError) { $matches = false; }
            if ($matches) { $ld = $node; break; }
        }
    }
    $data = []; $firstId = null;
    $queries = $next['props']['pageProps']['dehydratedState']['queries'] ?? [];
    foreach (is_array($queries) ? $queries : [] as $query) {
        if (!is_array($query)) { continue; }
        $key = $query['queryKey'] ?? [];
        if (($key[1]['workCode'] ?? null) !== $id) { continue; }
        $candidate = $query['state']['data'] ?? [];
        if (!is_array($candidate)) { continue; }
        if (($key[0] ?? null) === '/api/contents/details/work' && ($candidate['work']['code'] ?? null) === $id) { $data = $candidate; }
        if (($key[0] ?? null) === '/api/contents/details/episode' && ($key[1]['episodeType'] ?? null) === 'first') {
            $firstId = kadocomi_text($candidate['episode']['id'] ?? null);
        }
    }
    $work = $data['work'] ?? [];
    $meta = [];
    foreach ($xpath->query('//meta[@content]') as $node) {
        $key = $node->getAttribute('property') ?: $node->getAttribute('name');
        if (in_array($key, ['og:title', 'og:description', 'description', 'og:image'], true)) { $meta[$key] = kadocomi_text($node->getAttribute('content')); }
    }
    $metaTitle = isset($meta['og:title']) ? preg_replace('/｜カドコミ.*\z/u', '', $meta['og:title']) : null;
    $title = kadocomi_text($ld['name'] ?? null) ?? kadocomi_text($work['title'] ?? null) ?? kadocomi_text($metaTitle);
    if ($title === null) { $title = kadocomi_text($xpath->evaluate('string((//h1)[1])')); }
    if ($title === null) { throw new KadocomiError('作品名取得失敗：作品名を確認できませんでした。HTML構造が変更された可能性があります。'); }
    if ($ld !== []) { $sources[] = 'JSON-LD（作品URL一致）'; }
    if ($work !== []) { $sources[] = '__NEXT_DATA__（作品コード一致）'; }
    if ($meta !== []) { $sources[] = 'metaタグ（不足項目の補完）'; }
    if ($work === []) { $warnings[] = '作品コードが一致するページ内JSONを取得できませんでした。作者・エピソード等が欠ける可能性があります。'; }
    $tags = [];
    foreach (($work['tags'] ?? []) as $tag) { if (is_array($tag) && ($name = kadocomi_text($tag['name'] ?? null)) !== null) { $tags[] = $name; } }
    if (is_string($ld['keywords'] ?? null)) { $tags = [$ld['keywords']]; }
    $image = $ld['image'] ?? null;
    if (is_array($image)) { $image = $image['url'] ?? null; }
    $thumbnail = kadocomi_text($image) ?? kadocomi_text($work['originalThumbnail'] ?? null) ?? kadocomi_text($work['thumbnail'] ?? null) ?? ($meta['og:image'] ?? null);
    if ($thumbnail !== null && (!http_url($thumbnail) || parse_url($thumbnail, PHP_URL_USER) !== null || parse_url($thumbnail, PHP_URL_PASS) !== null)) { $thumbnail = null; }
    $authors = $work['authors'] ?? [];
    if (isset($ld['author']) && is_array($ld['author'])) { $authors = array_is_list($ld['author']) ? $ld['author'] : [$ld['author']]; }
    $result = [
        'work' => ['title' => $title, 'id' => $id, 'url' => $canonical,
            'description' => kadocomi_text($ld['description'] ?? null) ?? kadocomi_text($work['summary'] ?? null) ?? ($meta['og:description'] ?? $meta['description'] ?? null),
            'label' => kadocomi_text($data['label']['name'] ?? null),
            'next_update' => kadocomi_text($work['nextUpdateDateText'] ?? null), 'thumbnail_url' => $thumbnail, 'tags' => $tags],
        'creators' => kadocomi_parse_creators(is_array($authors) ? $authors : []),
        'episodes' => kadocomi_parse_episodes($data, $id, $firstId), 'sources' => $sources,
    ];
    $warnings[] = '無料／有料は根拠となる明示データがないため未取得です。';
    $warnings[] = '公開日はupdateDateを候補表示しています。初回公開日時かどうかは未確認です。日時は取得元の表記（ZはUTC）を維持します。';
    $warnings[] = '公開終了日時の9999年は特別値とみなし未取得にしています。無期限とは断定していません。';
    $warnings[] = 'エピソードはこのHTML内の範囲のみです。全話の取得を保証せず、追加ページ・APIへアクセスしません。';
    $warnings[] = 'メタ情報の取得・再利用に関する許諾は未確認です。利用規約の情報利用制限を確認してください。';
    $result['warnings'] = $warnings;
    // Explicit field projection only: never expose whole JSON, headers, cookies or query state.
    $rawEpisodes = [];
    foreach (['firstEpisodes', 'latestEpisodes'] as $group) {
        foreach (($data[$group]['result'] ?? []) as $episode) {
            if (!is_array($episode)) { continue; }
            $row = [];
            foreach (['code', 'title', 'subTitle', 'updateDate', 'deliveryPeriod'] as $field) {
                $row[$field] = kadocomi_text($episode[$field] ?? null);
            }
            $rawEpisodes[$group][] = $row;
        }
    }
    $rawWork = [];
    foreach (['code', 'title', 'summary', 'nextUpdateDateText'] as $field) {
        $rawWork[$field] = kadocomi_text($work[$field] ?? null);
    }
    $rawLd = [];
    foreach (['@type', 'name', 'description', 'keywords'] as $field) {
        $rawLd[$field] = kadocomi_text($ld[$field] ?? null);
    }
    $result['details'] = ['sources' => $sources, 'json_ld' => $rawLd,
        'page_json_work' => $rawWork, 'page_json_episodes' => $rawEpisodes];
    return $result;
}
