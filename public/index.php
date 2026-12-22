<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/lib.php';

session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax',
    'secure'=> (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
session_start();
if (!empty($_SESSION['uid']) && time() - (int)($_SESSION['last_activity'] ?? time()) > 7200) {
    $_SESSION = []; session_regenerate_id(true);
}
$_SESSION['last_activity'] = time();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self' data:");

$pdo = db();
$route = $_GET['r'] ?? 'home';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function check_csrf(): void {
    if (!hash_equals(csrf_token(), $_POST['csrf'] ?? '')) { http_response_code(419); exit('Invalid CSRF token. Go back and retry.'); }
}
function flash(string $msg, string $type='ok'): void { $_SESSION['flash'][] = [$type,$msg]; }
function redirect(string $r, array $q=[]): never {
    header('Location: index.php?r=' . $r . ($q ? '&' . http_build_query($q) : '')); exit;
}
function current_user(PDO $pdo): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u = fetch_one($pdo,'SELECT id,name,email,role,is_active FROM users WHERE id=?',[(int)$_SESSION['uid']]);
    return ($u && (int)$u['is_active'] === 1) ? $u : null;
}
$user = current_user($pdo);
function require_login(?array $user): array { if (!$user) redirect('login'); return $user; }
function require_admin(?array $user): array {
    if (!$user) redirect('login');
    if ($user['role'] !== 'admin') { http_response_code(403); exit('Forbidden: admin only.'); }
    return $user;
}
function app_name(PDO $pdo): string { return setting($pdo,'app_name','Ads Campaign Analyzer'); }

function layout(PDO $pdo, ?array $user, string $title, string $body): void {
    $demo = is_demo();
    $nav = '<a href="index.php">Home</a><a href="index.php?r=pricing">Pricing</a><a href="index.php?r=faq">FAQ</a>';
    if ($user) {
        $nav .= '<a href="index.php?r=dashboard">Dashboard</a><a href="index.php?r=accounts">Ad accounts</a>'
              . '<a href="index.php?r=import">Import CSV</a><a href="index.php?r=analysis">Analysis</a>'
              . '<a href="index.php?r=compare">Compare</a><a href="index.php?r=data">Data</a>'
              . '<a href="index.php?r=reports">Reports</a><a href="index.php?r=integrations">Integrations</a>';
        if ($user['role'] === 'admin') $nav .= '<a href="index.php?r=admin">Admin</a>';
        $nav .= '<span class="who">' . e($user['name']) . ' (' . e($user['role']) . ')</span>'
              . '<form method="post" action="index.php?r=logout" class="inline">' . csrf_field()
              . '<button class="linkbtn">Log out</button></form>';
    } else {
        $nav .= '<a href="index.php?r=login">Log in</a><a class="btn small" href="index.php?r=register">Register</a>';
    }
    $flashes = '';
    foreach ($_SESSION['flash'] ?? [] as [$t,$m]) $flashes .= '<div class="flash ' . e($t) . '">' . e($m) . '</div>';
    $_SESSION['flash'] = [];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . e($title) . ' — ' . e(app_name($pdo)) . '</title>'
       . '<meta name="description" content="Analyse exported Google Ads campaign performance: CTR, CPC, CPA, ROAS, wasted spend and budget pacing with explainable recommendations.">'
       . '<link rel="stylesheet" href="assets/style.css"></head><body>'
       . '<header><a class="brand" href="index.php">' . e(app_name($pdo)) . '</a><nav>' . $nav . '</nav></header><main>'
       . ($demo ? '<div class="banner">DEMO MODE (SQLite fallback, sample campaign data &amp; sample pricing). '
                . 'Production uses MySQL — run <a href="install.php">install.php</a>. '
                . 'Google Ads API/OAuth, payments and email are <strong>NOT connected</strong>; CSV import is the working data path. '
                . 'Demo logins: analyst@example.com / Analyst@12345 · admin@example.com / Admin@12345</div>' : '')
       . $flashes . $body
       . '</main><footer><a href="index.php?r=privacy">Privacy</a> · <a href="index.php?r=terms">Terms</a> · '
       . '<a href="index.php?r=contact">Contact</a><br><small>Not affiliated with or endorsed by Google. '
       . 'Google Ads is a trademark of Google LLC; the name is used descriptively only. '
       . 'This tool never changes your ad account automatically — recommendations are for human review.</small></footer>'
       . '<script src="assets/app.js" defer></script></body></html>';
}

/* ---- shared helpers ---- */
function my_accounts(PDO $pdo, array $user): array {
    return $user['role'] === 'admin'
        ? fetch_all($pdo,'SELECT * FROM ad_accounts ORDER BY name')
        : fetch_all($pdo,'SELECT * FROM ad_accounts WHERE owner_id=? ORDER BY name',[$user['id']]);
}
function selected_account(PDO $pdo, array $user): ?array {
    $id = (int)($_GET['account'] ?? $_POST['account_id'] ?? 0);
    if ($id) { $a = account_for_user($pdo,$user,$id); if ($a) return $a; }
    $all = my_accounts($pdo,$user);
    return $all[0] ?? null;
}
function period(): array {
    $to = $_GET['to'] ?? date('Y-m-d');
    $from = $_GET['from'] ?? date('Y-m-d', strtotime('-27 days'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)) $from = date('Y-m-d', strtotime('-27 days'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)) $to = date('Y-m-d');
    if ($from > $to) [$from,$to] = [$to,$from];
    if ((strtotime($to) - strtotime($from)) > 366 * 86400) $from = date('Y-m-d', strtotime($to . ' -366 days'));
    return [$from,$to];
}
function account_period_form(array $accounts, ?array $sel, string $from, string $to, string $route): string {
    $opts = '';
    foreach ($accounts as $a) $opts .= '<option value="'.(int)$a['id'].'"'
        .($sel && (int)$a['id']===(int)$sel['id']?' selected':'').'>'.e($a['name']).' ('.e($a['currency']).')</option>';
    return '<form method="get" class="filters"><input type="hidden" name="r" value="'.e($route).'">'
        . '<label>Ad account <select name="account">'.$opts.'</select></label>'
        . '<label>From <input type="date" name="from" value="'.e($from).'"></label>'
        . '<label>To <input type="date" name="to" value="'.e($to).'"></label>'
        . '<button class="btn small">Apply</button></form>';
}
function kpi_cards(array $m, string $cur): string {
    $cards = [
        ['Cost', fmt_money($m['cost_minor'],$cur)], ['Clicks', number_format($m['clicks'])],
        ['Impressions', number_format($m['impressions'])], ['CTR', fmt_pct($m['ctr_hundredths'])],
        ['Avg. CPC', $m['cpc_minor']===null?'n/a':fmt_money($m['cpc_minor'],$cur)],
        ['Conversions', fmt_conversions($m['conversions_milli'])],
        ['Conv. rate', fmt_pct($m['conv_rate_hundredths'])],
        ['CPA', $m['cpa_minor']===null?'n/a (0 conv.)':fmt_money($m['cpa_minor'],$cur)],
        ['Conv. value', fmt_money($m['conv_value_minor'],$cur)], ['ROAS', fmt_roas($m['roas_hundredths'])],
    ];
    $h = '<div class="grid stats">';
    foreach ($cards as [$k,$v]) $h .= '<div class="card"><small>'.e($k).'</small><strong>'.e($v).'</strong></div>';
    return $h . '</div>';
}
function pacing_for(PDO $pdo, array $account, string $asOf): array {
    $monthStart = substr($asOf,0,8) . '01';
    $spent = period_totals($pdo,(int)$account['id'],$monthStart,$asOf)['cost_minor'];
    return budget_pacing($spent,(int)$account['monthly_budget_minor'],$asOf);
}
function findings_for(PDO $pdo, array $account, string $from, string $to): array {
    $id = (int)$account['id'];
    return analyze(
        aggregated($pdo,$id,'keyword',$from,$to),
        aggregated($pdo,$id,'search_term',$from,$to),
        aggregated($pdo,$id,'campaign',$from,$to),
        goals_for($pdo,$id), pacing_for($pdo,$account,$to), $account['currency']);
}
function finding_html(array $f, string $cur): string {
    return '<article class="card finding '.e($f['severity']).'"><h3><span class="tag '.e($f['severity']).'">'
        . e(strtoupper($f['severity'])) . '</span> ' . e(str_replace('_',' ',$f['rule'])) . '</h3>'
        . '<p><strong>' . e($f['entity']) . '</strong></p><p>' . e($f['evidence']) . '</p>'
        . '<p><strong>Recommendation:</strong> ' . e($f['recommendation']) . '</p>'
        . '<p><strong>Estimated impact:</strong> ' . e($f['impact_label'])
        . ($f['est_impact_minor'] ? ' — ' . e(fmt_money((int)$f['est_impact_minor'],$cur)) : '') . '</p>'
        . '<p class="basis">' . e($f['basis']) . '</p></article>';
}
function no_account(PDO $pdo, ?array $user): void {
    layout($pdo,$user,'No ad account','<h1>No ad account yet</h1><p>Create an ad-account record, then import a '
        . 'Google Ads CSV export (or enter data manually) to analyse it.</p>'
        . '<p><a class="btn" href="index.php?r=account_edit">Add ad account</a></p>');
}
function tz_options(string $sel): string {
    $common = ['Asia/Kolkata','Asia/Dubai','Asia/Singapore','Europe/London','Europe/Berlin',
               'America/New_York','America/Chicago','America/Los_Angeles','Australia/Sydney','UTC'];
    $h=''; foreach ($common as $t) $h .= '<option'.($t===$sel?' selected':'').'>'.e($t).'</option>';
    if (!in_array($sel,$common,true)) $h .= '<option selected>'.e($sel).'</option>';
    return $h;
}
function csv_safe(string $v): string { // spreadsheet formula-injection guard
    return preg_match('/^[=+\-@\t]/', $v) ? "'" . $v : $v;
}

