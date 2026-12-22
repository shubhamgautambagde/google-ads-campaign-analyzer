<?php
declare(strict_types=1);

/* Ads Campaign Analyzer — core library.
   Descriptive use only: this tool analyses performance data the advertiser
   exports from Google Ads (CSV) or enters manually. It is not affiliated with
   or endorsed by Google, uses no Google logo, and makes NO automatic changes
   to any ad account. The Google Ads API / OAuth is NOT connected in this
   build (see README); CSV import is the working data path — no API sync is
   faked anywhere.

   Exact money handling: all money is stored as INTEGER minor units
   (paise/cents) in *_minor columns; conversions as integer milli-units
   (1000 = 1.000 conversion, Google Ads reports fractional conversions);
   ratios as integer hundredths. No float ever touches stored money. */

function app_root(): string { return dirname(__DIR__); }
function e($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function now_utc(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); }
function fmt_utc(DateTimeImmutable $d): string { return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
function valid_tz(string $tz): bool { return in_array($tz, timezone_identifiers_list(), true); }
function fetch_one(PDO $pdo, string $sql, array $p = []): ?array {
    $st = $pdo->prepare($sql); $st->execute($p); $r = $st->fetch(); return $r ?: null;
}
function fetch_all(PDO $pdo, string $sql, array $p = []): array {
    $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll();
}

function load_config(): ?array {
    $f = app_root() . '/config.php';
    if (is_file($f)) { $c = require $f; if (is_array($c)) return $c; }
    return null;
}
function is_demo(): bool { return load_config() === null; }

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = load_config();
    if ($cfg && ($cfg['driver'] ?? '') === 'mysql') {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'], (int)($cfg['port'] ?? 3306), $cfg['database']);
        $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
    // Labelled SQLite DEMO fallback (no config.php present).
    $path = getenv('APP_DB_PATH') ?: (app_root() . '/storage/demo.sqlite');
    $fresh = !is_file($path);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    if ($fresh) { create_schema_sqlite($pdo); seed_demo($pdo); }
    return $pdo;
}

function create_schema_sqlite(PDO $pdo): void {
    $sql = [
    "CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'analyst', is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS ad_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER NOT NULL, name TEXT NOT NULL, customer_id TEXT DEFAULT '', currency TEXT NOT NULL DEFAULT 'INR', timezone TEXT NOT NULL DEFAULT 'Asia/Kolkata', monthly_budget_minor INTEGER NOT NULL DEFAULT 0, notes TEXT DEFAULT '', is_sample INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_accounts_owner ON ad_accounts(owner_id)",
    "CREATE TABLE IF NOT EXISTS campaigns (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'enabled', campaign_type TEXT DEFAULT '', daily_budget_minor INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, UNIQUE(account_id, name))",
    "CREATE TABLE IF NOT EXISTS ad_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER NOT NULL, name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'enabled', created_at TEXT NOT NULL, UNIQUE(campaign_id, name))",
    "CREATE TABLE IF NOT EXISTS goals (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL UNIQUE, target_cpa_minor INTEGER NOT NULL DEFAULT 0, target_roas_hundredths INTEGER NOT NULL DEFAULT 0, min_ctr_hundredths INTEGER NOT NULL DEFAULT 100, min_spend_alert_minor INTEGER NOT NULL DEFAULT 0, min_impressions INTEGER NOT NULL DEFAULT 1000, qs_threshold INTEGER NOT NULL DEFAULT 4, cpa_tolerance_pct INTEGER NOT NULL DEFAULT 25, updated_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS imports (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, filename TEXT DEFAULT '', source TEXT NOT NULL DEFAULT 'csv', rows_ok INTEGER NOT NULL DEFAULT 0, rows_skipped INTEGER NOT NULL DEFAULT 0, notes TEXT DEFAULT '', created_by INTEGER, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS metric_rows (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, campaign_id INTEGER, ad_group_id INTEGER, level TEXT NOT NULL DEFAULT 'keyword', keyword_text TEXT DEFAULT '', search_term TEXT DEFAULT '', match_type TEXT DEFAULT '', quality_score INTEGER, stat_date TEXT NOT NULL, impressions INTEGER NOT NULL DEFAULT 0, clicks INTEGER NOT NULL DEFAULT 0, cost_minor INTEGER NOT NULL DEFAULT 0, conversions_milli INTEGER NOT NULL DEFAULT 0, conv_value_minor INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT 'csv', import_id INTEGER, row_hash TEXT NOT NULL, created_at TEXT NOT NULL, UNIQUE(account_id, row_hash))",
    "CREATE INDEX IF NOT EXISTS idx_metrics_account_date ON metric_rows(account_id, stat_date, level)",
    "CREATE INDEX IF NOT EXISTS idx_metrics_campaign ON metric_rows(campaign_id, stat_date)",
    "CREATE TABLE IF NOT EXISTS saved_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER NOT NULL, account_id INTEGER NOT NULL, title TEXT NOT NULL, period_from TEXT NOT NULL, period_to TEXT NOT NULL, summary TEXT DEFAULT '', findings_json TEXT DEFAULT '[]', notes TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS alert_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, rule TEXT NOT NULL, detail TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'queued_not_sent', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, actor TEXT DEFAULT '', action TEXT NOT NULL, detail TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, ip_hash TEXT NOT NULL, created_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_rate ON rate_limits(bucket, ip_hash, created_at)",
    ];
    foreach ($sql as $s) $pdo->exec($s);
}

function setting(PDO $pdo, string $k, string $default = ''): string {
    $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?'); $st->execute([$k]);
    $v = $st->fetchColumn(); return $v === false ? $default : (string)$v;
}
function set_setting(PDO $pdo, string $k, string $v): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$k,$v]);
    } else {
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k,$v]);
    }
}
function audit(PDO $pdo, string $actor, string $action, string $detail=''): void {
    $pdo->prepare('INSERT INTO audit_logs (actor,action,detail,created_at) VALUES (?,?,?,?)')
        ->execute([$actor,$action,substr($detail,0,500),fmt_utc(now_utc())]);
}
function rate_limit_ok(PDO $pdo, string $bucket, string $ip, int $maxPerHour): bool {
    $hash = hash('sha256', $ip);
    $since = fmt_utc(now_utc()->modify('-1 hour'));
    $c = fetch_one($pdo,'SELECT COUNT(*) AS c FROM rate_limits WHERE bucket=? AND ip_hash=? AND created_at>?',[$bucket,$hash,$since]);
    if ((int)$c['c'] >= $maxPerHour) return false;
    $pdo->prepare('INSERT INTO rate_limits (bucket,ip_hash,created_at) VALUES (?,?,?)')->execute([$bucket,$hash,fmt_utc(now_utc())]);
    return true;
}
function tx_begin(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $pdo->exec('BEGIN IMMEDIATE');
    else $pdo->beginTransaction();
}
function tx_commit(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $pdo->exec('COMMIT');
    else $pdo->commit();
}
function tx_rollback(PDO $pdo): void {
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $pdo->exec('ROLLBACK');
        elseif ($pdo->inTransaction()) $pdo->rollBack();
    } catch (Throwable) {}
}

