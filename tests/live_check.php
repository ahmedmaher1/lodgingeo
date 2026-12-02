<?php
/**
 * Post-deploy verification of the live site (brief §15). Read-only.
 * Usage: php tests/live_check.php [https://lodgingeo.com]
 * Env: WA_DIGITS  digits of the WhatsApp number that must never appear in page HTML (not stored in Git).
 */
declare(strict_types=1);

$base = rtrim($argv[1] ?? 'https://lodgingeo.com', '/');
$wa = preg_replace('/\D+/', '', (string) getenv('WA_DIGITS'));
require dirname(__DIR__) . '/inc/routes.php';

$fails = 0;
$passes = 0;
function ok(bool $c, string $m): void
{
    global $fails, $passes;
    $c ? $passes++ : ($fails++ || true);
    if (!$c) {
        echo "FAIL: $m\n";
    }
}

/** @return array{0:int,1:array<string,string>,2:string} */
function get(string $url, string $method = 'GET'): array
{
    $h = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'lodgingeo-live-check',
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$h) {
            if (preg_match('/^HTTP\//', $line)) {
                $h = [];
            }
            $p = strpos($line, ':');
            if ($p !== false) {
                $k = strtolower(trim(substr($line, 0, $p)));
                $v = trim(substr($line, $p + 1));
                $h[$k] = isset($h[$k]) ? $h[$k] . ', ' . $v : $v;
            }
            return strlen($line);
        },
    ]);
    $body = (string) curl_exec($ch);
    $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$st, $h, $body];
}

// Sitemap: every URL 200 over HTTPS with its real H1.
[$st, $h, $xml] = get("$base/sitemap.xml");
ok($st === 200 && @simplexml_load_string($xml) !== false, 'sitemap.xml is valid XML (200)');
preg_match_all('~<loc>([^<]+)</loc>~', $xml, $m);
ok(count($m[1]) === count(routes()), 'sitemap lists ' . count(routes()) . ' pages');
foreach ($m[1] as $loc) {
    $path = (string) parse_url($loc, PHP_URL_PATH);
    [$st, $h, $html] = get($base . $path);
    $h1 = routes()[$path]['h1'] ?? '';
    ok($st === 200, "$path 200 (got $st)");
    ok($h1 !== '' && str_contains($html, '>' . htmlspecialchars($h1, ENT_QUOTES | ENT_HTML5) . '</h1>'), "$path shows its H1 \"$h1\"");
    if ($wa !== '') {
        ok(!str_contains($html, $wa) && !str_contains($html, substr($wa, -10)), "$path does not contain the WhatsApp number");
    }
    if (in_array($path, ['/', '/hotel-database-sample/'], true)) {
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $js);
        foreach ($js[1] as $b) {
            ok(json_decode($b, true) !== null, "$path JSON-LD parses");
        }
        ok(count($js[1]) > 0, "$path has JSON-LD");
    }
    if ($path === '/') {
        ok(str_contains($h['content-security-policy'] ?? '', "default-src 'self'"), 'CSP header present');
        ok(($h['x-content-type-options'] ?? '') === 'nosniff', 'nosniff header present');
        ok(($h['referrer-policy'] ?? '') === 'strict-origin-when-cross-origin', 'Referrer-Policy header present');
        ok(str_starts_with($h['strict-transport-security'] ?? '', 'max-age=31536000'), 'HSTS header present');
    }
}

// Canonical redirects: first response is a 301 and the chain ends at the canonical URL.
$host = (string) parse_url($base, PHP_URL_HOST);
foreach (["http://$host/" => "$base/", "https://www.$host/" => "$base/", "http://www.$host/" => "$base/", "$base/index.php" => "$base/", "$base/data" => "$base/data/"] as $from => $to) {
    [$st] = get($from);
    if ($st === 0) {
        echo "SKIP: $from not reachable from this network (plain HTTP blocked by a proxy?)\n";
        continue;
    }
    $ch = curl_init($from);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    curl_exec($ch);
    $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $hops = (int) curl_getinfo($ch, CURLINFO_REDIRECT_COUNT);
    curl_close($ch);
    ok($st === 301 && $final === $to && $hops <= 2, "$from 301 -> $to ($hops hops, ends at $final)");
}

