<?php
/**
 * Isnatic admin dashboard (single file: JSON API + rendered page).
 *
 * Shows users, their onboarding stage, selected services and topic alerts,
 * news throughput and cron health. `?api=1` returns the same data as JSON.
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

/** Aggregate everything the dashboard shows into one array (also served as JSON). */
function buildPayload() {
    global $SERVICES;
    $users = [];
    foreach (getAllUsers() as $id => $u) {
        $stage = !empty($u['setup_complete']) ? 'done' : (($u['state'] ?? '') === 'select_subs' ? 'subs' : (($u['state'] ?? '') === 'select_services' ? 'services' : 'start'));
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

    // News
    $news = readJson(NEWS_FILE, []);
    $byService = [];
    foreach ($SERVICES as $s) $byService[$s['name']] = 0;
    foreach ($news as $n) { $k = $n['service_name'] ?? ''; if ($k !== '') $byService[$k] = ($byService[$k] ?? 0) + 1; }
    $sent = 0; foreach ($news as $n) if (!empty($n['sent'])) $sent++;

    // Cron health: parse the tail of cron.log.
    // Lines look like "YYYY-MM-DD HH:MM:SS - <message>".
    $log = trim(tailFile(DATA_DIR . '/cron.log'));
    $lines = $log === '' ? [] : array_slice(preg_split('/\r\n|\n|\r/', $log) ?: [], -40);
    $lastRun = null; $recent = []; $errors = 0;
    foreach ($lines as $ln) {
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) - (.*)$/u', $ln, $m)) {
            $ts = strtotime($m[1]); if ($ts) $lastRun = $ts;
            if (preg_match('/(\d+) (?:new item|خبر جدید)/u', $m[2], $mm)) $recent[] = (int)$mm[1];
            if (preg_match('/error|failed|unexpected|خطا|ناموفق|غیرمنتظره/iu', $m[2])) $errors++;
        }
    }
    return [
        'now' => time(),
        'users' => $users,
        'news' => ['total' => count($news), 'sent' => $sent, 'byService' => $byService],
        'cron' => ['lastRun' => $lastRun, 'recent' => $recent, 'errors' => $errors],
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
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>داشبورد ایسناتیک</title>
<style>
:root{--navy:#0B1F4D;--navy2:#07142F;--card:rgba(255,255,255,.055);--line:rgba(140,243,232,.13);--teal:#8CF3E8;--green:#22C55E;--amber:#F5B94A;--rose:#FF8A8A;--txt:#EAF2FF;--mut:#9FB3D9}
*{box-sizing:border-box}
html{background:var(--navy2);min-height:100%}
body{margin:0;font-family:Vazirmatn,"IRANSans",Tahoma,"Segoe UI",sans-serif;color:var(--txt);min-height:100vh;
 background:radial-gradient(1100px 520px at 85% -10%,#173a85 0%,transparent 60%),radial-gradient(900px 500px at 0% 110%,#0f4a63 0%,transparent 55%),linear-gradient(180deg,var(--navy),var(--navy2));background-repeat:no-repeat}
.wrap{max-width:1280px;margin:0 auto;padding:22px 18px 60px}
header{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-bottom:22px}
.brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:26px;letter-spacing:1px;direction:ltr}
.brand .tick{display:inline-grid;place-items:center;width:30px;height:30px;border-radius:9px;background:#E4FFFB;color:var(--green);font-size:20px;line-height:1}
.brand small{font-weight:500;font-size:14px;letter-spacing:0;color:var(--mut);direction:rtl;margin-inline-start:6px}
.sp{flex:1}
.btn{background:var(--card);border:1px solid var(--line);color:var(--txt);padding:8px 14px;border-radius:12px;cursor:pointer;font:inherit;font-size:13px;text-decoration:none;display:inline-flex;gap:6px;align-items:center;transition:.15s}
.btn:hover{background:rgba(140,243,232,.12)}.btn.on{background:rgba(140,243,232,.2);border-color:var(--teal)}
.upd{font-size:12px;color:var(--mut)}
.grid{display:grid;gap:14px}
.kpis{grid-template-columns:repeat(auto-fit,minmax(170px,1fr));margin-bottom:14px}
.card{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:18px;backdrop-filter:blur(8px);position:relative;overflow:hidden}
.card h3{margin:0 0 14px;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px}
.card h3 span.sub{font-weight:400;color:var(--mut);font-size:12px;margin-inline-start:auto}
.kpi .l{font-size:12.5px;color:var(--mut)}.kpi .v{font-size:32px;font-weight:800;margin-top:6px;line-height:1.1}
.kpi .d{font-size:12px;color:var(--mut);margin-top:6px}.kpi:before{content:"";position:absolute;inset-inline-start:0;top:0;bottom:0;width:4px;background:var(--c,var(--teal))}
.cols{grid-template-columns:repeat(12,1fr);margin-bottom:14px}
.c4{grid-column:span 4}.c5{grid-column:span 5}.c6{grid-column:span 6}.c7{grid-column:span 7}.c8{grid-column:span 8}.c12{grid-column:span 12}
@media(max-width:980px){.c4,.c5,.c6,.c7,.c8{grid-column:span 12}}
.bar{display:flex;align-items:center;gap:10px;margin:9px 0;font-size:13px}
.bar .n{width:128px;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar .t{flex:1;height:12px;background:rgba(255,255,255,.07);border-radius:99px;overflow:hidden}
.bar .t i{display:block;height:100%;border-radius:99px;background:linear-gradient(90deg,var(--teal),var(--green));transition:width .6s}
.bar .c{width:70px;text-align:left;color:var(--mut);font-size:12px;direction:ltr}
.funnel .t i{background:linear-gradient(90deg,#5fd8ff,var(--teal))}
.chips{display:flex;flex-wrap:wrap;gap:8px}
.chip{background:rgba(140,243,232,.1);border:1px solid rgba(140,243,232,.22);border-radius:99px;padding:4px 11px;font-size:12.5px;display:inline-flex;gap:6px;align-items:center}
.chip b{color:var(--teal);font-weight:700}
.chip.s{padding:2px 9px;font-size:11.5px}
.empty{color:var(--mut);font-size:13px;padding:10px 0}
.badge{padding:3px 10px;border-radius:99px;font-size:11.5px;font-weight:700;white-space:nowrap}
.b-done{background:rgba(34,197,94,.16);color:#6ee59a}.b-subs{background:rgba(245,185,74,.16);color:var(--amber)}
.b-services{background:rgba(95,216,255,.15);color:#7fdcff}.b-start{background:rgba(255,138,138,.15);color:var(--rose)}
.tools{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:12px}
.tools input{background:rgba(255,255,255,.08);border:1px solid var(--line);color:var(--txt);border-radius:12px;padding:9px 14px;font:inherit;font-size:13px;min-width:220px}
.tools input:focus{outline:2px solid var(--teal)}
.tw{overflow:auto;border-radius:12px}
table{width:100%;border-collapse:collapse;font-size:13px}
th{position:sticky;top:0;background:#0f2a63;color:var(--mut);font-weight:600;text-align:right;padding:10px 12px;cursor:pointer;white-space:nowrap;user-select:none}
td{padding:11px 12px;border-top:1px solid rgba(255,255,255,.06);vertical-align:top}
tr.row{cursor:pointer}tr.row:hover td{background:rgba(140,243,232,.05)}
tr.det td{background:rgba(0,0,0,.18);padding:14px 18px}
.det h4{margin:10px 0 6px;font-size:12.5px;color:var(--teal)}.det h4:first-child{margin-top:0}
.ltr{direction:ltr;unicode-bidi:embed;display:inline-block}
.mut{color:var(--mut)}
.blur .pii{filter:blur(6px);transition:.2s}.blur .pii:hover{filter:none}
.spark{display:flex;align-items:flex-end;gap:6px;height:130px;padding-top:6px}
.spark div{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;gap:5px;font-size:10.5px;color:var(--mut)}
.spark i{display:block;width:100%;min-height:3px;border-radius:7px 7px 3px 3px;background:linear-gradient(180deg,var(--teal),var(--green))}
.dot{width:9px;height:9px;border-radius:50%;display:inline-block;background:var(--c)}
.pill{display:flex;gap:8px;align-items:center;font-size:13px;margin:8px 0}
.small{font-size:12px}
</style>
</head>
<body>
<div class="wrap" id="app">
 <header>
  <div class="brand">ISNA<span class="tick">✓</span><small>داشبورد ایسناتیک</small></div>
  <div class="sp"></div>
  <span class="upd" id="upd"></span>
  <button class="btn" id="priv" title="محو کردن نام‌ها (برای اسکرین‌شات)">🙈 حالت حریم خصوصی</button>
  <button class="btn" id="ref">🔄 به‌روزرسانی</button>
  <?php if ($AUTH): ?><a class="btn" href="?logout=1">خروج</a><?php endif; ?>
 </header>
 <div class="grid kpis" id="kpis"></div>
 <div class="grid cols">
  <div class="card c5"><h3>🪜 قیف ثبت‌نام <span class="sub">کاربران در کدام مرحله‌اند</span></h3><div id="funnel" class="funnel"></div></div>
  <div class="card c7"><h3>📈 کاربران جدید در ۱۴ روز اخیر <span class="sub" id="growthSub"></span></h3><div id="growth"></div></div>
  <div class="card c6"><h3>📰 محبوب‌ترین سرویس‌ها <span class="sub">تعداد کاربران</span></h3><div id="svc"></div></div>
  <div class="card c6"><h3>🔔 کلمه‌های اعلان <span class="sub" id="topicSub"></span></h3><div id="topics"></div></div>
  <div class="card c8"><h3>🗞 زیرسرویس‌های محبوب <span class="sub">بیشترین انتخاب‌ها</span></h3><div id="subs"></div></div>
  <div class="card c4"><h3>⚙️ اخبار و کران‌جاب</h3><div id="newsBox"></div></div>
 </div>
 <div class="card c12">
  <h3>👥 کاربران <span class="sub" id="ucount"></span></h3>
  <div class="tools">
   <input id="q" placeholder="جستجو: نام، یوزرنیم، سرویس یا کلمه…">
   <span id="stageBtns"></span>
  </div>
  <div class="tw"><table><thead><tr id="thead"></tr></thead><tbody id="tbody"></tbody></table></div>
 </div>
</div>
<script>
var DATA = <?= $payload ?>;
var STAGES = [
 {k:'start',n:'شروع کرده',c:'#FF8A8A'},{k:'services',n:'در حال انتخاب سرویس',c:'#7fdcff'},
 {k:'subs',n:'در حال انتخاب زیرسرویس',c:'#F5B94A'},{k:'done',n:'تکمیل‌شده',c:'#6ee59a'}];
var fa = new Intl.NumberFormat('fa'); var N = function(x){return fa.format(x);};
var dfmt = new Intl.DateTimeFormat('fa-IR',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Tehran'});
var dshort = new Intl.DateTimeFormat('fa-IR',{month:'short',day:'numeric',timeZone:'Asia/Tehran'});
var state = {q:'',stage:'all',sort:'seen',dir:-1,open:{}};

function el(t,a,c){var x=document.createElement(t);if(a)for(var k in a){if(k==='class')x.className=a[k];else if(k==='style')x.style.cssText=a[k];else x.setAttribute(k,a[k]);}
 (c||[]).forEach(function(y){x.appendChild(typeof y==='string'?document.createTextNode(y):y);});return x;}
function ago(ts){ if(!ts) return '—'; var d=DATA.now-ts; if(d<90) return 'همین الان'; if(d<3600) return N(Math.round(d/60))+' دقیقه پیش';
 if(d<86400) return N(Math.round(d/3600))+' ساعت پیش'; var days=Math.round(d/86400); return days===1?'دیروز':N(days)+' روز پیش'; }
function stageOf(k){return STAGES.filter(function(s){return s.k===k;})[0];}
function clear(id){var n=document.getElementById(id);n.innerHTML='';return n;}
function bars(host,rows,max,cls){ if(!rows.length){host.appendChild(el('div',{class:'empty'},['هنوز داده‌ای نیست.']));return;}
 rows.forEach(function(r){host.appendChild(el('div',{class:'bar'},[el('div',{class:'n',title:r[0]},[r[0]]),
  el('div',{class:'t'},[el('i',{style:'width:'+Math.max(2,(r[1]/max)*100)+'%'})]),el('div',{class:'c'},[r[2]||N(r[1])])]));}); }

function render(){
 var U = DATA.users, total = U.length;
 var done = U.filter(function(u){return u.stage==='done';}).length;
 var withTopics = U.filter(function(u){return u.topics.length;}).length;
 var act24 = U.filter(function(u){return u.seen && DATA.now-u.seen<86400;}).length;
 var hasSeen = U.some(function(u){return u.seen;});
 var newToday = U.filter(function(u){return u.joined && DATA.now-u.joined<86400;}).length;
 var rate = total? Math.round(done/total*100):0;
 var kp = clear('kpis');
 [['👥 کل کاربران',N(total),'ثبت‌شده در بات','#8CF3E8'],
  ['✅ تکمیل‌شده',N(done),'٪'+N(rate)+' از کل','#22C55E'],
  ['⏳ نیمه‌کاره',N(total-done),'هنوز تنظیمات را تمام نکرده‌اند','#F5B94A'],
  ['🔥 فعال ۲۴ ساعت اخیر',hasSeen?N(act24):'—',hasSeen?'تعامل با بات':'پس از به‌روزرسانی بات نمایش داده می‌شود','#7fdcff'],
  ['🔔 دارای اعلان',N(withTopics),'کاربر با حداقل یک اعلان با موضوع','#c4a6ff'],
  ['🗞 خبر امروز',N(DATA.news.total),N(DATA.news.sent)+' ارسال‌شده','#ff9ec7']].forEach(function(k){
  kp.appendChild(el('div',{class:'card kpi',style:'--c:'+k[3]},[el('div',{class:'l'},[k[0]]),el('div',{class:'v'},[k[1]]),el('div',{class:'d'},[k[2]])]));});

 // funnel (cumulative)
 var order=['start','services','subs','done'], f=clear('funnel');
 var cum = order.map(function(k,i){return U.filter(function(u){return order.indexOf(u.stage)>=i;}).length;});
 STAGES.forEach(function(s,i){
  var pct = total? Math.round(cum[i]/total*100):0;
  f.appendChild(el('div',{class:'bar'},[el('div',{class:'n'},[el('span',{class:'dot',style:'--c:'+s.c}),' '+s.n]),
   el('div',{class:'t'},[el('i',{style:'width:'+Math.max(2,pct)+'%;background:'+s.c})]),el('div',{class:'c'},[N(cum[i])+' · ٪'+N(pct)])]));});
 f.appendChild(el('div',{class:'mut small',style:'margin-top:10px'},['هر مرحله شامل کاربرانی است که به آن رسیده‌اند یا از آن گذشته‌اند.']));

 // growth
 var g=clear('growth'), days=[], base=new Date(DATA.now*1000);
 var tz=function(ts){return new Date(ts*1000).toLocaleDateString('en-CA',{timeZone:'Asia/Tehran'});};
 for(var i=13;i>=0;i--){var ts=DATA.now-i*86400; days.push({key:tz(ts),ts:ts,n:0});}
 var any=false; U.forEach(function(u){if(!u.joined)return;any=true;var k=tz(u.joined);days.forEach(function(d){if(d.key===k)d.n++;});});
 document.getElementById('growthSub').textContent = any? N(newToday)+' نفر در ۲۴ ساعت اخیر':'';
 if(!any){g.appendChild(el('div',{class:'empty'},['تاریخ عضویت فقط برای کاربرانی که بعد از به‌روزرسانی بات /start بزنند ثبت می‌شود. به‌زودی این نمودار پر می‌شود.']));}
 else{var mx=Math.max.apply(null,days.map(function(d){return d.n;}).concat([1])); var sp=el('div',{class:'spark'});
  days.forEach(function(d){sp.appendChild(el('div',{title:d.n+''},[el('span',{},[d.n?N(d.n):'']),el('i',{style:'height:'+(d.n/mx*100)+'%'}),el('span',{},[dshort.format(new Date(d.ts*1000))])]));});g.appendChild(sp);}

 // services
 var sc={}, subc={};
 U.forEach(function(u){u.services.forEach(function(s){sc[s.name]=(sc[s.name]||0)+1;s.subs.forEach(function(b){var k=s.name+' › '+b;subc[k]=(subc[k]||0)+1;});});});
 var sr=Object.keys(sc).map(function(k){return [k,sc[k]];}).sort(function(a,b){return b[1]-a[1];});
 bars(clear('svc'),sr,sr.length?sr[0][1]:1);
 var br=Object.keys(subc).map(function(k){return [k,subc[k]];}).sort(function(a,b){return b[1]-a[1];}).slice(0,10);
 bars(clear('subs'),br,br.length?br[0][1]:1);

 // topics
 var tc={}, tn=0; U.forEach(function(u){u.topics.forEach(function(t){tn++;t.words.forEach(function(w){tc[w]=(tc[w]||0)+1;});});});
 var tr=Object.keys(tc).map(function(k){return [k,tc[k]];}).sort(function(a,b){return b[1]-a[1];});
 document.getElementById('topicSub').textContent=N(tn)+' اعلان · '+N(tr.length)+' کلمه‌ی متفاوت';
 var th=clear('topics'); if(!tr.length) th.appendChild(el('div',{class:'empty'},['هنوز کسی اعلان با موضوع نساخته است.']));
 else{var ch=el('div',{class:'chips'}); var mxw=tr[0][1]; tr.slice(0,40).forEach(function(r){
   ch.appendChild(el('span',{class:'chip',style:'font-size:'+(12+Math.round(r[1]/mxw*5))+'px'},[r[0],el('b',{},[N(r[1])])]));}); th.appendChild(ch);}

 // news + cron
 var nb=clear('newsBox');
 nb.appendChild(el('div',{class:'pill'},['📦 ',el('b',{},[N(DATA.news.total)]),' خبر در حافظه‌ی امروز']));
 nb.appendChild(el('div',{class:'pill'},['📨 ',el('b',{},[N(DATA.news.sent)]),' خبر ارسال‌شده']));
 var lr = DATA.cron.lastRun, fresh = lr && DATA.now-lr<900;
 nb.appendChild(el('div',{class:'pill'},[el('span',{class:'dot',style:'--c:'+(fresh?'#22C55E':'#FF8A8A')}),' آخرین اجرای کران‌جاب: ',el('b',{},[lr?ago(lr):'نامشخص'])]));
 if(lr&&!fresh) nb.appendChild(el('div',{class:'small',style:'color:var(--rose)'},['⚠️ کران‌جاب بیش از ۱۵ دقیقه است اجرا نشده.']));
 if(DATA.cron.errors) nb.appendChild(el('div',{class:'small',style:'color:var(--amber)'},['⚠️ '+N(DATA.cron.errors)+' خطا در لاگ اخیر']));
 var rec=DATA.cron.recent.slice(-12);
 if(rec.length){var m2=Math.max.apply(null,rec.concat([1])),sp2=el('div',{class:'spark',style:'height:60px;margin-top:12px'});
  rec.forEach(function(v){sp2.appendChild(el('div',{title:v+' خبر'},[el('i',{style:'height:'+(v/m2*100)+'%'})]));});nb.appendChild(sp2);
  nb.appendChild(el('div',{class:'small mut'},['خبرهای جدید در ۱۲ اجرای آخر']));}

 renderTable();
}

function renderTable(){
 var U=DATA.users.slice(), q=state.q.trim().toLowerCase();
 var sb=clear('stageBtns');
 [{k:'all',n:'همه'}].concat(STAGES.map(function(s){return {k:s.k,n:s.n};})).forEach(function(s){
  var cnt = s.k==='all'?DATA.users.length:DATA.users.filter(function(u){return u.stage===s.k;}).length;
  var b=el('button',{class:'btn'+(state.stage===s.k?' on':''),style:'margin-inline-end:6px'},[s.n+' ('+N(cnt)+')']);
  b.onclick=function(){state.stage=s.k;renderTable();};sb.appendChild(b);});
 U=U.filter(function(u){
  if(state.stage!=='all'&&u.stage!==state.stage) return false;
  if(!q) return true;
  var hay=[u.name,u.username,u.id].concat(u.services.map(function(s){return s.name+' '+s.subs.join(' ');})).concat(u.topics.map(function(t){return t.words.join(' ');})).join(' ').toLowerCase();
  return hay.indexOf(q)>-1;});
 var key=state.sort;
 U.sort(function(a,b){var x,y;
  if(key==='name'){x=a.name;y=b.name;return state.dir*x.localeCompare(y,'fa');}
  if(key==='stage'){x=['start','services','subs','done'].indexOf(a.stage);y=['start','services','subs','done'].indexOf(b.stage);}
  else if(key==='svc'){x=a.services.length;y=b.services.length;}
  else if(key==='topics'){x=a.topics.length;y=b.topics.length;}
  else if(key==='joined'){x=a.joined||0;y=b.joined||0;}
  else{x=a.seen||0;y=b.seen||0;}
  return state.dir*(x-y);});
 document.getElementById('ucount').textContent=N(U.length)+' از '+N(DATA.users.length)+' کاربر';
 var cols=[['name','کاربر'],['stage','مرحله'],['svc','سرویس‌ها'],['topics','اعلان‌ها'],['joined','عضویت'],['seen','آخرین فعالیت']];
 var th=clear('thead'); cols.forEach(function(c){var t=el('th',{},[c[1]+(state.sort===c[0]?(state.dir<0?' ▾':' ▴'):'')]);
  t.onclick=function(){if(state.sort===c[0])state.dir*=-1;else{state.sort=c[0];state.dir=-1;}renderTable();};th.appendChild(t);});
 var tb=clear('tbody');
 if(!U.length){tb.appendChild(el('tr',{},[el('td',{colspan:6,class:'empty'},['کاربری با این فیلتر پیدا نشد.'])]));return;}
 U.forEach(function(u){
  var s=stageOf(u.stage);
  var svcCell=el('div',{class:'chips'}); if(!u.services.length) svcCell.appendChild(el('span',{class:'mut'},['—']));
  u.services.slice(0,3).forEach(function(x){svcCell.appendChild(el('span',{class:'chip s'},[x.name]));});
  if(u.services.length>3) svcCell.appendChild(el('span',{class:'mut small'},['+'+N(u.services.length-3)]));
  var row=el('tr',{class:'row'},[
   el('td',{},[el('div',{class:'pii'},[el('b',{},[u.name||'—'])]),el('div',{class:'mut small pii ltr'},[u.username?'@'+u.username:'#'+u.id])]),
   el('td',{},[el('span',{class:'badge b-'+u.stage},[s.n])]),
   el('td',{},[svcCell]),
   el('td',{},[u.topics.length?el('span',{class:'chip s'},['🔔 '+N(u.topics.length)]):el('span',{class:'mut'},['—'])]),
   el('td',{class:'mut'},[u.joined?dshort.format(new Date(u.joined*1000)):'—']),
   el('td',{class:'mut'},[ago(u.seen)])]);
  row.onclick=function(){state.open[u.id]=!state.open[u.id];renderTable();};
  tb.appendChild(row);
  if(state.open[u.id]){
   var d=el('div',{class:'det'});
   d.appendChild(el('h4',{},['سرویس‌ها و زیرسرویس‌ها']));
   if(!u.services.length) d.appendChild(el('div',{class:'mut small'},['هنوز انتخاب نکرده.']));
   u.services.forEach(function(x){var line=el('div',{class:'chips',style:'margin-bottom:6px'},[el('b',{style:'margin-inline-end:6px'},[x.name+':'])]);
     if(!x.subs.length) line.appendChild(el('span',{class:'mut small'},['همه‌ی خبرهای این سرویس']));
     x.subs.forEach(function(b){line.appendChild(el('span',{class:'chip s'},[b]));});d.appendChild(line);});
   d.appendChild(el('h4',{},['اعلان‌های با موضوع']));
   if(!u.topics.length) d.appendChild(el('div',{class:'mut small'},['ندارد.']));
   u.topics.forEach(function(t){var line=el('div',{class:'chips',style:'margin-bottom:6px'},[]);
     t.words.forEach(function(w){line.appendChild(el('span',{class:'chip s'},[w]));});
     line.appendChild(el('span',{class:'mut small'},[t.mode==='all'?'(همه‌ی کلمات)':'(حداقل یکی)']));d.appendChild(line);});
   d.appendChild(el('div',{class:'mut small pii ltr',style:'margin-top:8px'},['ID: '+u.id]));
   if(u.joined) d.appendChild(el('div',{class:'mut small',style:'margin-top:4px'},['عضویت: '+dfmt.format(new Date(u.joined*1000))]));
   tb.appendChild(el('tr',{class:'det'},[el('td',{colspan:6},[d])]));}
 });
}

function stamp(){document.getElementById('upd').textContent='به‌روز شد: '+dfmt.format(new Date(DATA.now*1000));}
function refresh(){ var b=document.getElementById('ref'); b.textContent='⏳ …';
 fetch('?api=1',{credentials:'same-origin',cache:'no-store'}).then(function(r){if(r.status===401){location.reload();throw 0;}return r.json();})
 .then(function(j){DATA=j;render();stamp();b.textContent='🔄 به‌روزرسانی';}).catch(function(){b.textContent='🔄 به‌روزرسانی';}); }
document.getElementById('ref').onclick=refresh;
document.getElementById('q').oninput=function(){state.q=this.value;renderTable();};
document.getElementById('priv').onclick=function(){var a=document.getElementById('app');a.classList.toggle('blur');this.classList.toggle('on');};
render();stamp();setInterval(refresh,60000);
</script>
</body>
</html>
