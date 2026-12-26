<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
// Pure validation tests: do not load config.php or connect to a database.
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/app/work_registration.php';

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
    $checks++;
}

$context = [
    'services' => [['id' => 1, 'name' => 'Test service', 'is_active' => 1]],
    'roles' => [['id' => 2, 'name' => 'Test role']],
    'limits' => ['work' => ['title' => 5]],
    'byte_limits' => [],
    'author_name_limit' => 5,
    'sort_order_max' => 255,
];
$input = [
    'work' => ['title' => '  作品名　', 'status' => 'ongoing', 'is_visible' => '1'],
    'source' => ['service_id' => '1', 'external_work_id' => 'TEST_1', 'official_url' => 'https://example.com/work', 'is_visible' => '1'],
    'authors' => [['name' => '　作者　', 'role_id' => '2', 'sort_order' => '1'], ['name' => '', 'role_id' => 'invalid', 'sort_order' => 'invalid']],
];
[$data, $errors] = \Biyori\validate_registration(\Biyori\registration_values($input, true), $context);
check($errors === [], 'valid minimal registration');
check($data['work']['title'] === '作品名' && $data['authors'][0]['name'] === '作者', 'unicode trimming');
check(count($data['authors']) === 1, 'blank author skipped');
check(!$data['has_episode'], 'empty episode skipped');
check($data['source']['is_fetch_enabled'] === 0 && $data['work']['is_visible'] === 1, 'checkbox normalization');

$bad = $input;
$bad['work']['title'] = '123456';
$bad['work']['status'] = 'invalid';
$bad['source']['service_id'] = '99';
$bad['source']['official_url'] = 'javascript:alert(1)';
$bad['source']['next_update_date'] = '2026-02-30';
$bad['authors'][0]['role_id'] = '99';
$bad['authors'][0]['sort_order'] = '256';
[, $errors] = \Biyori\validate_registration(\Biyori\registration_values($bad, true), $context);
foreach (['work.title', 'work.status', 'source.service_id', 'source.official_url', 'source.next_update_date', 'authors.0.role_id', 'authors.0.sort_order'] as $key) {
    check(isset($errors[$key]), $key . ' rejected');
}

$partial = $input;
$partial['episode'] = ['is_free' => '0'];
[$data, $errors] = \Biyori\validate_registration(\Biyori\registration_values($partial, true), $context);
check($data['has_episode'] && $data['episode']['is_free'] === 0, 'paid episode is nonempty');
foreach (['external_episode_id', 'title', 'official_url'] as $key) {
    check(isset($errors['episode.' . $key]), 'partial episode requires ' . $key);
}
$complete = $input;
$complete['episode'] = ['external_episode_id' => 'E1', 'title' => '第1話', 'official_url' => 'https://example.com/episode', 'published_at' => '2026-09-10T12:00', 'expires_at' => '2026-09-11T12:00', 'is_latest' => '1', 'is_first' => '1', 'is_visible' => '1'];
[$data, $errors] = \Biyori\validate_registration(\Biyori\registration_values($complete, true), $context);
check($errors === [] && $data['has_episode'] && $data['episode']['is_free'] === null, 'complete episode with unknown free state');
check($data['episode']['published_at'] === '2026-09-10 12:00:00', 'datetime normalized');
$complete['episode']['expires_at'] = '2026-09-09T12:00';
[, $errors] = \Biyori\validate_registration(\Biyori\registration_values($complete, true), $context);
check(isset($errors['episode.expires_at']), 'expiry before publication rejected');