/* ================= Public pages ================= */
function page_home(PDO $pdo, ?array $user): void {
    $body = '<section class="hero"><h1>Find wasted ad spend in your exported campaign data</h1>'
      . '<p>Import a Google Ads CSV export (campaign, keyword or search-term report) and get transparent '
      . 'CTR, CPC, CPA, ROAS and conversion-rate metrics, budget pacing, period comparison and '
      . 'explainable recommendations — every estimate shows its formula. No automatic changes are ever made to your account.</p>'
      . '<p><a class="btn" href="index.php?r=register">Create free account</a> '
      . '<a class="btn ghost" href="index.php?r=login">Log in</a></p></section>'
      . '<h2>What it checks</h2><div class="grid">'
      . '<article class="card"><h3>Wasted spend</h3><p>Keywords and search terms spending past your threshold with zero conversions, including broad-match waste.</p></article>'
      . '<article class="card"><h3>Targets</h3><p>CPA and ROAS against your own configurable benchmarks, low CTR and low Quality Score flags.</p></article>'
      . '<article class="card"><h3>Budget pacing</h3><p>Month-to-date spend vs monthly budget with a straight-line projection and overspend/underspend alerts.</p></article>'
      . '<article class="card"><h3>Period comparison</h3><p>Current period vs the previous equal-length period, with honest “n/a” where a metric is undefined (e.g. CPA at zero conversions).</p></article></div>'
      . '<h2>How it works</h2><ol class="steps"><li><strong>Export</strong> a report from Google Ads (Reports → Download → .csv), segmented by Day.</li>'
      . '<li><strong>Import</strong> the CSV here — preamble rows, totals rows, currency symbols and column-name variants are handled.</li>'
      . '<li><strong>Review</strong> findings with evidence and impact basis, export recommendations, and apply changes yourself in Google Ads.</li></ol>'
      . '<p class="warn">The Google Ads API/OAuth connection is <strong>not connected</strong> in this build '
      . '(it needs an approved developer token and OAuth consent). CSV import is the working path — no API sync is simulated.</p>';
    layout($pdo,$user,'Home',$body);
}
function page_static(PDO $pdo, ?array $user, string $which): void {
    $pages = [
      'pricing' => ['Pricing','<h1>Pricing <small>(sample pricing — owner to replace)</small></h1>'
        . '<div class="grid"><article class="card"><h3>Starter (Sample)</h3><p><strong>₹999/mo (sample)</strong></p><p>1 ad account, CSV imports, analysis &amp; exports.</p></article>'
        . '<article class="card"><h3>Agency (Sample)</h3><p><strong>₹2,999/mo (sample)</strong></p><p>10 ad accounts, saved reports, anomaly alert queue.</p></article>'
        . '<article class="card"><h3>Scale (Sample)</h3><p><strong>₹7,999/mo (sample)</strong></p><p>Unlimited accounts and seats (sample limits).</p></article></div>'
        . '<p><strong>No payment gateway is connected</strong> — nothing is charged online by this software; '
        . 'plans above are sample figures for the owner to replace.</p>'],
      'faq' => ['FAQ','<h1>FAQ</h1><h3>Does it connect to my Google Ads account?</h3>'
        . '<p>Not in this build. The Google Ads API needs an approved developer token and OAuth; until the owner connects it, '
        . 'you export CSV reports from Google Ads and import them here. Nothing is synced or changed automatically.</p>'
        . '<h3>Which CSV should I export?</h3><p>Campaign, Keywords or Search terms report, segmented by Day, with '
        . 'Impr., Clicks, Cost, Conversions and Conv. value columns. Keyword exports can include Match type and Quality Score.</p>'
        . '<h3>Why is CPA “n/a”?</h3><p>With zero conversions CPA is undefined; the tool shows n/a instead of dividing by zero or inventing a number.</p>'
        . '<h3>Are savings guaranteed?</h3><p>No. Impact estimates are period-bound upper bounds with the formula shown; results depend on what you change.</p>'],
      'privacy' => ['Privacy','<h1>Privacy policy</h1><p><em>Placeholder — owner must review and replace before go-live.</em></p>'
        . '<p>We store account details and the advertising performance data you import. Do not import personal data of ad viewers; '
        . 'aggregate campaign statistics only.</p>'],
      'terms' => ['Terms','<h1>Terms</h1><p><em>Placeholder — owner must review and replace before go-live.</em></p>'
        . '<p>Analysis is advisory only; you remain responsible for changes in your ad account and for conversion-tracking accuracy.</p>'],
      'contact' => ['Contact','<h1>Contact</h1><p>' . (setting($pdo,'contact_email')
            ? 'Email: ' . e(setting($pdo,'contact_email')) : 'Contact details not configured yet (Admin → Settings).') . '</p>'],
    ];
    [$t,$b] = $pages[$which]; layout($pdo,$user,$t,$b);
}
function page_auth(PDO $pdo, ?array $user, string $which): void {
    if ($which === 'login') {
        $body = '<h1>Log in</h1><form method="post" action="index.php?r=login" class="card narrow">' . csrf_field()
          . '<label>Email <input name="email" type="email" required autocomplete="email"></label>'
          . '<label>Password <input name="password" type="password" required autocomplete="current-password"></label>'
          . '<button class="btn">Log in</button>'
          . '<p><small>Forgot password? Email reset is not connected in this build — ask an admin to reset it.</small></p></form>';
    } else {
        $body = '<h1>Register</h1><form method="post" action="index.php?r=register" class="card narrow">' . csrf_field()
          . '<label>Name <input name="name" required autocomplete="name"></label>'
          . '<label>Email <input name="email" type="email" required autocomplete="email"></label>'
          . '<label>Password (10+ characters) <input name="password" type="password" required minlength="10" autocomplete="new-password"></label>'
          . '<button class="btn">Create account</button></form>';
    }
    layout($pdo,$user,ucfirst($which),$body);
}

/* ================= App pages ================= */
function page_dashboard(PDO $pdo, array $user): void {
    $accounts = my_accounts($pdo,$user); $sel = selected_account($pdo,$user);
    if (!$sel) { no_account($pdo,$user); return; }
    [$from,$to] = period(); $cur = $sel['currency'];
    $totals = period_totals($pdo,(int)$sel['id'],$from,$to);
    $daily = daily_series($pdo,(int)$sel['id'],$from,$to);
    $chart = svg_bar_chart(array_column($daily,'stat_date'),
        array_map(fn($r)=>(int)$r['cost_minor'],$daily),$cur,'Daily cost');
    $camps = aggregated($pdo,(int)$sel['id'],'campaign',$from,$to);
    usort($camps, fn($a,$b)=>(int)$b['cost_minor']<=>(int)$a['cost_minor']);
    $campChart = svg_hbar_chart(array_column($camps,'campaign'),
        array_map(fn($r)=>(int)$r['cost_minor'],$camps),$cur,'Cost by campaign');
    $pacing = pacing_for($pdo,$sel,$to);
    $findings = findings_for($pdo,$sel,$from,$to);
    $top = ''; foreach (array_slice($findings,0,5) as $f) $top .= finding_html($f,$cur);
    $body = '<h1>Dashboard</h1>' . account_period_form($accounts,$sel,$from,$to,'dashboard')
      . '<p><strong>'.e($sel['name']).'</strong>'.($sel['customer_id']?' · Customer ID '.e($sel['customer_id']):'')
      . ' · '.e($cur).' · '.e($sel['timezone'])
      . ($totals['level'] ? ' · totals from '.e(str_replace('_',' ',$totals['level'])).'-level rows (no double-counting)' : ' · no data in period')
      . ((int)$sel['is_sample'] ? ' · <span class="tag medium">SAMPLE DATA</span>' : '') . '</p>'
      . kpi_cards($totals,$cur) . $chart . '<div style="height:1rem"></div>' . $campChart
      . '<h2>Budget pacing</h2><div class="card"><p>Spent <strong>'.e(fmt_money($pacing['spent_minor'],$cur))
      . '</strong> of '.e(fmt_money($pacing['budget_minor'],$cur)).' monthly budget by day '
      . $pacing['elapsed_days'].'/'.$pacing['days_in_month'].' ('.e(fmt_pct($pacing['spent_pct_hundredths']))
      . '); projected <strong>'.e(fmt_money($pacing['projected_minor'],$cur)).'</strong> ('
      . e(fmt_pct($pacing['projected_pct_hundredths'])).'). Basis: month-to-date × days in month ÷ elapsed days, as of '.e($to).'.</p></div>'
      . '<h2>Top findings ('.count($findings).' total)</h2>' . ($top ?: '<p>No findings — either no data or everything is within your benchmarks.</p>')
      . '<p><a class="btn" href="index.php?r=analysis&account='.(int)$sel['id'].'&from='.e($from).'&to='.e($to).'">Full analysis</a> '
      . '<a class="btn ghost" href="index.php?r=import&account='.(int)$sel['id'].'">Import CSV</a></p>';
    layout($pdo,$user,'Dashboard',$body);
}

