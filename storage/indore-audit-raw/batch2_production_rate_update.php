<?php
declare(strict_types=1);

/**
 * Owner-approved production purchase rate update (21 materials max).
 * Credentials: VT_ADMIN_EMAIL, VT_ADMIN_PASS
 */

$base = 'https://veggietokri.com';
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$outDir = getenv('OUTPUT_DIR') ?: '/var/www/html/veggie_tokri/storage/indore-audit-raw';
$timestamp = date('Y-m-d_His');

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

$approvedByCode = [
    "GREEN-PEAS-MATAR" => 72.0,
    "RIDGE-GOURD-TURAI" => 37.0,
    "ROUND-GOURD-TINDA" => 39.0,
    "SPRING-ONION" => 52.0,
    "CURRY-LEAVES-KADI-PATTA" => 127.0,
    "LEMON" => 52.0,
    "MUSTARD-LEAVES-SARSON" => 39.0,
    "BATHUA" => 39.0,
    "CUMIN-SEEDS-JEERA" => 227.0,
    "CORIANDER-SEEDS" => 82.0,
];

final class Http
{
    private string $cookieFile;
    public ?string $csrf = null;
    public string $lastUrl = '';

    public function __construct(private string $base)
    {
        $this->cookieFile = sys_get_temp_dir() . '/vt_rate_' . getmypid() . '.txt';
    }

    public function __destruct()
    {
        @unlink($this->cookieFile);
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, array $fields, bool $multipart = false): array
    {
        return $this->request('POST', $path, $fields, $multipart);
    }

    private function request(string $method, string $path, array $fields = [], bool $multipart = false): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->base . $path;
        $this->lastUrl = $url;
        $ch = curl_init($url);
        $headers = [];
        $body = null;
        if ($method === 'POST') {
            $body = $multipart ? $fields : http_build_query($fields);
            if (!$multipart) {
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            }
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => array_merge($headers, ['User-Agent: VeggieTokri-RateUpdate/1.0']),
            CURLOPT_HEADER => true,
            CURLOPT_POST => $method === 'POST',
            CURLOPT_POSTFIELDS => $method === 'POST' ? $body : null,
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            throw new RuntimeException(curl_error($ch));
        }
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        $respHeaders = substr($raw, 0, $headerSize);
        $bodyStr = substr($raw, $headerSize);
        if (preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $bodyStr, $m)) {
            $this->csrf = $m[1];
        }
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $bodyStr, $m2)) {
            $this->csrf = $m2[1];
        }

        return ['code' => $code, 'body' => $bodyStr, 'ctype' => $ctype, 'headers' => $respHeaders];
    }
}

function login(Http $http, string $email, string $pass): void
{
    $http->get('/admin/login.php');
    if ($http->csrf === null) {
        $http->get('/admin/login');
    }
    if ($http->csrf === null) {
        throw new RuntimeException('No CSRF on login');
    }
    $http->post('/admin/login.php', [
        '_csrf_token' => $http->csrf,
        'email' => $email,
        'password' => $pass,
    ]);
    $dash = $http->get('/admin/dashboard.php');
    if (!str_contains($dash['body'], 'Dashboard') && !str_contains($dash['body'], 'dashboard')) {
        throw new RuntimeException('Login failed');
    }
}

function parseExportCsv(string $csv): array
{
    $rows = [];
    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $csv);
    rewind($fh);
    $headers = null;
    while (($data = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if ($headers === null) {
            $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $data[0]);
            $headers = array_map('strtolower', array_map('trim', $data));
            continue;
        }
        $row = [];
        foreach ($headers as $i => $h) {
            $row[$h] = trim((string) ($data[$i] ?? ''));
        }
        if (($row['raw_material_code'] ?? '') !== '') {
            $rows[strtoupper($row['raw_material_code'])] = $row;
        }
    }
    fclose($fh);

    return $rows;
}

function buildImportCsv(array $exportRows, array $approvedByCode): string
{
    $lines = [['raw_material_code', 'raw_material_name', 'purchase_unit', 'current_rate', 'new_rate']];
    foreach ($approvedByCode as $code => $rate) {
        if (!isset($exportRows[$code])) {
            continue;
        }
        $e = $exportRows[$code];
        $lines[] = [
            $code,
            $e['raw_material_name'],
            $e['purchase_unit'],
            $e['current_rate'],
            number_format($rate, 2, '.', ''),
        ];
    }
    $fh = fopen('php://memory', 'r+');
    foreach ($lines as $line) {
        fputcsv($fh, $line);
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);

    return $csv ?: '';
}

