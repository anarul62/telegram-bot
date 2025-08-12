<?php
// prediction_bot.php
// PHP 7.4+
// Usage:
//  - Webhook mode (HTTP POST from Telegram): deploy as web service and set webhook to https://<your-url>/prediction_bot.php
//  - CLI single tick: php prediction_bot.php tick 30   # send prediction for 30s mode now
//  - CLI background loop: php prediction_bot.php loop  # runs scheduler for INTERVALS env (30,60,180 default)
//  - Telegram commands (when webhook configured): /predict [30|60|180], /report <mode> <number>, /history [mode]
// Environment variables:
//  BOT_TOKEN (required), CHAT_ID (required for auto sending), DATA_DIR (optional), INTERVALS (comma-separated, default 30,60,180)

date_default_timezone_set('UTC');

// -------- CONFIG (env) ----------
$BOT_TOKEN = getenv('8324651705:AAG6fyMu3E147XYcL8lp1xM8IoT8vadAc0E') ?: '';
$CHAT_ID   = getenv('6525785749')   ?: ''; // where to auto-send; if empty, script will not auto-broadcast
$DATA_DIR  = getenv('DATA_DIR') ?: __DIR__ . '/data';
$INTERVALS = getenv('INTERVALS') ?: '30,60,180'; // seconds, comma separated

if (!is_dir($DATA_DIR)) @mkdir($DATA_DIR, 0755, true);

// -------- util helpers ----------
function http_post_json($url, $data) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err) return ['ok'=>false,'error'=>$err];
    $json = json_decode($res, true);
    return $json ?: ['ok'=>false,'raw'=>$res];
}

function telegram_send($text, $chatId = null) {
    global $BOT_TOKEN, $CHAT_ID;
    if (!$BOT_TOKEN) return ['ok'=>false,'error'=>'BOT_TOKEN not set'];
    if ($chatId === null) $chatId = $CHAT_ID;
    if (!$chatId) return ['ok'=>false,'error'=>'CHAT_ID not set'];

    $url = "https://api.telegram.org/bot{$BOT_TOKEN}/sendMessage";
    $data = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'Markdown'
    ];
    // Use http_post_json for JSON body
    return http_post_json($url, $data);
}

function file_path_for_mode($mode) {
    global $DATA_DIR;
    $safe = preg_replace('/[^a-z0-9_-]/i','', (string)$mode);
    return rtrim($DATA_DIR,'/') . "/history_{$safe}.json";
}

function load_history($mode) {
    $file = file_path_for_mode($mode);
    if (!file_exists($file)) return [];
    $txt = @file_get_contents($file);
    $arr = json_decode($txt, true);
    if (!is_array($arr)) return [];
    return $arr;
}
function save_history($mode, $arr) {
    $file = file_path_for_mode($mode);
    // keep last 1000 entries
    $arr = array_slice($arr, -1000);
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode(array_values($arr), JSON_PRETTY_PRINT));
    rename($tmp, $file);
}

// append a result: item = ['period'=>..., 'number'=>int, 'time'=>timestamp]
function append_result($mode, $period, $number) {
    $history = load_history($mode);
    $history[] = ['period'=>$period, 'number'=> (int)$number, 'time'=> time()];
    save_history($mode, $history);
    return true;
}