function page_accounts(PDO $pdo, array $user): void {
    $rows = '';
    foreach (my_accounts($pdo,$user) as $a) {
        $cnt = fetch_one($pdo,'SELECT COUNT(*) c, MAX(stat_date) mx FROM metric_rows WHERE account_id=?',[$a['id']]);
        $rows .= '<tr><td><a href="index.php?r=account&id='.(int)$a['id'].'">'.e($a['name']).'</a>'
          . ((int)$a['is_sample']?' <span class="tag medium">SAMPLE</span>':'')
          . '</td><td>'.e($a['customer_id'] ?: '—').'</td><td>'.e($a['currency']).'</td><td>'.e($a['timezone'])
          . '</td><td class="num">'.e(fmt_money((int)$a['monthly_budget_minor'],$a['currency']))
          . '</td><td class="num">'.number_format((int)$cnt['c']).'</td><td>'.e($cnt['mx'] ?: '—').'</td></tr>';
    }
    layout($pdo,$user,'Ad accounts','<h1>Ad accounts</h1>'
      . '<p>These are records for data you import — linking here does not connect to Google (API/OAuth not connected).</p>'
      . '<div class="tablewrap"><table><tr><th>Name</th><th>Customer ID</th><th>Currency</th><th>Timezone</th>'
      . '<th>Monthly budget</th><th>Metric rows</th><th>Latest data</th></tr>'
      . ($rows ?: '<tr><td colspan="7">No accounts yet.</td></tr>') . '</table></div>'
      . '<p><a class="btn" href="index.php?r=account_edit">Add ad account</a></p>');
}

function page_account_edit(PDO $pdo, array $user): void {
    $id = (int)($_GET['id'] ?? 0);
    $a = $id ? account_for_user($pdo,$user,$id) : null;
    if ($id && !$a) { http_response_code(404); exit('Account not found.'); }
    $a = $a ?: ['id'=>0,'name'=>'','customer_id'=>'','currency'=>'INR','timezone'=>'Asia/Kolkata',
                 'monthly_budget_minor'=>0,'notes'=>''];
    $body = '<h1>'.($id?'Edit':'Add').' ad account</h1>'
      . '<form method="post" action="index.php?r=account_save" class="card">' . csrf_field()
      . '<input type="hidden" name="id" value="'.(int)$a['id'].'">'
      . '<label>Account name <input name="name" required value="'.e($a['name']).'" placeholder="e.g. My Store — Search"></label>'
      . '<label>Google Ads Customer ID (optional, for your reference) <input name="customer_id" value="'.e($a['customer_id']).'" placeholder="123-456-7890" pattern="[0-9-]*"></label>'
      . '<label>Currency code <input name="currency" required maxlength="8" value="'.e($a['currency']).'"></label>'
      . '<label>Account timezone <select name="timezone">'.tz_options($a['timezone']).'</select></label>'
      . '<label>Monthly budget (in account currency) <input name="monthly_budget" inputmode="decimal" value="'.e(minor_to_input((int)$a['monthly_budget_minor'])).'"></label>'
      . '<label>Notes <textarea name="notes" rows="3">'.e($a['notes']).'</textarea></label>'
      . '<button class="btn">Save account</button></form>';
    layout($pdo,$user,'Ad account',$body);
}

