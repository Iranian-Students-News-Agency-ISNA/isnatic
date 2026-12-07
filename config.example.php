<?php
/**
 * Isnatic - application configuration (template).
 *
 * Copy this file to `config.php` and set BOT_TOKEN. The real `config.php` is
 * git-ignored so the token never ends up in version control.
 */

// ---- Core settings ----
// Bot token issued by @BotFather. Never commit the real value.
define('BOT_TOKEN', 'PUT_YOUR_TELEGRAM_BOT_TOKEN_HERE');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');

// Runtime storage. Must be writable by the web server / cron user and must
// never be web-accessible (see data/.htaccess).
define('DATA_DIR', __DIR__ . '/data');
define('USERS_FILE', DATA_DIR . '/users.json');
define('NEWS_FILE', DATA_DIR . '/news.json');
define('GUIDS_FILE', DATA_DIR . '/guids.json');

// Base URL of ISNA's per-category RSS feeds: RSS_BASE . <feed id>.
define('RSS_BASE', 'https://www.isna.ir/rss/tp/');

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0755, true);
}

// ---- News service catalogue ----
// Top-level services (s1..s8) map to ISNA RSS feeds; `subs` are sub-services.
// Only the top-level feeds are polled: every RSS item carries a
// "<service> > <sub-service>" <category>, which is used to route it to the
// matching sub-service.
//
// IMPORTANT: users' sub-service selections are stored by *index*, so new
// sub-services must always be appended at the end of a list, never inserted.
$SERVICES = [
    's1' => ['name' => 'علمی‌ و دانشگاهی', 'rss' => 5, 'subs' => [
        ['name' => 'علم', 'rss' => 44],
        ['name' => 'پژوهش', 'rss' => 38],
        ['name' => 'فناوری', 'rss' => 41],
        ['name' => 'جهاد دانشگاهی', 'rss' => 303],
        ['name' => 'هوش مصنوعی', 'rss' => 535],
        ['name' => 'آموزش', 'rss' => 390],
        ['name' => 'صنفی،فرهنگی‌ودانشجویی', 'rss' => 392],
        ['name' => 'دانش‌بنیان‌ها', 'rss' => 536],
    ]],
    's2' => ['name' => 'سیاسی', 'rss' => 14, 'subs' => [
        ['name' => 'اندیشه امام و رهبری', 'rss' => 240],
        ['name' => 'سیاست داخلی', 'rss' => 152],
        ['name' => 'دولت', 'rss' => 155],
        ['name' => 'مجلس', 'rss' => 158],
        ['name' => 'دفاعی - امنیتی', 'rss' => 407],
        ['name' => 'حقوقی و قضایی', 'rss' => 164],
    ]],
    's3' => ['name' => 'فرهنگی و هنری', 'rss' => 20, 'subs' => [
        ['name' => 'دین و اندیشه', 'rss' => 167],
        ['name' => 'فرهنگ عمومی', 'rss' => 113],
        ['name' => 'ادبیات و کتاب', 'rss' => 95],
        ['name' => 'سینما و تئاتر', 'rss' => 98],
        ['name' => 'تجسمی و موسیقی', 'rss' => 101],
        ['name' => 'گردشگری و میراث', 'rss' => 110],
        ['name' => 'رسانه', 'rss' => 298],
        ['name' => 'فرهنگ حماسه', 'rss' => 31],
    ]],
    's4' => ['name' => 'اقتصادی', 'rss' => 34, 'subs' => [
        ['name' => 'اقتصاد کلان', 'rss' => 68],
        ['name' => 'تولید و تجارت', 'rss' => 74],
        ['name' => 'انرژی', 'rss' => 77],
        ['name' => 'عمران و اشتغال', 'rss' => 80],
        ['name' => 'ارتباطات و فناوری اطلاعات', 'rss' => 92],
    ]],
    's5' => ['name' => 'اجتماعی', 'rss' => 9, 'subs' => [
        ['name' => 'جامعه، شهری', 'rss' => 47],
        ['name' => 'سلامت', 'rss' => 50],
        ['name' => 'خانواده', 'rss' => 53],
        ['name' => 'آموزش و پرورش', 'rss' => 59],
        ['name' => 'محیط زیست', 'rss' => 62],
        ['name' => 'حوادث، انتظامی', 'rss' => 65],
        ['name' => 'سبک زندگی', 'rss' => 550],
    ]],
    's6' => ['name' => 'جهان', 'rss' => 17, 'subs' => [
        ['name' => 'ایران در جهان', 'rss' => 521],
        ['name' => 'سیاست خارجی', 'rss' => 161],
        ['name' => 'آمریکا و اروپا', 'rss' => 143],
        ['name' => 'غرب آسیا و آفریقا', 'rss' => 140],
        ['name' => 'آسیا و اقیانوسیه', 'rss' => 522],
        ['name' => 'محور مقاومت', 'rss' => 146],
        ['name' => 'گزارش و تحلیل', 'rss' => 149],
        ['name' => 'انرژی هسته‌ای', 'rss' => 170],
    ]],
    's7' => ['name' => 'ورزشی', 'rss' => 24, 'subs' => [
        ['name' => 'فوتبال، فوتسال', 'rss' => 119],
        ['name' => 'کشتی، رزمی', 'rss' => 122],
        ['name' => 'جهان ورزش', 'rss' => 125],
        ['name' => 'توپ و تور', 'rss' => 137],
        ['name' => 'ورزش بانوان', 'rss' => 128],
        ['name' => 'علم ورزش', 'rss' => 131],
        ['name' => 'سایر ورزش‌ها', 'rss' => 134],
        ['name' => 'ویدیوی ورزشی', 'rss' => 512],
    ]],
    's8' => ['name' => 'استان‌ها', 'rss' => 30, 'subs' => [
        ['name' => 'آذربایجان شرقی', 'rss' => 260],
        ['name' => 'آذربایجان غربی', 'rss' => 219],
        ['name' => 'اردبیل', 'rss' => 212],
        ['name' => 'البرز', 'rss' => 221],
        ['name' => 'اصفهان', 'rss' => 258],
        ['name' => 'ایلام', 'rss' => 223],
        ['name' => 'بوشهر', 'rss' => 225],
        ['name' => 'تهران', 'rss' => 262],
        ['name' => 'چهارمحال و بختیاری', 'rss' => 264],
        ['name' => 'خراسان شمالی', 'rss' => 227],
        ['name' => 'خراسان جنوبی', 'rss' => 296],
        ['name' => 'خراسان رضوی', 'rss' => 266],
        ['name' => 'خوزستان', 'rss' => 307],
        ['name' => 'زنجان', 'rss' => 268],
        ['name' => 'فارس', 'rss' => 274],
        ['name' => 'قم', 'rss' => 276],
        ['name' => 'قزوین', 'rss' => 231],
        ['name' => 'سمنان', 'rss' => 270],
        ['name' => 'سیستان و بلوچستان', 'rss' => 272],
        ['name' => 'کردستان', 'rss' => 229],
        ['name' => 'کرمان', 'rss' => 278],
        ['name' => 'کرمانشاه', 'rss' => 305],
        ['name' => 'کهگیلویه و بویراحمد', 'rss' => 280],
        ['name' => 'گلستان', 'rss' => 233],
        ['name' => 'گیلان', 'rss' => 282],
        ['name' => 'لرستان', 'rss' => 284],
        ['name' => 'مرکزی', 'rss' => 288],
        ['name' => 'مازندران', 'rss' => 286],
        ['name' => 'هرمزگان', 'rss' => 290],
        ['name' => 'یزد', 'rss' => 0], // no dedicated feed id known; replace 0 if one exists
        ['name' => 'همدان', 'rss' => 292],
    ]],
];