// -------- Prediction AI logic (simple Markov + frequency) ----------
function predict_from_history($history) {
    // history: array of ['period','number','time'] ordered oldest->newest
    $nums = array_map(function($r){ return (int)$r['number']; }, $history);
    $len = count($nums);
    if ($len == 0) {
        // no data => choose random
        $num = random_int(0,9);
        return ['number'=>$num, 'bigsmall'=>($num>=5?'Big':'Small'),'confidence'=>0.15,'explain'=>'No history — random'];
    }

    // frequency
    $freq = [];
    foreach ($nums as $n) { $freq[$n] = ($freq[$n] ?? 0) + 1; }
    arsort($freq);
    $most_common = array_keys($freq)[0];
    $most_common_count = reset($freq);

    // Build simple transition map (prev -> next counts)
    $trans = [];
    for ($i=0;$i<$len-1;$i++){
        $a = $nums[$i]; $b = $nums[$i+1];
        if (!isset($trans[$a])) $trans[$a] = [];
        $trans[$a][$b] = ($trans[$a][$b] ?? 0) + 1;
    }

    // Try Markov prediction: look at last number and choose the most frequent successor
    $last = $nums[$len-1];
    if (isset($trans[$last]) && count($trans[$last])>0) {
        arsort($trans[$last]);
        $candidate = array_keys($trans[$last])[0];
        $succ_count = reset($trans[$last]);
        $total_succ = array_sum($trans[$last]);
        $conf = min(0.95, 0.2 + ($succ_count / $total_succ) * 0.8); // scale to 0.2..0.95
        return [
            'number' => (int)$candidate,
            'bigsmall' => ((int)$candidate >= 5 ? 'Big' : 'Small'),
            'confidence' => round($conf, 3),
            'explain' => "Markov: last={$last}, next_most={$candidate} ({$succ_count}/{$total_succ})"
        ];
    }

    // else fallback: pick most common with probability 70%, else weighted random by frequency
    if (mt_rand(1,100) <= 70) {
        $conf = min(0.9, 0.15 + ($most_common_count / max(1,$len)) * 0.85);
        return [
            'number' => (int)$most_common,
            'bigsmall' => ((int)$most_common >= 5 ? 'Big' : 'Small'),
            'confidence' => round($conf,3),
            'explain' => "Fallback: most common ({$most_common_count}/{$len})"
        ];
    } else {
        // weighted random
        $pool = [];
        foreach ($freq as $k=>$v) {
            for ($i=0;$i<$v;$i++) $pool[] = (int)$k;
        }
        if (count($pool)==0) {
            $choice = random_int(0,9);
        } else {
            $choice = $pool[array_rand($pool)];
        }
        $conf = round(min(0.85, 0.1 + ($freq[$choice] ?? 1)/ max(1,$len) * 0.8),3);
        return [
            'number' => (int)$choice,
            'bigsmall' => ($choice>=5?'Big':'Small'),
            'confidence' => $conf,
            'explain' => "Weighted-random fallback"
        ];
    }
}

// -------- CLI tick function: compute & (optionally) broadcast ----------
function tick_and_send($mode) {
    global $CHAT_ID;
    $history = load_history($mode);
    $prediction = predict_from_history($history);
    // period label - use utc timestamp string
    $periodLabel = date('YmdHis');
    $text = "*Prediction* — mode: {$mode}\n";
    $text .= "Period: `{$periodLabel}`\n";
    $text .= "Number: *{$prediction['number']}*  ({$prediction['bigsmall']})\n";
    $text .= "Confidence: *" . (round($prediction['confidence']*100,1)) . "%*\n";
    $text .= "_Explain_: {$prediction['explain']}\n\n";
    $text .= "_Note: statistical prediction — not guaranteed._";
    // auto-send only if CHAT_ID configured
    if (!empty($CHAT_ID)) {
        $res = telegram_send($text, $CHAT_ID);
        return ['ok'=>true,'sent'=>$res,'payload'=>$prediction];
    } else {
        return ['ok'=>false,'error'=>'CHAT_ID not configured','payload'=>$prediction,'message'=>$text];
    }
}

// -------- Webhook handler for Telegram commands ----------
function handle_webhook() {
    $input = file_get_contents("php://input");
    if (!$input) { http_response_code(200); echo 'ok'; return; }
    $data = json_decode($input, true);
    if (!$data) { http_response_code(200); echo 'ok'; return; }

    // basic parsing
    $message = $data['message'] ?? $data['edited_message'] ?? null;
    if (!$message) { http_response_code(200); echo 'ok'; return; }
    $chat_id = $message['chat']['id'];
    $text = trim($message['text'] ?? '');

    if (!$text) {
        http_response_code(200); echo 'ok'; return;
    }

    $parts = preg_split('/\s+/', $text);
    $cmd = strtolower($parts[0]);

    // Commands:
    // /start
    // /predict [30|60|180]
    // /report <mode> <number>
    // /history [mode]
    // /help
    if ($cmd === '/start' || $cmd === '/help') {
        $reply = "🤖 Prediction Bot\nCommands:\n/predict [30|60|180]\n/report <mode> <number>   (e.g. /report 60 7)\n/history [mode]\n\nNote: Add actual results via /report to improve predictions.";
        telegram_send_reply($reply, $chat_id);
        http_response_code(200); echo 'ok'; return;
    } elseif ($cmd === '/predict') {
        $mode = $parts[1] ?? '60';
        $history = load_history($mode);
        $pred = predict_from_history($history);
        $periodLabel = date('YmdHis');
        $txt = "*Prediction* — mode: {$mode}\nPeriod: `{$periodLabel}`\nNumber: *{$pred['number']}* ({$pred['bigsmall']})\nConfidence: *".(round($pred['confidence']*100,1))."%*\nExplain: {$pred['explain']}";
        telegram_send_reply($txt, $chat_id);
        http_response_code(200); echo 'ok'; return;
    } elseif ($cmd === '/report') {
        // allow /report <mode> <number>  OR /report <number> (default 60)
        if (count($parts) == 2) {
            $mode = '60';
            $number = (int)$parts[1];
        } else {
            $mode = $parts[1];
            $number = (int)$parts[2];
        }
        if ($number < 0 || $number > 9) {
            telegram_send_reply("Number must be 0-9.", $chat_id);
            http_response_code(200); echo 'ok'; return;
        }
        // period auto as YmdHis
        $period = date('YmdHis');
        append_result($mode, $period, $number);
        telegram_send_reply("Saved: mode {$mode} period {$period} => {$number}", $chat_id);
        http_response_code(200); echo 'ok'; return;
    } elseif ($cmd === '/history') {
        $mode = $parts[1] ?? '60';
        $h = load_history($mode);
        if (empty($h)) {
            telegram_send_reply("No history for mode {$mode}", $chat_id);
        } else {
            $lines = [];
            $last = array_slice($h, -10);
            foreach ($last as $row) {
                $lines[] = "{$row['period']} => {$row['number']}";
            }
            telegram_send_reply("Last " . count($last) . " results for {$mode}:\n" . implode("\n", $lines), $chat_id);
        }
        http_response_code(200); echo 'ok'; return;
    } else {
        // unknown - ignore
        http_response_code(200); echo 'ok'; return;
    }
}

