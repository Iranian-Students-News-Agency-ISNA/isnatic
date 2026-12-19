<?php
/**
 * Isnatic - shared library.
 *
 * Telegram API helpers, flock-protected JSON storage, the inline-keyboard
 * "panel" builders and the topic-alert matching logic. Included by the webhook
 * (index.php), the cron jobs and the admin dashboard.
 */

require_once __DIR__ . '/config.php';

// Per-user limits for topic alerts.
define('MAX_TOPICS', 5);
define('MAX_TOPIC_WORDS', 10);

// ===== Telegram API =====

/**
 * Call a Telegram Bot API method.
 *
 * @param  string $method Method name, e.g. "sendMessage".
 * @param  array  $params Request parameters (form-encoded).
 * @return array|null     Decoded JSON response, or null on transport failure.
 */
function tg($method, $params = []) {
    $ch = curl_init(API_URL . $method);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res, true);
}

/** Send an HTML-formatted message (link previews off), optionally with a keyboard. */
function sendMessage($chatId, $text, $keyboard = null) {
    $p = ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($keyboard) $p['reply_markup'] = json_encode($keyboard);
    return tg('sendMessage', $p);
}

/** Send a photo by URL (Telegram fetches it) with an optional HTML caption. */
function sendPhoto($chatId, $photoUrl, $caption = '') {
    $p = ['chat_id' => $chatId, 'photo' => $photoUrl, 'parse_mode' => 'HTML'];
    if ($caption !== '') $p['caption'] = $caption;
    return tg('sendPhoto', $p);
}

/**
 * Deliver a news item: photo on top with the text as caption (channel style).
 * Falls back to a plain text message when there is no photo or Telegram rejects it.
 */
function sendNewsMessage($chatId, $text, $photoUrl = '') {
    if ($photoUrl !== '') {
        if (mb_strlen(strip_tags($text), 'UTF-8') <= 1000) {
            $r = sendPhoto($chatId, $photoUrl, $text);
            if (!empty($r['ok'])) return $r;
        } else {
            $r = sendPhoto($chatId, $photoUrl);
            if (!empty($r['ok'])) return sendMessage($chatId, $text);
        }
    }
    return sendMessage($chatId, $text);
}