function page_account(PDO $pdo, array $user): void {
    $a = account_for_user($pdo,$user,(int)($_GET['id'] ?? 0));
    if (!$a) { http_response_code(404); exit('Account not found.'); }
    $cur = $a['currency']; $g = goals_for($pdo,(int)$a['id']);
    [$from,$to] = period();
    $camps = fetch_all($pdo,'SELECT c.*, (SELECT COUNT(*) FROM ad_groups g WHERE g.campaign_id=c.id) groups_count
        FROM campaigns c WHERE c.account_id=? ORDER BY c.name',[$a['id']]);
    $campRows = '';
    $agg = [];
    foreach (aggregated($pdo,(int)$a['id'],'campaign',$from,$to) as $r) $agg[$r['campaign']] = metrics($r);
    foreach ($camps as $c) {
        $m = $agg[$c['name']] ?? metrics([]);
        $campRows .= '<tr><td>'.e($c['name']).'</td><td>'.e($c['campaign_type'] ?: '—').'</td><td>'.e($c['status'])
          . '</td><td class="num">'.e(fmt_money((int)$c['daily_budget_minor'],$cur)).'</td><td class="num">'.(int)$c['groups_count']
          . '</td><td class="num">'.e(fmt_money($m['cost_minor'],$cur)).'</td><td class="num">'.number_format($m['clicks'])
          . '</td><td class="num">'.e(fmt_pct($m['ctr_hundredths'])).'</td><td class="num">'
          . e($m['cpa_minor']===null?'n/a':fmt_money($m['cpa_minor'],$cur)).'</td><td class="num">'.e(fmt_roas($m['roas_hundredths'])).'</td></tr>';
    }
    $imports = fetch_all($pdo,'SELECT * FROM imports WHERE account_id=? ORDER BY id DESC LIMIT 10',[$a['id']]);
    $impRows = '';
    foreach ($imports as $i) $impRows .= '<tr><td>'.e(substr($i['created_at'],0,16)).' UTC</td><td>'.e($i['filename'] ?: $i['source'])
      . '</td><td class="num">'.(int)$i['rows_ok'].'</td><td class="num">'.(int)$i['rows_skipped'].'</td><td>'.e($i['notes']).'</td></tr>';
    $body = '<h1>'.e($a['name']).((int)$a['is_sample']?' <span class="tag medium">SAMPLE DATA</span>':'').'</h1>'
      . '<p>Customer ID '.e($a['customer_id'] ?: '—').' · '.e($cur).' · '.e($a['timezone'])
      . ' · Monthly budget '.e(fmt_money((int)$a['monthly_budget_minor'],$cur)).'</p>'
      . '<p><a class="btn small" href="index.php?r=account_edit&id='.(int)$a['id'].'">Edit account</a> '
      . '<a class="btn small" href="index.php?r=import&account='.(int)$a['id'].'">Import CSV</a> '
      . '<a class="btn small ghost" href="index.php?r=manual&account='.(int)$a['id'].'">Manual entry</a> '
      . '<a class="btn small ghost" href="index.php?r=analysis&account='.(int)$a['id'].'">Analysis</a></p>'
      . '<h2>Goal benchmarks</h2><form method="post" action="index.php?r=goals_save" class="card">' . csrf_field()
      . '<input type="hidden" name="account_id" value="'.(int)$a['id'].'">'
      . '<label>Target CPA ('.e($cur).', 0 = off) <input name="target_cpa" inputmode="decimal" value="'.e(minor_to_input((int)$g['target_cpa_minor'])).'"></label>'
      . '<label>Target ROAS (e.g. 4.00, 0 = off) <input name="target_roas" inputmode="decimal" value="'.e(minor_to_input((int)$g['target_roas_hundredths'])).'"></label>'
      . '<label>Minimum CTR % benchmark <input name="min_ctr" inputmode="decimal" value="'.e(minor_to_input((int)$g['min_ctr_hundredths'])).'"></label>'
      . '<label>Wasted-spend alert threshold ('.e($cur).', 0 = auto: 2× target CPA) <input name="min_spend" inputmode="decimal" value="'.e(minor_to_input((int)$g['min_spend_alert_minor'])).'"></label>'
      . '<label>Minimum impressions before low-CTR flag <input name="min_impressions" type="number" min="1" value="'.(int)$g['min_impressions'].'"></label>'
      . '<label>Quality Score flag at or below <input name="qs_threshold" type="number" min="1" max="10" value="'.(int)$g['qs_threshold'].'"></label>'
      . '<label>CPA tolerance % above target before flag <input name="cpa_tolerance" type="number" min="0" max="500" value="'.(int)$g['cpa_tolerance_pct'].'"></label>'
      . '<button class="btn">Save benchmarks</button></form>'
      . '<h2>Campaigns ('.e($from).' to '.e($to).')</h2>'
      . '<form method="get" class="filters"><input type="hidden" name="r" value="account"><input type="hidden" name="id" value="'.(int)$a['id'].'">'
      . '<label>From <input type="date" name="from" value="'.e($from).'"></label><label>To <input type="date" name="to" value="'.e($to).'"></label>'
      . '<button class="btn small">Apply</button></form>'
      . '<div class="tablewrap"><table><tr><th>Campaign</th><th>Type</th><th>Status</th><th>Daily budget</th><th>Ad groups</th>'
      . '<th>Cost</th><th>Clicks</th><th>CTR</th><th>CPA</th><th>ROAS</th></tr>'
      . ($campRows ?: '<tr><td colspan="10">No campaigns yet — import a CSV.</td></tr>') . '</table></div>'
      . '<h2>Campaign settings</h2><p><small>Update type / daily budget / status per campaign (your own records; nothing is sent to Google).</small></p>';
    foreach ($camps as $c) {
        $body .= '<form method="post" action="index.php?r=campaign_save" class="filters">' . csrf_field()
          . '<input type="hidden" name="campaign_id" value="'.(int)$c['id'].'">'
          . '<label>'.e($c['name']).' — type <input name="campaign_type" value="'.e($c['campaign_type']).'"></label>'
          . '<label>Daily budget <input name="daily_budget" inputmode="decimal" value="'.e(minor_to_input((int)$c['daily_budget_minor'])).'"></label>'
          . '<label>Status <select name="status">'
          . '<option'.($c['status']==='enabled'?' selected':'').'>enabled</option>'
          . '<option'.($c['status']==='paused'?' selected':'').'>paused</option></select></label>'
          . '<button class="btn small">Save</button></form>';
    }
    $body .= '<h2>Recent imports</h2><div class="tablewrap"><table><tr><th>When</th><th>File/source</th><th>Rows in</th><th>Skipped</th><th>Notes</th></tr>'
      . ($impRows ?: '<tr><td colspan="5">No imports yet.</td></tr>') . '</table></div>'
      . '<h2>Danger zone</h2><form method="post" action="index.php?r=account_delete" data-confirm="Delete this account and all its imported data?">' . csrf_field()
      . '<input type="hidden" name="account_id" value="'.(int)$a['id'].'"><button class="btn danger">Delete account &amp; data</button></form>';
    layout($pdo,$user,$a['name'],$body);
}

function page_import(PDO $pdo, array $user): void {
    $accounts = my_accounts($pdo,$user); $sel = selected_account($pdo,$user);
    if (!$sel) { no_account($pdo,$user); return; }
    $opts = '';
    foreach ($accounts as $a) $opts .= '<option value="'.(int)$a['id'].'"'
        .((int)$a['id']===(int)$sel['id']?' selected':'').'>'.e($a['name']).' ('.e($a['currency']).')</option>';
    $body = '<h1>Import Google Ads CSV export</h1>'
      . '<p>In Google Ads: open the Campaigns, Keywords or Search terms report → segment by <strong>Day</strong> → '
      . 'Download → .csv. Include Impr., Clicks, Cost, Conversions, Conv. value (and Match type / Quality Score for keywords). '
      . 'Title/preamble rows and totals rows are skipped automatically; re-importing the same file is de-duplicated. '
      . 'Derived columns (CTR, Avg. CPC) are ignored and recomputed exactly from raw numbers.</p>'
      . '<form method="post" action="index.php?r=import" enctype="multipart/form-data" class="card">' . csrf_field()
      . '<label>Ad account <select name="account_id">'.$opts.'</select></label>'
      . '<label>CSV file (max 5 MB) <input type="file" name="csv_file" accept=".csv,.tsv,.txt"></label>'
      . '<p id="csv-file-name"><small></small></p>'
      . '<label>…or paste CSV text <textarea name="csv_text" rows="8" placeholder="Campaign,Ad group,Keyword,Match type,Quality Score,Day,Impr.,Clicks,Cost,Conversions,Conv. value"></textarea></label>'
      . '<label>Date to use if the export has no Day column <input type="date" name="fallback_date" value="'.date('Y-m-d').'"></label>'
      . '<button class="btn">Import &amp; analyse</button></form>'
      . '<p><a href="index.php?r=template_csv">Download a sample CSV template</a> · '
      . '<a href="index.php?r=manual&account='.(int)$sel['id'].'">Or enter a row manually</a></p>'
      . '<p class="warn">Importing only stores data in this tool. It does not connect to or change your Google Ads account '
      . '(Google Ads API/OAuth: <strong>not connected</strong>).</p>';
    layout($pdo,$user,'Import CSV',$body);
}

function page_manual(PDO $pdo, array $user): void {
    $accounts = my_accounts($pdo,$user); $sel = selected_account($pdo,$user);
    if (!$sel) { no_account($pdo,$user); return; }
    $opts = '';
    foreach ($accounts as $a) $opts .= '<option value="'.(int)$a['id'].'"'
        .((int)$a['id']===(int)$sel['id']?' selected':'').'>'.e($a['name']).' ('.e($a['currency']).')</option>';
    $body = '<h1>Manual performance entry</h1><p>One campaign / ad-group / keyword / search-term row for one day. '
      . 'Leave keyword and search term empty for a campaign-level row.</p>'
      . '<form method="post" action="index.php?r=manual" class="card">' . csrf_field()
      . '<label>Ad account <select name="account_id">'.$opts.'</select></label>'
      . '<label>Campaign <input name="campaign" required></label>'
      . '<label>Ad group <input name="ad_group"></label>'
      . '<label>Keyword <input name="keyword"></label>'
      . '<label>Search term <input name="search_term"></label>'
      . '<label>Match type <select name="match_type"><option value="">—</option><option>Exact</option><option>Phrase</option><option>Broad</option></select></label>'
      . '<label>Quality Score (1–10, optional) <input name="quality_score" type="number" min="1" max="10"></label>'
      . '<label>Date <input name="stat_date" type="date" required value="'.date('Y-m-d').'"></label>'
      . '<label>Impressions <input name="impressions" type="number" min="0" value="0"></label>'
      . '<label>Clicks <input name="clicks" type="number" min="0" value="0"></label>'
      . '<label>Cost (account currency) <input name="cost" inputmode="decimal" value="0"></label>'
      . '<label>Conversions (fractions allowed) <input name="conversions" inputmode="decimal" value="0"></label>'
      . '<label>Conversion value <input name="conv_value" inputmode="decimal" value="0"></label>'
      . '<button class="btn">Save row</button></form>';
    layout($pdo,$user,'Manual entry',$body);
}

function page_analysis(PDO $pdo, array $user): void {
    $accounts = my_accounts($pdo,$user); $sel = selected_account($pdo,$user);
    if (!$sel) { no_account($pdo,$user); return; }
    [$from,$to] = period(); $cur = $sel['currency'];
    $findings = findings_for($pdo,$sel,$from,$to);
    $sev = $_GET['severity'] ?? '';
    if (in_array($sev,['high','medium','low'],true))
        $findings = array_values(array_filter($findings, fn($f)=>$f['severity']===$sev));
    $html = ''; foreach ($findings as $f) $html .= finding_html($f,$cur);
    $q = 'account='.(int)$sel['id'].'&from='.e($from).'&to='.e($to);
    $body = '<h1>Analysis &amp; recommendations</h1>' . account_period_form($accounts,$sel,$from,$to,'analysis')
      . '<p class="subnav"><a href="index.php?r=analysis&'.$q.'">All</a>'
      . '<a href="index.php?r=analysis&'.$q.'&severity=high">High</a>'
      . '<a href="index.php?r=analysis&'.$q.'&severity=medium">Medium</a>'
      . '<a href="index.php?r=analysis&'.$q.'&severity=low">Low</a>'
      . '<a href="index.php?r=analysis_export&'.$q.'">Export findings CSV</a></p>'
      . '<p>'.count($findings).' finding(s) for '.e($from).' to '.e($to)
      . '. Estimates are period-bound with the basis shown — not guaranteed savings. '
      . 'Apply any change yourself in Google Ads; this tool makes no automatic changes.</p>'
      . ($html ?: '<p>No findings at this severity. Check benchmarks on the account page or widen the period.</p>')
      . '<h2>Save as report</h2><form method="post" action="index.php?r=report_save" class="card">' . csrf_field()
      . '<input type="hidden" name="account_id" value="'.(int)$sel['id'].'">'
      . '<input type="hidden" name="from" value="'.e($from).'"><input type="hidden" name="to" value="'.e($to).'">'
      . '<label>Title <input name="title" required value="Analysis '.e($from).' to '.e($to).'"></label>'
      . '<label>Notes <textarea name="notes" rows="3"></textarea></label>'
      . '<button class="btn">Save report snapshot</button></form>';
    layout($pdo,$user,'Analysis',$body);
}

function page_compare(PDO $pdo, array $user): void {
    $accounts = my_accounts($pdo,$user); $sel = selected_account($pdo,$user);
    if (!$sel) { no_account($pdo,$user); return; }
    [$from,$to] = period(); $cur = $sel['currency'];
    $days = (int)((strtotime($to)-strtotime($from))/86400) + 1;
    $prevTo = date('Y-m-d', strtotime($from.' -1 day'));
    $prevFrom = date('Y-m-d', strtotime($prevTo.' -'.($days-1).' days'));
    $current = period_totals($pdo,(int)$sel['id'],$from,$to);
    $previous = period_totals($pdo,(int)$sel['id'],$prevFrom,$prevTo);
    $rows = '';
    foreach (compare_periods($current,$previous,$cur) as $r) {
        $chg = $r['change_hundredths'];
        $chgHtml = $chg === null ? 'n/a (prev. 0 or undefined)'
            : '<span class="'.($chg>=0?'pos':'neg').'">'.($chg>=0?'+':'').e(fmt_pct($chg)).'</span>';
        $rows .= '<tr><td>'.e($r['label']).'</td><td class="num">'.e($r['current'])
               . '</td><td class="num">'.e($r['previous']).'</td><td class="num">'.$chgHtml.'</td></tr>';
    }
    $daily = daily_series($pdo,(int)$sel['id'],$from,$to);
    $body = '<h1>Period-over-period comparison</h1>' . account_period_form($accounts,$sel,$from,$to,'compare')
      . '<p>Current <strong>'.e($from).' to '.e($to).'</strong> ('.$days.' days) vs previous '
      . '<strong>'.e($prevFrom).' to '.e($prevTo).'</strong>. Note conversion windows/attribution in the '
      . 'source export affect comparability; currency is '.e($cur).' throughout.</p>'
      . '<div class="tablewrap"><table><tr><th>Metric</th><th>Current</th><th>Previous</th><th>Change</th></tr>'
      . $rows . '</table></div><div style="height:1rem"></div>'
      . svg_bar_chart(array_column($daily,'stat_date'),array_map(fn($r)=>(int)$r['cost_minor'],$daily),$cur,'Daily cost (current period)');
    layout($pdo,$user,'Compare',$body);
}

function page_data(PDO $pdo, array $user): void {
    $accounts = my_accounts($pdo,$user); $sel = selected_account($pdo,$user);
    if (!$sel) { no_account($pdo,$user); return; }
    [$from,$to] = period(); $cur = $sel['currency'];
    $level = $_GET['level'] ?? ''; $match = $_GET['match'] ?? ''; $q = trim($_GET['q'] ?? '');
    $campaignId = (int)($_GET['campaign'] ?? 0);
    $page = max(1,(int)($_GET['page'] ?? 1)); $per = 25;
    $where = 'm.account_id=? AND m.stat_date BETWEEN ? AND ?'; $p = [$sel['id'],$from,$to];
    if (in_array($level,['campaign','ad_group','keyword','search_term'],true)) { $where.=' AND m.level=?'; $p[]=$level; }
    if (in_array($match,['Exact','Phrase','Broad'],true)) { $where.=' AND m.match_type=?'; $p[]=$match; }
    if ($campaignId) { $where.=' AND m.campaign_id=?'; $p[]=$campaignId; }
    if ($q !== '') { $where.=' AND (m.keyword_text LIKE ? OR m.search_term LIKE ? OR c.name LIKE ?)';
        $like='%'.$q.'%'; array_push($p,$like,$like,$like); }
    $total = (int)(fetch_one($pdo,"SELECT COUNT(*) c FROM metric_rows m JOIN campaigns c ON c.id=m.campaign_id WHERE $where",$p)['c'] ?? 0);
    $rows = fetch_all($pdo,"SELECT m.*, c.name campaign_name, COALESCE(g.name,'') ad_group_name
        FROM metric_rows m JOIN campaigns c ON c.id=m.campaign_id LEFT JOIN ad_groups g ON g.id=m.ad_group_id
        WHERE $where ORDER BY m.stat_date DESC, m.cost_minor DESC LIMIT $per OFFSET ".(($page-1)*$per),$p);
    $campOpts = '<option value="0">All campaigns</option>';
    foreach (fetch_all($pdo,'SELECT * FROM campaigns WHERE account_id=? ORDER BY name',[$sel['id']]) as $c)
        $campOpts .= '<option value="'.(int)$c['id'].'"'.((int)$c['id']===$campaignId?' selected':'').'>'.e($c['name']).'</option>';
    $levelOpts = '<option value="">All levels</option>';
    foreach (['campaign','ad_group','keyword','search_term'] as $l)
        $levelOpts .= '<option value="'.$l.'"'.($l===$level?' selected':'').'>'.e(str_replace('_',' ',$l)).'</option>';
    $matchOpts = '<option value="">All match types</option>';
    foreach (['Exact','Phrase','Broad'] as $mt)
        $matchOpts .= '<option'.($mt===$match?' selected':'').'>'.$mt.'</option>';
    $acctOpts = '';
    foreach ($accounts as $a) $acctOpts .= '<option value="'.(int)$a['id'].'"'
        .((int)$a['id']===(int)$sel['id']?' selected':'').'>'.e($a['name']).'</option>';
    $tr = '';
    foreach ($rows as $r) {
        $m = metrics($r);
        $tr .= '<tr><td>'.e($r['stat_date']).'</td><td>'.e($r['level']).'</td><td>'.e($r['campaign_name'])
          . '</td><td>'.e($r['ad_group_name']).'</td><td>'.e($r['keyword_text']).'</td><td>'.e($r['search_term'])
          . '</td><td>'.e($r['match_type']).'</td><td class="num">'.e($r['quality_score'] ?? '—')
          . '</td><td class="num">'.number_format($m['impressions']).'</td><td class="num">'.number_format($m['clicks'])
          . '</td><td class="num">'.e(fmt_pct($m['ctr_hundredths'])).'</td><td class="num">'.e(fmt_money($m['cost_minor'],$cur))
          . '</td><td class="num">'.e(fmt_conversions($m['conversions_milli']))
          . '</td><td class="num">'.e($m['cpa_minor']===null?'n/a':fmt_money($m['cpa_minor'],$cur))
          . '</td><td class="num">'.e(fmt_roas($m['roas_hundredths'])).'</td><td>'.e($r['source'])
          . '</td><td><form method="post" action="index.php?r=row_delete" data-confirm="Delete this metric row?">' . csrf_field()
          . '<input type="hidden" name="row_id" value="'.(int)$r['id'].'"><button class="linkbtn danger-t">Delete</button></form></td></tr>';
    }
    $pages = max(1,(int)ceil($total/$per)); $pager = '';
    $base = ['r'=>'data','account'=>$sel['id'],'from'=>$from,'to'=>$to,'level'=>$level,'match'=>$match,'q'=>$q,'campaign'=>$campaignId];
    for ($i=1;$i<=$pages;$i++) $pager .= $i===$page ? '<strong>'.$i.'</strong> '
        : '<a href="index.php?'.e(http_build_query(array_merge($base,['page'=>$i]))).'">'.$i.'</a> ';
    $body = '<h1>Performance data</h1>'
      . '<form method="get" class="filters"><input type="hidden" name="r" value="data">'
      . '<label>Account <select name="account">'.$acctOpts.'</select></label>'
      . '<label>From <input type="date" name="from" value="'.e($from).'"></label>'
      . '<label>To <input type="date" name="to" value="'.e($to).'"></label>'
      . '<label>Level <select name="level">'.$levelOpts.'</select></label>'
      . '<label>Campaign <select name="campaign">'.$campOpts.'</select></label>'
      . '<label>Match <select name="match">'.$matchOpts.'</select></label>'
      . '<label>Search <input name="q" value="'.e($q).'" placeholder="keyword / search term"></label>'
      . '<button class="btn small">Filter</button></form>'
      . '<p>'.$total.' row(s). Totals elsewhere use the highest report level present so campaign + keyword imports never double-count.</p>'
      . '<div class="tablewrap"><table><tr><th>Date</th><th>Level</th><th>Campaign</th><th>Ad group</th><th>Keyword</th>'
      . '<th>Search term</th><th>Match</th><th>QS</th><th>Impr.</th><th>Clicks</th><th>CTR</th><th>Cost</th><th>Conv.</th>'
      . '<th>CPA</th><th>ROAS</th><th>Source</th><th></th></tr>'
      . ($tr ?: '<tr><td colspan="17">No rows match.</td></tr>') . '</table></div>'
      . '<div class="pager">'.$pager.'</div>';
    layout($pdo,$user,'Data',$body);
}

function page_reports(PDO $pdo, array $user): void {
    $rows = $user['role']==='admin'
        ? fetch_all($pdo,'SELECT r.*, a.name account_name FROM saved_reports r JOIN ad_accounts a ON a.id=r.account_id ORDER BY r.id DESC')
        : fetch_all($pdo,'SELECT r.*, a.name account_name FROM saved_reports r JOIN ad_accounts a ON a.id=r.account_id WHERE r.owner_id=? ORDER BY r.id DESC',[$user['id']]);
    $tr = '';
    foreach ($rows as $r) $tr .= '<tr><td><a href="index.php?r=report&id='.(int)$r['id'].'">'.e($r['title'])
      . '</a></td><td>'.e($r['account_name']).'</td><td>'.e($r['period_from']).' to '.e($r['period_to'])
      . '</td><td>'.e($r['summary']).'</td><td>'.e(substr($r['created_at'],0,16)).' UTC</td></tr>';
    layout($pdo,$user,'Reports','<h1>Saved reports &amp; notes</h1>'
      . '<p>Save a snapshot from the Analysis page; findings are frozen as they were, with your notes.</p>'
      . '<div class="tablewrap"><table><tr><th>Title</th><th>Account</th><th>Period</th><th>Summary</th><th>Saved</th></tr>'
      . ($tr ?: '<tr><td colspan="5">No saved reports yet.</td></tr>') . '</table></div>');
}
function page_report(PDO $pdo, array $user): void {
    $r = fetch_one($pdo,'SELECT r.*, a.name account_name, a.currency FROM saved_reports r
        JOIN ad_accounts a ON a.id=r.account_id WHERE r.id=?',[(int)($_GET['id'] ?? 0)]);
    if (!$r || ($user['role']!=='admin' && (int)$r['owner_id']!==(int)$user['id'])) {
        http_response_code(404); exit('Report not found.');
    }
    $findings = json_decode($r['findings_json'] ?: '[]', true) ?: [];
    $html = ''; foreach ($findings as $f) $html .= finding_html($f,$r['currency']);
    $body = '<h1>'.e($r['title']).'</h1><p>'.e($r['account_name']).' · '.e($r['period_from']).' to '.e($r['period_to'])
      . ' · '.e($r['summary']).'</p>' . ($html ?: '<p>No findings in this snapshot.</p>')
      . '<h2>Notes</h2><form method="post" action="index.php?r=report_notes" class="card">' . csrf_field()
      . '<input type="hidden" name="report_id" value="'.(int)$r['id'].'">'
      . '<label>Notes <textarea name="notes" rows="4">'.e($r['notes']).'</textarea></label>'
      . '<button class="btn">Save notes</button></form>'
      . '<form method="post" action="index.php?r=report_delete" data-confirm="Delete this report?">' . csrf_field()
      . '<input type="hidden" name="report_id" value="'.(int)$r['id'].'"><button class="btn danger">Delete report</button></form>';
    layout($pdo,$user,$r['title'],$body);
}

function page_integrations(PDO $pdo, array $user): void {
    $body = '<h1>Integrations</h1>'
      . '<article class="card"><h3>Google Ads API / OAuth — NOT connected</h3>'
      . '<p>No developer token or OAuth consent is configured, so this app cannot sync from or change any Google Ads account, '
      . 'and it never pretends to. Working path today: export CSV reports from Google Ads and import them here.</p>'
      . '<p>To connect later the owner must: obtain an approved Google Ads API developer token, create OAuth client '
      . 'credentials, complete Google verification as required, and store tokens encrypted server-side. '
      . 'A read-only reporting scope should be used first; no automatic spend changes.</p></article>'
      . '<article class="card"><h3>Payments — NOT connected</h3><p>Sample pricing is shown on the Pricing page; '
      . 'no gateway is connected and nothing is charged online.</p></article>'
      . '<article class="card"><h3>Email / alerts — NOT connected</h3><p>Anomaly alerts from cron are queued in-system '
      . 'as <em>queued_not_sent</em>. Connect an SMTP/API mail provider to actually send them; password reset by email '
      . 'is likewise unavailable until then (admin can reset).</p></article>';
    layout($pdo,$user,'Integrations',$body);
}

function page_profile(PDO $pdo, array $user): void {
    $body = '<h1>Profile</h1><form method="post" action="index.php?r=profile" class="card narrow">' . csrf_field()
      . '<label>Name <input name="name" required value="'.e($user['name']).'"></label>'
      . '<p>Email: '.e($user['email']).' · Role: '.e($user['role']).'</p>'
      . '<label>Current password (to change password) <input name="current_password" type="password"></label>'
      . '<label>New password (10+ characters) <input name="new_password" type="password" minlength="10"></label>'
      . '<button class="btn">Save profile</button></form>';
    layout($pdo,$user,'Profile',$body);
}

function page_admin(PDO $pdo, array $user): void {
    $users = fetch_all($pdo,'SELECT * FROM users ORDER BY id');
    $uRows = '';
    foreach ($users as $u) {
        $uRows .= '<tr><td>'.e($u['name']).'</td><td>'.e($u['email']).'</td><td>'.e($u['role']).'</td><td>'
          . ((int)$u['is_active']?'active':'disabled').'</td><td>'
          . '<form method="post" action="index.php?r=admin_user" class="inline-form">' . csrf_field()
          . '<input type="hidden" name="user_id" value="'.(int)$u['id'].'">'
          . '<select name="role"><option'.($u['role']==='analyst'?' selected':'').'>analyst</option>'
          . '<option'.($u['role']==='admin'?' selected':'').'>admin</option></select>'
          . '<label class="check"><input type="checkbox" name="is_active" value="1"'.((int)$u['is_active']?' checked':'').'> active</label>'
          . '<input name="new_password" type="password" placeholder="reset password (optional)">'
          . '<button class="btn small">Save</button></form></td></tr>';
    }
    $alerts = fetch_all($pdo,'SELECT q.*, a.name account_name FROM alert_queue q
        JOIN ad_accounts a ON a.id=q.account_id ORDER BY q.id DESC LIMIT 20');
    $aRows = '';
    foreach ($alerts as $al) $aRows .= '<tr><td>'.e(substr($al['created_at'],0,16)).'</td><td>'.e($al['account_name'])
      . '</td><td>'.e($al['rule']).'</td><td>'.e($al['detail']).'</td><td>'.e($al['status']).'</td></tr>';
    $audit = fetch_all($pdo,'SELECT * FROM audit_logs ORDER BY id DESC LIMIT 30');
    $auRows = '';
    foreach ($audit as $al) $auRows .= '<tr><td>'.e(substr($al['created_at'],0,16)).'</td><td>'.e($al['actor'])
      . '</td><td>'.e($al['action']).'</td><td>'.e($al['detail']).'</td></tr>';
    $body = '<h1>Admin</h1><div class="grid stats">'
      . '<div class="card"><small>Users</small><strong>'.count($users).'</strong></div>'
      . '<div class="card"><small>Ad accounts</small><strong>'.(int)fetch_one($pdo,'SELECT COUNT(*) c FROM ad_accounts')['c'].'</strong></div>'
      . '<div class="card"><small>Metric rows</small><strong>'.number_format((int)fetch_one($pdo,'SELECT COUNT(*) c FROM metric_rows')['c']).'</strong></div>'
      . '<div class="card"><small>Queued alerts (not sent)</small><strong>'.(int)fetch_one($pdo,"SELECT COUNT(*) c FROM alert_queue WHERE status='queued_not_sent'")['c'].'</strong></div></div>'
      . '<h2>Settings</h2><form method="post" action="index.php?r=admin_settings" class="card">' . csrf_field()
      . '<label>App name <input name="app_name" value="'.e(app_name($pdo)).'"></label>'
      . '<label>Contact email <input name="contact_email" type="email" value="'.e(setting($pdo,'contact_email')).'"></label>'
      . '<button class="btn">Save settings</button></form>'
      . '<h2>Users</h2><div class="tablewrap"><table><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Manage</th></tr>'
      . $uRows . '</table></div>'
      . '<h2>Anomaly alert queue (email not connected — queued, not sent)</h2>'
      . '<div class="tablewrap"><table><tr><th>When (UTC)</th><th>Account</th><th>Rule</th><th>Detail</th><th>Status</th></tr>'
      . ($aRows ?: '<tr><td colspan="5">No alerts queued. Cron: php scripts/cron.php</td></tr>') . '</table></div>'
      . '<h2>Audit log</h2><div class="tablewrap"><table><tr><th>When (UTC)</th><th>Actor</th><th>Action</th><th>Detail</th></tr>'
      . $auRows . '</table></div>';
    layout($pdo,$user,'Admin',$body);
}

/* ================= POST handlers ================= */
if ($method === 'POST') {
    check_csrf();
    switch ($route) {
        case 'register': {
            if (!rate_limit_ok($pdo,'register',$ip,10)) { flash('Too many attempts. Try later.','err'); redirect('register'); }
            $name = trim($_POST['name'] ?? ''); $email = trim($_POST['email'] ?? '');
            $pass = $_POST['password'] ?? '';
            if ($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($pass)<10) {
                flash('Enter name, valid email and a 10+ character password.','err'); redirect('register');
            }
            if (fetch_one($pdo,'SELECT id FROM users WHERE email=?',[$email])) {
                flash('That email is already registered. Log in instead.','err'); redirect('login');
            }
            $pdo->prepare('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)')
                ->execute([$name,$email,password_hash($pass,PASSWORD_DEFAULT),'analyst',fmt_utc(now_utc())]);
            $_SESSION['uid'] = (int)$pdo->lastInsertId(); session_regenerate_id(true);
            audit($pdo,$email,'register'); flash('Welcome! Add your first ad account.');
            redirect('account_edit');
        }
        case 'login': {
            if (!rate_limit_ok($pdo,'login',$ip,20)) { flash('Too many login attempts. Try later.','err'); redirect('login'); }
            $u = fetch_one($pdo,'SELECT * FROM users WHERE email=?',[trim($_POST['email'] ?? '')]);
            if (!$u || !(int)$u['is_active'] || !password_verify($_POST['password'] ?? '',$u['password_hash'])) {
                flash('Invalid email or password.','err'); redirect('login');
            }
            $_SESSION['uid'] = (int)$u['id']; session_regenerate_id(true);
            audit($pdo,$u['email'],'login'); redirect('dashboard');
        }
        case 'logout': {
            $_SESSION = []; session_regenerate_id(true); redirect('home');
        }
        case 'account_save': {
            $u = require_login($user);
            $id = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? ''); $customerId = trim($_POST['customer_id'] ?? '');
            $currency = strtoupper(trim($_POST['currency'] ?? 'INR'));
            $tz = $_POST['timezone'] ?? 'Asia/Kolkata';
            if ($name==='' || !preg_match('/^[A-Z]{3,8}$/',$currency) || !valid_tz($tz)
                || ($customerId!=='' && !preg_match('/^[0-9-]+$/',$customerId))) {
                flash('Check name, currency code, timezone and Customer ID format.','err'); redirect('account_edit',['id'=>$id]);
            }
            $budget = max(0, parse_money_minor($_POST['monthly_budget'] ?? '0'));
            $now = fmt_utc(now_utc());
            if ($id) {
                if (!account_for_user($pdo,$u,$id)) { http_response_code(404); exit('Account not found.'); }
                $pdo->prepare('UPDATE ad_accounts SET name=?,customer_id=?,currency=?,timezone=?,monthly_budget_minor=?,notes=?,updated_at=? WHERE id=?')
                    ->execute([$name,$customerId,$currency,$tz,$budget,trim($_POST['notes'] ?? ''),$now,$id]);
                audit($pdo,$u['email'],'account_update',$name); flash('Account saved.'); redirect('account',['id'=>$id]);
            }
            $pdo->prepare('INSERT INTO ad_accounts (owner_id,name,customer_id,currency,timezone,monthly_budget_minor,notes,created_at,updated_at)
                           VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$u['id'],$name,$customerId,$currency,$tz,$budget,trim($_POST['notes'] ?? ''),$now,$now]);
            $id = (int)$pdo->lastInsertId();
            audit($pdo,$u['email'],'account_create',$name); flash('Account created. Now import a CSV export.');
            redirect('import',['account'=>$id]);
        }
        case 'account_delete': {
            $u = require_login($user);
            $a = account_for_user($pdo,$u,(int)($_POST['account_id'] ?? 0));
            if (!$a) { http_response_code(404); exit('Account not found.'); }
            $pdo->prepare('DELETE FROM metric_rows WHERE account_id=?')->execute([$a['id']]);
            $pdo->prepare('DELETE FROM saved_reports WHERE account_id=?')->execute([$a['id']]);
            $pdo->prepare('DELETE FROM alert_queue WHERE account_id=?')->execute([$a['id']]);
            $pdo->prepare('DELETE FROM imports WHERE account_id=?')->execute([$a['id']]);
            $pdo->prepare('DELETE FROM goals WHERE account_id=?')->execute([$a['id']]);
            $pdo->prepare('DELETE FROM ad_groups WHERE campaign_id IN (SELECT id FROM campaigns WHERE account_id=?)')->execute([$a['id']]);
            $pdo->prepare('DELETE FROM campaigns WHERE account_id=?')->execute([$a['id']]);
            $pdo->prepare('DELETE FROM ad_accounts WHERE id=?')->execute([$a['id']]);
            audit($pdo,$u['email'],'account_delete',$a['name']); flash('Account and its data deleted.');
            redirect('accounts');
        }
        case 'goals_save': {
            $u = require_login($user);
            $a = account_for_user($pdo,$u,(int)($_POST['account_id'] ?? 0));
            if (!$a) { http_response_code(404); exit('Account not found.'); }
            save_goals($pdo,(int)$a['id'],[
                'target_cpa_minor'=>max(0,parse_money_minor($_POST['target_cpa'] ?? '0')),
                'target_roas_hundredths'=>max(0,parse_roas_hundredths($_POST['target_roas'] ?? '0')),
                'min_ctr_hundredths'=>max(0,parse_pct_hundredths($_POST['min_ctr'] ?? '1')),
                'min_spend_alert_minor'=>max(0,parse_money_minor($_POST['min_spend'] ?? '0')),
                'min_impressions'=>max(1,(int)($_POST['min_impressions'] ?? 1000)),
                'qs_threshold'=>max(1,min(10,(int)($_POST['qs_threshold'] ?? 4))),
                'cpa_tolerance_pct'=>max(0,min(500,(int)($_POST['cpa_tolerance'] ?? 25))),
            ]);
            audit($pdo,$u['email'],'goals_update',$a['name']); flash('Benchmarks saved.');
            redirect('account',['id'=>$a['id']]);
        }
        case 'campaign_save': {
            $u = require_login($user);
            $c = fetch_one($pdo,'SELECT c.* FROM campaigns c JOIN ad_accounts a ON a.id=c.account_id
                WHERE c.id=?'.($u['role']==='admin'?'':' AND a.owner_id=?'),
                $u['role']==='admin' ? [(int)($_POST['campaign_id'] ?? 0)] : [(int)($_POST['campaign_id'] ?? 0),$u['id']]);
            if (!$c) { http_response_code(404); exit('Campaign not found.'); }
            $status = in_array($_POST['status'] ?? '',['enabled','paused'],true) ? $_POST['status'] : 'enabled';
            $pdo->prepare('UPDATE campaigns SET campaign_type=?,daily_budget_minor=?,status=? WHERE id=?')
                ->execute([trim($_POST['campaign_type'] ?? ''),max(0,parse_money_minor($_POST['daily_budget'] ?? '0')),$status,$c['id']]);
            flash('Campaign settings saved (local record only).');
            redirect('account',['id'=>$c['account_id']]);
        }
        case 'import': {
            $u = require_login($user);
            if (!rate_limit_ok($pdo,'import',$ip,60)) { flash('Too many imports. Try later.','err'); redirect('import'); }
            $a = account_for_user($pdo,$u,(int)($_POST['account_id'] ?? 0));
            if (!$a) { http_response_code(404); exit('Account not found.'); }
            $text = trim($_POST['csv_text'] ?? ''); $filename = 'pasted CSV';
            if (!empty($_FILES['csv_file']['tmp_name']) && ($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                if ((int)$_FILES['csv_file']['size'] > 5*1024*1024) { flash('CSV file too large (max 5 MB).','err'); redirect('import',['account'=>$a['id']]); }
                $ext = strtolower(pathinfo($_FILES['csv_file']['name'] ?? '',PATHINFO_EXTENSION));
                if (!in_array($ext,['csv','tsv','txt'],true)) { flash('Only .csv/.tsv/.txt files are accepted.','err'); redirect('import',['account'=>$a['id']]); }
                $text = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
                $filename = basename((string)$_FILES['csv_file']['name']);
            }
            if ($text === '') { flash('Choose a CSV file or paste CSV text.','err'); redirect('import',['account'=>$a['id']]); }
            $fallback = $_POST['fallback_date'] ?? date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$fallback)) $fallback = date('Y-m-d');
            $parsed = parse_ads_csv($text,$fallback);
            if (!$parsed['header_found'] || !$parsed['rows']) {
                flash('No data rows recognised. Export with Campaign/Keyword + Impr./Clicks/Cost columns (see template).','err');
                redirect('import',['account'=>$a['id']]);
            }
            tx_begin($pdo);
            try {
                $pdo->prepare('INSERT INTO imports (account_id,filename,source,created_by,created_at) VALUES (?,?,?,?,?)')
                    ->execute([$a['id'],$filename,'csv',$u['id'],fmt_utc(now_utc())]);
                $importId = (int)$pdo->lastInsertId();
                [$inserted,$dup] = import_rows($pdo,(int)$a['id'],$parsed['rows'],'csv',$importId);
                $skipped = $parsed['skipped'] + $dup;
                $notes = ($dup ? "$dup duplicate row(s) skipped. " : '')
                    . implode(' ', $parsed['errors']);
                $pdo->prepare('UPDATE imports SET rows_ok=?,rows_skipped=?,notes=? WHERE id=?')
                    ->execute([$inserted,$skipped,substr($notes,0,500),$importId]);
                tx_commit($pdo);
            } catch (Throwable $ex) { tx_rollback($pdo); throw $ex; }
            audit($pdo,$u['email'],'csv_import',$a['name'].": $inserted in, $skipped skipped");
            flash("Imported $inserted row(s); $skipped skipped (totals/duplicates/invalid).");
            redirect('analysis',['account'=>$a['id']]);
        }
        case 'manual': {
            $u = require_login($user);
            $a = account_for_user($pdo,$u,(int)($_POST['account_id'] ?? 0));
            if (!$a) { http_response_code(404); exit('Account not found.'); }
            $campaign = trim($_POST['campaign'] ?? ''); $date = $_POST['stat_date'] ?? '';
            if ($campaign==='' || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) {
                flash('Campaign and a valid date are required.','err'); redirect('manual',['account'=>$a['id']]);
            }
            $keyword = trim($_POST['keyword'] ?? ''); $search = trim($_POST['search_term'] ?? '');
            $adGroup = trim($_POST['ad_group'] ?? '');
            $qs = trim($_POST['quality_score'] ?? '');
            $row = ['campaign'=>$campaign,'ad_group'=>$adGroup,'keyword'=>$keyword,'search_term'=>$search,
                'match_type'=>normalize_match_type($_POST['match_type'] ?? ''),
                'quality_score'=>$qs==='' ? null : max(1,min(10,(int)$qs)),
                'level'=>$search!==''?'search_term':($keyword!==''?'keyword':($adGroup!==''?'ad_group':'campaign')),
                'stat_date'=>$date,
                'impressions'=>max(0,(int)($_POST['impressions'] ?? 0)),
                'clicks'=>max(0,(int)($_POST['clicks'] ?? 0)),
                'cost_minor'=>max(0,parse_money_minor($_POST['cost'] ?? '0')),
                'conversions_milli'=>max(0,parse_conversions_milli($_POST['conversions'] ?? '0')),
                'conv_value_minor'=>max(0,parse_money_minor($_POST['conv_value'] ?? '0'))];
            [$inserted,$dup] = import_rows($pdo,(int)$a['id'],[$row],'manual',null);
            audit($pdo,$u['email'],'manual_entry',$campaign);
            flash($inserted ? 'Row saved.' : 'Identical row already exists — not duplicated.', $inserted?'ok':'err');
            redirect('data',['account'=>$a['id']]);
        }
        case 'row_delete': {
            $u = require_login($user);
            $row = fetch_one($pdo,'SELECT m.* FROM metric_rows m JOIN ad_accounts a ON a.id=m.account_id
                WHERE m.id=?'.($u['role']==='admin'?'':' AND a.owner_id=?'),
                $u['role']==='admin' ? [(int)($_POST['row_id'] ?? 0)] : [(int)($_POST['row_id'] ?? 0),$u['id']]);
            if (!$row) { http_response_code(404); exit('Row not found.'); }
            $pdo->prepare('DELETE FROM metric_rows WHERE id=?')->execute([$row['id']]);
            flash('Metric row deleted.'); redirect('data',['account'=>$row['account_id']]);
        }
        case 'report_save': {
            $u = require_login($user);
            $a = account_for_user($pdo,$u,(int)($_POST['account_id'] ?? 0));
            if (!$a) { http_response_code(404); exit('Account not found.'); }
            $from = $_POST['from'] ?? date('Y-m-d',strtotime('-27 days'));
            $to = $_POST['to'] ?? date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)) {
                flash('Invalid period.','err'); redirect('analysis',['account'=>$a['id']]);
            }
            $findings = findings_for($pdo,$a,$from,$to);
            $totals = period_totals($pdo,(int)$a['id'],$from,$to);
            $summary = count($findings).' findings · cost '.fmt_money($totals['cost_minor'],$a['currency'])
                .' · CPA '.($totals['cpa_minor']===null?'n/a':fmt_money($totals['cpa_minor'],$a['currency']))
                .' · ROAS '.fmt_roas($totals['roas_hundredths']);
            $pdo->prepare('INSERT INTO saved_reports (owner_id,account_id,title,period_from,period_to,summary,findings_json,notes,created_at)
                           VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$u['id'],$a['id'],trim($_POST['title'] ?? 'Analysis'),$from,$to,$summary,
                    json_encode($findings),trim($_POST['notes'] ?? ''),fmt_utc(now_utc())]);
            $reportId = (int)$pdo->lastInsertId();
            audit($pdo,$u['email'],'report_save',$a['name']); flash('Report snapshot saved.');
            redirect('report',['id'=>$reportId]);
        }
        case 'report_notes': case 'report_delete': {
            $u = require_login($user);
            $r = fetch_one($pdo,'SELECT * FROM saved_reports WHERE id=?',[(int)($_POST['report_id'] ?? 0)]);
            if (!$r || ($u['role']!=='admin' && (int)$r['owner_id']!==(int)$u['id'])) {
                http_response_code(404); exit('Report not found.');
            }
            if ($route === 'report_notes') {
                $pdo->prepare('UPDATE saved_reports SET notes=? WHERE id=?')
                    ->execute([trim($_POST['notes'] ?? ''),$r['id']]);
                flash('Notes saved.'); redirect('report',['id'=>$r['id']]);
            }
            $pdo->prepare('DELETE FROM saved_reports WHERE id=?')->execute([$r['id']]);
            flash('Report deleted.'); redirect('reports');
        }
        case 'profile': {
            $u = require_login($user);
            $name = trim($_POST['name'] ?? '');
            if ($name !== '') $pdo->prepare('UPDATE users SET name=? WHERE id=?')->execute([$name,$u['id']]);
            $new = $_POST['new_password'] ?? '';
            if ($new !== '') {
                $row = fetch_one($pdo,'SELECT password_hash FROM users WHERE id=?',[$u['id']]);
                if (!password_verify($_POST['current_password'] ?? '',$row['password_hash']) || strlen($new)<10) {
                    flash('Current password wrong or new password under 10 characters.','err'); redirect('profile');
                }
                $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                    ->execute([password_hash($new,PASSWORD_DEFAULT),$u['id']]);
                session_regenerate_id(true);
            }
            flash('Profile saved.'); redirect('profile');
        }
        case 'admin_settings': {
            require_admin($user);
            set_setting($pdo,'app_name',trim($_POST['app_name'] ?? 'Ads Campaign Analyzer'));
            set_setting($pdo,'contact_email',trim($_POST['contact_email'] ?? ''));
            flash('Settings saved.'); redirect('admin');
        }
        case 'admin_user': {
            $admin = require_admin($user);
            $target = fetch_one($pdo,'SELECT * FROM users WHERE id=?',[(int)($_POST['user_id'] ?? 0)]);
            if (!$target) { http_response_code(404); exit('User not found.'); }
            $role = in_array($_POST['role'] ?? '',['admin','analyst'],true) ? $_POST['role'] : 'analyst';
            $active = !empty($_POST['is_active']) ? 1 : 0;
            if ((int)$target['id'] === (int)$admin['id']) { $role='admin'; $active=1; } // don't lock yourself out
            $pdo->prepare('UPDATE users SET role=?,is_active=? WHERE id=?')->execute([$role,$active,$target['id']]);
            $new = $_POST['new_password'] ?? '';
            if ($new !== '') {
                if (strlen($new)<10) { flash('Reset password must be 10+ characters.','err'); redirect('admin'); }
                $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                    ->execute([password_hash($new,PASSWORD_DEFAULT),$target['id']]);
            }
            audit($pdo,$admin['email'],'admin_user_update',$target['email']);
            flash('User updated.'); redirect('admin');
        }
        default: http_response_code(404); exit('Not found.');
    }
}

