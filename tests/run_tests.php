<?php
declare(strict_types=1);
/* Run: php tests/run_tests.php   (uses a throwaway SQLite DB, deleted after) */
$tmp = sys_get_temp_dir() . '/ads_analyzer_test_' . bin2hex(random_bytes(4)) . '.sqlite';
putenv('APP_DB_PATH=' . $tmp);
require dirname(__DIR__) . '/app/lib.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name\n"; } else { $fail++; echo "FAIL  $name\n"; }
}
function eq($got, $want, string $name): void {
    ok($got === $want, $name . ($got === $want ? '' : ' (got ' . var_export($got, true)
        . ', want ' . var_export($want, true) . ')'));
}

/* --- Exact money / number parsing (integer minor units, no floats) --- */
eq(parse_money_minor('₹1,23,456.78'), 12345678, 'Indian-grouped rupees to paise');
eq(parse_money_minor('$1,234.5'), 123450, 'dollar amount, 1 decimal');
eq(parse_money_minor('(₹500.00)'), -50000, 'parentheses = negative');
eq(parse_money_minor('12.345'), 1235, 'third decimal rounds half up');
eq(parse_money_minor('12.344'), 1234, 'third decimal rounds down');
eq(parse_money_minor('--'), 0, '"--" parses as 0');
eq(parse_money_minor(''), 0, 'empty parses as 0');
eq(parse_money_minor('Rs. 999'), 99900, 'Rs. prefix stripped');
eq(parse_money_minor('1,000.00'), 100000, 'western grouping');
eq(parse_conversions_milli('12.3456'), 12346, 'fractional conversions to milli, rounded');
eq(parse_conversions_milli('0'), 0, 'zero conversions');
eq(parse_count('1,234'), 1234, 'count with comma');
eq(parse_pct_hundredths('1.25%'), 125, 'percent to hundredths');
eq(parse_roas_hundredths('4.5'), 450, 'ROAS to hundredths');
eq(fmt_money(12345678, 'INR'), '₹1,23,456.78', 'INR formatting uses Indian grouping');
eq(fmt_money(123456, 'USD'), '$1,234.56', 'USD formatting');
eq(fmt_money(-50000, 'INR'), '-₹500.00', 'negative money formatting');
eq(fmt_money(5, 'INR'), '₹0.05', 'sub-rupee formatting');
eq(minor_to_input(123450), '1234.50', 'minor to editable input');
eq(fmt_conversions(2500), '2.5', 'conversions formatting trims zeros');
eq(fmt_pct(125), '1.25%', 'pct formatting');
eq(fmt_pct(null), 'n/a', 'null pct is n/a');
eq(div_round(5, 2), 3, 'div_round half away from zero');
eq(div_round(-5, 2), -3, 'div_round negative');

/* --- Metrics + divide-by-zero safety --- */
$m = metrics(['impressions'=>1000,'clicks'=>50,'cost_minor'=>100000,
              'conversions_milli'=>2500,'conv_value_minor'=>400000]);
eq($m['ctr_hundredths'], 500, 'CTR 50/1000 = 5.00%');
eq($m['cpc_minor'], 2000, 'CPC = cost/clicks');
eq($m['cpa_minor'], 40000, 'CPA with fractional conversions');
eq($m['roas_hundredths'], 400, 'ROAS 4.00x');
eq($m['conv_rate_hundredths'], 500, 'conversion rate 2.5/50 = 5.00%');
$z = metrics(['impressions'=>1000,'clicks'=>50,'cost_minor'=>100000,
              'conversions_milli'=>0,'conv_value_minor'=>0]);
eq($z['cpa_minor'], null, 'zero conversions: CPA null (no div-by-zero)');
eq($z['roas_hundredths'], 0, 'zero value, positive cost: ROAS 0');
$z2 = metrics([]);
eq($z2['ctr_hundredths'], null, 'zero impressions: CTR null');
eq($z2['cpc_minor'], null, 'zero clicks: CPC null');
eq($z2['conv_rate_hundredths'], null, 'zero clicks: conv rate null');
eq($z2['roas_hundredths'], null, 'zero cost: ROAS null');
eq(metrics(['cost_minor'=>10001,'conversions_milli'=>3000,'clicks'=>1,'impressions'=>10])['cpa_minor'],
   3334, 'CPA rounding to nearest paise');
eq(pct_change_hundredths(150, 100), 5000, 'pct change +50%');
eq(pct_change_hundredths(50, 100), -5000, 'pct change -50%');
eq(pct_change_hundredths(50, 0), null, 'pct change vs zero previous is null');

/* --- Budget pacing --- */
$p = budget_pacing(7500000, 15000000, '2026-01-15');
eq($p['days_in_month'], 31, 'pacing days in month');
eq($p['elapsed_days'], 15, 'pacing elapsed days');
eq($p['projected_minor'], 15500000, 'pacing projection = spent*31/15');
eq($p['expected_by_now_minor'], 7258065, 'pacing expected by now');
eq($p['spent_pct_hundredths'], 5000, 'pacing spent 50.00%');
eq(budget_pacing(100, 0, '2026-02-10')['spent_pct_hundredths'], null, 'zero budget: pct null');