$duplicate = $input;
$duplicate['authors'][] = $input['authors'][0];
[, $errors] = \Biyori\validate_registration(\Biyori\registration_values($duplicate, true), $context);
check(isset($errors['authors.2.name']), 'duplicate credit rejected');
$malformed = $input;
$malformed['work']['title'] = ['bad'];
[, $errors] = \Biyori\validate_registration(\Biyori\registration_values($malformed, true), $context);
check(isset($errors['_input']), 'array input rejected');
foreach (['0', '-1', '1.0', '1e2', ' 1', '01', '999999999999999999999', [], null] as $id) {
    check(\Biyori\positive_id($id) === null, 'invalid positive ID');
}
check(\Biyori\positive_id('1') === '1', 'valid positive ID');
check(\Biyori\positive_id('18446744073709551615') === '18446744073709551615', 'unsigned BIGINT maximum');
check(\Biyori\positive_id('18446744073709551616') === null, 'unsigned BIGINT overflow');
check(\Biyori\parsed_date('2024-02-29') === '2024-02-29', 'leap day accepted');
check(\Biyori\parsed_date('2025-02-29') === null, 'invalid leap day rejected');
check(\Biyori\parsed_date("2026-09-10\0") === null, 'null byte in date rejected');
check(!\Biyori\http_url('data:text/html,bad') && \Biyori\http_url('https://example.com/'), 'URL schemes');
check(\Biyori\e('<script>"&') === '&lt;script&gt;&quot;&amp;', 'HTML escaping');
$_SESSION = [];
$token = \Biyori\csrf_token();
check(strlen($token) === 64 && \Biyori\csrf_valid($token), 'CSRF valid');
check(!\Biyori\csrf_valid('bad') && !\Biyori\csrf_valid([]), 'CSRF invalid');
unset($_SESSION['csrf_token']);
check(!\Biyori\csrf_valid($token), 'CSRF old token rejected');