/** Delete a message; a no-op when no id is given. */
function deleteMsg($chatId, $messageId) {
    if ($messageId) tg('deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId]);
}

/** Acknowledge a callback query, optionally showing a short toast to the user. */
function answerCb($id, $text = '') {
    tg('answerCallbackQuery', ['callback_query_id' => $id, 'text' => $text]);
}

// ===== JSON storage (flock-protected) =====

/** Read a JSON file under a shared lock; returns $default if missing or invalid. */
function readJson($file, $default = []) {
    if (!file_exists($file)) return $default;
    $fp = fopen($file, 'r');
    if (!$fp) return $default;
    flock($fp, LOCK_SH);
    $content = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $data = json_decode($content, true);
    return $data === null ? $default : $data;
}

/** Replace a JSON file's contents under an exclusive lock (UTF-8, pretty-printed). */
function writeJson($file, $data) {
    $fp = fopen($file, 'c');
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

/**
 * Take the global user-state lock.
 *
 * Telegram may deliver several callbacks in parallel (e.g. rapid taps on
 * checkbox buttons). Each handler holds this lock for its read-modify-write
 * cycle so no update is lost. Release it with unlockState().
 *
 * @return resource Lock file handle.
 */
function lockState() {
    $fp = fopen(DATA_DIR . '/.lock', 'c');
    flock($fp, LOCK_EX);
    return $fp;
}
/** Release the lock obtained from lockState(). */
function unlockState($fp) {
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
}

/** Load all user records, keyed by Telegram chat id. */
function getAllUsers() { return readJson(USERS_FILE, []); }
/** Persist all user records. Call only while holding lockState(). */
function saveAllUsers($users) { writeJson(USERS_FILE, $users); }

// ===== Single-panel UI: one message that is edited on every tap =====

/**
 * Render a panel by editing an existing message in place.
 *
 * Falls back to sending a new message when the old one can no longer be edited
 * (deleted, too old). A "message is not modified" reply counts as success.
 *
 * @param  int|string  $chatId
 * @param  int|null    $messageId Message to edit, or null to send a new one.
 * @param  array       $panel     [text, inline keyboard] as returned by the panel*() builders.
 * @return int|null               Id of the message now showing the panel.
 */
function showPanel($chatId, $messageId, $panel) {
    list($text, $kb) = $panel;
    if ($messageId) {
        $r = tg('editMessageText', [
            'chat_id' => $chatId, 'message_id' => $messageId, 'text' => $text,
            'parse_mode' => 'HTML', 'disable_web_page_preview' => true,
            'reply_markup' => json_encode($kb),
        ]);
        if (!empty($r['ok'])) return $messageId;
        if (strpos($r['description'] ?? '', 'not modified') !== false) return $messageId;
    }
    $r = sendMessage($chatId, $text, $kb);
    return $r['result']['message_id'] ?? null;
}

/** Show a panel as a fresh message at the bottom of the chat and delete the previous panel. */
function openPanel($chatId, &$user, $panel) {
    deleteMsg($chatId, $user['panel_id'] ?? null);
    $user['panel_id'] = showPanel($chatId, null, $panel);
}

/** Persistent reply keyboard with the single "my panel" shortcut button. */
function mainMenuKeyboard() {
    return ['keyboard' => [[['text' => '🏠 پنل من']]], 'resize_keyboard' => true, 'is_persistent' => true];
}

// ===== Panel builders =====
// Each panel*() function returns [message text, inline keyboard markup].

/** Lay buttons out in rows of $cols. */
function grid($buttons, $cols = 2) {
    $rows = [];
    foreach (array_chunk($buttons, $cols) as $r) $rows[] = $r;
    return $rows;
}

/** One-button row linking to the contextual help for step $k (see helpPanel()). */
function helpRow($k) {
    return [['text' => '🆘 نیاز به راهنمایی دارم', 'callback_data' => 'h:' . $k]];
}

/** Step-by-step help text for a given step key; unknown keys fall back to the main help. */
function helpPanel($k) {
    $t = [
        'svc' => "<b>🆘 راهنمای انتخاب سرویس‌ها</b>\n\n" .
            "۱) روی اسم هر سرویس بزن؛ کنارش تیک ✅ می‌خوره (یعنی انتخاب شد).\n" .
            "۲) اگه اشتباه زدی، دوباره روی همون سرویس بزن تا تیکش برداشته بشه.\n" .
            "۳) هر چندتا سرویس که دوست داری می‌تونی انتخاب کنی.\n" .
            "۴) آخر کار دکمه‌ی <b>«✅✅ تایید ✅✅»</b> رو بزن.\n\n" .
            "بعد از انتخاب، خبرهای همین سرویس‌ها برات می‌آد.",
        'subs' => "<b>🆘 راهنمای انتخاب زیرسرویس‌ها</b>\n\n" .
            "هر سرویس چند زیرسرویس داره؛ مثلاً سرویس «سیاسی» زیرسرویس‌هایی مثل «مجلس» داره.\n\n" .
            "۱) روی زیرسرویس‌هایی که می‌خوای بزن تا تیک ✅ بخورن.\n" .
            "۲) اگه هیچ‌کدوم رو انتخاب نکنی، همه‌ی خبرهای اون سرویس برات می‌آد.\n" .
            "۳) دکمه‌ی <b>«تایید»</b> رو بزن تا بری مرحله‌ی بعد.\n" .
            "۴) اگه نمی‌خوای زیرسرویس انتخاب کنی، «رد کردن همه‌ی زیرسرویس‌ها» رو بزن.\n\n" .
            "بعداً هم از پنل من می‌تونی زیرسرویس‌ها رو عوض کنی.",
        'pick' => "<b>🆘 راهنمای ویرایش زیرسرویس‌ها</b>\n\n" .
            "۱) اسم سرویسی که می‌خوای زیرسرویس‌هاش رو تغییر بدی بزن.\n" .
            "۲) توی صفحه‌ی بعد، زیرسرویس‌ها رو تیک بزن یا تیکشون رو بردار.\n" .
            "۳) «تایید» رو بزن تا ذخیره بشه.\n\n" .
            "اگه سرویسی توی این فهرست نیست، اول از «📰 سرویس‌ها» اون رو اضافه کن.",
        'qsubs' => "<b>🆘 راهنمای زیرسرویس‌ها</b>\n\n" .
            "هر سرویس چند زیرسرویس داره؛ مثلاً سرویس «سیاسی» زیرسرویس‌هایی مثل «مجلس» داره.\n\n" .
            "✅ <b>اگه «بله» رو بزنی</b>، برای هر سرویس انتخابی فهرست زیرسرویس‌ها رو می‌بینی و فقط خبرهای همون‌ها رو می‌گیری.\n" .
            "⏭ <b>اگه «نه» رو بزنی</b>، همه‌ی خبرهای سرویس‌هات برات می‌آد؛ بعداً هم می‌تونی زیرسرویس انتخاب کنی.",
        'main' => "<b>🆘 راهنمای پنل من</b>\n\n" .
            "📰 <b>سرویس‌ها</b>: انتخاب یا تغییر سرویس‌های خبری\n" .
            "🎯 <b>زیرسرویس‌ها</b>: انتخاب دقیق‌تر داخل هر سرویس\n" .
            "🔔 <b>اعلان‌ها</b>: دریافت خبرهایی که یک کلمه‌ی خاص دارن (مثل «دلار»)\n" .
            "📲 <b>دنبال‌کردن ایسنا</b>: لینک شبکه‌های اجتماعی ایسنا\n\n" .
            "هر وقت پنل رو گم کردی، دکمه‌ی «🏠 پنل من» پایین صفحه رو بزن.",
        'topics' => "<b>🆘 راهنمای اعلان‌ها</b>\n\n" .
            "اعلان یعنی هر خبری که کلمه‌ی دلخواه تو داشته باشه برات بیاد، حتی اگه توی سرویس‌هات نباشه.\n\n" .
            "<b>ساخت اعلان:</b>\n" .
            "۱) «➕ ساخت اعلان جدید» رو بزن.\n" .
            "۲) کلمه‌ها رو بنویس و بفرست؛ چندتا رو با ویرگول جدا کن (مثلاً: دلار، طلا).\n" .
            "۳) اگه چندتا کلمه نوشتی، انتخاب کن همه‌شون توی خبر باشه یا حداقل یکی.\n\n" .
            "<b>ویرایش یا حذف:</b> روی اسم اعلان (⚙️) بزن و از صفحه‌ی بعد گزینه‌ات رو انتخاب کن.",
        'topic' => "<b>🆘 راهنمای ویرایش اعلان</b>\n\n" .
            "🔁 <b>تغییر شرط</b>: بین «همه‌ی کلمات توی خبر باشه» و «حداقل یکی باشه» جابه‌جا می‌شه.\n" .
            "✏️ <b>ویرایش کلمات</b>: کلمه‌های جدید رو بفرست؛ جایگزین قبلی‌ها می‌شن.\n" .
            "🗑 <b>حذف</b>: اعلان رو پاک می‌کنه.\n\n" .
            "«خبرهای امروز که می‌خوره» نشون می‌ده امروز چندتا خبر با این اعلان جور بوده.",
        'ask' => "<b>🆘 راهنمای نوشتن کلمه‌ها</b>\n\n" .
            "۱) توی همین گفتگو، کلمه‌ی مدنظرت رو بنویس و بفرست؛ مثلاً: <code>دلار</code>\n" .
            "۲) برای چندتا کلمه، با ویرگول یا توی خط‌های جدا بنویس؛ مثلاً: <code>دلار، طلا، سکه</code>\n" .
            "۳) هر کلمه رو ساده و کوتاه بنویس؛ بات اون رو توی تیتر و خلاصه‌ی خبرها می‌گرده.\n\n" .
            "پشیمون شدی؟ «↩️ انصراف» رو بزن.",
        'mode' => "<b>🆘 راهنمای شرط اعلان</b>\n\n" .
            "🔗 <b>همه‌ی کلمات توش باشه</b>: فقط خبرهایی که همه‌ی کلمه‌هات رو دارن می‌آد (دقیق‌تر، خبر کمتر).\n" .
            "✳️ <b>حداقل یکی باشه</b>: خبری که حتی یکی از کلمه‌هات رو داشته باشه می‌آد (خبر بیشتر).\n\n" .
            "بعداً هم می‌تونی شرط رو عوض کنی.",
    ];
    return ($t[$k] ?? $t['main']);
}

/** Main "my panel": summary of the user's services, sub-services and topic alerts. */
function panelMain($user) {
    global $SERVICES;
    $lines = ['<b>🏠 پنل تو</b>', '', '📰 <b>سرویس‌ها:</b>'];
    foreach ($user['services'] ?? [] as $key) {
        $names = array_map(function ($i) use ($SERVICES, $key) {
            return $SERVICES[$key]['subs'][$i]['name'] ?? '';
        }, $user['subs'][$key] ?? []);
        $lines[] = '• ' . $SERVICES[$key]['name'] . ($names ? ' (' . implode('، ', $names) . ')' : '');
    }
    $lines[] = '';
    $lines[] = '🔔 <b>اعلان‌های با موضوع:</b>' . (empty($user['topics']) ? ' ندارید' : '');
    foreach ($user['topics'] ?? [] as $t) $lines[] = '• ' . htmlspecialchars(implode('، ', normTopic($t)['words']));
    $lines[] = '';
    $lines[] = '💡 <b>اعلان</b> چیزی جدا از سرویس و زیرسرویس است و کارش فرق دارد:';
    $lines[] = '📰 <b>سرویس و زیرسرویس:</b> مشخص می‌کنی از کدام بخش‌های ایسنا خبر بگیری؛ مثلاً همه‌ی خبرهای «سیاسی».';
    $lines[] = '🔔 <b>اعلان با موضوع:</b> یک کلمه یا چند کلمه می‌دهی، مثلاً «هوش مصنوعی» یا «دلار». هر خبری که این کلمه در تیتر یا خلاصه‌اش باشد برایت می‌آید، حتی اگر در سرویس‌های انتخابی‌ات نباشد.';
    return [implode("\n", $lines), ['inline_keyboard' => [
        [['text' => '📰 سرویس‌ها', 'callback_data' => 'm:svc'], ['text' => '🎯 زیرسرویس‌ها', 'callback_data' => 'm:subs']],
        [['text' => '🔔 اعلان‌ها', 'callback_data' => 't:list'], ['text' => '🆘 راهنمایی', 'callback_data' => 'h:main']],
        [['text' => '📲 دنبال‌کردن ایسنا در شبکه‌های اجتماعی', 'callback_data' => 'm:follow']],
    ]]];
}

/** General help screen. */
function panelHelp() {
    return ["این بات اخبار ایسنا رو بر اساس سلیقه‌ی تو برات می‌فرسته:\n\n" .
        "📰 <b>سرویس‌ها و زیرسرویس‌ها</b>: هر خبری که توی اون سرویس‌ها منتشر بشه.\n" .
        "🔔 <b>اعلان با موضوع</b>: هر خبری که کلمه‌های مدنظرت توی تیتر یا خلاصه‌ش باشه (تا " . MAX_TOPICS . " اعلان).\n\n" .
        "📲 اگه خواستی ایسنا رو توی پیام‌رسان‌های دیگه (روبیکا، بله، ایتا، سروش، شاد، آپارات و ...) هم دنبال کنی، از پنل من دکمه‌ی «دنبال‌کردن ایسنا» رو بزن.\n\nهر خبر فقط یک بار برات می‌آد. برای دیدن پنل هر وقت خواستی دکمه‌ی «🏠 پنل من» رو بزن.",
        ['inline_keyboard' => [[['text' => '↩️ بازگشت', 'callback_data' => 'm:main']]]]];
}

/** Service picker (multi-select checkboxes). $setup is true during onboarding. */
function panelServices($selected, $setup) {
    global $SERVICES;
    $b = [];
    foreach ($SERVICES as $key => $s) $b[] = ['text' => (in_array($key, $selected) ? '✅ ' : '') . $s['name'], 'callback_data' => 's:' . $key];
    $rows = grid($b);
    $rows[] = [['text' => $setup ? '✅✅ تایید و ادامه ✅✅' : '✅✅ تایید ✅✅', 'callback_data' => 's:ok']];
    $rows[] = helpRow('svc');
    if (!$setup) $rows[] = [['text' => '↩️ انصراف', 'callback_data' => 'm:main']];
    return [($setup ? "سرویس‌های خبری مدنظرت رو انتخاب کن (چندتا می‌تونی) و <b>«تایید» رو بزن</b>:" : "سرویس‌های خبری رو ویرایش کن و <b>«تایید» رو بزن</b>:"), ['inline_keyboard' => $rows]];
}

/** Sub-service picker for one service; $left/$total drive the onboarding progress hint. */
function panelSubs($key, $selected, $setup, $left = 0, $total = 0) {
    global $SERVICES;
    $b = [];
    foreach ($SERVICES[$key]['subs'] as $i => $sub) $b[] = ['text' => (in_array($i, $selected) ? '✅ ' : '') . $sub['name'], 'callback_data' => 'u:' . $key . ':' . $i];
    $rows = grid($b);
    $rows[] = [['text' => $setup ? '✅✅ تایید و بعدی ✅✅' : '✅✅ تایید ✅✅', 'callback_data' => 'u:' . $key . ':ok']];
    $rows[] = helpRow('subs');
    if ($setup) $rows[] = [['text' => '⏭ رد کردن همه‌ی زیرسرویس‌ها', 'callback_data' => 'u:skip']];
    else $rows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'm:subs']];
    $head = $setup ? 'مرحله‌ی ' . ($total - $left + 1) . ' از ' . $total . "\n" : '';
    return [$head . '«' . $SERVICES[$key]['name'] . "»: زیرسرویس‌های مدنظرت رو انتخاب کن و <b>«تایید» رو بزن</b> (اختیاری؛ اگه چیزی انتخاب نکنی همه‌ی خبرهای این سرویس میاد):", ['inline_keyboard' => $rows]];
}

