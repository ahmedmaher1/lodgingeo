<?php
/**
 * Owner-only maintenance jobs, for erasure requests and post-deploy test cleanup.
 *
 * Upload a JSON job as public_html/.lodgingeo-maintenance.json (a dotfile, denied over HTTP;
 * only the hosting account can write it). The next request runs it once, deletes the job file
 * and writes the result to storage/maintenance-report.json (denied over HTTP).
 *
 *   {"lookup": ["a@example.com"], "erase": ["a@example.com"], "error_log_tail": 50, "clear_report": false}
 *   {"export": true}                         full backup of leads and messages into the report
 *   {"import": {"leads": [...], "messages": [...]}}   restore rows from an export (ids are reassigned)
 *   {"spam_summary": true}                   aggregate spam analysis: no message text, no email addresses
 *   {"reclassify": true}                     mark stored rows that the current content rules flag (is_spam/spam_reason only)
 *   {"ip_check": true}                       compare REMOTE_ADDR with the proxy headers on this (the owner's) request
 */
declare(strict_types=1);

function run_maintenance(): void
{
    $jobFile = (string) cfg('MAINTENANCE_JOB', ROOT . '/.lodgingeo-maintenance.json');
    $reportFile = (string) cfg('MAINTENANCE_REPORT', ROOT . '/storage/maintenance-report.json');
    if (!is_file($jobFile)) {
        return;
    }
    $job = json_decode((string) file_get_contents($jobFile), true);
    @unlink($jobFile);
    if (!is_array($job)) {
        return;
    }
    if (!empty($job['clear_report'])) {
        @unlink($reportFile);
        return;
    }
    $emails = fn(string $k) => array_values(array_filter(array_map(fn($e) => strtolower(trim((string) $e)), (array) ($job[$k] ?? []))));
    $pdo = db();
    $report = ['ran_at' => gmdate('c'), 'lookup' => [], 'erased' => []];

    foreach ($emails('lookup') as $email) {
        $l = $pdo->prepare('SELECT id, created_at, source_page, is_free_email, download_count, token_expires_at, SUBSTR(token, 1, 8) AS token_prefix FROM leads WHERE email = ?');
        $l->execute([$email]);
        $m = $pdo->prepare('SELECT id, created_at, form, data_needed FROM messages WHERE email = ?');
        $m->execute([$email]);
        $report['lookup'][$email] = ['leads' => $l->fetchAll(), 'messages' => $m->fetchAll()];
    }
    foreach ($emails('erase') as $email) {
        $a = $pdo->prepare('DELETE FROM leads WHERE email = ?');
        $a->execute([$email]);
        $b = $pdo->prepare('DELETE FROM messages WHERE email = ?');
        $b->execute([$email]);
        $c = $pdo->prepare('DELETE FROM rate_events WHERE kind = ? AND key_hash = ?');
        $c->execute(['email', email_key($email)]);
        $report['erased'][$email] = ['leads' => $a->rowCount(), 'messages' => $b->rowCount(), 'rate_events' => $c->rowCount()];
    }
    if (!empty($job['export'])) {
        $report['export'] = [
            'leads' => $pdo->query('SELECT * FROM leads ORDER BY id')->fetchAll(),
            'messages' => $pdo->query('SELECT * FROM messages ORDER BY id')->fetchAll(),
        ];
    }
    if (isset($job['import']) && is_array($job['import'])) {
        $report['imported'] = [];
        foreach (['leads', 'messages'] as $table) {
            $cols = maintenance_columns($table);
            $count = 0;
            foreach ((array) ($job['import'][$table] ?? []) as $row) {
                $row = array_intersect_key((array) $row, array_flip($cols));
                if (!$row) {
                    continue;
                }
                $names = array_keys($row);
                $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')';
                $pdo->prepare($sql)->execute(array_values($row));
                $count++;
            }
            $report['imported'][$table] = $count;
        }
    }
    if (!empty($job['reclassify'])) {
        $report['reclassified'] = reclassify_spam($pdo);
    }
    if (!empty($job['ip_check'])) {
        $xff = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        $report['ip_check'] = [
            'remote_addr' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'x_real_ip' => (string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''),
            'x_forwarded_for_first' => $xff,
            'client_ip_used' => client_ip(),
        ];
    }
    if (!empty($job['spam_summary'])) {
        $report['spam_summary'] = spam_summary($pdo);
    }
    $n = (int) ($job['error_log_tail'] ?? 0);
    if ($n > 0) {
        $log = (string) cfg('ERROR_LOG', '');
        $lines = is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $report['error_log_tail'] = array_slice($lines, -min($n, 200));
    }
    @file_put_contents($reportFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
}

/** Columns that may be restored (never the id). */
function maintenance_columns(string $table): array
{
    return $table === 'leads'
        ? ['created_at', 'name', 'email', 'email_domain', 'is_free_email', 'company', 'countries', 'marketing_opt_in', 'source_page',
           'landing_page', 'referrer', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'ip_hash', 'user_agent', 'token',
           'token_expires_at', 'download_count', 'first_downloaded_at', 'last_downloaded_at', 'is_spam', 'spam_reason']
        : ['created_at', 'form', 'name', 'email', 'company', 'countries', 'data_needed', 'format', 'frequency', 'message', 'source_page',
           'landing_page', 'referrer', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'ip_hash', 'user_agent', 'is_spam', 'spam_reason'];
}

/**
 * Aggregate view of stored submissions for spam analysis. Returns counts only:
 * no message text, names or email addresses (email domains and hash prefixes only).
 */
function spam_summary(PDO $pdo): array
{
    $out = ['proxy_headers_seen' => array_values(array_filter(array_keys($_SERVER), fn($k) => preg_match(
        '/^HTTP_(X_FORWARDED_FOR|X_REAL_IP|CF_CONNECTING_IP|TRUE_CLIENT_IP|X_CLIENT_IP|FORWARDED|X_FORWARDED_PROTO|CDN_LOOP|X_HCDN.*)$/', $k)))];
    $stop = array_flip(['that', 'this', 'with', 'from', 'your', 'have', 'will', 'what', 'about', 'there', 'their', 'would', 'could',
        'which', 'when', 'were', 'been', 'they', 'them', 'into', 'just', 'like', 'also', 'more', 'some', 'only', 'other', 'than', 'then',
        'here', 'hello', 'thank', 'thanks', 'please', 'regards', 'need', 'want', 'data', 'hotel', 'hotels']);
    foreach (['leads' => 'source_page', 'messages' => 'form'] as $table => $formCol) {
        $rows = $pdo->query("SELECT * FROM $table ORDER BY created_at")->fetchAll();
        $t = ['total' => count($rows), 'distinct_ip_hashes' => count(array_unique(array_column($rows, 'ip_hash'))), 'already_marked_spam' => 0, 'by_form' => [], 'by_day' => [], 'by_hour_utc' => [],
              'links' => ['rows_with_link_in_text' => 0, 'rows_with_2plus_links' => 0, 'rows_with_link_in_name' => 0, 'link_tlds' => []],
              'would_flag_now' => [], 'top_ip_hash_prefixes' => [], 'top_email_domains' => [], 'free_email_rows' => 0,
              'top_user_agents' => [], 'gaps_under_60s_same_ip' => 0, 'empty_referrer_and_landing' => 0, 'top_words' => []];
        $ips = $domains = $uas = $words = $tlds = [];
        $lastByIp = [];
        foreach ($rows as $r) {
            $t['already_marked_spam'] += (int) ($r['is_spam'] ?? 0);
            $f = (string) ($r[$formCol] ?? '');
            $t['by_form'][$f] = ($t['by_form'][$f] ?? 0) + 1;
            $day = substr((string) $r['created_at'], 0, 10);
            $t['by_day'][$day] = ($t['by_day'][$day] ?? 0) + 1;
            $hour = substr((string) $r['created_at'], 11, 2);
            $t['by_hour_utc'][$hour] = ($t['by_hour_utc'][$hour] ?? 0) + 1;
            $text = (string) ($r['message'] ?? '') . ' ' . (string) ($r['company'] ?? '') . ' ' . (string) ($r['countries'] ?? '');
            $links = count_links($text);
            $t['links']['rows_with_link_in_text'] += $links > 0 ? 1 : 0;
            $t['links']['rows_with_2plus_links'] += count_links((string) ($r['message'] ?? '')) >= 2 ? 1 : 0;
            $t['links']['rows_with_link_in_name'] += (count_links((string) $r['name']) > 0 || has_bare_domain((string) $r['name'])) ? 1 : 0;
            if (preg_match_all('~(?:https?://|www\.)([^\s/?#]+)~i', $text, $mm)) {
                foreach ($mm[1] as $host) {
                    $tld = strtolower((string) substr(strrchr($host, '.') ?: '', 1));
                    if ($tld !== '') {
                        $tlds[$tld] = ($tlds[$tld] ?? 0) + 1;
                    }
                }
            }
            $flag = content_flag_reason(['name' => (string) $r['name'], 'company' => (string) ($r['company'] ?? ''),
                'countries' => (string) ($r['countries'] ?? ''), 'message' => (string) ($r['message'] ?? '')]);
            $flagKey = $flag ?? 'not_flagged';
            $t['would_flag_now'][$flagKey] = ($t['would_flag_now'][$flagKey] ?? 0) + 1;
            $ip = substr((string) $r['ip_hash'], 0, 8);
            $ips[$ip] = ($ips[$ip] ?? 0) + 1;
            $ts = strtotime((string) $r['created_at']);
            if (isset($lastByIp[$ip]) && $ts - $lastByIp[$ip] < 60) {
                $t['gaps_under_60s_same_ip']++;
            }
            $lastByIp[$ip] = $ts;
            $d = strtolower((string) substr(strrchr((string) $r['email'], '@') ?: '', 1));
            $domains[$d] = ($domains[$d] ?? 0) + 1;
            $t['free_email_rows'] += in_array($d, FREE_EMAIL_DOMAINS, true) ? 1 : 0;
            $ua = mb_substr((string) ($r['user_agent'] ?? ''), 0, 60);
            $uas[$ua] = ($uas[$ua] ?? 0) + 1;
            $t['empty_referrer_and_landing'] += (empty($r['referrer']) && empty($r['landing_page'])) ? 1 : 0;
            foreach (preg_split('/[^\p{L}]+/u', mb_strtolower((string) ($r['message'] ?? ''))) ?: [] as $w) {
                if (mb_strlen($w) >= 4 && !isset($stop[$w])) {
                    $words[$w] = ($words[$w] ?? 0) + 1;
                }
            }
        }
        foreach (['top_ip_hash_prefixes' => $ips, 'top_email_domains' => $domains, 'top_user_agents' => $uas, 'top_words' => $words] as $k => $arr) {
            arsort($arr);
            $t[$k] = array_slice($arr, 0, $k === 'top_words' ? 25 : 10, true);
        }
        arsort($tlds);
        $t['links']['link_tlds'] = array_slice($tlds, 0, 10, true);
        ksort($t['by_day']);
        ksort($t['by_hour_utc']);
        $out[$table] = $t;
    }
    return $out;
}

/** Apply the current content rules to stored rows not yet marked; returns counts per reason. Deletes nothing. */
function reclassify_spam(PDO $pdo): array
{
    $out = [];
    foreach (['leads', 'messages'] as $table) {
        $rows = $pdo->query("SELECT id, name, company, countries" . ($table === 'messages' ? ', message' : '') . " FROM $table WHERE is_spam = 0")->fetchAll();
        $upd = $pdo->prepare("UPDATE $table SET is_spam = 1, spam_reason = ? WHERE id = ?");
        $counts = [];
        foreach ($rows as $r) {
            $flag = content_flag_reason(['name' => (string) $r['name'], 'company' => (string) ($r['company'] ?? ''),
                'countries' => (string) ($r['countries'] ?? ''), 'message' => (string) ($r['message'] ?? '')]);
            if ($flag !== null) {
                $upd->execute([$flag, $r['id']]);
                $counts[$flag] = ($counts[$flag] ?? 0) + 1;
            }
        }
        $out[$table] = $counts;
    }
    return $out;
}