/* ================= Exact number parsing / formatting (pure) ================= */

/** Round half away from zero for a rational $num/$den (den > 0). Integer math only. */
function div_round(int $num, int $den): int {
    if ($den <= 0) throw new InvalidArgumentException('denominator must be > 0');
    $q = intdiv(abs($num), $den); $r = abs($num) % $den;
    if (2 * $r >= $den) $q++;
    return $num < 0 ? -$q : $q;
}

/** Parse a decimal string to integer scaled by 10^$scale, string math only.
    Tolerates currency symbols/codes, Indian & western comma grouping, spaces,
    %, parentheses for negatives, "--"/empty as 0. Extra decimals round half up. */
function parse_decimal_scaled(?string $s, int $scale): int {
    if ($s === null) return 0;
    $s = trim(str_replace(["\xC2\xA0", ' '], '', $s));
    if ($s === '' || $s === '--' || $s === '-' || strcasecmp($s, 'n/a') === 0) return 0;
    $neg = false;
    if (str_starts_with($s, '(') && str_ends_with($s, ')')) { $neg = true; $s = substr($s, 1, -1); }
    // Strip currency symbols, codes and percent sign.
    $s = preg_replace('/(₹|Rs\.?|INR|USD|EUR|GBP|AED|\$|€|£|%)/iu', '', $s) ?? $s;
    $s = str_replace(',', '', trim($s));
    if (str_starts_with($s, '-')) { $neg = true; $s = substr($s, 1); }
    if (str_starts_with($s, '+')) $s = substr($s, 1);
    if ($s === '' || !preg_match('/^\d*(\.\d*)?$/', $s)) return 0;
    [$intPart, $fracPart] = array_pad(explode('.', $s, 2), 2, '');
    $intPart = $intPart === '' ? '0' : $intPart;
    $keep = substr(str_pad($fracPart, $scale, '0'), 0, $scale);
    $rest = substr($fracPart, $scale);
    $val = (int)$intPart * (10 ** $scale) + ($keep === '' ? 0 : (int)$keep);
    if ($rest !== '' && $rest[0] >= '5') $val++;   // round half up on first dropped digit
    return $neg ? -$val : $val;
}
function parse_money_minor(?string $s): int { return parse_decimal_scaled($s, 2); }
function parse_conversions_milli(?string $s): int { return parse_decimal_scaled($s, 3); }
function parse_count(?string $s): int { return parse_decimal_scaled($s, 0); }
/** "1.25%" -> 125 (hundredths of a percent). Plain "1.25" also -> 125. */
function parse_pct_hundredths(?string $s): int { return parse_decimal_scaled($s, 2); }
/** "4.5" (ROAS) -> 450 hundredths. */
function parse_roas_hundredths(?string $s): int { return parse_decimal_scaled($s, 2); }

