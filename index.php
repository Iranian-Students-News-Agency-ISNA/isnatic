<?php
/**
 * Isnatic - Telegram webhook entry point.
 *
 * Telegram POSTs every update here. Two kinds are handled:
 *   - text messages  (/start, the panel shortcut, free text for topic alerts)
 *   - callback queries from the inline buttons; callback_data is "<kind>:<args>":
 *       m = menu, s = services, u = sub-services, q = "pick sub-services?" question,
 *       t = topic alerts, h = contextual help, j = legacy join step
 *
 * All state changes run inside lockState()/unlockState() to survive parallel taps.
 */

require_once __DIR__ . '/functions.php';

$update = json_decode(file_get_contents('php://input'), true);
if (!$update) { http_response_code(200); exit; }

// ================= Text messages =================
if (isset($update['message'])) {
    $msg = $update['message'];
    $chatId = $msg['chat']['id'];
    $msgId = $msg['message_id'];
    $firstName = $msg['from']['first_name'] ?? 'کاربر';
    $text = trim($msg['text'] ?? '');

    $lk = lockState();
    $users = getAllUsers();
    $user = $users[$chatId] ?? null;
    if ($user) { $user['last_seen'] = time(); $user['username'] = $msg['from']['username'] ?? ''; }
    $done = $user && !empty($user['setup_complete']);
    $state = $user['state'] ?? '';

    if ($text === '/start follow' && $user) {
        // Deep link from the welcome text ("follow ISNA"): show the social list
        $f = panelFollow(false);
        sendMessage($chatId, $f[0], $f[1]);
        $users[$chatId] = $user; saveAllUsers($users);
    }

    elseif ($text === '/start' || $text === '/start follow') {
        if ($done) {
            sendMessage($chatId, "سلام مجدد، <b>{$firstName}</b> عزیز 👋 تنظیمات قبلی‌ت فعاله.", mainMenuKeyboard());
            openPanel($chatId, $user, panelMain($user));
        } else {
            sendMessage($chatId,
                "سلام، <b>{$firstName}</b> عزیز 👋\n" .
                "به <b>ایسناتیک</b> خوش اومدی! این بات خبرها رو مستقیم از وب‌سایت ایسنا (isna.ir) می‌گیره و فقط اخبار سرویس‌هایی که انتخاب کنی رو برات می‌فرسته 📰\n\n" .
                "هدفش اینه که خبرهای مدنظرت رو راحت‌تر دریافت کنی؛ جایگزین کانال‌ها و صفحات رسمی ایسنا نیست و هیچ منافاتی با اون‌ها نداره. اگه دوست داشتی، <a href=\"https://t.me/Isnanewsbot?start=follow\">شبکه‌های اجتماعی ایسنا</a> رو هم دنبال کن 📲",
                mainMenuKeyboard());
            $user = [
                'chat_id' => $chatId, 'first_name' => $firstName,
                'username' => $msg['from']['username'] ?? '', 'joined_at' => time(), 'last_seen' => time(),
                'services' => [], 'subs' => [], 'setup_complete' => false,
                'state' => 'select_services', 'temp_services' => [], 'temp_subs' => [], 'sub_queue' => [],
            ];
            openPanel($chatId, $user, panelServices([], true));
        }
        $users[$chatId] = $user; saveAllUsers($users);
    }

    // Free text while creating/editing a topic alert: the words to watch
    elseif ($done && in_array($state, ['topic_words', 'topic_editwords']) && $text !== '' && $text[0] !== '/' && !in_array($text, ['🏠 پنل من'])) {
        deleteMsg($chatId, $msgId);
        $words = parseTopicWords($text);
        if (!$words) {
            $user['panel_id'] = showPanel($chatId, $user['panel_id'] ?? null, [panelAskWords()[0] . "\n\n⚠️ کلمه‌ای پیدا نشد، دوباره بفرست.", panelAskWords()[1]]);
        } elseif ($state === 'topic_editwords') {
            $i = $user['topic_draft']['index'] ?? -1;
            if (isset($user['topics'][$i])) {
                $user['topics'][$i] = normTopic($user['topics'][$i]);
                $user['topics'][$i]['words'] = $words;
            }
            unset($user['topic_draft']);
            $user['state'] = 'done';
            $user['panel_id'] = showPanel($chatId, $user['panel_id'] ?? null, isset($user['topics'][$i]) ? panelTopic($user, $i) : panelTopics($user));
        } elseif (count($words) === 1) {
            $user['topics'][] = ['words' => $words, 'mode' => 'any'];
            unset($user['topic_draft']);
            $user['state'] = 'done';
            $user['panel_id'] = showPanel($chatId, $user['panel_id'] ?? null, panelTopic($user, count($user['topics']) - 1, true));
        } else {
            $user['topic_draft'] = ['words' => $words];
            $user['state'] = 'topic_mode';
            $user['panel_id'] = showPanel($chatId, $user['panel_id'] ?? null, panelAskMode($words));
        }
        $users[$chatId] = $user; saveAllUsers($users);
    }

    elseif (in_array($text, ['🏠 پنل من', '/panel', '/profile', '/topics', '/help', '/cancel', '👤 پروفایل من', '🔔 اعلان‌های من', 'ℹ️ راهنما'])) {
        if (!$done) {
            sendMessage($chatId, 'هنوز تنظیمات اولیه رو انجام ندادی. لطفاً دستور /start رو بزن.');
        } else {
            $user['state'] = 'done';
            unset($user['topic_draft']);
            if ($text === '/topics' || $text === '🔔 اعلان‌های من') $panel = panelTopics($user);
            elseif ($text === '/help' || $text === 'ℹ️ راهنما') $panel = panelHelp();
            else $panel = panelMain($user);
            openPanel($chatId, $user, $panel);
            $users[$chatId] = $user; saveAllUsers($users);
        }
    }
    exit;
}