/* ================= GET router ================= */
switch ($route) {
    case 'home': page_home($pdo,$user); break;
    case 'pricing': case 'faq': case 'privacy': case 'terms': case 'contact':
        page_static($pdo,$user,$route); break;
    case 'login': case 'register':
        if ($user) redirect('dashboard'); page_auth($pdo,$user,$route); break;
    case 'dashboard': page_dashboard($pdo,require_login($user)); break;
    case 'accounts': page_accounts($pdo,require_login($user)); break;
    case 'account': page_account($pdo,require_login($user)); break;
    case 'account_edit': page_account_edit($pdo,require_login($user)); break;
    case 'import': page_import($pdo,require_login($user)); break;
    case 'manual': page_manual($pdo,require_login($user)); break;
    case 'analysis': page_analysis($pdo,require_login($user)); break;
    case 'compare': page_compare($pdo,require_login($user)); break;
    case 'data': page_data($pdo,require_login($user)); break;
    case 'reports': page_reports($pdo,require_login($user)); break;
    case 'report': page_report($pdo,require_login($user)); break;
    case 'integrations': page_integrations($pdo,require_login($user)); break;
    case 'profile': page_profile($pdo,require_login($user)); break;
    case 'admin': page_admin($pdo,require_admin($user)); break;
    case 'template_csv': {
        require_login($user);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ads-export-template.csv"');
        echo "Campaign,Ad group,Keyword,Match type,Quality Score,Day,Impr.,Clicks,Cost,Conversions,Conv. value\n";
        echo "Search - Example (Sample),Example Group,example keyword,Phrase,7," . date('Y-m-d') . ",1000,40,1200.00,3,6000.00\n";
        break;
    }
    case 'analysis_export': {
        $u = require_login($user);
        $sel = selected_account($pdo,$u);
        if (!$sel) { http_response_code(404); exit('No account.'); }
        [$from,$to] = period();
        $findings = findings_for($pdo,$sel,$from,$to);
        audit($pdo,$u['email'],'findings_export',$sel['name']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="findings-' . $from . '-to-' . $to . '.csv"');
        $out = fopen('php://output','w');
        fputcsv($out,['Severity','Rule','Entity','Evidence','Recommendation','Estimated impact','Impact ('.$sel['currency'].')','Basis'],
            ',', '"', '\\');
        foreach ($findings as $f) {
            fputcsv($out,[$f['severity'],$f['rule'],csv_safe($f['entity']),csv_safe($f['evidence']),
                csv_safe($f['recommendation']),$f['impact_label'],
                $f['est_impact_minor'] ? minor_to_input((int)$f['est_impact_minor']) : '',
                csv_safe($f['basis'])], ',', '"', '\\');
        }
        fclose($out);
        break;
    }
    default: http_response_code(404); layout($pdo,$user,'Not found','<h1>404 — page not found</h1><p><a href="index.php">Go home</a></p>');
}