function currency_symbol(string $cur): string {
    return ['INR'=>'₹','USD'=>'$','EUR'=>'€','GBP'=>'£','AED'=>'AED ','JPY'=>'¥'][strtoupper($cur)] ?? (strtoupper($cur) . ' ');
}
/** Indian digit grouping (lakh/crore style) for the integer part. */
function group_indian(string $digits): string {
    $neg = str_starts_with($digits, '-'); if ($neg) $digits = substr($digits, 1);
    if (strlen($digits) <= 3) return ($neg ? '-' : '') . $digits;
    $last3 = substr($digits, -3); $rest = substr($digits, 0, -3);
    $parts = [];
    while (strlen($rest) > 2) { $parts[] = substr($rest, -2); $rest = substr($rest, 0, -2); }
    if ($rest !== '') $parts[] = $rest;
    return ($neg ? '-' : '') . implode(',', array_reverse($parts)) . ',' . $last3;
}
function fmt_money(int $minor, string $cur = 'INR'): string {
    $neg = $minor < 0; $abs = abs($minor);
    $major = (string)intdiv($abs, 100); $frac = str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
    $grouped = strtoupper($cur) === 'INR' ? group_indian($major) : number_format((int)$major);
    return ($neg ? '-' : '') . currency_symbol($cur) . $grouped . '.' . $frac;
}
/** Minor units -> plain editable decimal string "1234.50". */
function minor_to_input(int $minor): string {
    $neg = $minor < 0; $abs = abs($minor);
    return ($neg ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
}
function fmt_conversions(int $milli): string {
    $neg = $milli < 0; $abs = abs($milli);
    $s = number_format(intdiv($abs, 1000)) . '.' . str_pad((string)($abs % 1000), 3, '0', STR_PAD_LEFT);
    $s = rtrim(rtrim($s, '0'), '.');
    return ($neg ? '-' : '') . ($s === '' ? '0' : $s);
}
function fmt_pct(?int $hundredths): string {
    if ($hundredths === null) return 'n/a';
    $neg = $hundredths < 0; $abs = abs($hundredths);
    return ($neg ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT) . '%';
}
function fmt_roas(?int $hundredths): string {
    if ($hundredths === null) return 'n/a';
    $neg = $hundredths < 0; $abs = abs($hundredths);
    return ($neg ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT) . 'x';
}

/* ================= Metrics (pure, integer math, null = undefined) =================
   Row shape: impressions, clicks, cost_minor, conversions_milli, conv_value_minor. */

function metrics(array $r): array {
    $impr = (int)($r['impressions'] ?? 0); $clicks = (int)($r['clicks'] ?? 0);
    $cost = (int)($r['cost_minor'] ?? 0); $conv = (int)($r['conversions_milli'] ?? 0);
    $value = (int)($r['conv_value_minor'] ?? 0);
    return [
        'impressions' => $impr, 'clicks' => $clicks, 'cost_minor' => $cost,
        'conversions_milli' => $conv, 'conv_value_minor' => $value,
        // CTR in hundredths of a percent: clicks/impr * 10000
        'ctr_hundredths' => $impr > 0 ? div_round($clicks * 10000, $impr) : null,
        'cpc_minor' => $clicks > 0 ? div_round($cost, $clicks) : null,
        // CPA: cost / (conv_milli/1000); undefined (null) at zero conversions — never div-by-zero
        'cpa_minor' => $conv > 0 ? div_round($cost * 1000, $conv) : null,
        // ROAS hundredths: value/cost * 100; undefined at zero cost
        'roas_hundredths' => $cost > 0 ? div_round($value * 100, $cost) : null,
        // Conversion rate hundredths of a percent: (conv_milli/1000)/clicks * 10000
        'conv_rate_hundredths' => $clicks > 0 ? div_round($conv * 10, $clicks) : null,
        'value_per_conv_minor' => $conv > 0 ? div_round($value * 1000, $conv) : null,
    ];
}
function sum_rows(array $rows): array {
    $t = ['impressions'=>0,'clicks'=>0,'cost_minor'=>0,'conversions_milli'=>0,'conv_value_minor'=>0];
    foreach ($rows as $r) foreach ($t as $k => $_) $t[$k] += (int)($r[$k] ?? 0);
    return $t;
}
/** Percent change in hundredths of a percent; null when previous is 0 (shown as "new / n/a"). */
function pct_change_hundredths(int $current, int $previous): ?int {
    if ($previous === 0) return null;
    return div_round(($current - $previous) * 10000, abs($previous));
}
/** Budget pacing for a calendar month. $spentMinor month-to-date, $asOf 'Y-m-d'. */
function budget_pacing(int $spentMinor, int $monthlyBudgetMinor, string $asOf): array {
    $d = new DateTimeImmutable($asOf);
    $daysInMonth = (int)$d->format('t'); $elapsed = (int)$d->format('j');
    $projected = $elapsed > 0 ? div_round($spentMinor * $daysInMonth, $elapsed) : $spentMinor;
    $expectedByNow = div_round($monthlyBudgetMinor * $elapsed, $daysInMonth);
    return [
        'spent_minor' => $spentMinor, 'budget_minor' => $monthlyBudgetMinor,
        'days_in_month' => $daysInMonth, 'elapsed_days' => $elapsed,
        'expected_by_now_minor' => $expectedByNow, 'projected_minor' => $projected,
        'spent_pct_hundredths' => $monthlyBudgetMinor > 0 ? div_round($spentMinor * 10000, $monthlyBudgetMinor) : null,
        'projected_pct_hundredths' => $monthlyBudgetMinor > 0 ? div_round($projected * 10000, $monthlyBudgetMinor) : null,
        'remaining_minor' => $monthlyBudgetMinor - $spentMinor,
    ];
}

/* ================= CSV import: tolerant Google Ads export parsing (pure) =================
   Handles: preamble/title rows before the header, BOM, tab/semicolon/comma
   delimiters, "Impr." / "Impressions", "Cost" / "Cost (INR)", "Conv. value",
   "Quality Score" / "Qual. score", totals rows (skipped), "--" blanks,
   currency symbols, grouped numbers, several date formats. Derived columns
   in the export (CTR, Avg. CPC, Cost / conv.) are ignored and recomputed
   from raw impressions/clicks/cost/conversions/value. */

function normalize_header(string $h): string {
    $h = strtolower(trim(str_replace("\xEF\xBB\xBF", '', $h)));
    $h = preg_replace('/\([^)]*\)/', '', $h) ?? $h;      // drop "(INR)" etc.
    $h = preg_replace('/[^a-z0-9]+/', ' ', $h) ?? $h;
    return trim(preg_replace('/\s+/', ' ', $h) ?? $h);
}
function header_field(string $normalized): ?string {
    static $map = [
        'campaign' => 'campaign', 'campaign name' => 'campaign',
        'ad group' => 'ad_group', 'adgroup' => 'ad_group',
        'keyword' => 'keyword', 'search keyword' => 'keyword',
        'search term' => 'search_term', 'search terms' => 'search_term',
        'match type' => 'match_type', 'keyword match type' => 'match_type',
        'quality score' => 'quality_score', 'qual score' => 'quality_score',
        'impr' => 'impressions', 'impressions' => 'impressions',
        'clicks' => 'clicks',
        'cost' => 'cost',
        'conversions' => 'conversions', 'conv' => 'conversions', 'all conv' => 'conversions',
        'conv value' => 'conv_value', 'conversion value' => 'conv_value',
        'all conv value' => 'conv_value', 'total conv value' => 'conv_value',
        'day' => 'date', 'date' => 'date',
    ];
    return $map[$normalized] ?? null;
}
function parse_stat_date(string $s): ?string {
    $s = trim($s);
    if ($s === '' || $s === '--') return null;
    foreach (['Y-m-d', 'Y/m/d', 'd M Y', 'M j, Y', 'j M Y', 'd-m-Y'] as $f) {
        $d = DateTimeImmutable::createFromFormat('!' . $f, $s);
        if ($d && $d->format($f) === $s) return $d->format('Y-m-d');
    }
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m)) {
        // Ambiguous slash dates: if first part > 12 it must be d/m/Y, else m/d/Y
        // (Google Ads exports use the account locale; ISO dates are unambiguous).
        [$a, $b, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        [$day, $mon] = $a > 12 ? [$a, $b] : [$b, $a];
        if (checkdate($mon, $day, $y)) return sprintf('%04d-%02d-%02d', $y, $mon, $day);
    }
    return null;
}
function normalize_match_type(string $s): string {
    $s = strtolower(trim(str_replace(['[', ']', '"'], '', $s)));
    return match (true) {
        str_contains($s, 'exact') => 'Exact',
        str_contains($s, 'phrase') => 'Phrase',
        str_contains($s, 'broad') => 'Broad',
        $s === '' || $s === '--' => '',
        default => ucfirst($s),
    };
}

/** Parse CSV text. $fallbackDate used when the export has no Day column.
    Returns ['rows'=>[...], 'skipped'=>int, 'errors'=>[...], 'header_found'=>bool] */
function parse_ads_csv(string $text, string $fallbackDate): array {
    $text = str_replace("\xEF\xBB\xBF", '', $text);
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    // Detect delimiter from the first line that looks like a header.
    $delim = ',';
    foreach ($lines as $ln) {
        if (stripos($ln, 'campaign') !== false || stripos($ln, 'keyword') !== false) {
            $counts = [',' => substr_count($ln, ','), "\t" => substr_count($ln, "\t"), ';' => substr_count($ln, ';')];
            arsort($counts); $delim = (string)array_key_first($counts);
            break;
        }
    }
    $fh = fopen('php://temp', 'r+'); fwrite($fh, $text); rewind($fh);
    $header = null; $rows = []; $skipped = 0; $errors = [];
    while (($cells = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
        if ($cells === [null] || trim(implode('', array_map(fn($c) => (string)$c, $cells))) === '') continue;
        if ($header === null) {
            $fields = [];
            foreach ($cells as $i => $c) {
                $f = header_field(normalize_header((string)$c));
                if ($f && !in_array($f, $fields, true)) $fields[$i] = $f;
            }
            $hasEntity = array_intersect($fields, ['campaign','keyword','search_term']);
            $hasMetric = array_intersect($fields, ['clicks','cost','impressions']);
            if ($hasEntity && $hasMetric) { $header = $fields; continue; }
            continue; // preamble / title rows before the real header
        }
        $r = [];
        foreach ($header as $i => $f) $r[$f] = trim((string)($cells[$i] ?? ''));
        $campaign = $r['campaign'] ?? '';
        $first = strtolower($campaign !== '' ? $campaign : ($r['keyword'] ?? ($r['search_term'] ?? '')));
        if ($first === '' || str_starts_with($first, 'total')) { $skipped++; continue; }
        $date = isset($r['date']) ? parse_stat_date($r['date']) : null;
        if ($date === null) $date = $fallbackDate;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) {
            $skipped++; $errors[] = 'Row skipped: unparseable date "' . ($r['date'] ?? '') . '"';
            continue;
        }
        $keyword = trim(str_replace(['[', ']', '"'], '', $r['keyword'] ?? ''));
        $searchTerm = trim($r['search_term'] ?? '');
        $adGroup = trim($r['ad_group'] ?? '');
        $level = $searchTerm !== '' ? 'search_term'
            : ($keyword !== '' ? 'keyword' : ($adGroup !== '' ? 'ad_group' : 'campaign'));
        $qsRaw = trim($r['quality_score'] ?? '');
        $qs = ($qsRaw === '' || $qsRaw === '--') ? null : max(1, min(10, parse_count($qsRaw)));
        if ($qsRaw !== '' && $qsRaw !== '--' && parse_count($qsRaw) === 0) $qs = null;
        $rows[] = [
            'campaign' => $campaign !== '' ? $campaign : '(no campaign)',
            'ad_group' => $adGroup, 'keyword' => $keyword, 'search_term' => $searchTerm,
            'match_type' => normalize_match_type($r['match_type'] ?? ''),
            'quality_score' => $qs, 'level' => $level, 'stat_date' => $date,
            'impressions' => max(0, parse_count($r['impressions'] ?? '0')),
            'clicks' => max(0, parse_count($r['clicks'] ?? '0')),
            'cost_minor' => max(0, parse_money_minor($r['cost'] ?? '0')),
            'conversions_milli' => max(0, parse_conversions_milli($r['conversions'] ?? '0')),
            'conv_value_minor' => max(0, parse_money_minor($r['conv_value'] ?? '0')),
        ];
    }
    fclose($fh);
    return ['rows' => $rows, 'skipped' => $skipped, 'errors' => array_slice($errors, 0, 10),
            'header_found' => $header !== null];
}