/* --- Tolerant CSV parsing (Google Ads export shapes) --- */
$csv = "Keyword report\n\"Dec 1, 2026 - Dec 28, 2026\"\n"
  . "Campaign,Ad group,Keyword,Match type,Quality Score,Day,Impr.,Clicks,Cost (INR),Conversions,Conv. value,CTR\n"
  . "\"Search, Generic\",Running,running shoes,Phrase,7,\"Dec 1, 2026\",\"4,000\",120,\"5,400.00\",6,\"12,000.00\",3.00%\n"
  . "Search - Generic,Running,[cheap shoes],Broad match,3,2026-12-02,6000,48,1440.00,0,0.00,0.80%\n"
  . "Total - all campaigns,,,,,,10000,168,6840.00,6,12000.00,1.68%\n";
$parsed = parse_ads_csv($csv, '2026-12-01');
ok($parsed['header_found'], 'CSV header found after preamble rows');
eq(count($parsed['rows']), 2, 'CSV totals row skipped, 2 data rows');
eq($parsed['rows'][0]['campaign'], 'Search, Generic', 'quoted campaign with comma');
eq($parsed['rows'][0]['stat_date'], '2026-12-01', 'date "Dec 1, 2026" parsed');
eq($parsed['rows'][0]['cost_minor'], 540000, 'CSV cost to paise');
eq($parsed['rows'][0]['impressions'], 4000, 'CSV Impr. column mapped');
eq($parsed['rows'][1]['keyword'], 'cheap shoes', 'keyword brackets stripped');
eq($parsed['rows'][1]['match_type'], 'Broad', 'match type normalised');
eq($parsed['rows'][1]['quality_score'], 3, 'quality score parsed');
eq($parsed['rows'][1]['level'], 'keyword', 'keyword level detected');
$tsv = "Campaign\tSearch term\tClicks\tCost\tConversions\nSearch\tfree shoes\t20\t600.00\t0\n";
$pt = parse_ads_csv($tsv, '2026-12-05');
eq(count($pt['rows']), 1, 'TSV export parsed');
eq($pt['rows'][0]['level'], 'search_term', 'search-term level detected');
eq($pt['rows'][0]['stat_date'], '2026-12-05', 'fallback date used without Day column');
eq(parse_stat_date('13/12/2026'), '2026-12-13', 'slash date d/m when first > 12');
eq(parse_stat_date('12/13/2026'), '2026-12-13', 'slash date m/d otherwise');
eq(parse_stat_date('not a date'), null, 'bad date rejected');
ok(!parse_ads_csv("hello\nworld\n", '2026-12-01')['header_found'], 'no header: header_found false');

/* --- Rules engine --- */
$goals = ['target_cpa_minor'=>50000,'target_roas_hundredths'=>400,'min_ctr_hundredths'=>150,
    'min_spend_alert_minor'=>100000,'min_impressions'=>1000,'qs_threshold'=>4,'cpa_tolerance_pct'=>25];
$keywords = [
  ['campaign'=>'Generic','ad_group'=>'Running','keyword_text'=>'cheap shoes','search_term'=>'',
   'match_type'=>'Broad','quality_score'=>3,'impressions'=>6000,'clicks'=>48,
   'cost_minor'=>200000,'conversions_milli'=>0,'conv_value_minor'=>0],
  ['campaign'=>'Generic','ad_group'=>'Running','keyword_text'=>'running shoes','search_term'=>'',
   'match_type'=>'Phrase','quality_score'=>7,'impressions'=>4000,'clicks'=>120,
   'cost_minor'=>540000,'conversions_milli'=>6000,'conv_value_minor'=>1200000],
];
$search = [['campaign'=>'Generic','ad_group'=>'Running','keyword_text'=>'cheap shoes',
   'search_term'=>'free running shoes','match_type'=>'Broad','quality_score'=>null,
   'impressions'=>900,'clicks'=>20,'cost_minor'=>150000,'conversions_milli'=>0,'conv_value_minor'=>0]];
$campaigns = [['campaign'=>'Generic','ad_group'=>'','keyword_text'=>'','search_term'=>'',
   'match_type'=>'','quality_score'=>null,'impressions'=>10000,'clicks'=>168,
   'cost_minor'=>1000000,'conversions_milli'=>6000,'conv_value_minor'=>2000000]];
$pacing = budget_pacing(14000000, 15000000, '2026-01-15');
$findings = analyze($keywords, $search, $campaigns, $goals, $pacing, 'INR');
$rules = array_column($findings, 'rule');
foreach (['broad_match_waste','low_ctr','low_quality_score','high_cpa_vs_target',
          'search_term_waste','low_roas_vs_target','budget_pacing_over'] as $rule) {
    ok(in_array($rule, $rules, true), "rule fires: $rule");
}
$byRule = [];
foreach ($findings as $f) $byRule[$f['rule']] = $f;
eq($byRule['broad_match_waste']['est_impact_minor'], 200000, 'wasted-spend impact = period cost');
eq($byRule['high_cpa_vs_target']['est_impact_minor'], 240000, 'high-CPA excess = cost - target*conv');
eq($byRule['low_roas_vs_target']['est_impact_minor'], 2000000, 'ROAS shortfall = target*cost - value');
ok(array_reduce($findings, fn($c,$f) => $c && $f['basis'] !== '' && $f['recommendation'] !== '', true),
   'every finding has recommendation + impact basis');
