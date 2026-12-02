<?php
/**
 * Smoke test (brief §13). Usage: php tests/smoke_test.php
 * Starts `php -S 127.0.0.1:8080 index.php` with SQLite and MAIL_TRANSPORT=log.
 * Env: SMOKE_PORT (default 8080).
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$port = (int) (getenv('SMOKE_PORT') ?: 8080);
$base = "http://127.0.0.1:$port";
$tmp  = sys_get_temp_dir() . '/lodgingeo-smoke-' . getmypid();
@mkdir($tmp . '/samples', 0777, true);
$fakeWa = '19995550123';
$sampleName = 'lodgingeo-hotel-data-sample-2026-10.xlsx';

/** Write the test server config; the server re-reads it on every request. */
function write_config(array $over = []): void
{
    global $tmp, $fakeWa;
    file_put_contents("$tmp/config.php", '<?php return ' . var_export($over + [
        'ENV' => 'testing', 'DB_DSN' => "sqlite:$tmp/test.sqlite", 'MAIL_TRANSPORT' => 'log', 'MAIL_LOG' => "$tmp/mail.log",
        'ERROR_LOG' => "$tmp/error.log", 'OWNER_NOTIFY_EMAIL' => 'owner@example.com', 'IP_SALT' => 'test-salt', 'APP_SECRET' => 'test-secret',
        'WHATSAPP_NUMBER' => $fakeWa, 'CHECK_DNS' => false, 'SAMPLE_DIR' => "$tmp/samples", 'RATE_LIMIT_IP_HOUR' => 50,
        'MIN_SUBMIT_SECONDS' => 3, 'MAINTENANCE_JOB' => "$tmp/job.json", 'MAINTENANCE_REPORT' => "$tmp/report.json",
    ], true) . ';');
    clearstatcache();
}
write_config();

$fails = 0;
$passes = 0;
function ok(bool $cond, string $msg): void
{
    global $fails, $passes;
    if ($cond) {
        $passes++;
    } else {
        $fails++;
        echo "FAIL: $msg\n";
    }
}

/** @return array{0:int,1:array<string,string>,2:string} */
function req(string $method, string $path, ?array $post = null, array $headers = []): array
{
    global $base;
    $ch = curl_init($base . $path);
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            $p = strpos($line, ':');
            if ($p !== false) {
                $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $respHeaders, $body];
}

function form_fields(string $html, string $formId): array
{
    if (!preg_match('~<form[^>]*id="' . preg_quote($formId, '~') . '"[^>]*>(.*?)</form>~s', $html, $m)) {
        return [];
    }
    preg_match_all('~<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"~', $m[1], $mm, PREG_SET_ORDER);
    $out = [];
    foreach ($mm as $x) {
        $out[$x[1]] = html_entity_decode($x[2], ENT_QUOTES);
    }
    $out['website'] = '';
    return $out;
}