/** Onboarding question: does the user want to pick sub-services at all? */
function panelAskSubs() {
    return ["✅ سرویس‌هات ذخیره شد.\n\nمی‌خوای <b>زیرسرویس</b> هم انتخاب کنی؟\n\n" .
        "اگه بله، برای هر سرویس می‌تونی فقط بخش‌های مدنظرت رو انتخاب کنی؛ مثلاً از «سیاسی» فقط «مجلس».\n" .
        "اگه نه، همه‌ی خبرهای سرویس‌هایی که انتخاب کردی برات می‌آد.", ['inline_keyboard' => [
        [['text' => '✅✅ بله، زیرسرویس انتخاب می‌کنم ✅✅', 'callback_data' => 'q:yes']],
        [['text' => '⏭ نه، همه‌ی خبرهای سرویس‌ها رو می‌خوام', 'callback_data' => 'q:no']],
        helpRow('qsubs'),
    ]]];
}

/** Service chooser used when editing sub-services after onboarding. */
function panelPickService($user) {
    global $SERVICES;
    $b = [];
    foreach ($user['services'] as $key) $b[] = ['text' => $SERVICES[$key]['name'], 'callback_data' => 'p:' . $key];
    $rows = grid($b);
    $rows[] = helpRow('pick');
    $rows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'm:main']];
    return ['زیرسرویس دقیق کدوم سرویس رو می‌خوای ویرایش کنی؟', ['inline_keyboard' => $rows]];
}