// helper to reply (uses parse_mode Markdown)
function telegram_send_reply($text, $chat_id) {
    global $BOT_TOKEN;
    if (!$BOT_TOKEN) return;
    $url = "https://api.telegram.org/bot{$BOT_TOKEN}/sendMessage";
    $data = ['chat_id'=>$chat_id,'text'=>$text,'parse_mode'=>'Markdown'];
    http_post_json($url, $data);
}

// -------- CLI runner (scheduling) ----------
function run_loop() {
    global $INTERVALS;
    $parts = array_filter(array_map('trim', explode(',', $INTERVALS)));
    $intervals = array_map('intval', $parts);
    if (empty($intervals)) $intervals = [30,60,180];

    // initialize next send times
    $next = [];
    $now = time();
    foreach ($intervals as $iv) {
        $next[$iv] = $now + $iv;
    }

    echo "Starting loop for intervals: " . implode(",", $intervals) . " (DATA_DIR=" . getenv('DATA_DIR') . ")\n";
    while (true) {
        $now = time();
        foreach ($intervals as $iv) {
            if ($now >= $next[$iv]) {
                echo "[".date('Y-m-d H:i:s')."] Sending prediction for {$iv}s\n";
                $mode = (string)$iv;
                $res = tick_and_send($mode);
                // optional: log to file
                $log = "[".date('Y-m-d H:i:s')."] mode={$mode} res=" . json_encode($res) . PHP_EOL;
                file_put_contents(rtrim(getenv('DATA_DIR')?:__DIR__.'/data','/')."/bot.log", $log, FILE_APPEND);
                $next[$iv] += $iv;
            }
        }
        sleep(1);
    }
}

// CLI quick tick
$argvMode = $argv[1] ?? null;
if (php_sapi_name() === 'cli') {
    if ($argvMode === 'loop') {
        // check BOT_TOKEN & CHAT_ID but allow running even if CHAT_ID empty (just won't auto-send)
        run_loop();
        exit;
    } elseif ($argvMode === 'tick') {
        $mode = $argv[2] ?? '60';
        $r = tick_and_send($mode);
        echo json_encode($r, JSON_PRETTY_PRINT) . PHP_EOL;
        exit;
    } elseif ($argvMode === 'predict') {
        // local predict only and print
        $mode = $argv[2] ?? '60';
        $history = load_history($mode);
        $p = predict_from_history($history);
        echo "Predict for mode {$mode}: {$p['number']} ({$p['bigsmall']}) conf=" . ($p['confidence']*100) . "% explain: {$p['explain']}\n";
        exit;
    } elseif ($argvMode === 'report') {
        // php prediction_bot.php report 60 7
        $m = $argv[2] ?? '60';
        $num = isset($argv[3]) ? intval($argv[3]) : null;
        if ($num === null) { echo "Usage: php prediction_bot.php report <mode> <number>\n"; exit; }
        append_result($m, date('YmdHis'), $num);
        echo "Saved {$num} into mode {$m}\n";
        exit;
    } else {
        // no arg: show help
        echo "prediction_bot.php - CLI usage:\n";
        echo "  php prediction_bot.php loop         # run scheduler loop (background worker)\n";
        echo "  php prediction_bot.php tick 60      # send one prediction for mode 60\n";
        echo "  php prediction_bot.php predict 60   # show prediction locally\n";
        echo "  php prediction_bot.php report 60 7  # add a result\n";
        exit;
    }
}

// If not CLI: assume webhook call from Telegram
handle_webhook();
http_response_code(200);
echo 'ok';