eq($findings[0]['severity'], 'high', 'findings sorted high severity first');
eq(analyze([], [], [], $goals, null, 'INR'), [], 'no data: no findings');
$healthy = analyze([['campaign'=>'Brand','ad_group'=>'','keyword_text'=>'brand','search_term'=>'',
   'match_type'=>'Exact','quality_score'=>9,'impressions'=>800,'clicks'=>96,'cost_minor'=>172800,
   'conversions_milli'=>8000,'conv_value_minor'=>2000000]], [], [], $goals, null, 'INR');
eq($healthy, [], 'healthy keyword: no findings');

/* --- Period comparison --- */
$cmp = compare_periods(metrics(['impressions'=>200,'clicks'=>10,'cost_minor'=>1000,
        'conversions_milli'=>1000,'conv_value_minor'=>4000]),
    metrics(['impressions'=>100,'clicks'=>10,'cost_minor'=>1000,
        'conversions_milli'=>0,'conv_value_minor'=>0]), 'INR');
$cmpByLabel = array_column($cmp, null, 'label');
eq($cmpByLabel['Impressions']['change_hundredths'], 10000, 'compare impressions +100%');
eq($cmpByLabel['CPA']['previous'], 'n/a (0 conv.)', 'compare CPA previous n/a at zero conv');
eq($cmpByLabel['Conversions']['change_hundredths'], null, 'compare change null vs zero previous');

/* --- DB: demo seed, ownership, de-dupe, no double-counting, cron --- */
$pdo = db();
$analyst = fetch_one($pdo, "SELECT * FROM users WHERE email='analyst@example.com'");
ok($analyst !== null, 'demo analyst seeded');
$account = fetch_one($pdo, 'SELECT * FROM ad_accounts WHERE owner_id=?', [$analyst['id']]);
ok($account && (int)$account['is_sample'] === 1, 'sample account seeded and labelled');
$to = date('Y-m-d'); $from = date('Y-m-d', strtotime('-27 days'));
$totals = period_totals($pdo, (int)$account['id'], $from, $to);
eq($totals['level'], 'campaign', 'totals use campaign level (no double-counting)');
ok($totals['cost_minor'] > 0 && $totals['conversions_milli'] > 0, 'seeded totals positive');
$seedFindings = analyze(aggregated($pdo,(int)$account['id'],'keyword',$from,$to),
    aggregated($pdo,(int)$account['id'],'search_term',$from,$to),
    aggregated($pdo,(int)$account['id'],'campaign',$from,$to),
    goals_for($pdo,(int)$account['id']), null, 'INR');
ok(in_array('broad_match_waste', array_column($seedFindings,'rule'), true),
   'sample data triggers broad-match waste finding');
$other = ['id'=>999999,'role'=>'analyst','email'=>'other@example.com','name'=>'Other'];
eq(account_for_user($pdo, $other, (int)$account['id']), null, 'cross-owner account access denied (IDOR)');
ok(account_for_user($pdo, ['id'=>1,'role'=>'admin'], (int)$account['id']) !== null, 'admin can access account');
// Import de-duplication on a fresh account.
$pdo->prepare('INSERT INTO ad_accounts (owner_id,name,currency,timezone,monthly_budget_minor,created_at,updated_at)
               VALUES (?,?,?,?,?,?,?)')
    ->execute([$analyst['id'],'Test Account','INR','Asia/Kolkata',10000000,fmt_utc(now_utc()),fmt_utc(now_utc())]);
$testAcct = (int)$pdo->lastInsertId();
[$ins1, $dup1] = import_rows($pdo, $testAcct, $parsed['rows'], 'csv', null);
[$ins2, $dup2] = import_rows($pdo, $testAcct, $parsed['rows'], 'csv', null);
eq($ins1, 2, 'first import inserts rows');
eq($ins2, 0, 're-import inserts nothing');
eq($dup2, 2, 're-import counted as duplicates');
$cron = run_cron($pdo);
ok($cron['alerts_queued_not_sent'] >= 1, 'cron queues high-severity alerts');
$alert = fetch_one($pdo, 'SELECT * FROM alert_queue LIMIT 1');
eq($alert['status'], 'queued_not_sent', 'alerts queued_not_sent (email not connected, never faked sent)');
ok(rate_limit_ok($pdo, 'test', '1.2.3.4', 2), 'rate limit allows first');
ok(rate_limit_ok($pdo, 'test', '1.2.3.4', 2), 'rate limit allows second');
ok(!rate_limit_ok($pdo, 'test', '1.2.3.4', 2), 'rate limit blocks third');

echo "\n$pass passed, $fail failed\n";
@unlink($tmp); @unlink($tmp . '-wal'); @unlink($tmp . '-shm');
exit($fail ? 1 : 0);
