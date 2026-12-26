<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
// PDO doubles and an HTTP trap only; no config.php, real DB, or network access.
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/app/kadocomi_candidates.php';

$checks = 0;
function candidate_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $message); }
    $checks++;
}
class CandidatePDO extends PDO
{
    public array $queries = [];
    public array $services = [['id' => '8']];
    public array $sources = [
        ['id' => '1', 'service_id' => '8', 'external_work_id' => 'KC_019793_S', 'work_id' => '12', 'is_visible' => 0],
        ['id' => '2', 'service_id' => '9', 'external_work_id' => 'KC_019979_S', 'work_id' => '13', 'is_visible' => 1],
    ];
    public bool $fail = false;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($this->fail) { throw new PDOException('SECRET_DB_SENTINEL'); }
        candidate_check(str_starts_with($query, 'SELECT '), 'only SELECT is allowed');
        return new CandidateStatement($this, $query);
    }
}
class CandidateStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private CandidatePDO $pdo, private string $sql) {}
    public function execute(?array $params = null): bool
    {
        $params ??= [];
        preg_match_all('/:([a-z_0-9]+)/', $this->sql, $matches);
        $expected = $matches[1]; $actual = array_keys($params);
        sort($expected); sort($actual);
        candidate_check($expected === $actual && count(array_unique($expected)) === count($expected), 'unique bound placeholders');
        if (str_contains($this->sql, 'FROM services')) {
            candidate_check($params === ['slug' => 'kadocomi'], 'service matched by slug');
            $this->rows = $this->pdo->services;
        } else {
            candidate_check(str_contains($this->sql, 'service_id = :service_id AND external_work_id IN ('), 'composite identity lookup');
            candidate_check(!preg_match('/is_visible|is_active|title/', $this->sql), 'hidden sources included, no title matching');
            $serviceId = (string) $params['service_id']; unset($params['service_id']);
            $this->rows = array_values(array_filter($this->pdo->sources, fn(array $row): bool => $row['service_id'] === $serviceId && in_array($row['external_work_id'], $params, true)));
        }
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
}

$base = 'https://comic-walker.com/detail/';
$first = $base . 'KC_019793_S'; $second = $base . 'KC_019979_S';
$parsed = Biyori\kadocomi_candidate_urls(" \r\n$first\r$second/episodes/ABC_123/?x=1#part\nhttp://COMIC-WALKER.COM/detail/KC_019979_S/\n");
candidate_check($parsed['works'] === ['KC_019793_S' => $first, 'KC_019979_S' => $second] && $parsed['invalid'] === [], 'line endings, blank lines, query, episode and duplicate normalization');
$invalids = ['https://example.com/detail/KC_1_S', 'https://comic-walker.com.evil.test/detail/KC_1_S', 'https://www.comic-walker.com/detail/KC_1_S', 'https://a@comic-walker.com/detail/KC_1_S', 'https://comic-walker.com:443/detail/KC_1_S', 'ftp://comic-walker.com/detail/KC_1_S', 'javascript:alert(1)', 'https://comic-walker.com/detail/KC_1_S/other', 'https://comic-walker.com/detail/%4bC_1_S', '</textarea><script>UNTRUSTED</script>', $base . str_repeat('1', 2050)];
foreach ($invalids as $bad) {
    $badParsed = Biyori\kadocomi_candidate_urls($bad);
    candidate_check($badParsed['works'] === [] && $badParsed['invalid'][0]['url'] === $bad, 'invalid value retained without candidate');
}
foreach (['', " \n\t\r\n", implode("\n", array_fill(0, 501, $first)), implode("\n", array_fill(0, 501, 'invalid'))] as $bad) {
    try { Biyori\kadocomi_candidate_urls($bad); candidate_check(false, 'empty/over-limit rejected'); }
    catch (Biyori\KadocomiError) { candidate_check(true, 'empty/over-limit rejected'); }
}
$pdo = new CandidatePDO();
$matches = Biyori\kadocomi_candidate_matches($pdo, $parsed['works']);
candidate_check(count($pdo->queries) === 2 && $matches['registered'][0]['work_id'] === '12' && $matches['unregistered'][0]['id'] === 'KC_019979_S', 'hidden source registered, other-service source unregistered, two queries');
$large = [];
for ($i = 1; $i <= 500; $i++) { $large[] = $base . 'KC_' . $i . '_S'; }
$largeParsed = Biyori\kadocomi_candidate_urls(implode("\n", $large));
$pdo = new CandidatePDO();
$matches = Biyori\kadocomi_candidate_matches($pdo, $largeParsed['works']);
candidate_check(count($matches['unregistered']) === 500 && count($pdo->queries) === 2, '500 URLs use two SELECTs');
foreach ([[], [['id' => '8'], ['id' => '9']]] as $services) {
    $pdo = new CandidatePDO(); $pdo->services = $services;
    try { Biyori\kadocomi_candidate_matches($pdo, $parsed['works']); candidate_check(false, 'ambiguous service rejected'); }
    catch (Biyori\KadocomiError) { candidate_check(count($pdo->queries) === 1, 'no source query with missing/ambiguous service'); }
}