$confirmedContext = \Biyori\registration_constraints() + ['services' => $context['services'], 'roles' => $context['roles']];
$boundary = $input;
$boundary['work']['title'] = str_repeat('漫', 500);
$boundary['work']['synopsis'] = str_repeat('a', 65535);
$boundary['authors'][0]['name'] = str_repeat('者', 255);
$boundary['authors'][0]['sort_order'] = '4294967295';
[, $errors] = \Biyori\validate_registration(\Biyori\registration_values($boundary, true), $confirmedContext);
check($errors === [], 'confirmed schema maximum lengths');
$boundary['work']['title'] .= '漫';
$boundary['work']['synopsis'] = str_repeat('漫', 21846);
$boundary['authors'][0]['name'] .= '者';
$boundary['authors'][0]['sort_order'] = '4294967296';
[, $errors] = \Biyori\validate_registration(\Biyori\registration_values($boundary, true), $confirmedContext);
foreach (['work.title', 'work.synopsis', 'authors.0.name', 'authors.0.sort_order'] as $key) {
    check(isset($errors[$key]), 'schema boundary rejected: ' . $key);
}
foreach ([['source', 'external_work_id', 150], ['source', 'title', 500], ['source', 'label', 255], ['episode', 'external_episode_id', 200], ['episode', 'title', 500], ['episode', 'number_label', 100]] as [$group, $key, $limit]) {
    $boundary = $input;
    $boundary[$group][$key] = str_repeat('x', $limit + 1);
    [, $errors] = \Biyori\validate_registration(\Biyori\registration_values($boundary, true), $confirmedContext);
    check(isset($errors[$group . '.' . $key]), 'column overflow: ' . $group . '.' . $key);
}
foreach ([['source', 'official_url'], ['source', 'thumbnail_url'], ['episode', 'official_url']] as [$group, $key]) {
    $boundary = $input;
    $boundary[$group][$key] = 'https://example.com/' . str_repeat('a', 1000);
    [, $errors] = \Biyori\validate_registration(\Biyori\registration_values($boundary, true), $confirmedContext);
    check(isset($errors[$group . '.' . $key]), 'URL column overflow: ' . $group . '.' . $key);
}
// PDO doubles exercise control flow without opening a connection or issuing SQL.
class MemoryPDO extends PDO
{
    public array $tables = ['works' => [], 'work_sources' => [], 'creators' => [], 'work_creators' => [], 'episodes' => []];
    public array $calls = [];
    public array $responses = [];
    public ?string $failTable = null;
    public bool $duplicateRace = false;
    public bool $lockAvailable = true;
    public bool $released = false;
    public int $commits = 0;
    public int $rollbacks = 0;
    private bool $transaction = false;
    private array $snapshot = [];
    private int $sequence = 100;
    private string $insertId = '0';
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->calls[] = $query;
        return new MemoryStatement($this, $query);
    }
    public function beginTransaction(): bool { $this->snapshot = $this->tables; $this->transaction = true; return true; }
    public function inTransaction(): bool { return $this->transaction; }
    public function commit(): bool { $this->commits++; $this->transaction = false; return true; }
    public function rollBack(): bool { $this->rollbacks++; $this->tables = $this->snapshot; $this->transaction = false; return true; }
    public function lastInsertId(?string $name = null): string|false { return $this->insertId; }
    public function run(string $sql, array $parameters): array
    {
        preg_match_all('/:([a-z_]+)/', $sql, $matches);
        $expected = $matches[1];
        $actual = array_keys($parameters);
        sort($expected); sort($actual);
        check($expected === $actual && count($expected) === count(array_unique($expected)), 'SQL placeholders match bound values');
        if (str_starts_with($sql, 'SELECT GET_LOCK')) { return [[$this->lockAvailable ? 1 : 0]]; }
        if (str_starts_with($sql, 'SELECT RELEASE_LOCK')) { $this->released = true; return [[1]]; }
        if (str_starts_with($sql, 'SELECT id FROM work_sources')) {
            foreach ($this->tables['work_sources'] as $row) {
                if ($row['service_id'] === $parameters['service_id'] && $row['external_work_id'] === $parameters['external_work_id']) { return [['id' => $row['id']]]; }
            }
            return [];
        }
        if (str_starts_with($sql, 'SELECT id FROM creators')) {
            foreach ($this->tables['creators'] as $row) {
                if ($row['name'] === $parameters['name']) { return [['id' => $row['id']]]; }
            }
            return [];
        }
        if (preg_match('/\AINSERT INTO ([a-z_]+) \(([^)]+)\) VALUES/', $sql, $match)) {
            $table = $match[1];
            check($this->transaction, 'insert is inside transaction');
            $columns = array_map('trim', explode(',', $match[2]));
            sort($columns);
            check($columns === $actual, 'INSERT column names match parameters');
            if ($this->duplicateRace && $table === 'work_sources') {
                $exception = new PDOException('SECRET_SENTINEL');
                $exception->errorInfo = ['23000', 1062, 'SECRET_SENTINEL'];
                throw $exception;
            }
            if ($this->failTable === $table) { throw new PDOException('SECRET_SENTINEL'); }
            $this->insertId = (string) ++$this->sequence;
            $this->tables[$table][] = ['id' => $this->insertId] + $parameters;
            return [];
        }
        if ($this->responses !== []) { return array_shift($this->responses); }
        throw new RuntimeException('Unexpected fixture query');
    }
}

