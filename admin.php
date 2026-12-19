<?php
/**
 * Isnatic admin dashboard (single file: JSON API + rendered page).
 *
 * Shows key numbers, sign-up status, growth, popular services, alert words,
 * the user list and cron health. `?api=1` returns the same data as JSON.
 *
 * SECURITY: the page lists usernames and chat ids. With ADMIN_PASSWORD_HASH
 * empty (the default) it is open to anyone who knows the URL. For any public
 * deployment either set a password hash, or restrict access at the web-server
 * level (HTTP auth / IP allow-list), or delete this file.
 *
 * Generate a hash with:  php -r 'echo password_hash("your-password", PASSWORD_DEFAULT);'
 */
// Empty = no login. Otherwise a password_hash() value (login enabled).
const ADMIN_PASSWORD_HASH = '';

require_once __DIR__ . '/functions.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
session_name('isnatic_admin');
session_start();

/** HTML-escape a value for safe output. */
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$AUTH = ADMIN_PASSWORD_HASH !== '';

// ---------- Logout ----------
if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: admin.php'); exit; }

// ---------- Login ----------
$err = '';
if ($AUTH && empty($_SESSION['ok'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        $_SESSION['tries'] = ($_SESSION['tries'] ?? 0) + 1;
        if ($_SESSION['tries'] > 8) { sleep(5); }
        if (password_verify($_POST['password'], ADMIN_PASSWORD_HASH)) {
            session_regenerate_id(true);
            $_SESSION['ok'] = true; $_SESSION['tries'] = 0;
            header('Location: admin.php'); exit;
        }
        sleep(1);
        $err = 'رمز اشتباه است.';
    }
    if (isset($_GET['api'])) { http_response_code(401); echo '{"error":"unauthorized"}'; exit; }
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ورود</title>
    <style>body{font-family:Tahoma,sans-serif;background:radial-gradient(1000px 500px at 80% -10%,#16367d,#0B1F4D 60%,#07142F);color:#fff;display:grid;place-items:center;min-height:100vh;margin:0}
    .c{background:rgba(255,255,255,.06);border:1px solid rgba(140,243,232,.2);border-radius:20px;padding:30px;width:min(360px,92%);text-align:center;backdrop-filter:blur(10px)}
    input,button{font:inherit;padding:12px 14px;border-radius:12px;border:0;margin-top:12px;width:100%;box-sizing:border-box}
    input{background:rgba(255,255,255,.1);color:#fff;text-align:center}button{background:#8CF3E8;color:#0B1F4D;font-weight:bold;cursor:pointer}
    .e{color:#ff9b9b;margin-top:10px;font-size:14px}</style>
    <div class="c"><div style="font-size:30px;font-weight:800;letter-spacing:1px">ISNA<span style="color:#22C55E"> ✓</span></div>
    <div style="opacity:.7;margin-top:4px">داشبورد ایسناتیک</div>
    <form method="post"><input type="password" name="password" placeholder="رمز عبور" autofocus required><button>ورود</button></form>'
    . ($err ? '<div class="e">' . e($err) . '</div>' : '') . '</div></html>';
    exit;
}

// ---------- Data ----------

/** Read roughly the last $bytes bytes of a (possibly large) file. */
function tailFile($file, $bytes = 12000) {
    if (!is_file($file)) return '';
    $size = filesize($file); $fp = fopen($file, 'r');
    $cut = $size > $bytes;
    if ($cut) fseek($fp, -$bytes, SEEK_END);
    $t = stream_get_contents($fp); fclose($fp);
    // The seek may land inside a multi-byte UTF-8 character; drop the partial
    // first line so later preg_*() calls with the /u flag never see invalid UTF-8.
    if ($cut && ($nl = strpos($t, "\n")) !== false) $t = substr($t, $nl + 1);
    return $t;
}

/** Classify one cron.log message: returns [type, label, severity, feedId|null] or null when it is not a problem line. */
function classifyCronLine($msg) {
    $feed = preg_match('~rss/tp/(\d+)~', $msg, $f) ? (int)$f[1] : null;
    if (mb_strpos($msg, 'خطای cURL') === 0) {
        if (preg_match('/Could not resolve host/i', $msg))                          return ['dns', 'عدم شناسایی آدرس ایسنا (DNS)', 'warn', $feed];
        if (preg_match('/Operation timed out/i', $msg))                             return ['timeout', 'timeout در دریافت فید', 'warn', $feed];
        if (preg_match('/Connection timed out|Failed to connect|Could not connect/i', $msg)) return ['connect', 'عدم برقراری اتصال به ایسنا', 'warn', $feed];
        if (preg_match('/SSL|TLS/i', $msg))                                         return ['tls', 'خطای اتصال امن (TLS/SSL)', 'warn', $feed];
        if (preg_match('/reset|closed abruptly|Recv failure|Empty reply/i', $msg))  return ['reset', 'قطع شدن ارتباط حین دریافت', 'warn', $feed];
        return ['curl', 'خطای شبکه‌ی دیگر', 'warn', $feed];
    }
    if (mb_strpos($msg, 'کد HTTP غیرمنتظره') === 0) {
        $code = preg_match('/\((\d+)\)/', $msg, $h) ? $h[1] : '?';
        return ['http' . $code, 'پاسخ خطای HTTP ' . $code . ' از ایسنا', 'warn', $feed];
    }
    if (mb_strpos($msg, 'پارس XML ناموفق') === 0)  return ['xml', 'فید نامعتبر (خطای XML)', 'bad', $feed];
    if (mb_strpos($msg, 'هیچ آیتمی در فید') === 0) return ['empty', 'فید بدون خبر', 'warn', $feed];
    return null;
}

/**
 * Every problem seen in cron.log (feed errors, cron stoppages) and error_log (PHP errors) of the last 14 days,
 * merged into incidents: events of one kind closer than a few minutes become one row with a count.
 * Timestamps are Unix epoch; the page shows them in Tehran time.
 */
function buildIncidents($now) {
    global $SERVICES;
    $feedNames = [];
    foreach ($SERVICES as $sv) $feedNames[(int)$sv['rss']] = $sv['name'];
    $since = $now - 14 * 86400;
    $open = []; $done = [];

    $add = function ($key, $type, $label, $sev, $ts, $feed, $detail, $gap) use (&$open, &$done, $feedNames) {
        if (isset($open[$key]) && $ts - $open[$key]['end'] <= $gap) {
            $open[$key]['end'] = $ts; $open[$key]['count']++;
        } else {
            if (isset($open[$key])) $done[] = $open[$key];
            $open[$key] = ['start' => $ts, 'end' => $ts, 'type' => $type, 'label' => $label, 'sev' => $sev,
                           'count' => 1, 'feeds' => [], 'detail' => $detail];
        }
        if ($feed !== null) $open[$key]['feeds'][$feedNames[$feed] ?? ('فید ' . $feed)] = true;
    };

    // --- cron.log ---
    $log = trim(tailFile(DATA_DIR . '/cron.log', 700000));
    $prev = null;
    foreach ($log === '' ? [] : (preg_split('/\r\n|\n|\r/', $log) ?: []) as $ln) {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) - (.*)$/u', $ln, $m)) continue;
        $ts = strtotime($m[1]); if (!$ts) continue;
        if ($prev !== null && $ts - $prev > 600 && $ts >= $since) {
            $done[] = ['start' => $prev, 'end' => $ts, 'type' => 'gap', 'label' => 'توقف cron (اجرا نشده)', 'sev' => 'bad',
                       'count' => 1, 'feeds' => [], 'detail' => ''];
        }
        $prev = $ts;
        if ($ts < $since) continue;
        $c = classifyCronLine($m[2]); if (!$c) continue;
        $detail = preg_match('/ : (.*)$/u', $m[2], $d) ? $d[1] : preg_replace('~\s*برای\s*https?://\S+~u', '', $m[2]);
        $add($c[0], $c[0], $c[1], $c[2], $ts, $c[3], mb_substr($detail, 0, 160), 600);
    }
    if ($prev !== null && $now - $prev > 900) { // same threshold as the "cron stopped" alert
        $done[] = ['start' => $prev, 'end' => null, 'type' => 'gap', 'label' => 'توقف cron (اجرا نشده)', 'sev' => 'bad',
                   'count' => 1, 'feeds' => [], 'detail' => ''];
    }

    // --- PHP error_log (same folder as this file) ---
    $plog = trim(tailFile(__DIR__ . '/error_log', 300000));
    foreach ($plog === '' ? [] : (preg_split('/\r\n|\n|\r/', $plog) ?: []) as $ln) {
        if (!preg_match('/^\[(\d{1,2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2}) ([^\]]+)\] (.*)$/u', $ln, $m)) continue;
        try { $ts = (new DateTime($m[1], new DateTimeZone($m[2])))->getTimestamp(); } catch (Throwable $e) { continue; }
        if ($ts < $since) continue;
        $level = 'خطا'; $msg = $m[3];
        if (preg_match('/^PHP (Fatal error|Parse error|Warning|Notice|Deprecated):\s*(.*)$/u', $msg, $pm)) { $level = $pm[1]; $msg = $pm[2]; }
        $msg = trim(preg_replace('~/\S*/(?=[^/\s]+\.php)~', '', $msg)); // drop server paths: admin.php:98
        $add('php:' . md5($level . $msg), 'php', 'خطای PHP (' . $level . ')', ($level === 'Fatal error' || $level === 'Parse error') ? 'bad' : 'warn',
             $ts, null, mb_substr($msg, 0, 220), 3600);
    }

    foreach ($open as $i) $done[] = $i;
    foreach ($done as &$i) $i['feeds'] = array_keys($i['feeds'] ?? []);
    unset($i);
    usort($done, function ($a, $b) { return $b['start'] <=> $a['start']; });
    return array_slice($done, 0, 300);
}

/** Aggregate everything the dashboard shows into one array (also served as JSON). */
function buildPayload() {
    global $SERVICES;
    $users = [];
    foreach (getAllUsers() as $id => $u) {
        // Unfinished users are either choosing services, or past that and on the sub-service step.
        $stage = !empty($u['setup_complete']) ? 'done' : (in_array($u['state'] ?? '', ['ask_subs', 'select_subs'], true) ? 'subs' : 'services');
        $svcKeys = !empty($u['setup_complete']) ? ($u['services'] ?? []) : ($u['temp_services'] ?? []);
        $subsSrc = !empty($u['setup_complete']) ? ($u['subs'] ?? []) : ($u['temp_subs'] ?? []);
        $svcs = [];
        foreach ($svcKeys as $k) {
            if (!isset($SERVICES[$k])) continue;
            $subNames = [];
            foreach ($subsSrc[$k] ?? [] as $i) if (isset($SERVICES[$k]['subs'][$i])) $subNames[] = $SERVICES[$k]['subs'][$i]['name'];
            $svcs[] = ['name' => $SERVICES[$k]['name'], 'subs' => $subNames];
        }
        $topics = [];
        foreach ($u['topics'] ?? [] as $t) { $t = normTopic($t); $topics[] = ['words' => $t['words'] ?? [], 'mode' => $t['mode']]; }
        $users[] = [
            'id' => (string)$id, 'name' => $u['first_name'] ?? '', 'username' => $u['username'] ?? '',
            'stage' => $stage, 'services' => $svcs, 'topics' => $topics,
            'joined' => $u['joined_at'] ?? null, 'seen' => $u['last_seen'] ?? null,
        ];
    }

    // News collected since the last daily clear.
    $news = readJson(NEWS_FILE, []);

    // Cron health: parse the tail of cron.log.
    // Lines look like "YYYY-MM-DD HH:MM:SS - <message>".
    $log = trim(tailFile(DATA_DIR . '/cron.log', 80000));
    $lines = $log === '' ? [] : (preg_split('/\r\n|\n|\r/', $log) ?: []);
    $lastRun = null; $errors = 0; $since = time() - 86400;
    foreach ($lines as $ln) {
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) - (.*)$/u', $ln, $m)) {
            $ts = strtotime($m[1]); if (!$ts) continue;
            $lastRun = $ts;
            if ($ts >= $since && preg_match('/error|failed|unexpected|خطا|ناموفق|غیرمنتظره/iu', $m[2])) $errors++;
        }
    }
    return [
        'now' => time(),
        'users' => $users,
        'news' => ['total' => count($news)],
        'cron' => ['lastRun' => $lastRun, 'errors' => $errors],
        'incidents' => buildIncidents(time()),
    ];
}

if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(buildPayload(), JSON_UNESCAPED_UNICODE);
    exit;
}
$payload = json_encode(buildPayload(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#0A1530">
<title>داشبورد ایسناتیک</title>
<link rel="icon" href="data:,">
<style>
:root{--bg:#0A1530;--card:#111F42;--soft:#182850;--line:#22345F;--teal:#8CF3E8;--green:#34D399;--amber:#F5B94A;--blue:#7CC4FF;--rose:#FF8A8A;--txt:#EDF3FF;--mut:#93A6CC;color-scheme:dark}
*{box-sizing:border-box}
html{background:var(--bg)}
body{margin:0;font-family:Vazirmatn,"IRANSans",Tahoma,"Segoe UI",sans-serif;font-size:14px;line-height:1.6;color:var(--txt);-webkit-text-size-adjust:100%}
button,input,select{font:inherit;color:inherit}
button{cursor:pointer}
:focus-visible{outline:2px solid var(--teal);outline-offset:2px}
.wrap{max-width:1120px;margin:0 auto;padding:16px 16px 48px}
header{display:flex;align-items:center;gap:8px;margin-bottom:16px}
.brand{flex:1;min-width:0}
.brand h1{margin:0;font-size:18px;font-weight:800;line-height:1.4}
.status{display:flex;align-items:center;gap:6px;color:var(--mut);font-size:12px}
.status i{width:8px;height:8px;border-radius:50%;background:var(--green);flex:none}
.status.bad i{background:var(--rose)}
.btn{background:var(--card);border:1px solid var(--line);border-radius:10px;min-height:38px;padding:0 12px;display:inline-flex;align-items:center;justify-content:center;gap:6px;text-decoration:none;color:var(--txt);font-size:13px;white-space:nowrap}
.btn:hover{background:var(--soft)}.btn.on{border-color:var(--teal);color:var(--teal)}
.alert{background:rgba(245,185,74,.1);border:1px solid rgba(245,185,74,.35);color:var(--amber);border-radius:12px;padding:10px 14px;margin-bottom:12px;font-size:13px}
.alert.bad{background:rgba(255,138,138,.1);border-color:rgba(255,138,138,.4);color:var(--rose)}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;min-width:0}
.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:12px}
.kpi .l{color:var(--mut);font-size:12.5px}
.kpi .v{font-size:30px;font-weight:800;line-height:1.3;margin-top:4px}
.kpi .d{color:var(--mut);font-size:12px}
.cols{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:12px}
.head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px;flex-wrap:wrap}
h2{margin:0;font-size:14.5px;font-weight:700}
.head .note{color:var(--mut);font-size:12px}
.seg{display:inline-flex;background:var(--bg);border-radius:10px;padding:3px;gap:2px}
.seg button{border:0;background:none;border-radius:8px;padding:3px 12px;font-size:12px;color:var(--mut)}
.seg button.on{background:var(--soft);color:var(--txt)}
.chart{display:flex;align-items:flex-end;gap:4px;height:120px;direction:ltr}
.chart div{flex:1;height:100%;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:3px;min-width:0;font-size:10.5px;color:var(--mut)}
.chart i{display:block;width:100%;max-width:28px;background:var(--teal);border-radius:5px 5px 2px 2px;min-height:2px}
.chart .zero i{background:var(--line)}
.axis{display:flex;justify-content:space-between;direction:ltr;color:var(--mut);font-size:11px;margin-top:8px}
.stack{display:flex;height:14px;border-radius:99px;overflow:hidden;gap:2px;margin:6px 0 14px}
.stack i{display:block;height:100%}
.legend div{display:flex;align-items:center;gap:8px;padding:7px 0;border-top:1px solid var(--line);font-size:13px}
.legend div:first-child{border-top:0}
.legend i{width:9px;height:9px;border-radius:3px;flex:none}
.legend span{flex:1}.legend small{color:var(--mut);min-width:38px;text-align:left}
.rank{margin:10px 0}
.rank div{display:flex;justify-content:space-between;gap:10px;font-size:13px;margin-bottom:4px}
.rank span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
.rank b{font-weight:600;color:var(--mut);font-size:12px}
.rank p{margin:0;height:6px;background:var(--bg);border-radius:99px;overflow:hidden}
.rank p i{display:block;height:100%;background:var(--teal);border-radius:99px}
.more{width:100%;margin-top:8px;background:none;border:0;color:var(--teal);font-size:12.5px;padding:8px}
.chips{display:flex;flex-wrap:wrap;gap:6px;min-width:0}
.chip{background:var(--soft);border-radius:8px;padding:2px 9px;font-size:12px;max-width:100%;overflow-wrap:anywhere}
.chip b{color:var(--teal);margin-inline-start:6px}
.mut{color:var(--mut)}.empty{color:var(--mut);font-size:13px;padding:12px 0;text-align:center}
.tools{display:flex;gap:8px;margin-bottom:10px}
.tools input,.tools select{background:var(--bg);border:1px solid var(--line);border-radius:10px;min-height:40px;padding:0 12px}
.tools input{flex:1;min-width:0}
.filters{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px}
.filters button{border:1px solid var(--line);background:none;border-radius:99px;padding:5px 13px;font-size:12.5px;color:var(--mut)}
.filters button.on{background:var(--teal);border-color:var(--teal);color:var(--bg);font-weight:700}
.cgrid{display:grid;grid-template-columns:minmax(0,1.4fr) 150px minmax(0,2fr) 70px 110px;grid-template-areas:"who stage svc alerts seen";gap:12px;align-items:center}
.thead{color:var(--mut);font-size:12px;padding:6px 10px}
.user{border-top:1px solid var(--line)}
.row{width:100%;background:none;border:0;text-align:right;padding:11px 10px}
.row:hover,.user.open .row{background:rgba(140,243,232,.04)}
.who{grid-area:who;min-width:0}.who b,.who small{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.who small{color:var(--mut);font-size:12px;direction:ltr;unicode-bidi:plaintext;text-align:right}
.stage{grid-area:stage}.svc{grid-area:svc}.alerts{grid-area:alerts;font-size:12.5px}.seen{grid-area:seen;color:var(--mut);font-size:12px}
.badge{display:inline-block;border-radius:99px;padding:1px 10px;font-size:11.5px;white-space:nowrap}
.det{background:var(--bg);border-radius:12px;padding:12px 14px;margin:0 0 12px}
.det h3{margin:0 0 6px;font-size:12px;color:var(--teal)}
.det section+section{margin-top:14px}
.line{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:6px;font-size:13px}
.blur .pii{filter:blur(6px);user-select:none}
.tw{overflow-x:auto;margin-top:4px}
table.inc{width:100%;border-collapse:collapse;font-size:13px;min-width:640px}
table.inc th{color:var(--mut);font-weight:500;font-size:12px;text-align:right;padding:6px 10px;white-space:nowrap}
table.inc td{padding:9px 10px;border-top:1px solid var(--line);vertical-align:top}
table.inc small{display:block;color:var(--mut);font-size:11.5px}
table.inc .when{white-space:nowrap}
table.inc .cnt{white-space:nowrap;font-weight:700}
table.inc .msg{color:var(--mut);font-size:12px;overflow-wrap:anywhere;direction:ltr;unicode-bidi:plaintext;text-align:right;max-width:340px}
.alert.link{cursor:pointer}
@media(max-width:620px){
 table.inc{min-width:0}
 table.inc thead{display:none}
 table.inc,table.inc tbody,table.inc tr,table.inc td{display:block}
 table.inc tr{border-top:1px solid var(--line);padding:10px 2px}
 table.inc td{border:0;padding:2px 0}
 table.inc td[data-l]::before{content:attr(data-l) ': ';color:var(--mut);font-weight:400}
 table.inc td[data-l] .chips{display:inline-flex}
 table.inc .msg{max-width:none}
}
.m-only{display:none}
@media(max-width:860px){
 .cols{grid-template-columns:minmax(0,1fr)}
 .thead{display:none}
 .cgrid{grid-template-columns:minmax(0,1fr) auto;grid-template-areas:"who stage" "svc svc" "alerts seen";gap:6px 10px}
 .row{padding:12px 4px}
 .stage,.seen{justify-self:end}
 .alerts.none{visibility:hidden}
 .m-only{display:inline}
}
@media(max-width:620px){
 .wrap{padding:12px 10px 40px}
 .kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
 .cols{gap:8px;margin-bottom:8px}
 .card{padding:13px}
 .kpi .v{font-size:25px}
 .btn{min-width:40px;padding:0 10px}
 .btn .t{display:none}
 .tools input,.tools select{font-size:16px}
 .tools select{max-width:42%}
}
</style>
</head>
<body>
<div class="wrap" id="app">
 <header>
  <div class="brand">
   <h1>داشبورد ایسناتیک</h1>
   <div class="status" id="status"><i></i><span></span></div>
  </div>
  <button class="btn" id="priv" aria-pressed="false" title="محو کردن نام‌ها">🙈 <span class="t">مخفی کردن نام‌ها</span></button>
  <button class="btn" id="ref" title="به‌روزرسانی">↻ <span class="t">به‌روزرسانی</span></button>
  <?php if ($AUTH): ?><a class="btn" href="?logout=1">خروج</a><?php endif; ?>
 </header>
 <div id="alerts"></div>
 <div class="kpis" id="kpis"></div>

 <div class="cols">
  <section class="card">
   <div class="head"><h2>عضویت در ۱۴ روز اخیر</h2><span class="note" id="growthNote"></span></div>
   <div class="chart" id="growth"></div><div class="axis" id="axis"></div>
  </section>
  <section class="card">
   <div class="head"><h2>وضعیت ثبت‌نام</h2></div>
   <div id="signup"></div>
  </section>
  <section class="card">
   <div class="head"><h2>پرطرفدارترین‌ها</h2>
    <div class="seg" id="seg"><button type="button" data-v="svc">سرویس</button><button type="button" data-v="sub">زیرسرویس</button></div></div>
   <div id="popular"></div>
  </section>
  <section class="card">
   <div class="head"><h2>کلمه‌های اعلان</h2><span class="note" id="topicNote"></span></div>
   <div id="topics"></div>
  </section>
 </div>

 <section class="card" id="incidents" style="margin-bottom:12px">
  <div class="head"><h2>گزارش خطا و قطعی‌ها <span class="mut" style="font-weight:400;font-size:12px">(به وقت تهران)</span></h2>
   <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><span class="note" id="incNote"></span><div class="seg" id="incSeg"></div></div></div>
  <div class="filters" id="incFilters"></div>
  <div class="tw" id="incTable"></div>
 </section>

 <section class="card">
  <div class="head"><h2>کاربران</h2><span class="note" id="ucount"></span></div>
  <div class="tools">
   <input id="q" type="search" placeholder="جستجو…" aria-label="جستجو">
   <select id="sort" aria-label="ترتیب">
    <option value="seen">آخرین فعالیت</option>
    <option value="joined">جدیدترین عضو</option>
    <option value="name">نام</option>
    <option value="topics">بیشترین اعلان</option>
   </select>
  </div>
  <div class="filters" id="filters"></div>
  <div class="cgrid thead"><span class="who">کاربر</span><span class="stage">وضعیت</span><span class="svc">سرویس‌ها</span><span class="alerts">اعلان</span><span class="seen">آخرین فعالیت</span></div>
  <div id="list"></div>
 </section>
</div>
<script>
var DATA = <?= $payload ?>;
var STAGES = {
 done:{n:'تکمیل‌شده',c:'#34D399'},
 services:{n:'مانده در انتخاب سرویس',s:'انتخاب سرویس',c:'#7CC4FF'},
 subs:{n:'مانده در انتخاب زیرسرویس',s:'انتخاب زیرسرویس',c:'#F5B94A'}};
var PAGE = 20, TOP = 6;
var fa = new Intl.NumberFormat('fa-IR'), N = function(x){return fa.format(x);};
var TZ = 'Asia/Tehran';
var dfull = new Intl.DateTimeFormat('fa-IR',{dateStyle:'medium',timeStyle:'short',timeZone:TZ});
var dshort = new Intl.DateTimeFormat('fa-IR',{month:'short',day:'numeric',timeZone:TZ});
var dkey = new Intl.DateTimeFormat('en-CA',{timeZone:TZ});
var state = {q:'',stage:'all',sort:'seen',limit:PAGE,open:{},tab:'svc',allPop:false,incType:'all',incRange:7*86400,incLimit:15};
var dtime = new Intl.DateTimeFormat('fa-IR',{hour:'2-digit',minute:'2-digit',timeZone:TZ});
var INC_RANGES=[[86400,'۲۴ ساعت'],[7*86400,'۷ روز'],[14*86400,'۱۴ روز']];

function $(id){return document.getElementById(id);}
function el(tag,attrs,kids){var x=document.createElement(tag);for(var k in attrs||{})x.setAttribute(k,attrs[k]);
 [].concat(kids==null?[]:kids).forEach(function(c){x.appendChild(typeof c==='object'?c:document.createTextNode(c));});return x;}
function fill(id,kids){var n=$(id);n.textContent='';[].concat(kids).forEach(function(c){n.appendChild(c);});return n;}
function empty(t){return el('div',{'class':'empty'},t);}
function count(list,fn){return list.filter(fn).length;}
function pct(a,b){return b?Math.round(a/b*100):0;}
function ago(ts){if(!ts)return '—';var d=DATA.now-ts;if(d<90)return 'همین الان';if(d<3600)return N(Math.round(d/60))+' دقیقه پیش';
 if(d<86400)return N(Math.round(d/3600))+' ساعت پیش';var days=Math.round(d/86400);return days===1?'دیروز':N(days)+' روز پیش';}
function ranking(map){return Object.keys(map).map(function(k){return [k,map[k]];}).sort(function(a,b){return b[1]-a[1];});}

function renderStatus(){
 var last=DATA.cron.lastRun, stale=!last||DATA.now-last>900, s=$('status');
 s.className='status'+(stale?' bad':'');
 s.lastChild.textContent=last?'آخرین دریافت خبر: '+ago(last):'کران‌جاب هنوز اجرا نشده';
 s.title='داده‌ها: '+dfull.format(new Date(DATA.now*1000));
 var a=[];
 if(stale) a.push(el('div',{'class':'alert bad'},'دریافت خبر متوقف شده است. کران‌جاب را بررسی کنید.'));
 if(DATA.cron.errors){var al=el('div',{'class':'alert link',title:'مشاهده‌ی جدول خطاها'},N(DATA.cron.errors)+' خطا در دریافت خبر طی ۲۴ ساعت اخیر ← مشاهده‌ی جزئیات');
  al.onclick=function(){$('incidents').scrollIntoView({behavior:'smooth'});};a.push(al);}
 fill('alerts',a);
}

function renderKpis(){
 var U=DATA.users,total=U.length,done=count(U,function(u){return u.stage==='done';});
 var within=function(f,s){return count(U,function(u){return u[f]&&DATA.now-u[f]<s;});};
 fill('kpis',[
  ['کل کاربران',N(total),N(within('joined',86400))+' عضو جدید در ۲۴ ساعت'],
  ['نرخ تکمیل ثبت‌نام',N(pct(done,total))+'٪',N(done)+' نفر از '+N(total)],
  ['فعال در ۲۴ ساعت',N(within('seen',86400)),N(within('seen',7*86400))+' نفر در ۷ روز'],
  ['خبرهای امروز',N(DATA.news.total),'دریافت‌شده از ایسنا']
 ].map(function(k){return el('div',{'class':'card kpi'},[el('div',{'class':'l'},k[0]),el('div',{'class':'v'},k[1]),el('div',{'class':'d'},k[2])]);}));
}

function renderGrowth(){
 var days=[],byKey={},sum=0;
 for(var i=13;i>=0;i--){var ts=DATA.now-i*86400,d={ts:ts,n:0};days.push(d);byKey[dkey.format(new Date(ts*1000))]=d;}
 DATA.users.forEach(function(u){if(!u.joined)return;var d=byKey[dkey.format(new Date(u.joined*1000))];if(d){d.n++;sum++;}});
 var max=Math.max.apply(null,days.map(function(d){return d.n;}).concat(1));
 var date=function(d){return dshort.format(new Date(d.ts*1000));};
 $('growthNote').textContent=N(sum)+' کاربر جدید';
 fill('growth',days.map(function(d){return el('div',{'class':d.n?'':'zero',title:date(d)+': '+N(d.n)},
  [el('span',{},d.n?N(d.n):''),el('i',{style:'height:'+(d.n/max*78)+'%'})]);}));
 fill('axis',[days[0],days[7],days[13]].map(function(d){return el('span',{},date(d));}));
}

function renderSignup(){
 var U=DATA.users,total=U.length;
 var rows=Object.keys(STAGES).map(function(k){return {s:STAGES[k],n:count(U,function(u){return u.stage===k;})};});
 if(!total){fill('signup',empty('هنوز کاربری ثبت نشده است.'));return;}
 fill('signup',[
  el('div',{'class':'stack'},rows.filter(function(r){return r.n;}).map(function(r){return el('i',{style:'flex:'+r.n+';background:'+r.s.c,title:r.s.n});})),
  el('div',{'class':'legend'},rows.map(function(r){return el('div',{},[el('i',{style:'background:'+r.s.c}),el('span',{},r.s.n),el('b',{},N(r.n)),el('small',{},N(pct(r.n,total))+'٪')]);}))]);
}

function renderPopular(){
 var map={};
 DATA.users.forEach(function(u){u.services.forEach(function(s){
  if(state.tab==='svc') map[s.name]=(map[s.name]||0)+1;
  else s.subs.forEach(function(b){var k=s.name+' › '+b;map[k]=(map[k]||0)+1;});});});
 var rows=ranking(map),max=rows.length?rows[0][1]:1;
 [].forEach.call($('seg').children,function(b){b.className=b.getAttribute('data-v')===state.tab?'on':'';});
 var out=rows.slice(0,state.allPop?15:TOP).map(function(r){return el('div',{'class':'rank'},[
  el('div',{},[el('span',{title:r[0]},r[0]),el('b',{},N(r[1])+' کاربر')]),el('p',{},el('i',{style:'width:'+(r[1]/max*100)+'%'}))]);});
 if(rows.length>TOP){var m=el('button',{type:'button','class':'more'},state.allPop?'نمایش کمتر':'نمایش بیشتر');
  m.onclick=function(){state.allPop=!state.allPop;renderPopular();};out.push(m);}
 fill('popular',out.length?out:empty('هنوز داده‌ای نیست.'));
}

function renderTopics(){
 var map={},n=0;
 DATA.users.forEach(function(u){if(u.topics.length)n++;var seen={};
  u.topics.forEach(function(t){t.words.forEach(function(w){if(!seen['$'+w]){seen['$'+w]=1;map[w]=(map[w]||0)+1;}});});});
 var rows=ranking(map);
 $('topicNote').textContent=N(n)+' کاربر دارای اعلان';
 fill('topics',rows.length?el('div',{'class':'chips'},rows.slice(0,24).map(function(r){
  return el('span',{'class':'chip'},[r[0],el('b',{},N(r[1]))]);})):empty('هنوز کسی اعلان نساخته است.'));
}

function details(u){
 var services=u.services.length?u.services.map(function(s){return el('div',{'class':'line'},[el('b',{},s.name+':')].concat(
   s.subs.length?s.subs.map(function(b){return el('span',{'class':'chip'},b);}):[el('span',{'class':'mut'},'همه‌ی خبرها')]));})
  :[el('div',{'class':'mut'},'هنوز انتخابی ندارد.')];
 var parts=[el('section',{},[el('h3',{},'سرویس‌ها')].concat(services))];
 if(u.topics.length) parts.push(el('section',{},[el('h3',{},'اعلان‌ها')].concat(u.topics.map(function(t){
  return el('div',{'class':'line'},t.words.map(function(w){return el('span',{'class':'chip'},w);}).concat(
   t.words.length>1?[el('span',{'class':'mut'},t.mode==='all'?'همه‌ی کلمات':'حداقل یکی')]:[]));}))));
 parts.push(el('section',{'class':'mut'},[el('div',{},'عضویت: '+(u.joined?dfull.format(new Date(u.joined*1000)):'—')),
  el('div',{'class':'pii'},'شناسه: '+u.id)]));
 return el('div',{'class':'det'},parts);
}

function userItem(u){
 var s=STAGES[u.stage],open=!!state.open[u.id];
 var chips=u.services.slice(0,3).map(function(x){return el('span',{'class':'chip'},x.name);});
 if(u.services.length>3) chips.push(el('span',{'class':'chip mut'},'+'+N(u.services.length-3)));
 var row=el('button',{type:'button','class':'row cgrid','aria-expanded':String(open)},[
  el('span',{'class':'who pii'},[el('b',{},u.name||'بدون نام'),el('small',{},u.username?'@'+u.username:'')]),
  el('span',{'class':'stage'},el('span',{'class':'badge',style:'color:'+s.c+';background:'+s.c+'22'},s.s||s.n)),
  el('span',{'class':'svc chips'},chips.length?chips:el('span',{'class':'mut'},'بدون سرویس')),
  el('span',{'class':'alerts'+(u.topics.length?'':' none')},u.topics.length?['🔔 '+N(u.topics.length),el('span',{'class':'m-only'},' اعلان')]:'—'),
  el('span',{'class':'seen'},ago(u.seen))]);
 var item=el('div',{'class':'user'+(open?' open':'')},open?[row,details(u)]:row);
 row.onclick=function(){state.open[u.id]=!open;var next=userItem(u);item.replaceWith(next);next.firstChild.focus({preventScroll:true});};
 return item;
}

function renderList(){
 var all=DATA.users,q=state.q.trim().toLowerCase();
 fill('filters',['all'].concat(Object.keys(STAGES)).map(function(k){
  var n=k==='all'?all.length:count(all,function(u){return u.stage===k;});
  var b=el('button',{type:'button','class':state.stage===k?'on':''},(k==='all'?'همه':STAGES[k].s||STAGES[k].n)+' '+N(n));
  b.onclick=function(){state.stage=k;state.limit=PAGE;renderList();};return b;}));
 var U=all.filter(function(u){
  if(state.stage!=='all'&&u.stage!==state.stage) return false;
  return !q||[u.name,u.username,u.id].concat(u.services.map(function(s){return s.name+' '+s.subs.join(' ');}),
   u.topics.map(function(t){return t.words.join(' ');})).join(' ').toLowerCase().indexOf(q)>-1;});
 var k=state.sort;
 U.sort(function(a,b){
  if(k==='name') return a.name.localeCompare(b.name,'fa');
  if(k==='topics') return b.topics.length-a.topics.length||(b.seen||0)-(a.seen||0);
  return (b[k]||0)-(a[k]||0);});
 $('ucount').textContent=U.length===all.length?N(all.length)+' نفر':N(U.length)+' از '+N(all.length)+' نفر';
 var out=U.slice(0,state.limit).map(userItem);
 if(U.length>state.limit){var m=el('button',{type:'button','class':'more'},'نمایش '+N(Math.min(PAGE,U.length-state.limit))+' نفر بعدی');
  m.onclick=function(){state.limit+=PAGE;renderList();};out.push(m);}
 fill('list',out.length?out:empty('کاربری پیدا نشد.'));
}

function dur(s){
 if(s<60) return '';
 if(s<3600) return N(Math.round(s/60))+' دقیقه';
 var h=Math.floor(s/3600),m=Math.round((s%3600)/60);
 if(s>=86400){var d=Math.floor(s/86400),hh=Math.floor((s%86400)/3600);return N(d)+' روز'+(hh?' و '+N(hh)+' ساعت':'');}
 return N(h)+' ساعت'+(m?' و '+N(m)+' دقیقه':'');
}

function incRow(i){
 var start=new Date(i.start*1000),when=[el('span',{},dfull.format(start))];
 var end=i.end===null?DATA.now:i.end, len=end-i.start;
 if(i.end===null){when.push(el('small',{},'هنوز ادامه دارد'));if(len>=60)when.push(el('small',{},'مدت: '+dur(len)));}
 else if(len>=60){
  var same=dkey.format(start)===dkey.format(new Date(i.end*1000));
  when.push(el('small',{},'تا '+(same?dtime:dfull).format(new Date(i.end*1000))));
  when.push(el('small',{},'مدت: '+dur(len)));
 }
 var col=i.sev==='bad'?'#FF8A8A':'#F5B94A';
 var src;
 if(i.feeds.length){
  src=el('span',{'class':'chips'},i.feeds.slice(0,3).map(function(f){return el('span',{'class':'chip'},f);})
   .concat(i.feeds.length>3?[el('span',{'class':'chip mut'},'+'+N(i.feeds.length-3))]:[]));
 } else src=el('span',{'class':'mut'},i.type==='gap'?'cron':i.type==='php'?'سرور (PHP)':'—');
 var detail=i.type==='gap'?'cron به مدت '+dur(len)+' اجرا نشده است':i.detail;
 return el('tr',{},[
  el('td',{'class':'when'},when),
  el('td',{},el('span',{'class':'badge',style:'color:'+col+';background:'+col+'22'},i.label)),
  el('td',{'data-l':'منبع'},src),
  el('td',{'class':'cnt','data-l':'تعداد'},i.type==='gap'?'—':N(i.count)),
  el('td',{'class':'msg'},detail)]);
}

function renderIncidents(){
 var all=DATA.incidents||[],cut=DATA.now-state.incRange;
 var inR=all.filter(function(i){return (i.end===null?DATA.now:i.end)>=cut;});
 $('incNote').textContent=N(inR.length)+' مورد';
 fill('incSeg',INC_RANGES.map(function(r){
  var b=el('button',{type:'button','class':r[0]===state.incRange?'on':''},r[1]);
  b.onclick=function(){state.incRange=r[0];state.incLimit=15;renderIncidents();};return b;}));
 var types={},order=[];
 inR.forEach(function(i){if(!types[i.type]){types[i.type]={label:i.label,n:0};order.push(i.type);}types[i.type].n++;});
 if(state.incType!=='all'&&!types[state.incType]) state.incType='all';
 order.sort(function(a,b){return types[b].n-types[a].n;});
 fill('incFilters',[{k:'all',t:'همه',n:inR.length}].concat(order.map(function(k){return {k:k,t:k==='php'?'خطای PHP':types[k].label,n:types[k].n};}))
  .map(function(f){var b=el('button',{type:'button','class':state.incType===f.k?'on':''},f.t+' '+N(f.n));
   b.onclick=function(){state.incType=f.k;state.incLimit=15;renderIncidents();};return b;}));
 var rows=inR.filter(function(i){return state.incType==='all'||i.type===state.incType;});
 if(!rows.length){fill('incTable',empty('در این بازه خطا یا قطعی‌ای ثبت نشده است. ✓'));return;}
 var tbl=el('table',{'class':'inc'},[
  el('thead',{},el('tr',{},['زمان (تهران)','نوع مشکل','منبع','تعداد','جزئیات'].map(function(h){return el('th',{},h);}))),
  el('tbody',{},rows.slice(0,state.incLimit).map(incRow))]);
 var out=[tbl];
 if(rows.length>state.incLimit){var m=el('button',{type:'button','class':'more'},'نمایش '+N(Math.min(15,rows.length-state.incLimit))+' مورد بعدی');
  m.onclick=function(){state.incLimit+=15;renderIncidents();};out.push(m);}
 fill('incTable',out);
}

function render(){renderStatus();renderKpis();renderGrowth();renderSignup();renderPopular();renderTopics();renderIncidents();renderList();}
var busy=false;
function refresh(){
 if(busy)return;busy=true;$('ref').disabled=true;
 fetch('?api=1',{credentials:'same-origin',cache:'no-store'})
  .then(function(r){if(r.status===401){location.reload();}if(!r.ok)throw new Error(r.status);return r.json();})
  .then(function(j){DATA=j;render();})
  .catch(function(){fill('alerts',el('div',{'class':'alert bad'},'به‌روزرسانی ناموفق بود. اتصال را بررسی کنید.'));})
  .then(function(){busy=false;$('ref').disabled=false;});
}
$('ref').onclick=refresh;
$('q').oninput=function(){state.q=this.value;state.limit=PAGE;renderList();};
$('sort').onchange=function(){state.sort=this.value;state.limit=PAGE;renderList();};
$('seg').onclick=function(e){var v=e.target.getAttribute('data-v');if(v){state.tab=v;state.allPop=false;renderPopular();}};
$('priv').onclick=function(){var on=$('app').classList.toggle('blur');this.classList.toggle('on',on);this.setAttribute('aria-pressed',String(on));};
render();setInterval(refresh,60000);
</script>
</body>
</html>