class AppException extends RuntimeException {}

function upsert_campaign(PDO $pdo, int $accountId, string $name): int {
    $row = fetch_one($pdo, 'SELECT id FROM campaigns WHERE account_id=? AND name=?', [$accountId, $name]);
    if ($row) return (int)$row['id'];
    $pdo->prepare('INSERT INTO campaigns (account_id,name,created_at) VALUES (?,?,?)')
        ->execute([$accountId, $name, fmt_utc(now_utc())]);
    return (int)$pdo->lastInsertId();
}
function upsert_ad_group(PDO $pdo, int $campaignId, string $name): ?int {
    if ($name === '') return null;
    $row = fetch_one($pdo, 'SELECT id FROM ad_groups WHERE campaign_id=? AND name=?', [$campaignId, $name]);
    if ($row) return (int)$row['id'];
    $pdo->prepare('INSERT INTO ad_groups (campaign_id,name,created_at) VALUES (?,?,?)')
        ->execute([$campaignId, $name, fmt_utc(now_utc())]);
    return (int)$pdo->lastInsertId();
}
function metric_row_hash(array $r): string {
    return hash('sha256', implode('|', [
        $r['level'], $r['campaign'], $r['ad_group'], $r['keyword'], $r['search_term'],
        $r['match_type'], (string)($r['quality_score'] ?? ''), $r['stat_date'],
        $r['impressions'], $r['clicks'], $r['cost_minor'], $r['conversions_milli'], $r['conv_value_minor'],
    ]));
}
/** Insert parsed rows for an account. Exact re-imports are de-duplicated by
    row_hash (counted as skipped). Returns [inserted, duplicates]. */