// robots.txt
[$st, , $robots] = get("$base/robots.txt");
ok($st === 200 && str_contains($robots, "Sitemap: $base/sitemap.xml"), 'robots.txt valid');

// Denied paths.
foreach (['/.git/config', '/inc/site.php', '/data/columns.json', '/storage/samples/lodgingeo-hotel-data-sample-2026-10.xlsx', '/docs/PLAN.md',
          '/lodgingeo-config.php', '/../lodgingeo-config.php', '/.lodgingeo-config.incoming.php', '/vendor/phpmailer/src/PHPMailer.php',
          '/tests/smoke_test.php', '/.htaccess', '/.hostinger/site.json', '/data/redirects.csv'] as $p) {
    [$st] = get($base . $p);
    ok(in_array($st, [403, 404], true), "$p denied (got $st)");
}

// 404 and WhatsApp.
[$st, , $body] = get("$base/nope/");
ok($st === 404 && str_contains($body, 'noindex'), '/nope/ 404 noindex');
[$st, $h] = get("$base/whatsapp/");
ok($st === 302 && str_starts_with($h['location'] ?? '', 'https://wa.me/'), '/whatsapp/ 302 to wa.me');

// Turnstile on all three forms (active once the keys are in the server config).
[, $h, $contact] = get("$base/contact/?lc=" . time());
if (!str_contains($contact, 'class="cf-turnstile"')) {
    echo "SKIP: Turnstile not active (no keys in lodgingeo-config.php)\n";
} else {
    foreach (["$base/?lc=" . time() => ['sample-form', 'contact-short'], "$base/hotel-database-sample/?lc=" . time() => ['sample-form'], "$base/contact/?lc=" . time() => ['contact-form']] as $url => $ids) {
        [$st, $hh, $html] = get($url);
        foreach ($ids as $id) {
            preg_match('~<form[^>]*id="' . $id . '"[^>]*>(.*?)</form>~s', $html, $fm);
            ok(str_contains($fm[1] ?? '', 'class="cf-turnstile"'), "Turnstile widget inside #$id on " . parse_url($url, PHP_URL_PATH));
        }
        ok(str_contains($html, 'https://challenges.cloudflare.com/turnstile/v0/api.js'), 'Turnstile script on ' . parse_url($url, PHP_URL_PATH));
        foreach (['script-src', 'frame-src', 'connect-src'] as $dir) {
            ok((bool) preg_match('~(^|;|, )\s*' . $dir . ' [^;]*https://challenges\.cloudflare\.com~', $hh['content-security-policy'] ?? ''), "CSP $dir allows challenges.cloudflare.com on " . parse_url($url, PHP_URL_PATH));
        }
    }
    // A POST without a token must be refused before anything is saved or emailed.
    preg_match('~<form[^>]*id="contact-form"[^>]*>(.*?)</form>~s', $contact, $fm);
    preg_match_all('~<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"~', $fm[1] ?? '', $mm, PREG_SET_ORDER);
    $post = ['website' => '', 'name' => 'Live check (no token)', 'email' => 'maher+notoken@lodgingeo.com', 'message' => 'Automated check: this must be refused.'];
    foreach ($mm as $x) {
        $post[$x[1]] = html_entity_decode($x[2], ENT_QUOTES);
    }
    sleep(4);
    $ch = curl_init("$base/contact-submit/");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ["Origin: $base"]]);
    $body = (string) curl_exec($ch);
    $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    ok($st === 400 && str_contains($body, 'Please try again, or email maher@lodgingeo.com.'), 'POST without a Turnstile token is refused');
}

echo "\n$passes passed, $fails failed\n";
exit($fails ? 1 : 0);