function extractMaterialIdsFromRatesPage(string $html): array
{
    $map = [];
    if (preg_match_all('/<tr[^>]*data-rate-row[^>]*data-current="([^"]+)"[^>]*>.*?name="new_rate\[(\d+)\]".*?<td data-label="Code">([^<]+)</s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $map[strtoupper(trim($match[3]))] = (int) $match[2];
        }
    }
    return $map;
}

$http = new Http($base);
login($http, $email, $pass);

$ratesPage = $http->get('/admin/pricing/rates.php');
if ($http->csrf === null) {
    throw new RuntimeException('No CSRF on rates page');
}
$csrf = $http->csrf;

// Export backup
$exportRes = $http->post('/admin/pricing/rates.php', [
    '_csrf_token' => $csrf,
    'action' => 'export',
]);
$backupPath = $outDir . '/purchase-rates-backup-' . $timestamp . '.csv';
file_put_contents($backupPath, $exportRes['body']);
$exportRows = parseExportCsv($exportRes['body']);

// Build import file (only approved codes present in production)
$importCsv = buildImportCsv($exportRows, $approvedByCode);
$importPath = $outDir . '/purchase-rates-import-batch2-' . $timestamp . '.csv';
file_put_contents($importPath, $importCsv);

$tmpImport = tempnam(sys_get_temp_dir(), 'vtimp');
file_put_contents($tmpImport, $importCsv);
$cFile = new CURLFile($tmpImport, 'text/csv', 'approved-rates.csv');

$ratesPage2 = $http->get('/admin/pricing/rates.php');
$csrf = $http->csrf ?? $csrf;

$upload = $http->post('/admin/pricing/rates.php', [
    '_csrf_token' => $csrf,
    'action' => 'import_upload',
    'rates_csv' => $cFile,
], true);

@unlink($tmpImport);

$previewToken = null;
if (preg_match('/preview=([a-f0-9]+)/i', $http->lastUrl, $tm)) {
    $previewToken = $tm[1];
}
if ($previewToken === null && preg_match('/rates\.php\?preview=([a-f0-9]+)/i', $upload['body'], $tm2)) {
    $previewToken = $tm2[1];
}
if ($previewToken === null) {
    throw new RuntimeException('Import preview token not found — upload may have failed');
}

$previewPage = $http->get('/admin/pricing/rates.php?preview=' . $previewToken);
$csrf = $http->csrf ?? $csrf;
$confirm = $http->post('/admin/pricing/rates.php?preview=' . $previewToken, [
    '_csrf_token' => $csrf,
    'action' => 'import_confirm',
    'token' => $previewToken,
]);

// Re-export verify
$ratesPage3 = $http->get('/admin/pricing/rates.php');
$csrf = $http->csrf ?? $csrf;
$verifyExport = $http->post('/admin/pricing/rates.php', [
    '_csrf_token' => $csrf,
    'action' => 'export',
]);
$verifyPath = $outDir . '/purchase-rates-after-batch2-' . $timestamp . '.csv';
file_put_contents($verifyPath, $verifyExport['body']);
$afterRows = parseExportCsv($verifyExport['body']);

$report = [
    'backup' => $backupPath,
    'import_file' => $importPath,
    'verify_export' => $verifyPath,
    'results' => [],
    'skipped' => [],
];

foreach ($approvedByCode as $code => $target) {
    if (!isset($exportRows[$code])) {
        $report['skipped'][] = ['material' => $code, 'reason' => 'Code not found in production export'];
        continue;
    }
    $prev = (float) $exportRows[$code]['current_rate'];
    $name = $exportRows[$code]['raw_material_name'];
    $unit = $exportRows[$code]['purchase_unit'];
    $after = isset($afterRows[$code]) ? (float) $afterRows[$code]['current_rate'] : null;
    $ok = $after !== null && abs($after - $target) < 0.01;
    $report['results'][] = [
        'material' => $name,
        'code' => $code,
        'material_id' => extractMaterialIdsFromRatesPage($ratesPage3['body'])[$code] ?? null,
        'previous' => $prev,
        'target' => $target,
        'after' => $after,
        'unit' => $unit,
        'verified' => $ok ? 'VERIFIED' : 'MISMATCH',
    ];
}

// batch2: no skips

file_put_contents($outDir . '/rate-update-batch2-result-' . $timestamp . '.json', json_encode($report, JSON_PRETTY_PRINT));
echo json_encode($report, JSON_PRETTY_PRINT) . "\n";