// ================= Inline button taps =================
if (isset($update['callback_query'])) {
    $cb = $update['callback_query'];
    $chatId = $cb['message']['chat']['id'];
    $messageId = $cb['message']['message_id'];
    $parts = explode(':', $cb['data']);

    // ---- Contextual help: sent as a separate message so the user's selections stay untouched ----
    if ($parts[0] === 'h') {
        answerCb($cb['id']);
        if (($parts[1] ?? '') === 'x') { deleteMsg($chatId, $messageId); }
        else { sendMessage($chatId, helpPanel($parts[1] ?? 'main'), ['inline_keyboard' => [[['text' => '✖️ بستن راهنما', 'callback_data' => 'h:x']]]]); }
        exit;
    }

    $lk = lockState();
    $users = getAllUsers();
    $user = $users[$chatId] ?? null;
    if (!$user) { unlockState($lk); answerCb($cb['id']); exit; }
    $user['last_seen'] = time();
    $user['username'] = $cb['from']['username'] ?? '';

    $user['panel_id'] = $messageId;
    $setup = empty($user['setup_complete']);
    $subKey = $setup ? 'temp_subs' : 'subs';
    $toast = '';
    $panel = null;
    $k = $parts[0];

    // ---- Backward compatibility: users stuck on the removed channel-join step just continue ----
    if ($k === 'j') {
        if (!$setup) { answerCb($cb['id']); exit; }
        $user['state'] = 'select_services';
        $panel = panelServices([], true);
    }

    // ---- Main menu ----
    elseif ($k === 'm') {
        $user['state'] = 'done';
        unset($user['topic_draft']);
        if ($setup) { answerCb($cb['id']); exit; }
        if ($parts[1] === 'main') $panel = panelMain($user);
        elseif ($parts[1] === 'help') $panel = panelHelp();
        elseif ($parts[1] === 'follow') $panel = panelFollow();
        elseif ($parts[1] === 'svc') {
            $user['temp_services'] = $user['services'];
            $panel = panelServices($user['temp_services'], false);
        } elseif ($parts[1] === 'subs') {
            $panel = $user['services'] ? panelPickService($user) : panelMain($user);
        }
    }

    // ---- Service selection ----
    elseif ($k === 's') {
        if ($parts[1] === 'ok') {
            if (empty($user['temp_services'])) { answerCb($cb['id'], 'حداقل یک سرویس رو انتخاب کن.'); exit; }
            if ($setup) {
                $user['state'] = 'ask_subs';
                $panel = panelAskSubs();
            } else {
                $user['services'] = $user['temp_services'];
                foreach ($user['subs'] as $key => $_) if (!in_array($key, $user['services'])) unset($user['subs'][$key]);
                $toast = 'ذخیره شد ✅';
                $panel = panelMain($user);
            }
        } else {
            $sel = $user['temp_services'] ?? [];
            $sel = in_array($parts[1], $sel) ? array_values(array_diff($sel, [$parts[1]])) : array_merge($sel, [$parts[1]]);
            $user['temp_services'] = $sel;
            $panel = panelServices($sel, $setup);
        }
    }

    // ---- Choose which service's sub-services to edit (from the panel) ----
    elseif ($k === 'p') {
        $panel = panelSubs($parts[1], $user['subs'][$parts[1]] ?? [], false);
    }

    // ---- Sub-services ----
    elseif ($k === 'u' || $k === 'q') {
        if ($k === 'q') {
            // Onboarding question "pick sub-services too?" (only valid during setup)
            if (!$setup || empty($user['temp_services'])) { answerCb($cb['id']); exit; }
            if ($parts[1] === 'yes') {
                $user['sub_queue'] = $user['temp_services'];
                $user['state'] = 'select_subs';
                $first = $user['sub_queue'][0];
                $panel = panelSubs($first, $user['temp_subs'][$first] ?? [], true, count($user['sub_queue']), count($user['temp_services']));
            } else {
                $user['sub_queue'] = [];
                $user['temp_subs'] = [];
            }
        } elseif ($parts[1] === 'skip') {
            $user['sub_queue'] = [];
        } else {
            $key = $parts[1];
            if ($parts[2] === 'ok') {
                $user[$subKey][$key] = $user[$subKey][$key] ?? [];
                $user['sub_queue'] = array_values(array_diff($user['sub_queue'] ?? [], [$key]));
                if (!$setup) { $toast = 'ذخیره شد ✅'; $panel = panelMain($user); }
            } else {
                $cur = $user[$subKey][$key] ?? [];
                $idx = (int)$parts[2];
                $cur = in_array($idx, $cur) ? array_values(array_diff($cur, [$idx])) : array_merge($cur, [$idx]);
                $user[$subKey][$key] = $cur;
                $panel = panelSubs($key, $cur, $setup, count($user['sub_queue'] ?? []), count($user['temp_services'] ?? []));
            }
        }
        if ($setup && $panel === null) {
            if (!empty($user['sub_queue'])) {
                $next = $user['sub_queue'][0];
                $panel = panelSubs($next, $user['temp_subs'][$next] ?? [], true, count($user['sub_queue']), count($user['temp_services']));
            } else {
                $user['services'] = $user['temp_services'];
                $user['subs'] = $user['temp_subs'];
                $user['setup_complete'] = true;
                $user['state'] = 'done';
                $toast = 'تنظیمات ذخیره شد ✅';
                $p = panelMain($user);
                $p[0] = "عالی! از این به بعد اخبار سرویس‌های انتخابی برات ارسال می‌شه ✅\n\n" . $p[0] .
                    (empty(array_filter($user['subs'] ?? [])) ? "\n\n🎯 هر وقت خواستی زیرسرویس انتخاب کنی: دکمه‌ی «🏠 پنل من» رو بزن، بعد «🎯 زیرسرویس‌ها» رو انتخاب کن." : '') .
                    "\n\nاگر فقط به یک موضوع علاقه داری، نیازی نیست سرویس‌های زیادی انتخاب کنی؛ یک اعلان بساز."  .
                    "\n\n📲 اگه دوست داشتی، ایسنا رو توی تلگرام، روبیکا، بله، ایتا، سروش، شاد و آپارات هم دنبال کن (اختیاریه).";
                array_unshift($p[1]['inline_keyboard'], [['text' => '🔔 ساخت اولین اعلان', 'callback_data' => 't:list']]);
                $panel = $p;
            }
        }
    }

    // ---- Topic alerts ----
    elseif ($k === 't' && !$setup) {
        $act = $parts[1];
        $i = isset($parts[2]) ? (int)$parts[2] : -1;
        $topics = $user['topics'] ?? [];
        if (in_array($act, ['v', 'm', 'd', 'w']) && !isset($topics[$i])) {
            $toast = 'این اعلان دیگه وجود نداره.';
            $panel = panelTopics($user);
        } elseif ($act === 'list') {
            $user['state'] = 'done';
            unset($user['topic_draft']);
            $panel = panelTopics($user);
        } elseif ($act === 'add') {
            if (count($topics) >= MAX_TOPICS) { $toast = 'حداکثر ' . MAX_TOPICS . ' اعلان.'; $panel = panelTopics($user); }
            else { $user['state'] = 'topic_words'; $panel = panelAskWords(); }
        } elseif ($act === 'v') {
            $panel = panelTopic($user, $i);
        } elseif ($act === 'm') {
            $user['topics'][$i] = normTopic($topics[$i]);
            $user['topics'][$i]['mode'] = $user['topics'][$i]['mode'] === 'all' ? 'any' : 'all';
            $toast = 'شرط تغییر کرد ✅';
            $panel = panelTopic($user, $i);
        } elseif ($act === 'w') {
            $user['state'] = 'topic_editwords';
            $user['topic_draft'] = ['index' => $i];
            $panel = panelAskWords();
        } elseif ($act === 'd') {
            array_splice($user['topics'], $i, 1);
            $toast = 'حذف شد 🗑';
            $panel = panelTopics($user);
        } elseif ($act === 'n') {
            $d = $user['topic_draft'] ?? null;
            if (($user['state'] ?? '') === 'topic_mode' && !empty($d['words']) && count($topics) < MAX_TOPICS) {
                $user['topics'][] = ['words' => $d['words'], 'mode' => $parts[2] === 'all' ? 'all' : 'any'];
                unset($user['topic_draft']);
                $user['state'] = 'done';
                $toast = 'اعلان ساخته شد ✅';
                $panel = panelTopic($user, count($user['topics']) - 1, true);
            } else {
                $panel = panelTopics($user);
            }
        }
    }

    // Persist state and release the lock first; only then talk to Telegram, whose
    // latency would otherwise hold up concurrent updates.
    $users[$chatId] = $user;
    saveAllUsers($users);
    unlockState($lk);
    answerCb($cb['id'], $toast);
    if ($panel) {
        $newId = showPanel($chatId, $messageId, $panel);
        if ($newId && $newId != $messageId) {
            $lk = lockState();
            $users = getAllUsers();
            if (isset($users[$chatId])) { $users[$chatId]['panel_id'] = $newId; saveAllUsers($users); }
            unlockState($lk);
        }
    }
    exit;
}