// ===== Topic alerts =====
// A topic is ['words' => string[], 'mode' => 'any'|'all']: a news item matches
// when it contains any (or all) of the words in its title or description.

/**
 * Normalise Persian/Arabic text for matching: unify Arabic/Persian letter
 * variants, strip diacritics, tatweel and zero-width/directional marks,
 * collapse whitespace and lower-case.
 */
function normText($s) {
    $s = str_replace(['ي', 'ى', 'ك', 'ۀ', 'ة', "\u{200C}", "\u{200F}", "\u{200E}"], ['ی', 'ی', 'ک', 'ه', 'ه', ' ', '', ''], $s);
    $s = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return mb_strtolower(trim($s), 'UTF-8');
}

/** Split user input on commas/semicolons/newlines into unique words (max length 50, max MAX_TOPIC_WORDS). */
function parseTopicWords($text) {
    $words = [];
    foreach (preg_split('/[,،;؛\n]+/u', $text) as $p) {
        $p = trim(preg_replace('/\s+/u', ' ', $p));
        if ($p !== '' && mb_strlen($p, 'UTF-8') <= 50 && !in_array($p, $words)) $words[] = $p;
    }
    return array_slice($words, 0, MAX_TOPIC_WORDS);
}

/** Normalise a stored topic, migrating the legacy 'groups' format and defaulting the mode. */
function normTopic($t) {
    if (!isset($t['words']) && isset($t['groups'])) {
        $t['words'] = array_merge(...$t['groups']);
        $t['mode'] = count($t['groups']) > 1 ? 'all' : 'any';
        unset($t['groups']);
    }
    $t['mode'] = ($t['mode'] ?? 'any') === 'all' ? 'all' : 'any';
    return $t;
}