function pdo(): PDO
{
    global $tmp;
    static $p = null;
    return $p ??= new PDO("sqlite:$tmp/test.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function count_rows(string $table): int
{
    try {
        return (int) pdo()->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    } catch (PDOException) {
        return 0;
    }
}

function count_where(string $table, string $where): int
{
    try {
        return (int) pdo()->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn();
    } catch (PDOException) {
        return 0;
    }
}

/** Every email the test server sent (MAIL_TRANSPORT=log). */
function mails(): array
{
    global $tmp;
    $out = [];
    foreach (is_file("$tmp/mail.log") ? (file("$tmp/mail.log", FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        if ($j = json_decode($line, true)) {
            $out[] = $j;
        }
    }
    return $out;
}

function mails_to(string $addr): array
{
    return array_values(array_filter(mails(), fn($m) => $m['to'] === $addr));
}

function lead_row(string $email): array
{
    return pdo()->query('SELECT * FROM leads WHERE email = ' . pdo()->quote($email) . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
}

function message_row(string $email): array
{
    return pdo()->query('SELECT * FROM messages WHERE email = ' . pdo()->quote($email) . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
}

/** The value of one CSP directive. */
function csp_directive(string $csp, string $name): string
{
    foreach (explode(';', $csp) as $d) {
        $d = trim($d);
        if (str_starts_with($d, $name . ' ')) {
            return $d;
        }
    }
    return '';
}

// ---------------------------------------------------------------- start server
$env = array_merge(getenv(), ['LODGINGEO_CONFIG' => "$tmp/config.php"]);
$proc = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0', '-S', "127.0.0.1:$port", 'index.php'], [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes, $root, $env);
register_shutdown_function(function () use ($proc, $tmp) {
    proc_terminate($proc);
    if (is_file("$tmp/error.log") && filesize("$tmp/error.log") > 0) {
        $lines = array_filter(file("$tmp/error.log", FILE_IGNORE_NEW_LINES) ?: [], fn($l) => !str_contains($l, 'Turnstile keys missing'));
        if ($lines) {
            echo "--- PHP error log ---\n" . implode("\n", $lines) . "\n";
        }
    }
});
for ($i = 0; $i < 50; $i++) {
    usleep(100000);
    if (@fsockopen('127.0.0.1', $port)) {
        break;
    }
}

require $root . '/inc/routes.php';
$routes = routes();

// ---------------------------------------------------------------- sitemap pages
[$st, $h, $xml] = req('GET', '/sitemap.xml');
ok($st === 200, 'sitemap.xml returns 200');
ok(str_contains($h['content-type'] ?? '', 'xml'), 'sitemap.xml has an XML content type');
ok(simplexml_load_string($xml) !== false, 'sitemap.xml is valid XML');
preg_match_all('~<loc>([^<]+)</loc>~', $xml, $m);
$locs = $m[1];
ok(count($locs) === count($routes), 'sitemap lists every route (' . count($locs) . '/' . count($routes) . ')');

$titles = $descs = [];
$links = [];
$pages = [];
foreach ($locs as $loc) {
    ok(str_starts_with($loc, 'https://lodgingeo.com/'), "sitemap URL is canonical: $loc");
    $path = substr($loc, strlen('https://lodgingeo.com'));
    [$st, $h, $html] = req('GET', $path);
    $pages[$path] = $html;
    ok($st === 200, "$path returns 200 (got $st)");
    ok(strlen($html) < 60 * 1024, "$path HTML under 60 KB (" . round(strlen($html) / 1024, 1) . ' KB)');
    ok(str_contains($h['content-security-policy'] ?? '', "default-src 'self'"), "$path sends CSP");
    ok(($h['x-content-type-options'] ?? '') === 'nosniff', "$path sends nosniff");
    ok(($h['referrer-policy'] ?? '') === 'strict-origin-when-cross-origin', "$path sends Referrer-Policy");
    ok(str_contains($html, '<html lang="en">'), "$path has lang=en");
    ok(str_contains($html, 'class="skip"'), "$path has a skip link");
    preg_match('~<title>(.*?)</title>~s', $html, $t);
    $title = html_entity_decode($t[1] ?? '', ENT_QUOTES);
    ok($title !== '' && mb_strlen($title) <= 60, "$path title <= 60 chars ($title)");
    preg_match('~<meta name="description" content="([^"]*)"~', $html, $d);
    $desc = html_entity_decode($d[1] ?? '', ENT_QUOTES);
    ok(mb_strlen($desc) >= 140 && mb_strlen($desc) <= 160, "$path description 140-160 chars (" . mb_strlen($desc) . ')');
    $titles[] = $title;
    $descs[] = $desc;
    ok(preg_match_all('~<h1[\s>]~', $html) === 1, "$path has exactly one h1");
    ok(str_contains($html, '<link rel="canonical" href="' . $loc . '">'), "$path canonical is $loc");
    foreach (['og:title', 'og:description', 'og:url', 'og:type', 'og:site_name', 'og:image'] as $og) {
        ok(str_contains($html, 'property="' . $og . '"'), "$path has $og");
    }
    ok(str_contains($html, 'name="twitter:card" content="summary_large_image"'), "$path has twitter:card");
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $js);
    ok(count($js[1]) >= 1, "$path has JSON-LD");
    foreach ($js[1] as $block) {
        ok(json_decode($block, true) !== null, "$path JSON-LD parses");
    }
    if ($path !== '/') {
        ok(str_contains($html, 'aria-label="Breadcrumb"'), "$path has breadcrumbs");
        ok(str_contains($html, '"BreadcrumbList"'), "$path has BreadcrumbList schema");
    }
    ok(str_contains($html, 'class="cta"'), "$path has the closing CTA");
    ok(!str_contains($html, $fakeWa), "$path does not contain the WhatsApp number");
    $text = strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $html));
    ok(!preg_match('/\bAPIs?\b|\bendpoints?\b|query param/i', $text), "$path never mentions an API");
    preg_match('~<main[^>]*>(.*)</main>~s', $html, $main);
    preg_match_all('~href="(/[^"/][^"]*|/)"~', $main[1] ?? '', $hm);
    ok(count(array_unique($hm[1])) >= 3, "$path has at least 3 internal links in main");
    preg_match_all('~href="(/[^"]*)"~', $html, $am);
    foreach ($am[1] as $href) {
        if (!str_starts_with($href, '//')) {
            $links[html_entity_decode($href)][] = $path;
        }
    }
    if (!empty($routes[$path]['guide'])) {
        preg_match('~<article>(.*)</article>~s', $html, $art);
        $words = str_word_count(strip_tags((string) preg_replace('~<pre>.*?</pre>~s', '', $art[1] ?? '')));
        ok($words >= 800 && $words <= 1200, "$path guide is 800-1200 words ($words)");
        ok(str_contains($html, '"@type":"Article"'), "$path has Article schema");
    }
}
ok(count(array_unique($titles)) === count($titles), 'titles are unique');
ok(count(array_unique($descs)) === count($descs), 'descriptions are unique');
ok(str_contains($pages['/'], '"@type":"Organization"') && str_contains($pages['/'], '"@type":"WebSite"'), 'home has Organization and WebSite schema');
foreach (['/', '/hotel-database-sample/', '/data-dictionary/'] as $p) {
    ok(str_contains($pages[$p], '"@type":"Dataset"'), "$p has Dataset schema");
}
foreach (['/', '/faq/'] as $p) {
    ok(str_contains($pages[$p], '"@type":"FAQPage"'), "$p has FAQPage schema");
}

// ---------------------------------------------------------------- internal links and anchors
$cache = $pages;
foreach ($links as $href => $from) {
    $frag = parse_url($href, PHP_URL_FRAGMENT);
    $p = (string) parse_url($href, PHP_URL_PATH);
    $q = parse_url($href, PHP_URL_QUERY);
    $target = $p . ($q ? '?' . $q : '');
    if (!isset($cache[$target])) {
        [$st, $h, $body] = req('GET', $target);
        $expected = $p === '/whatsapp/' ? 302 : 200;
        ok($st === $expected, "internal link $href resolves (got $st, from {$from[0]})");
        $cache[$target] = $body;
    }
    if ($frag) {
        ok(str_contains($cache[$target], 'id="' . $frag . '"'), "anchor #$frag exists on $p (linked from {$from[0]})");
    }
}

// ---------------------------------------------------------------- status codes, redirects, denied paths
[$st, $h, $body] = req('GET', '/nope/');
ok($st === 404, '/nope/ returns 404');
ok(str_contains($body, 'noindex'), '404 page is noindex');
[$st, $h] = req('GET', '/index.php');
ok($st === 301 && ($h['location'] ?? '') === '/', '/index.php 301 to /');
[$st, $h] = req('GET', '/data');
ok($st === 301 && ($h['location'] ?? '') === '/data/', '/data 301 to /data/');
foreach (['/inc/site.php', '/data/columns.json', '/data/redirects.csv', '/docs/PLAN.md', '/storage/samples/' . $sampleName,
          '/vendor/phpmailer/src/PHPMailer.php', '/tests/smoke_test.php', '/tools/build_data.py', '/.hostinger/site.json',
          '/.github/workflows/ci.yml', '/.htaccess'] as $denied) {
    [$st] = req('GET', $denied);
    ok(in_array($st, [403, 404], true), "$denied is denied (got $st)");
}
$csv = array_map('str_getcsv', file($root . '/data/redirects.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
array_shift($csv);
foreach ($csv as [$old, $new, $code]) {
    [$st, $h] = req('GET', $old);
    ok($st === (int) $code && ($h['location'] ?? '') === $new, "redirect $old -> $new ($st " . ($h['location'] ?? '') . ')');
}
[$st, $h, $body] = req('GET', '/robots.txt');
ok($st === 200 && str_contains($body, 'Sitemap: https://lodgingeo.com/sitemap.xml') && str_contains($body, 'Disallow: /download/'), 'robots.txt is valid');
[$st] = req('GET', '/llms.txt');
ok($st === 200, 'llms.txt returns 200');
$siteSrc = (string) file_get_contents($root . '/inc/site.php');
preg_match("~INDEXNOW_KEY\s*=\s*'([a-f0-9]+)'~", $siteSrc, $km);
[$st, $h, $body] = req('GET', '/' . $km[1] . '.txt');
ok($st === 200 && trim($body) === $km[1], 'IndexNow key file is served');
ok(filesize($root . '/assets/site.css') < 15 * 1024, 'CSS under 15 KB');
ok(filesize($root . '/assets/site.js') < 5 * 1024, 'JS under 5 KB');

// WhatsApp
[$st, $h] = req('GET', '/whatsapp/');
ok($st === 302 && str_starts_with($h['location'] ?? '', 'https://wa.me/'), '/whatsapp/ 302 to https://wa.me/');

// ---------------------------------------------------------------- sample-row blocks (Phase A: hidden)
$hasPreview = is_file($root . '/data/sample_preview.json');
ok(str_contains($pages['/'], 'Polygon grade</th>') === $hasPreview, 'home preview table shown only when sample_preview.json exists');
ok(str_contains($pages['/data/hotel-prices-by-booking-site/'], 'class="chart"') === is_file($root . '/data/rates_example.json'), 'rates chart shown only when rates_example.json exists');
ok(str_contains($pages['/data/hotel-contact-data/'], 'id="example"') === $hasPreview, 'contact example rows shown only when sample_preview.json exists');

// ---------------------------------------------------------------- sample form (no Turnstile keys: other checks only)
[, , $html] = req('GET', '/hotel-database-sample/');
$f = form_fields($html, 'sample-form');
ok(isset($f['ts'], $f['csrf'], $f['source_page']), 'sample form has ts, csrf and source_page');
$valid = fn(string $email) => $f + ['name' => 'Test Person', 'email' => $email, 'company' => 'Example Ltd', 'countries' => 'Spain', 'opt_in' => '1'];
$thanks = '/hotel-database-sample/thank-you/?t=';

// Hard failures: saved as spam, no email, normal success response.
$sent = count(mails());
[$st, $h] = req('POST', '/sample-request/', $valid('fast@example.com'));
$fast = lead_row('fast@example.com');
ok($st === 303 && str_starts_with($h['location'] ?? '', $thanks), 'too-fast submit gets the normal success redirect');
ok(($fast['is_spam'] ?? null) == 1 && ($fast['spam_reason'] ?? '') === 'too_fast', 'too-fast submit is saved with is_spam = 1, spam_reason too_fast');
[$st, , $body] = req('GET', $thanks . $fast['token']);
ok($st === 200 && str_contains($body, "We're preparing the latest sample"), 'spam lead sees the normal pending thank-you page');
[$st] = req('GET', '/download/' . $fast['token'] . '/');
ok($st === 410, 'spam lead token never downloads the sample');
sleep(3);
[$st, $h] = req('POST', '/sample-request/', ['website' => 'http://spam.example'] + $valid('hp@example.com'));
$hp = lead_row('hp@example.com');
ok($st === 303 && ($hp['is_spam'] ?? null) == 1 && ($hp['spam_reason'] ?? '') === 'honeypot', 'filled honeypot is saved as spam with the normal success response');
[$st, , $body] = req('POST', '/sample-request/', array_merge($valid(''), ['email' => '']));
ok($st === 422 && str_contains($body, 'Enter your email address.') && str_contains($body, 'aria-describedby="err-sample-email"'), 'missing email is rejected with a linked field error');
[$st] = req('POST', '/sample-request/', array_merge($valid('csrf@example.com'), ['csrf' => str_repeat('0', 64)]));
ok($st === 303 && (lead_row('csrf@example.com')['spam_reason'] ?? '') === 'bad_csrf', 'bad CSRF token is saved as spam');
[$st] = req('POST', '/sample-request/', $valid('x@mailinator.com'));
ok($st === 422 && lead_row('x@mailinator.com') === [], 'disposable email domain is rejected and not saved');
[$st] = req('POST', '/sample-request/', $valid('origin@example.com'), ['Origin: https://evil.example']);
ok($st === 303 && (lead_row('origin@example.com')['spam_reason'] ?? '') === 'cross_origin', 'cross-origin POST is saved as spam');
ok(count(mails()) === $sent, 'hard failures send no email at all');
ok(str_contains((string) @file_get_contents("$tmp/error.log"), 'Turnstile keys missing'), 'missing Turnstile keys log a warning');

// Phase A pending path: no workbook on disk.
@unlink("$tmp/samples/$sampleName");
[$st, $h] = req('POST', '/sample-request/', $valid('pending@example.com'));
ok($st === 303 && str_starts_with($h['location'] ?? '', $thanks), 'valid sample request redirects 303 to thank-you');
$tok1 = substr($h['location'] ?? '', strlen($thanks));
ok(count_where('leads', 'is_spam = 0') === 1 && preg_match('/^[a-f0-9]{64}$/', $tok1) === 1, 'valid sample request creates a lead and a token');
[$st, $h, $body] = req('GET', $thanks . $tok1);
ok($st === 200 && str_contains($body, "We're preparing the latest sample") && str_contains($body, 'noindex'), 'pending thank-you state shows (noindex)');
$owner = array_values(array_filter(mails(), fn($m) => str_contains($m['subject'], 'Sample: Test Person')));
ok($owner && str_contains($owner[0]['subject'], '[send sample manually]') && str_starts_with($owner[0]['subject'], '[Lodgingeo] Sample:'), 'owner notification is tagged [send sample manually]');
$pm = mails_to('pending@example.com');
ok(count($pm) === 1 && !str_contains($pm[0]['text'], '/download/'), 'visitor email sent without a link while pending');
$lead = lead_row('pending@example.com');
ok($lead['company'] === 'Example Ltd' && $lead['source_page'] === '/hotel-database-sample/' && strlen($lead['ip_hash']) === 64 && (int) $lead['is_spam'] === 0, 'lead stores fields, source page and IP hash');

// Same email within 7 days reuses the token; at most one visitor email per address per 24 hours.
[$st, $h] = req('POST', '/sample-request/', $valid('pending@example.com'));
ok(str_ends_with($h['location'] ?? '', $tok1) && count_where('leads', 'is_spam = 0') === 1, 'repeat request reuses the valid token');
ok(count(mails_to('pending@example.com')) === 1, 'repeat request sends no second visitor email within 24 hours');

// Content flags: saved as spam, owner email tagged [Possible spam], no email to the visitor.
[$st] = req('POST', '/sample-request/', array_merge($valid('seo@example.com'), ['company' => 'Best SEO Services Ltd']));
ok($st === 303 && (lead_row('seo@example.com')['spam_reason'] ?? '') === 'term:seo', 'spam term in company is flagged');
ok(mails_to('seo@example.com') === [], 'flagged sample request gets no visitor email');
ok((bool) array_filter(mails(), fn($m) => str_starts_with($m['subject'], '[Lodgingeo][Possible spam] Sample:')), 'flagged sample request reaches the owner tagged [Possible spam]');
[$st] = req('POST', '/sample-request/', array_merge($valid('nm@example.com'), ['name' => 'Visit www.spam-site.xyz now']));
ok($st === 303 && (lead_row('nm@example.com')['spam_reason'] ?? '') === 'link_in_name', 'link in the name is flagged');
[$st] = req('POST', '/sample-request/', array_merge($valid('travel@example.com'), ['company' => 'Hotels.com', 'countries' => 'Seoul, South Korea']));
ok((int) (lead_row('travel@example.com')['is_spam'] ?? 1) === 0, 'normal companies and places (Hotels.com, Seoul) are not flagged');

// Download path: workbook present.
$xlsx = "PK\x03\x04" . str_repeat('x', 2048);
file_put_contents("$tmp/samples/$sampleName", $xlsx);
[$st, $h] = req('POST', '/sample-request/', $valid('ready@example.com'));
$tok2 = substr($h['location'] ?? '', strlen($thanks));
[$st, , $body] = req('GET', $thanks . $tok2);
ok(str_contains($body, '/download/' . $tok2 . '/') && str_contains($body, "We've also emailed you the link."), 'ready thank-you shows the download button');
[$st, $h, $body] = req('GET', '/download/' . $tok2 . '/');
ok($st === 200 && $body === $xlsx, '/download/{token}/ streams the xlsx');
ok(($h['content-type'] ?? '') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'download Content-Type');
ok(($h['content-disposition'] ?? '') === 'attachment; filename="' . $sampleName . '"', 'download Content-Disposition');
ok(($h['x-robots-tag'] ?? '') === 'noindex' && ($h['cache-control'] ?? '') === 'private, no-store', 'download X-Robots-Tag and Cache-Control');
$cnt = (int) pdo()->query("SELECT download_count FROM leads WHERE token='$tok2'")->fetchColumn();
ok($cnt === 1, 'download increments the counter');
ok(str_contains(mails_to('ready@example.com')[0]['text'] ?? '', '/download/' . $tok2 . '/'), 'visitor email contains the download link');
[$st] = req('GET', '/download/' . str_repeat('0', 64) . '/');
ok($st === 410, 'unknown token returns 410');
$expired = str_repeat('e', 64);
pdo()->exec("INSERT INTO leads (created_at,name,email,email_domain,is_free_email,marketing_opt_in,ip_hash,token,token_expires_at,download_count)
             VALUES ('2026-01-01 00:00:00','Old','old@example.com','example.com',0,0,'" . str_repeat('a', 64) . "','$expired','2026-01-08 00:00:00',0)");
[$st, , $body] = req('GET', '/download/' . $expired . '/');
ok($st === 410 && str_contains($body, 'id="sample-form"'), 'expired token returns 410 with the form');
pdo()->exec("UPDATE leads SET download_count = 5 WHERE token='$tok2'");
[$st] = req('GET', '/download/' . $tok2 . '/');
ok($st === 410, 'token past 5 downloads returns 410');
[$st] = req('GET', '/storage/samples/' . $sampleName);
ok(in_array($st, [403, 404], true), 'sample file is not reachable by direct URL');

// ---------------------------------------------------------------- contact forms
[, , $html] = req('GET', '/contact/');
$c = form_fields($html, 'contact-form');
ok(isset($c['ts'], $c['csrf']), 'contact form has ts and csrf');
sleep(3);
[$st, , $body] = req('POST', '/contact-submit/', $c + ['name' => 'Kept Name', 'email' => 'c@example.com', 'message' => '']);
ok($st === 422 && str_contains($body, 'value="Kept Name"') && str_contains($body, 'Enter a message.'), 'contact error keeps typed values');
$secretMessage = 'Counts for Spain please, ref ZX-4417.';
[$st, $h] = req('POST', '/contact-submit/', $c + ['name' => 'Contact Person', 'email' => 'c@example.com', 'company' => 'Acme Hotels Supply',
    'countries' => 'Spain, Greece', 'data' => ['contacts', 'polygons'], 'format' => 'csv', 'frequency' => 'monthly', 'message' => $secretMessage]);
ok($st === 303 && ($h['location'] ?? '') === '/contact/?sent=1#contact-form', 'contact form redirects 303 with success');
ok(count_where('messages', 'is_spam = 0') === 1, 'contact form stores a message');
$msg = message_row('c@example.com');
ok($msg['data_needed'] === 'Contact details, Building polygons' && $msg['frequency'] === 'monthly' && (int) $msg['is_spam'] === 0, 'contact message stores checkboxes and options');
[$st, $h, $body] = req('GET', '/contact/?sent=1');
ok(str_contains($body, 'Your message has been sent') && str_contains($body, 'noindex'), 'contact success message shows (noindex)');
$ownerMail = array_values(array_filter(mails(), fn($m) => str_starts_with($m['subject'], '[Lodgingeo] Contact: Contact Person')));
ok($ownerMail && $ownerMail[0]['reply_to'] === 'c@example.com' && str_contains($ownerMail[0]['text'], $secretMessage), 'owner contact notification with Reply-To and the full message');
$ack = mails_to('c@example.com');
ok(count($ack) === 1 && str_contains($ack[0]['text'], 'Hello Contact Person,') && str_contains($ack[0]['text'], 'We got your message and will reply within 24 hours.')
    && str_contains($ack[0]['text'], 'Ahmed Maher, Lodgingeo'), 'acknowledgement has the agreed text and signature');
ok(!str_contains($ack[0]['text'] ?? '', 'ZX-4417') && !str_contains($ack[0]['text'] ?? '', 'Acme') && !str_contains($ack[0]['text'] ?? '', 'Greece'), 'acknowledgement contains no message text or other typed fields');
[$st] = req('POST', '/contact-submit/', $c + ['name' => 'Contact Person', 'email' => 'c@example.com', 'message' => 'A second question.']);
ok($st === 303 && count(mails_to('c@example.com')) === 1, 'second message from the same address within 24 hours gets no second acknowledgement');

// Content flag: 3 links.
[$st] = req('POST', '/contact-submit/', $c + ['name' => 'Link Person', 'email' => 'links@example.com',
    'message' => 'See http://a.example/x and https://b.example/y and www.c.example today']);
$lm = message_row('links@example.com');
ok($st === 303 && (int) ($lm['is_spam'] ?? 0) === 1 && ($lm['spam_reason'] ?? '') === 'links_in_message', 'message with 3 links is saved as spam (links_in_message)');
ok((bool) array_filter(mails(), fn($m) => str_starts_with($m['subject'], '[Lodgingeo][Possible spam] Contact: Link Person')), 'message with 3 links reaches the owner tagged [Possible spam]');
ok(mails_to('links@example.com') === [], 'message with 3 links gets no auto-reply');

// Home short form.
[, , $html] = req('GET', '/');
$s = form_fields($html, 'contact-short');
sleep(3);
[$st, $h] = req('POST', '/contact-submit/', $s + ['name' => 'Short Form', 'email' => 's@example.com', 'message' => 'Hello']);
ok($st === 303 && ($h['location'] ?? '') === '/?sent=1#contact', 'home short contact form works');
ok(message_row('s@example.com') !== [] && (int) message_row('s@example.com')['is_spam'] === 0, 'short form stores a message');

// Rate limit across all forms combined.
write_config(['RATE_LIMIT_IP_HOUR' => 1]);
$sent = count(mails());
[$st, $h] = req('POST', '/contact-submit/', $c + ['name' => 'Rate Person', 'email' => 'rl@example.com', 'message' => 'Hello again']);
ok($st === 303 && (message_row('rl@example.com')['spam_reason'] ?? '') === 'rate_limit_ip', 'over the combined per-IP limit: saved as spam with the normal success response');
ok(count(mails()) === $sent, 'rate-limited submission sends no email');
write_config();

// ---------------------------------------------------------------- Turnstile (Cloudflare's published test keys only)
$tsSitePass = '1x00000000000000000000AA';
$tsSecretPass = '1x0000000000000000000000000000000AA';
$tsSecretFail = '2x0000000000000000000000000000000AA';
$tsDummy = 'XXXX.DUMMY.TOKEN.XXXX';
write_config(['TURNSTILE_SITE_KEY' => $tsSitePass, 'TURNSTILE_SECRET' => $tsSecretPass]);
foreach (['/' => ['sample-form', 'contact-short'], '/hotel-database-sample/' => ['sample-form'], '/contact/' => ['contact-form']] as $p => $ids) {
    [$st, $h, $html] = req('GET', $p);
    foreach ($ids as $id) {
        preg_match('~<form[^>]*id="' . $id . '"[^>]*>(.*?)</form>~s', $html, $fm);
        ok(str_contains($fm[1] ?? '', 'class="cf-turnstile" data-sitekey="' . $tsSitePass . '"'), "Turnstile widget inside #$id on $p");
    }
    ok(str_contains($html, '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js"'), "Turnstile script loads on $p");
    ok(!str_contains($html, $tsSecretPass), "Turnstile secret never appears in the HTML of $p");
    $csp = $h['content-security-policy'] ?? '';
    foreach (['script-src', 'frame-src', 'connect-src'] as $dir) {
        ok(str_contains(csp_directive($csp, $dir), 'https://challenges.cloudflare.com'), "CSP $dir allows challenges.cloudflare.com on $p");
    }
}
[, , $html] = req('GET', '/contact/');
$t = form_fields($html, 'contact-form');
[, , $html] = req('GET', '/hotel-database-sample/');
$ts = form_fields($html, 'sample-form');
sleep(3);
$rows = count_rows('messages') + count_rows('leads');
$sent = count(mails());
[$st, , $body] = req('POST', '/contact-submit/', $t + ['name' => 'No Token', 'email' => 'notoken@example.com', 'message' => 'Hello']);
ok($st === 400 && str_contains($body, 'Please try again, or email maher@lodgingeo.com.'), 'contact POST without a Turnstile token is refused');
[$st, , $body] = req('POST', '/sample-request/', $ts + ['name' => 'No Token', 'email' => 'notoken2@example.com']);
ok($st === 400 && str_contains($body, 'Please try again, or email maher@lodgingeo.com.'), 'sample POST without a Turnstile token is refused');
ok(count_rows('messages') + count_rows('leads') === $rows && count(mails()) === $sent, 'refused Turnstile submissions save nothing and send nothing');
[$st] = req('POST', '/contact-submit/', $t + ['name' => 'Token Pass', 'email' => 'tspass@example.com', 'message' => 'Hello', 'cf-turnstile-response' => $tsDummy]);
ok($st === 303 && (int) (message_row('tspass@example.com')['is_spam'] ?? 1) === 0 && count(mails_to('tspass@example.com')) === 1, 'always-pass test key: submission accepted and acknowledged');
write_config(['TURNSTILE_SITE_KEY' => $tsSitePass, 'TURNSTILE_SECRET' => $tsSecretFail]);
$rows = count_rows('messages') + count_rows('leads');
[$st, , $body] = req('POST', '/contact-submit/', $t + ['name' => 'Token Fail', 'email' => 'tsfail@example.com', 'message' => 'Hello', 'cf-turnstile-response' => $tsDummy]);
ok($st === 400 && str_contains($body, 'Please try again, or email maher@lodgingeo.com.') && count_rows('messages') + count_rows('leads') === $rows, 'always-fail test key: submission refused and nothing saved');
write_config();

// ---------------------------------------------------------------- maintenance hook (lookup + erase)
file_put_contents("$tmp/job.json", json_encode(['lookup' => ['s@example.com'], 'erase' => ['s@example.com']]));
req('GET', '/faq/');
$rep = json_decode((string) @file_get_contents("$tmp/report.json"), true);
ok(!is_file("$tmp/job.json"), 'maintenance job file is consumed');
ok(count($rep['lookup']['s@example.com']['messages'] ?? []) === 1 && ($rep['erased']['s@example.com']['messages'] ?? 0) === 1, 'maintenance lookup and erase work');
ok(message_row('s@example.com') === [], 'erased message is gone');
[$st] = req('GET', '/.lodgingeo-maintenance.json');
ok(in_array($st, [403, 404], true), 'maintenance job path is denied');

// Reclassify stored rows with the current content rules (flags only, deletes nothing).
pdo()->exec("UPDATE leads SET is_spam = 0, spam_reason = NULL WHERE email = 'nm@example.com'");
$before = count_rows('leads');
file_put_contents("$tmp/job.json", json_encode(['reclassify' => true, 'ip_check' => true, 'spam_summary' => true]));
req('GET', '/faq/');
$rep = json_decode((string) @file_get_contents("$tmp/report.json"), true);
ok(($rep['reclassified']['leads']['link_in_name'] ?? 0) === 1 && (lead_row('nm@example.com')['spam_reason'] ?? '') === 'link_in_name' && count_rows('leads') === $before, 'reclassify marks flagged rows and deletes nothing');
ok(($rep['ip_check']['client_ip_used'] ?? '') === '127.0.0.1' && isset($rep['spam_summary']['leads']['distinct_ip_hashes']), 'ip_check and distinct_ip_hashes are reported');
ok(!str_contains((string) json_encode($rep['spam_summary'] ?? []), '@example.com'), 'spam_summary contains no email addresses');

// Backup and restore.
file_put_contents("$tmp/job.json", json_encode(['export' => true]));
req('GET', '/faq/');
$exp = json_decode((string) @file_get_contents("$tmp/report.json"), true)['export'] ?? [];
$nLeads = count_rows('leads');
$nMsgs = count_rows('messages');
ok(count($exp['leads'] ?? []) === $nLeads && count($exp['messages'] ?? []) === $nMsgs, 'maintenance export returns every lead and message');
pdo()->exec('DELETE FROM leads');
pdo()->exec('DELETE FROM messages');
file_put_contents("$tmp/job.json", json_encode(['import' => $exp]));
req('GET', '/faq/');
ok(count_rows('leads') === $nLeads && count_rows('messages') === $nMsgs, 'maintenance import restores every row');
$restored = pdo()->query("SELECT token FROM leads WHERE email='ready@example.com'")->fetchColumn();
ok($restored === $tok2, 'restored lead keeps its download token');

echo "\n$passes passed, $fails failed\n";
exit($fails > 0 ? 1 : 0);