class MemoryStatement extends PDOStatement
{
    private array $rows = [];
    private array $bound = [];
    public function __construct(private MemoryPDO $database, private string $sql) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { $this->bound[ltrim((string) $param, ':')] = $value; return true; }
    public function execute(?array $params = null): bool { $this->rows = $this->database->run($this->sql, $params ?? $this->bound); return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed { $row = array_shift($this->rows); return $row === null ? false : array_values($row)[$column]; }
}

[$minimalData] = \Biyori\validate_registration(\Biyori\registration_values($input, true), $confirmedContext);
$memory = new MemoryPDO();
$workId = \Biyori\register_work($memory, $minimalData);
check($workId === '101' && $memory->commits === 1 && $memory->rollbacks === 0 && $memory->released, 'successful commit and lock release');
check(count($memory->tables['works']) === 1 && count($memory->tables['work_sources']) === 1 && count($memory->tables['creators']) === 1 && count($memory->tables['work_creators']) === 1 && $memory->tables['episodes'] === [], 'minimal registration writes exactly expected rows');
check($memory->tables['works'][0]['title_search'] === null && $memory->tables['work_sources'][0]['last_fetched_at'] === null, 'nullable fields mapped to confirmed columns');
check($memory->tables['work_sources'][0]['source_url'] === $input['source']['official_url'], 'official URL maps to source_url');
$before = $memory->tables;
try { \Biyori\register_work($memory, $minimalData); check(false, 'duplicate must fail'); } catch (\Biyori\DuplicateWorkSource) {}
check($memory->tables === $before && $memory->rollbacks === 1, 'duplicate lookup rolls back with no additions');

$withEpisode = $input;
$withEpisode['authors'][] = ['name' => 'Second', 'role_id' => '2', 'sort_order' => '2'];
$withEpisode['episode'] = ['external_episode_id' => 'E1', 'title' => 'Episode', 'number_label' => '1', 'official_url' => 'https://example.com/episode', 'is_free' => '0', 'is_latest' => '1', 'is_first' => '1', 'is_visible' => '1'];
[$fullData, $errors] = \Biyori\validate_registration(\Biyori\registration_values($withEpisode, true), $confirmedContext);
check($errors === [], 'complete transaction fixture valid');
$memory = new MemoryPDO();
$memory->tables['creators'][] = ['id' => '7', 'name' => '作者'];
\Biyori\register_work($memory, $fullData);
check(count($memory->tables['creators']) === 2 && $memory->tables['work_creators'][0]['creator_id'] === '7', 'existing creator reused and new creator added');
$episode = $memory->tables['episodes'][0];
check($episode['episode_number'] === '1' && $episode['episode_url'] === 'https://example.com/episode' && $episode['is_free'] === 0 && $episode['available_until'] === null, 'episode confirmed-column mapping');
check($episode['first_detected_at'] === $episode['created_at'] && $episode['last_detected_at'] === $episode['updated_at'], 'manual detection timestamps initialized');
foreach (['works', 'work_sources', 'creators', 'work_creators', 'episodes'] as $table) {
    $memory = new MemoryPDO();
    $snapshot = $memory->tables;
    $memory->failTable = $table;
    try { \Biyori\register_work($memory, $fullData); check(false, 'failure injection'); }
    catch (RuntimeException $exception) {
        check(!str_contains($exception->getMessage(), 'SECRET_SENTINEL') && $exception->getPrevious() === null, 'exception sanitized');
    }
    check($memory->tables === $snapshot && $memory->commits === 0 && $memory->rollbacks === 1 && $memory->released, 'rollback at ' . $table);
}
$memory = new MemoryPDO();
$memory->duplicateRace = true;
try { \Biyori\register_work($memory, $fullData); check(false, 'unique constraint race'); } catch (\Biyori\DuplicateWorkSource) {}
check($memory->tables['works'] === [] && $memory->rollbacks === 1 && $memory->released, 'unique-constraint race removes newly inserted work');
$memory = new MemoryPDO();
$memory->lockAvailable = false;
try { \Biyori\register_work($memory, $fullData); check(false, 'lock timeout'); } catch (RuntimeException) {}
check($memory->tables['works'] === [] && $memory->commits === 0 && $memory->rollbacks === 0, 'lock timeout writes nothing');

require_once dirname(__DIR__) . '/app/works.php';
$memory = new MemoryPDO();
$memory->responses = [[]];
check(\Biyori\public_works($memory) === [], 'public list empty');
$row = ['id' => '1', 'title' => '<Work>', 'status' => 'ongoing', 'source_id' => '2', 'official_url' => 'https://example.com/', 'label' => null, 'next_update_date' => null, 'last_published_at' => null, 'service_name' => 'Service'];
$memory = new MemoryPDO();
$memory->responses = [[$row, array_replace($row, ['source_id' => '3'])], [['work_id' => '1', 'name' => 'Author', 'role_name' => 'Role']]];
$result = \Biyori\public_works($memory);
check(count($result) === 1 && count($result[0]['sources']) === 2 && count($result[0]['authors']) === 1, 'one card per work with multiple sources');
check(str_contains($memory->calls[0], 'w.is_visible = :work_visible AND ws.is_visible = :source_visible AND s.is_active = :service_active'), 'list SQL visibility conditions');
$memory = new MemoryPDO();
$memory->responses = [[]];
check(\Biyori\public_work($memory, '1') === null, 'missing or invisible detail');
$memory = new MemoryPDO();
$memory->responses = [[['id' => '1', 'title' => 'Title', 'status' => 'unknown']], [], [['id' => '2', 'official_url' => 'https://example.com/', 'service_name' => 'Service']]];
$result = \Biyori\public_work($memory, '1');
check(!array_key_exists('synopsis', $result) && !array_key_exists('episodes', $result), 'public detail omits synopsis and episodes');
check(count($memory->calls) === 3, 'public detail does not query episodes');
check(!preg_match('/description|label_name|next_update_date|last_published_at|episodes|thumbnail|tags/', implode(' ', $memory->calls)), 'detail SQL excludes restricted data');

// Render production templates with only the connection/bootstrap replaced in memory.
function render_fixture(string $relativePath, MemoryPDO $memory): array
{
    $path = dirname(__DIR__) . '/' . $relativePath;
    $source = file_get_contents($path);
    $source = str_replace(["require_once __DIR__ . '/includes/bootstrap.php';", "require __DIR__ . '/includes/bootstrap.php';"], '', $source);
    $source = str_replace('\\Biyori\\db()', '$memory', $source);
    $source = str_replace('__DIR__', var_export(dirname($path), true), $source);
    http_response_code(200);
    ob_start();
    eval(substr($source, 5));
    return [ob_get_clean(), http_response_code()];
}
$_COOKIE = [];
$_GET = ['work_id' => 'invalid'];
[$html, $status] = render_fixture('work.php', new MemoryPDO());
check($status === 404 && str_contains($html, '作品が見つかりません') && str_contains($html, 'site-footer'), 'invalid ID renders common 404');
$_GET = ['work_id' => '1'];
$memory = new MemoryPDO(); $memory->responses = [[]];
[$html, $status] = render_fixture('work.php', $memory);
check($status === 404, 'missing detail HTTP 404');
$memory = new MemoryPDO(); $memory->responses = [[]];
[$html] = render_fixture('works.php', $memory);
check(str_contains($html, '作品はただいま準備中です'), 'empty list copy');
$memory = new MemoryPDO();
$memory->responses = [[$row], [['work_id' => '1', 'name' => '<Author>', 'role_name' => '<Role>']]];
[$html] = render_fixture('works.php', $memory);
check(str_contains($html, '&lt;Work&gt;') && str_contains($html, '&lt;Author&gt;') && !str_contains($html, '<img'), 'list escapes text and has no thumbnails');
check(!preg_match('/掲載レーベル|次回更新予定日|直近公開日時|エピソード/', $html), 'list omits restricted sections');
check(!preg_match('/description|label_name|next_update_date|last_published_at|episodes|thumbnail|tags/', implode(' ', $memory->calls)), 'list SQL excludes restricted data');
$memory = new MemoryPDO();
$memory->responses = [[['id' => '1', 'title' => '<Title>', 'synopsis' => '<script>alert(1)</script>', 'status' => 'ongoing']], [], [['id' => '2', 'official_url' => 'https://example.com/?a=1&b=2', 'label' => '<Label>', 'next_update_date' => null, 'last_published_at' => null, 'service_name' => '<Service>']], [['id' => '3', 'title' => '<Episode>', 'number_label' => '1', 'official_url' => 'javascript:alert(1)', 'published_at' => null, 'is_free' => 0, 'is_latest' => 1, 'is_first' => 1, 'service_name' => '<Service>']]];
[$html, $status] = render_fixture('work.php', $memory);
check($status === 200 && str_contains($html, '&lt;Title&gt;') && str_contains($html, '&lt;Service&gt;'), 'detail escapes allowed content');
check(!str_contains($html, 'alert(1)') && !str_contains($html, '&lt;Episode&gt;') && !str_contains($html, '&lt;Label&gt;'), 'restricted fixture values absent from entire HTML');
check(str_contains($html, 'target="_blank" rel="noopener noreferrer"') && str_contains($html, '?a=1&amp;b=2') && !str_contains($html, 'javascript:') && !str_contains($html, '<img'), 'detail external links safe and images absent');
check(!preg_match('/エピソード一覧|episode-list|掲載レーベル|次回更新予定日|>有料<|>最新話<|>第1話</', $html), 'episode section and imported metadata absent');
check(str_contains($html, '作品の最新情報・あらすじ・公開話は公式サイトでご確認ください。'), 'original official-site guidance');
check(str_contains($html, '<title>&lt;Title&gt; | WEBまんが日和</title>') && str_contains($html, '<meta name="description" content="WEBまんが日和は、'), 'title and original meta description retained');
$memory = new MemoryPDO();
$memory->responses = [[['id' => '1', 'title' => 'Title', 'status' => 'unknown']], [], []];
[$html, $status] = render_fixture('work.php', $memory);
check($status === 404, 'source hidden between reads returns 404');
$memory = new MemoryPDO();
$memory->responses = [[['id' => '1', 'title' => 'Title', 'status' => 'unknown']], [], [['id' => '2', 'official_url' => 'javascript:alert(1)', 'service_name' => 'Service']]];
[$html] = render_fixture('work.php', $memory);
check(!str_contains($html, 'javascript:') && !str_contains($html, '公式作品ページを見る'), 'invalid official work URL omitted');
foreach (['works.php', 'work.php'] as $page) {
    [$html, $status] = render_fixture($page, new MemoryPDO());
    check($status === 503 && str_contains($html, '現在、作品情報を取得できません。') && !str_contains($html, 'Unexpected fixture query'), 'public failure stays sanitized: ' . $page);
}
$memory = new MemoryPDO();
$memory->responses = [[['id' => '1', 'name' => '<Service>', 'base_url' => 'https://example.com/?a=1&b=2', 'description' => 'IMPORTED_DESCRIPTION_SENTINEL'], ['id' => '2', 'name' => 'Invalid URL', 'base_url' => 'javascript:alert(1)', 'description' => null]]];
[$html] = render_fixture('services.php', $memory);
check(str_contains($html, '&lt;Service&gt;') && !str_contains($html, 'IMPORTED_DESCRIPTION_SENTINEL') && !str_contains($memory->calls[0], 'description'), 'services omit unverified descriptions from SQL and HTML');
check(str_contains($html, '?a=1&amp;b=2') && str_contains($html, 'target="_blank" rel="noopener noreferrer"') && !str_contains($html, 'javascript:'), 'service links remain safe');
foreach (['index.php', 'search.php', 'updates.php'] as $page) {
    $memory = new MemoryPDO();
    [$html, $status] = render_fixture($page, $memory);
    check($status === 200 && str_contains($html, '準備中') && $memory->calls === [], 'placeholder has no imported data query: ' . $page);
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $input;
$_POST['work']['title'] = '<script>input</script>';
$_POST['source']['next_update_date'] = '2026-02-30';
$_POST['authors'][0]['sort_order'] = 'invalid-order';
$_POST['csrf_token'] = 'invalid-token';
$_POST['form_complete'] = '1';
$memory = new MemoryPDO();
$memory->responses = [$context['services'], $context['roles']];
[$html] = render_fixture('admin/work_add.php', $memory);
check(str_contains($html, '送信内容を確認できませんでした') && $memory->tables['works'] === [], 'invalid CSRF does not write');
check(str_contains($html, 'value="&lt;script&gt;input&lt;/script&gt;"') && str_contains($html, 'value="2026-02-30"') && str_contains($html, 'value="invalid-order"'), 'invalid inputs preserved and escaped');
check(str_contains($html, 'name="authors[0][name]"') && str_contains($html, 'id="author-row-template"') && str_contains($html, 'data-add-author hidden'), 'first author without JS and additional-row template');
check(str_contains($html, '<meta name="robots" content="noindex, nofollow">') && str_contains($html, '公開画面へ戻る'), 'admin noindex and public link');

echo 'PASS: ' . $checks . ' checks (PDO doubles only; no DB connection or writes)' . PHP_EOL;