/** True when the (already normalised) text satisfies the topic's any/all rule. */
function topicMatches($topic, $haystackNorm) {
    $t = normTopic($topic);
    if (empty($t['words'])) return false;
    foreach ($t['words'] as $w) {
        $found = mb_strpos($haystackNorm, normText($w), 0, 'UTF-8') !== false;
        if ($t['mode'] === 'all' && !$found) return false;
        if ($t['mode'] === 'any' && $found) return true;
    }
    return $t['mode'] === 'all';
}

/** The topic words actually found in the text; shown to the user as the reason for the alert. */
function topicMatchedWords($topic, $haystackNorm) {
    $out = [];
    foreach (normTopic($topic)['words'] ?? [] as $w) {
        if (mb_strpos($haystackNorm, normText($w), 0, 'UTF-8') !== false) $out[] = $w;
    }
    return $out;
}

/** Short label for a topic: its first two words, with an ellipsis if there are more. */
function topicTitle($t) {
    $w = normTopic($t)['words'];
    return implode('، ', array_slice($w, 0, 2)) . (count($w) > 2 ? '…' : '');
}

/** Human-readable (Persian) description of a match mode. */
function modeText($mode) {
    return $mode === 'all' ? 'همه‌ی کلمات توی خبر باشه' : 'حداقل یکی از کلمات توی خبر باشه';
}