$dbCalls = 0; $httpCalls = 0;
function candidate_test_db(): PDO { $GLOBALS['dbCalls']++; return $GLOBALS['fixturePDO']; }
function candidate_http_trap(string $url): array { $GLOBALS['httpCalls']++; throw new RuntimeException('HTTP_TRAP'); }
function candidate_render(string $page): array
{
    static $renderCount = 0;
    $path = dirname(__DIR__) . '/admin/' . $page;
    $source = file_get_contents($path);
    $source = str_replace("require __DIR__ . '/includes/bootstrap.php';", '', $source);
    $source = str_replace('__DIR__', var_export(dirname($path), true), $source);
    $source = str_replace('\\Biyori\\db()', '\\candidate_test_db()', $source);
    if (isset($GLOBALS['candidateTestDir'])) {
        $source = str_replace('new \\Biyori\\KadocomiCandidateStore()', 'new \\Biyori\\KadocomiCandidateStore($GLOBALS[\'candidateTestDir\'])', $source);
    }
    $source = str_replace('\\Biyori\\kadocomi_fetch_page(', '\\candidate_http_trap(', $source);
    $source = str_replace('kadocomi_display', 'candidate_display_' . ++$renderCount, $source);
    http_response_code(200);
    ob_start();
    try { eval(substr($source, 5)); return [ob_get_contents(), http_response_code()]; }
    finally { ob_end_clean(); }
}
$_SESSION = ['csrf_token' => str_repeat('a', 64)]; $_GET = []; $_POST = [];
$fixturePDO = new CandidatePDO();
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
$beforeDb = $dbCalls;
foreach ([$second . '/episodes/ABC?x=1', 'http://comic-walker.com/detail/KC_019979_S/'] as $valid) {
    $_GET = ['url' => $valid];
    [$html] = candidate_render('kadocomi_import.php');
    candidate_check(str_contains($html, 'value="' . $second . '"') && $httpCalls === 0 && $dbCalls === $beforeDb, 'GET prefills normalized URL without HTTP or DB');
}
foreach (array_merge($invalids, [['nested']], [null]) as $bad) {
    $_GET = ['url' => $bad];
    [$html] = candidate_render('kadocomi_import.php');
    candidate_check(str_contains($html, 'maxlength="2048" value=""') && $httpCalls === 0 && $dbCalls === $beforeDb, 'invalid GET never prefilled/fetched');
}
$_SERVER['REQUEST_METHOD'] = 'POST'; $_GET = ['url' => $second];
$_POST = ['action' => 'fetch', 'kadocomi_url' => $first, 'csrf_token' => 'bad'];
[$html] = candidate_render('kadocomi_import.php');
candidate_check(str_contains($html, 'value="' . $first . '"') && str_contains($html, 'CSRF確認失敗') && $httpCalls === 0, 'POST wins over GET and invalid CSRF never fetches');
$_POST['csrf_token'] = $_SESSION['csrf_token'];
[$html] = candidate_render('kadocomi_import.php');
candidate_check($httpCalls === 1 && !str_contains($html, 'HTTP_TRAP'), 'only explicit valid POST reaches fetch trap, exception sanitized');
$bootstrap = file_get_contents(dirname(__DIR__) . '/admin/includes/bootstrap.php');
candidate_check(str_contains($bootstrap, 'X-Robots-Tag: noindex, nofollow') && str_contains($bootstrap, 'Cache-Control: no-store'), 'existing admin response policy retained');
echo 'PASS: ' . $checks . ' checks (PDO doubles and HTTP trap; no DB or HTTP access)' . PHP_EOL;