function import_rows(PDO $pdo, int $accountId, array $rows, string $source, ?int $importId): array {
    $inserted = 0; $dup = 0;
    $stmt = $pdo->prepare('INSERT INTO metric_rows
        (account_id,campaign_id,ad_group_id,level,keyword_text,search_term,match_type,quality_score,
         stat_date,impressions,clicks,cost_minor,conversions_milli,conv_value_minor,source,import_id,row_hash,created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($rows as $r) {
        $hash = metric_row_hash($r);
        if (fetch_one($pdo, 'SELECT id FROM metric_rows WHERE account_id=? AND row_hash=?', [$accountId, $hash])) {
            $dup++; continue;
        }
        $cid = upsert_campaign($pdo, $accountId, $r['campaign']);
        $gid = upsert_ad_group($pdo, $cid, $r['ad_group']);
        $stmt->execute([$accountId, $cid, $gid, $r['level'], $r['keyword'], $r['search_term'],
            $r['match_type'], $r['quality_score'], $r['stat_date'], $r['impressions'], $r['clicks'],
            $r['cost_minor'], $r['conversions_milli'], $r['conv_value_minor'], $source, $importId,
            $hash, fmt_utc(now_utc())]);
        $inserted++;
    }
    return [$inserted, $dup];
}

/* ================= Ownership-scoped queries ================= */

function account_for_user(PDO $pdo, array $user, int $accountId): ?array {
    $a = fetch_one($pdo, 'SELECT * FROM ad_accounts WHERE id=?', [$accountId]);
    if (!$a) return null;
    if ($user['role'] !== 'admin' && (int)$a['owner_id'] !== (int)$user['id']) return null;
    return $a;
}
function goals_for(PDO $pdo, int $accountId): array {
    $g = fetch_one($pdo, 'SELECT * FROM goals WHERE account_id=?', [$accountId]);
    return $g ?: ['account_id'=>$accountId,'target_cpa_minor'=>0,'target_roas_hundredths'=>0,
        'min_ctr_hundredths'=>100,'min_spend_alert_minor'=>0,'min_impressions'=>1000,
        'qs_threshold'=>4,'cpa_tolerance_pct'=>25];
}
function save_goals(PDO $pdo, int $accountId, array $g): void {
    $now = fmt_utc(now_utc());
    if (fetch_one($pdo, 'SELECT id FROM goals WHERE account_id=?', [$accountId])) {
        $pdo->prepare('UPDATE goals SET target_cpa_minor=?,target_roas_hundredths=?,min_ctr_hundredths=?,
            min_spend_alert_minor=?,min_impressions=?,qs_threshold=?,cpa_tolerance_pct=?,updated_at=? WHERE account_id=?')
            ->execute([$g['target_cpa_minor'],$g['target_roas_hundredths'],$g['min_ctr_hundredths'],
                $g['min_spend_alert_minor'],$g['min_impressions'],$g['qs_threshold'],$g['cpa_tolerance_pct'],$now,$accountId]);
    } else {
        $pdo->prepare('INSERT INTO goals (account_id,target_cpa_minor,target_roas_hundredths,min_ctr_hundredths,
            min_spend_alert_minor,min_impressions,qs_threshold,cpa_tolerance_pct,updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$accountId,$g['target_cpa_minor'],$g['target_roas_hundredths'],$g['min_ctr_hundredths'],
                $g['min_spend_alert_minor'],$g['min_impressions'],$g['qs_threshold'],$g['cpa_tolerance_pct'],$now]);
    }
}

/* Totals must not double-count: if several report levels exist for the same
   period (e.g. a campaign export AND a keyword export), totals use the
   highest level present: campaign > ad_group > keyword > search_term. */
function best_level(PDO $pdo, int $accountId, string $from, string $to, ?int $campaignId = null): ?string {
    $sql = 'SELECT DISTINCT level FROM metric_rows WHERE account_id=? AND stat_date BETWEEN ? AND ?';
    $p = [$accountId, $from, $to];
    if ($campaignId) { $sql .= ' AND campaign_id=?'; $p[] = $campaignId; }
    $levels = array_column(fetch_all($pdo, $sql, $p), 'level');
    foreach (['campaign','ad_group','keyword','search_term'] as $l)
        if (in_array($l, $levels, true)) return $l;
    return null;
}
function period_totals(PDO $pdo, int $accountId, string $from, string $to, ?int $campaignId = null): array {
    $level = best_level($pdo, $accountId, $from, $to, $campaignId);
    if ($level === null) return metrics([]) + ['level' => null];
    $sql = 'SELECT COALESCE(SUM(impressions),0) impressions, COALESCE(SUM(clicks),0) clicks,
            COALESCE(SUM(cost_minor),0) cost_minor, COALESCE(SUM(conversions_milli),0) conversions_milli,
            COALESCE(SUM(conv_value_minor),0) conv_value_minor
            FROM metric_rows WHERE account_id=? AND level=? AND stat_date BETWEEN ? AND ?';
    $p = [$accountId, $level, $from, $to];
    if ($campaignId) { $sql .= ' AND campaign_id=?'; $p[] = $campaignId; }
    $row = fetch_one($pdo, $sql, $p) ?: [];
    return metrics($row) + ['level' => $level];
}
function daily_series(PDO $pdo, int $accountId, string $from, string $to): array {
    $level = best_level($pdo, $accountId, $from, $to);
    if ($level === null) return [];
    return fetch_all($pdo, 'SELECT stat_date, SUM(impressions) impressions, SUM(clicks) clicks,
        SUM(cost_minor) cost_minor, SUM(conversions_milli) conversions_milli, SUM(conv_value_minor) conv_value_minor
        FROM metric_rows WHERE account_id=? AND level=? AND stat_date BETWEEN ? AND ?
        GROUP BY stat_date ORDER BY stat_date', [$accountId, $level, $from, $to]);
}
/** Aggregated entities at a level (keyword / search_term / campaign) for analysis. */
function aggregated(PDO $pdo, int $accountId, string $level, string $from, string $to): array {
    if ($level === 'campaign') {
        return fetch_all($pdo, 'SELECT c.name AS campaign, \'\' AS ad_group, \'\' AS keyword_text,
            \'\' AS search_term, \'\' AS match_type, NULL AS quality_score,
            SUM(m.impressions) impressions, SUM(m.clicks) clicks, SUM(m.cost_minor) cost_minor,
            SUM(m.conversions_milli) conversions_milli, SUM(m.conv_value_minor) conv_value_minor
            FROM metric_rows m JOIN campaigns c ON c.id=m.campaign_id
            WHERE m.account_id=? AND m.level=? AND m.stat_date BETWEEN ? AND ?
            GROUP BY c.name', [$accountId, $level, $from, $to]);
    }
    // Keyword/search-term rows: aggregate over days; QS = impression-weighted latest-ish (min reported).
    return fetch_all($pdo, 'SELECT c.name AS campaign, COALESCE(g.name,\'\') AS ad_group,
        m.keyword_text, m.search_term, m.match_type, MIN(m.quality_score) AS quality_score,
        SUM(m.impressions) impressions, SUM(m.clicks) clicks, SUM(m.cost_minor) cost_minor,
        SUM(m.conversions_milli) conversions_milli, SUM(m.conv_value_minor) conv_value_minor
        FROM metric_rows m JOIN campaigns c ON c.id=m.campaign_id
        LEFT JOIN ad_groups g ON g.id=m.ad_group_id
        WHERE m.account_id=? AND m.level=? AND m.stat_date BETWEEN ? AND ?
        GROUP BY c.name, g.name, m.keyword_text, m.search_term, m.match_type',
        [$accountId, $level, $from, $to]);
}

/* ================= Analysis rules engine (pure, explainable) =================
   Every finding shows its evidence numbers, the recommendation, and the
   estimated-impact BASIS (the exact formula), so nothing is a black box.
   Estimates are period-bound upper bounds, never promised savings/ROI.
   No finding ever changes the ad account — a human applies changes. */

function finding(string $severity, string $rule, string $entity, string $evidence,
                 string $recommendation, int $impactMinor, string $impactLabel, string $basis): array {
    return ['severity'=>$severity,'rule'=>$rule,'entity'=>$entity,'evidence'=>$evidence,
        'recommendation'=>$recommendation,'est_impact_minor'=>$impactMinor,
        'impact_label'=>$impactLabel,'basis'=>$basis];
}

/** $keywords/$searchTerms/$campaigns: aggregated rows (see aggregated()).
    $goals: goals_for() shape. $pacing: budget_pacing() or null. $cur: currency. */
function analyze(array $keywords, array $searchTerms, array $campaigns, array $goals,
                 ?array $pacing, string $cur = 'INR'): array {
    $out = [];
    $targetCpa = (int)$goals['target_cpa_minor'];
    $targetRoas = (int)$goals['target_roas_hundredths'];
    $minCtr = (int)$goals['min_ctr_hundredths'];
    $minImpr = max(1, (int)$goals['min_impressions']);
    $qsMax = (int)$goals['qs_threshold'];
    $tolPct = max(0, (int)$goals['cpa_tolerance_pct']);
    // Wasted-spend threshold: explicit goal, else 2x target CPA, else a floor.
    $wasteThreshold = (int)$goals['min_spend_alert_minor'] > 0
        ? (int)$goals['min_spend_alert_minor']
        : ($targetCpa > 0 ? 2 * $targetCpa : 100000); // default ₹1,000-equivalent minor units

    $entity = fn(array $r): string => trim(($r['campaign'] ?? '') .
        (($r['ad_group'] ?? '') !== '' ? ' › ' . $r['ad_group'] : '') .
        (($r['keyword_text'] ?? '') !== '' ? ' › "' . $r['keyword_text'] . '"' : '') .
        (($r['search_term'] ?? '') !== '' ? ' › search: "' . $r['search_term'] . '"' : '') .
        (($r['match_type'] ?? '') !== '' ? ' (' . $r['match_type'] . ')' : ''));

    foreach ($keywords as $r) {
        $m = metrics($r); $name = $entity($r);
        // 1) Wasted spend: meaningful cost, zero conversions.
        if ($m['conversions_milli'] === 0 && $m['cost_minor'] >= $wasteThreshold) {
            $broad = strcasecmp((string)($r['match_type'] ?? ''), 'Broad') === 0;
            $out[] = finding($m['cost_minor'] >= 3 * $wasteThreshold ? 'high' : 'medium',
                $broad ? 'broad_match_waste' : 'wasted_spend_zero_conversions', $name,
                fmt_money($m['cost_minor'], $cur) . ' spent, ' . $m['clicks'] . ' clicks, 0 conversions (threshold '
                    . fmt_money($wasteThreshold, $cur) . ').',
                $broad ? 'Review search terms; tighten to Phrase/Exact or add negatives, or pause if intent is wrong.'
                       : 'Check landing page & intent; consider pausing or reducing bids until it converts.',
                $m['cost_minor'], 'spend at risk (period)',
                'Basis: full period cost of this keyword, which produced 0 conversions. Upper bound only — pausing saves at most this much per similar period.');
        }
        // 2) Low CTR with enough impressions to judge.
        if ($m['impressions'] >= $minImpr && $m['ctr_hundredths'] !== null && $m['ctr_hundredths'] < $minCtr) {
            $clickGap = div_round($m['impressions'] * $minCtr, 10000) - $m['clicks'];
            $out[] = finding('medium', 'low_ctr', $name,
                'CTR ' . fmt_pct($m['ctr_hundredths']) . ' on ' . number_format($m['impressions'])
                    . ' impressions vs benchmark ' . fmt_pct($minCtr) . '.',
                'Rewrite ad copy to match intent, check keyword/ad relevance and ad rank lost to rank.',
                0, 'click gap ≈ ' . number_format(max(0, $clickGap)) . ' clicks',
                'Basis: impressions × benchmark CTR − actual clicks = clicks forgone at benchmark CTR. No money value claimed.');
        }
        // 3) High CPA vs target (with tolerance).
        if ($targetCpa > 0 && $m['cpa_minor'] !== null
            && $m['cpa_minor'] * 100 > $targetCpa * (100 + $tolPct)) {
            $excess = $m['cost_minor'] - div_round($targetCpa * $m['conversions_milli'], 1000);
            $out[] = finding($m['cpa_minor'] > 2 * $targetCpa ? 'high' : 'medium',
                'high_cpa_vs_target', $name,
                'CPA ' . fmt_money($m['cpa_minor'], $cur) . ' vs target ' . fmt_money($targetCpa, $cur)
                    . ' (+' . $tolPct . '% tolerance), ' . fmt_conversions($m['conversions_milli']) . ' conversions.',
                'Lower bids / tighten targeting, improve conversion rate, or move budget to keywords at/under target CPA.',
                max(0, $excess), 'excess cost vs target (period)',
                'Basis: actual cost − target CPA × conversions = ' . fmt_money($m['cost_minor'], $cur)
                    . ' − ' . fmt_money($targetCpa, $cur) . ' × ' . fmt_conversions($m['conversions_milli']) . '.');
        }
        // 4) Quality Score flag.
        $qs = $r['quality_score'] ?? null;
        if ($qs !== null && (int)$qs <= $qsMax && ($m['impressions'] >= 500 || $m['cost_minor'] >= $wasteThreshold)) {
            $out[] = finding((int)$qs <= 3 ? 'high' : 'medium', 'low_quality_score', $name,
                'Quality Score ' . (int)$qs . '/10 (flag ≤ ' . $qsMax . '), '
                    . fmt_money($m['cost_minor'], $cur) . ' spent, CTR ' . fmt_pct($m['ctr_hundredths']) . '.',
                'Improve expected CTR (ad relevance), landing-page experience and keyword grouping; split into a tighter ad group.',
                $m['cost_minor'], 'spend exposed to low QS',
                'Basis: period cost of this keyword is the spend exposed to higher CPCs from low QS. No CPC saving is promised.');
        }
    }

    // 5) Search-term waste: irrelevant/zero-conversion search terms.
    foreach ($searchTerms as $r) {
        $m = metrics($r);
        if ($m['conversions_milli'] === 0 && $m['cost_minor'] >= $wasteThreshold) {
            $out[] = finding('medium', 'search_term_waste', $entity($r),
                fmt_money($m['cost_minor'], $cur) . ' spent, ' . $m['clicks'] . ' clicks, 0 conversions.',
                'If intent is irrelevant, add as an exact-match negative keyword; if relevant, fix landing page/offer.',
                $m['cost_minor'], 'spend at risk (period)',
                'Basis: full period cost of this search term with 0 conversions (upper bound if negatived).');
        }
    }

    // 6) Campaign-level ROAS vs target.
    foreach ($campaigns as $r) {
        $m = metrics($r);
        if ($targetRoas > 0 && $m['roas_hundredths'] !== null && $m['cost_minor'] >= $wasteThreshold
            && $m['roas_hundredths'] < $targetRoas) {
            $shortfall = div_round($targetRoas * $m['cost_minor'], 100) - $m['conv_value_minor'];
            $out[] = finding($m['roas_hundredths'] * 2 < $targetRoas ? 'high' : 'medium',
                'low_roas_vs_target', $entity($r),
                'ROAS ' . fmt_roas($m['roas_hundredths']) . ' vs target ' . fmt_roas($targetRoas)
                    . ' on ' . fmt_money($m['cost_minor'], $cur) . ' cost.',
                'Shift budget toward campaigns at/above target ROAS; review conversion-value tracking accuracy first.',
                max(0, $shortfall), 'conversion-value shortfall vs target',
                'Basis: target ROAS × cost − actual conversion value. A value gap, not a cash saving.');
        }
        if ($m['conversions_milli'] === 0 && $m['cost_minor'] >= 3 * $wasteThreshold) {
            $out[] = finding('high', 'campaign_zero_conversions', $entity($r),
                fmt_money($m['cost_minor'], $cur) . ' spent with 0 conversions in the period.',
                'Verify conversion tracking before pausing; then check targeting, ads and landing page.',
                $m['cost_minor'], 'spend at risk (period)',
                'Basis: full campaign period cost with 0 recorded conversions (check tracking first).');
        }
    }

    // 7) Budget pacing vs monthly budget.
    if ($pacing && (int)$pacing['budget_minor'] > 0) {
        $projPct = $pacing['projected_pct_hundredths'];
        if ($projPct !== null && $projPct > 11000) {
            $out[] = finding('high', 'budget_pacing_over', 'Monthly budget pacing',
                'Spent ' . fmt_money($pacing['spent_minor'], $cur) . ' by day ' . $pacing['elapsed_days']
                    . '/' . $pacing['days_in_month'] . '; projected ' . fmt_money($pacing['projected_minor'], $cur)
                    . ' (' . fmt_pct($projPct) . ' of ' . fmt_money($pacing['budget_minor'], $cur) . ' budget).',
                'Reduce daily budgets or pause the highest-CPA keywords, or approve a higher monthly budget.',
                $pacing['projected_minor'] - $pacing['budget_minor'], 'projected overspend',
                'Basis: projection = month-to-date spend × days in month ÷ elapsed days; impact = projection − budget.');
        } elseif ($projPct !== null && $projPct < 7000 && $pacing['elapsed_days'] >= 7) {
            $out[] = finding('low', 'budget_pacing_under', 'Monthly budget pacing',
                'Spent ' . fmt_money($pacing['spent_minor'], $cur) . ' by day ' . $pacing['elapsed_days']
                    . '/' . $pacing['days_in_month'] . '; projected ' . fmt_money($pacing['projected_minor'], $cur)
                    . ' (' . fmt_pct($projPct) . ' of budget).',
                'Budget is underspending: consider raising daily budgets on converting campaigns or broadening keywords carefully.',
                $pacing['budget_minor'] - $pacing['projected_minor'], 'projected unspent budget',
                'Basis: projection = month-to-date spend × days in month ÷ elapsed days; impact = budget − projection.');
        }
    }

    $sevRank = ['high' => 0, 'medium' => 1, 'low' => 2];
    usort($out, fn($a, $b) => [$sevRank[$a['severity']], -$a['est_impact_minor']]
        <=> [$sevRank[$b['severity']], -$b['est_impact_minor']]);
    return $out;
}

/** Period-over-period comparison rows for display. */
function compare_periods(array $current, array $previous, string $cur = 'INR'): array {
    $defs = [
        ['Impressions', 'impressions', fn($v) => number_format((int)$v)],
        ['Clicks', 'clicks', fn($v) => number_format((int)$v)],
        ['CTR', 'ctr_hundredths', fn($v) => fmt_pct($v)],
        ['Avg. CPC', 'cpc_minor', fn($v) => $v === null ? 'n/a' : fmt_money((int)$v, $cur)],
        ['Cost', 'cost_minor', fn($v) => fmt_money((int)$v, $cur)],
        ['Conversions', 'conversions_milli', fn($v) => fmt_conversions((int)$v)],
        ['Conv. rate', 'conv_rate_hundredths', fn($v) => fmt_pct($v)],
        ['CPA', 'cpa_minor', fn($v) => $v === null ? 'n/a (0 conv.)' : fmt_money((int)$v, $cur)],
        ['Conv. value', 'conv_value_minor', fn($v) => fmt_money((int)$v, $cur)],
        ['ROAS', 'roas_hundredths', fn($v) => fmt_roas($v)],
    ];
    $rows = [];
    foreach ($defs as [$label, $key, $fmt]) {
        $c = $current[$key] ?? null; $p = $previous[$key] ?? null;
        $rows[] = ['label' => $label, 'current' => $fmt($c), 'previous' => $fmt($p),
            'change_hundredths' => ($c !== null && $p !== null) ? pct_change_hundredths((int)$c, (int)$p) : null];
    }
    return $rows;
}

/* ================= Inline SVG charts (pure) ================= */

function svg_bar_chart(array $labels, array $valuesMinor, string $cur, string $title): string {
    $n = count($valuesMinor);
    if ($n === 0) return '<p>No data for chart.</p>';
    $w = 720; $h = 220; $padL = 8; $padB = 34; $padT = 26;
    $max = max(1, max($valuesMinor));
    $plotH = $h - $padB - $padT; $slot = ($w - 2 * $padL) / $n; $barW = max(2, $slot * 0.68);
    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . e($title)
        . '" style="width:100%;height:auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px">';
    $svg .= '<text x="' . $padL . '" y="17" font-size="13" font-weight="700" fill="#17202a">' . e($title)
        . ' (max ' . e(fmt_money($max, $cur)) . ')</text>';
    foreach ($valuesMinor as $i => $v) {
        $bh = (int)round($plotH * $v / $max);
        $x = $padL + $i * $slot + ($slot - $barW) / 2; $y = $padT + ($plotH - $bh);
        $svg .= '<rect x="' . round($x, 1) . '" y="' . $y . '" width="' . round($barW, 1) . '" height="'
            . max(0, $bh) . '" rx="2" fill="#2563eb"><title>' . e($labels[$i] ?? '')
            . ': ' . e(fmt_money((int)$v, $cur)) . '</title></rect>';
        if ($n <= 16 || $i % (int)ceil($n / 12) === 0) {
            $svg .= '<text x="' . round($x + $barW / 2, 1) . '" y="' . ($h - 18)
                . '" font-size="9.5" text-anchor="middle" fill="#5b6b7a">' . e(substr((string)($labels[$i] ?? ''), 5)) . '</text>';
        }
    }
    return $svg . '</svg>';
}
function svg_hbar_chart(array $labels, array $valuesMinor, string $cur, string $title): string {
    $n = count($valuesMinor);
    if ($n === 0) return '<p>No data for chart.</p>';
    $rowH = 30; $w = 720; $h = 30 + $n * $rowH; $labelW = 210; $max = max(1, max($valuesMinor));
    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . e($title)
        . '" style="width:100%;height:auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px">';
    $svg .= '<text x="8" y="18" font-size="13" font-weight="700" fill="#17202a">' . e($title) . '</text>';
    foreach ($valuesMinor as $i => $v) {
        $y = 28 + $i * $rowH;
        $bw = (int)round(($w - $labelW - 130) * $v / $max);
        $label = (string)($labels[$i] ?? '');
        if (mb_strlen($label) > 30) $label = mb_substr($label, 0, 29) . '…';
        $svg .= '<text x="8" y="' . ($y + 15) . '" font-size="11.5" fill="#17202a">' . e($label) . '</text>'
            . '<rect x="' . $labelW . '" y="' . $y . '" width="' . max(0, $bw) . '" height="18" rx="3" fill="#0f766e"></rect>'
            . '<text x="' . ($labelW + $bw + 6) . '" y="' . ($y + 14) . '" font-size="11.5" fill="#334155">'
            . e(fmt_money((int)$v, $cur)) . '</text>';
    }
    return $svg . '</svg>';
}

/* ================= Cron =================
   Anomaly check queues alert rows. Email is NOT connected, so alerts stay
   'queued_not_sent' — never claimed sent. */
function run_cron(PDO $pdo): array {
    $queued = 0;
    $accounts = fetch_all($pdo, 'SELECT * FROM ad_accounts');
    $to = now_utc()->format('Y-m-d');
    $from = now_utc()->modify('-7 days')->format('Y-m-d');
    foreach ($accounts as $a) {
        $goals = goals_for($pdo, (int)$a['id']);
        $findings = analyze(
            aggregated($pdo, (int)$a['id'], 'keyword', $from, $to),
            aggregated($pdo, (int)$a['id'], 'search_term', $from, $to),
            aggregated($pdo, (int)$a['id'], 'campaign', $from, $to),
            $goals, null, $a['currency']);
        foreach ($findings as $f) {
            if ($f['severity'] !== 'high') continue;
            $exists = fetch_one($pdo, "SELECT id FROM alert_queue WHERE account_id=? AND rule=?
                AND detail=? AND created_at > ?", [$a['id'], $f['rule'], $f['entity'],
                fmt_utc(now_utc()->modify('-1 day'))]);
            if ($exists) continue;
            $pdo->prepare('INSERT INTO alert_queue (account_id,rule,detail,status,created_at) VALUES (?,?,?,?,?)')
                ->execute([$a['id'], $f['rule'], $f['entity'], 'queued_not_sent', fmt_utc(now_utc())]);
            $queued++;
        }
    }
    $pdo->prepare('DELETE FROM rate_limits WHERE created_at < ?')
        ->execute([fmt_utc(now_utc()->modify('-2 days'))]);
    return ['alerts_queued_not_sent' => $queued];
}

/* ================= Demo seed (fictional SAMPLE data, labelled) ================= */
function seed_demo(PDO $pdo): void {
    $now = fmt_utc(now_utc());
    foreach (['app_name'=>'Ads Campaign Analyzer','timezone'=>'Asia/Kolkata','currency'=>'INR',
              'contact_email'=>'','sample_data'=>'1'] as $k => $v) set_setting($pdo, $k, $v);
    $ins = function (string $sql, array $p) use ($pdo) {
        $pdo->prepare($sql)->execute($p); return (int)$pdo->lastInsertId();
    };
    $ins('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)',
        ['Demo Admin','admin@example.com',password_hash('Admin@12345', PASSWORD_DEFAULT),'admin',$now]);
    $analyst = $ins('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)',
        ['Demo Analyst','analyst@example.com',password_hash('Analyst@12345', PASSWORD_DEFAULT),'analyst',$now]);
    $account = $ins('INSERT INTO ad_accounts (owner_id,name,customer_id,currency,timezone,monthly_budget_minor,notes,is_sample,created_at,updated_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$analyst,'Sample Footwear Store (Sample)','123-456-7890','INR','Asia/Kolkata',15000000,
         'Fictional sample account with sample campaign data — replace with your own CSV imports.',1,$now,$now]);
    save_goals($pdo, $account, ['target_cpa_minor'=>50000,'target_roas_hundredths'=>400,
        'min_ctr_hundredths'=>150,'min_spend_alert_minor'=>100000,'min_impressions'=>1000,
        'qs_threshold'=>4,'cpa_tolerance_pct'=>25]);

    // [campaign, ad group, keyword, match, QS, impr/day, clicks/day, CPC minor, conv milli/day, value/conv minor]
    $keywords = [
        ['Search - Brand (Sample)','Brand','sample footwear store','Exact',9,800,96,1800,8000,250000],
        ['Search - Generic Shoes (Sample)','Running','running shoes online','Phrase',7,4000,120,4500,6000,200000],
        ['Search - Generic Shoes (Sample)','Running','cheap shoes','Broad',3,6000,48,3000,0,0],
        ['Search - Generic Shoes (Sample)','Running','best running shoes india','Exact',5,2000,50,6000,2000,180000],
        ['Search - Accessories (Sample)','Accessories','shoe laces','Exact',6,1500,30,1200,1500,40000],
    ];
    $rows = [];
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
    for ($d = 27; $d >= 0; $d--) {
        $date = $today->modify("-{$d} days")->format('Y-m-d');
        $campaignTotals = [];
        foreach ($keywords as $i => [$camp,$grp,$kw,$match,$qs,$impr,$clicks,$cpc,$convMilli,$valPerConv]) {
            // Deterministic ±10% daily variation + slight upward trend (no randomness).
            $pct = 100 + (($d * 7 + $i * 3) % 5 - 2) * 5 + intdiv(27 - $d, 7) * 3;
            $im = intdiv($impr * $pct, 100); $cl = intdiv($clicks * $pct, 100);
            $cost = $cl * $cpc; $cv = intdiv($convMilli * $pct, 100);
            $value = div_round($cv * $valPerConv, 1000);
            $rows[] = ['campaign'=>$camp,'ad_group'=>$grp,'keyword'=>$kw,'search_term'=>'',
                'match_type'=>$match,'quality_score'=>$qs,'level'=>'keyword','stat_date'=>$date,
                'impressions'=>$im,'clicks'=>$cl,'cost_minor'=>$cost,
                'conversions_milli'=>$cv,'conv_value_minor'=>$value];
            $campaignTotals[$camp] ??= ['impressions'=>0,'clicks'=>0,'cost_minor'=>0,'conversions_milli'=>0,'conv_value_minor'=>0];
            foreach (['impressions','clicks','cost_minor','conversions_milli','conv_value_minor'] as $k)
                $campaignTotals[$camp][$k] += ['impressions'=>$im,'clicks'=>$cl,'cost_minor'=>$cost,
                    'conversions_milli'=>$cv,'conv_value_minor'=>$value][$k];
        }
        // Performance Max sample campaign (campaign-level rows only).
        $pct = 100 + (($d * 3) % 5 - 2) * 5;
        $campaignTotals['Performance Max (Sample)'] = [
            'impressions'=>intdiv(20000*$pct,100),'clicks'=>intdiv(400*$pct,100),
            'cost_minor'=>intdiv(400*$pct,100)*2500,'conversions_milli'=>intdiv(4000*$pct,100),
            'conv_value_minor'=>div_round(intdiv(4000*$pct,100)*150000,1000)];
        foreach ($campaignTotals as $camp => $t) {
            $rows[] = ['campaign'=>$camp,'ad_group'=>'','keyword'=>'','search_term'=>'','match_type'=>'',
                'quality_score'=>null,'level'=>'campaign','stat_date'=>$date] + $t;
        }
        // Search-term sample rows (separate level; never double-counted in totals).
        $rows[] = ['campaign'=>'Search - Generic Shoes (Sample)','ad_group'=>'Running','keyword'=>'cheap shoes',
            'search_term'=>'free running shoes','match_type'=>'Broad','quality_score'=>null,'level'=>'search_term',
            'stat_date'=>$date,'impressions'=>900,'clicks'=>20,'cost_minor'=>60000,
            'conversions_milli'=>0,'conv_value_minor'=>0];
        $rows[] = ['campaign'=>'Search - Generic Shoes (Sample)','ad_group'=>'Running','keyword'=>'running shoes online',
            'search_term'=>'running shoes sale','match_type'=>'Phrase','quality_score'=>null,'level'=>'search_term',
            'stat_date'=>$date,'impressions'=>1100,'clicks'=>30,'cost_minor'=>135000,
            'conversions_milli'=>2000,'conv_value_minor'=>400000];
    }
    import_rows($pdo, $account, $rows, 'sample', null);
    // Sample campaign metadata (daily budgets are sample figures).
    foreach (['Search - Brand (Sample)'=>200000,'Search - Generic Shoes (Sample)'=>800000,
              'Search - Accessories (Sample)'=>100000,'Performance Max (Sample)'=>1000000] as $name => $budget) {
        $pdo->prepare('UPDATE campaigns SET daily_budget_minor=?, campaign_type=? WHERE account_id=? AND name=?')
            ->execute([$budget, str_contains($name, 'Performance') ? 'Performance Max' : 'Search', $account, $name]);
    }
    audit($pdo, 'system', 'seed_demo', 'Sample account + sample campaign data seeded (demo mode)');
}