/** How many of today's stored news items match the topic. */
function topicTodayCount($t) {
    $n = 0;
    foreach (readJson(NEWS_FILE, []) as $item) {
        if (topicMatches($t, normText(($item['title'] ?? '') . ' ' . ($item['description'] ?? '')))) $n++;
    }
    return $n;
}

/** List of the user's topic alerts. */
function panelTopics($user) {
    $topics = $user['topics'] ?? [];
    $lines = ['<b>🔔 اعلان‌های با موضوع</b> (' . count($topics) . ' از ' . MAX_TOPICS . ')', ''];
    if (!$topics) $lines[] = 'با اعلان، هر خبری که کلمه‌ی مدنظرت توی تیتر یا خلاصه‌ش باشه برات می‌آد؛ حتی اگه توی سرویس‌های انتخابی‌ت نباشه.';
    $rows = [];
    foreach ($topics as $i => $t) {
        $t = normTopic($t);
        $lines[] = ($i + 1) . '. ' . htmlspecialchars(implode('، ', $t['words'])) . ' — ' . ($t['mode'] === 'all' ? 'همه' : 'حداقل یکی');
        $rows[] = [['text' => '⚙️ ' . topicTitle($t), 'callback_data' => 't:v:' . $i]];
    }
    if (count($topics) < MAX_TOPICS) $rows[] = [['text' => '➕ ساخت اعلان جدید', 'callback_data' => 't:add']];
    $rows[] = helpRow('topics');
    $rows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'm:main']];
    return [implode("\n", $lines), ['inline_keyboard' => $rows]];
}

/** Detail/edit screen for topic #$i ($new flags a just-created topic). */
function panelTopic($user, $i, $new = false) {
    $t = normTopic($user['topics'][$i]);
    $text = ($new ? "✅ اعلان ساخته شد و فعاله! از این به بعد هر خبری که با این شرط بخوره برات ارسال می‌شه.\n\n" : '') .
        "<b>🔔 " . htmlspecialchars(topicTitle($t)) . "</b>\n\n" .
        'کلمات: ' . htmlspecialchars(implode('، ', $t['words'])) . "\n" .
        'شرط: ' . modeText($t['mode']) . "\n" .
        'خبرهای امروز که می‌خوره: ' . topicTodayCount($t);
    $other = $t['mode'] === 'all' ? 'any' : 'all';
    $top = $new ? [[['text' => '🏠 پنل من', 'callback_data' => 'm:main']]] : [];
    return [$text, ['inline_keyboard' => array_merge($top, [
        [['text' => '🔁 تغییر شرط به «' . modeText($other) . '»', 'callback_data' => 't:m:' . $i]],
        [['text' => '✏️ ویرایش کلمات', 'callback_data' => 't:w:' . $i], ['text' => '🗑 حذف', 'callback_data' => 't:d:' . $i]],
        helpRow('topic'),
        [['text' => '↩️ بازگشت به اعلان‌ها', 'callback_data' => 't:list']],
    ])]];
}

/** Prompt asking the user to type the alert words. */
function panelAskWords() {
    return ["کلمه‌هایی که می‌خوای توی تیتر یا خلاصه‌ی خبر باشن رو بفرست.\nچندتا رو با ویرگول یا توی خط‌های جدا بنویس.\nمثال: <code>دلار، طلا، سکه</code>",
        ['inline_keyboard' => [helpRow('ask'), [['text' => '↩️ انصراف', 'callback_data' => 't:list']]]]];
}

/** Prompt asking whether all words or any word must match. */
function panelAskMode($words) {
    return ['کلمات: <b>' . htmlspecialchars(implode('، ', $words)) . "</b>\n\nخبر وقتی برات ارسال بشه که…", ['inline_keyboard' => [
        [['text' => '🔗 همه‌ی کلمات توش باشه', 'callback_data' => 't:n:all']],
        [['text' => '✳️ حداقل یکی از کلمات باشه', 'callback_data' => 't:n:any']],
        helpRow('mode'),
        [['text' => '↩️ انصراف', 'callback_data' => 't:list']],
    ]]];
}


// ===== ISNA social media accounts (following is strictly optional) =====
// Edit only this list to add or remove entries: [network, [[button label, URL], ...]]
$SOCIALS = [
    ['تلگرام', [
        ['ایسنا', 'https://t.me/isna94'],
        ['ایسنا مدیا', 'https://t.me/isnamediaa'],
        ['ایسنا جهان', 'https://t.me/isnaworld'],
        ['ایسنا اقتصادی', 'https://t.me/isnaeco'],
        ['ایسنا ورزشی', 'https://t.me/sportIsna'],
    ]],
    ['روبیکا', [
        ['ایسنا', 'https://rubika.ir/isna24'],
        ['ورزشی', 'https://rubika.ir/sportisna'],
        ['ویدئو و عکس', 'https://rubika.ir/isnamedia'],
    ]],
    ['بله', [
        ['ایسنا', 'https://ble.ir/isna_farsi'],
        ['ورزشی', 'https://ble.ir/isnasport'],
    ]],
    ['ایتا', [['ایسنا', 'https://eitaa.com/isna24']]],
    ['سروش', [['ایسنا', 'https://splus.ir/isna24']]],
    ['شاد', [['ایسنا', 'https://shad.ir/isna24']]],
    ['آپارات', [['ایسنا', 'https://www.aparat.com/isna']]],
];

/** "Follow ISNA" list; $back adds a button returning to the main panel. */
function panelFollow($back = true) {
    global $SOCIALS;
    $rows = [];
    foreach ($SOCIALS as $net) {
        $btns = [];
        foreach ($net[1] as $l) {
            $label = count($net[1]) > 1 ? $net[0] . ' | ' . $l[0] : $net[0];
            $btns[] = ['text' => '📲 ' . $label, 'url' => $l[1]];
        }
        foreach (array_chunk($btns, 2) as $r) $rows[] = $r;
    }
    if ($back) $rows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'm:main']];
    return ["<b>📲 ایسنا رو دنبال کن</b>\n\nایسنا توی پیام‌رسان‌های دیگه هم فعاله؛ اگه دوست داشتی (کاملاً اختیاریه)، از دکمه‌های پایین دنبالش کن.",
        ['inline_keyboard' => $rows]];
}
