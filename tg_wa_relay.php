<?php
/**
 * tg_wa_relay.php : Relay Telegram → WhatsApp untuk Auto Report HRIS. Dijalankan di PC tempat WA Gateway (IMS) berjalan.
 *
 * HRIS (hosting) mengirim report ke Telegram dan menyematkan (pin) pesannya. Pesan itu membawa
 * tujuan WhatsApp & nomor tag dalam tautan tak terlihat. Skrip ini membaca pesan tersemat lewat
 * getChat (token bot yang sama), meneruskan teksnya ke WA Gateway lokal, lalu menyunting pesan Telegram
 * dengan tanda "✅ Diteruskan ke WhatsApp" (atau "⚠️ Gagal ...") yang dibaca balik oleh HRIS.
 * Semua pengaturan (aktif, tujuan WA, jam kirim) tetap di HRIS → Auto Report (super admin).
 *
 * Pemakaian (PHP CLI, mis. C:\xampp\php\php.exe):
 *   php tg_wa_relay.php          jalan ±1 menit, cek tiap 5 detik (Task Scheduler tiap 1 menit)
 *   php tg_wa_relay.php loop     jalan terus (mis. dijalankan saat login Windows)
 *   php tg_wa_relay.php grup     tampilkan daftar grup WhatsApp nomor bot (untuk diisi di HRIS)
 *
 * Konfigurasi: database/tg_wa_relay.json (dibuat otomatis, tidak di-commit):
 *   {"bot_token": "...", "chat_id": "...", "gateway_url": "http://127.0.0.1:3311", "gateway_key": ""}
 *   bot_token & chat_id = sama dengan Chat ID PERTAMA di HRIS. gateway_key kosong = dibaca dari
 *   ../packstock/config/wa_gateway.json.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

const RL_CONFIG = __DIR__ . '/database/tg_wa_relay.json';   // folder database/ diblokir dari web
const RL_STATE = __DIR__ . '/database/tg_wa_relay.state.json';
const RL_LOCK = __DIR__ . '/database/tg_wa_relay.lock';
defined('RL_TG_API') || define('RL_TG_API', getenv('RL_TG_API') ?: 'https://api.telegram.org');
const RL_MARK = 'https://example.com/hris-relay?d=';
const RL_OK = '✅ Diteruskan ke WhatsApp';
const RL_FAIL = '⚠️ Gagal diteruskan ke WhatsApp';
const RL_MAX_COBA = 12;   // ±1 menit percobaan sebelum ditandai gagal (HRIS lalu mengirim ulang)

date_default_timezone_set('Asia/Jakarta');

function rl_log(string $m): void { echo date('Y-m-d H:i:s') . ' ' . $m . PHP_EOL; }

function rl_config(): array {
    if (!is_file(RL_CONFIG)) {
        file_put_contents(RL_CONFIG, json_encode(['bot_token' => '', 'chat_id' => '', 'gateway_url' => 'http://127.0.0.1:3311', 'gateway_key' => ''], JSON_PRETTY_PRINT));
        rl_log('Isi ' . RL_CONFIG . ' (bot_token & chat_id) lalu jalankan lagi.');
        exit(1);
    }
    $c = json_decode((string)file_get_contents(RL_CONFIG), true) ?: [];
    $c['gateway_url'] = rtrim((string)($c['gateway_url'] ?? '') ?: 'http://127.0.0.1:3311', '/');
    if (empty($c['gateway_key'])) {
        $g = json_decode((string)@file_get_contents(__DIR__ . '/../packstock/config/wa_gateway.json'), true) ?: [];
        $c['gateway_key'] = (string)($g['secret'] ?? '');
        if (!empty($g['port']) && empty(json_decode((string)file_get_contents(RL_CONFIG), true)['gateway_url'])) $c['gateway_url'] = 'http://127.0.0.1:' . (int)$g['port'];
    }
    if (empty($c['bot_token']) || empty($c['chat_id'])) { rl_log('bot_token / chat_id di ' . RL_CONFIG . ' belum diisi.'); exit(1); }
    if ($c['gateway_key'] === '') { rl_log('Kunci WA Gateway tidak ditemukan; isi gateway_key.'); exit(1); }
    return $c;
}

function rl_http(string $method, string $url, ?array $json, array $headers = [], int $timeout = 30): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => array_merge($headers, ['Content-Type: application/json']),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => $timeout,
    ]);
    if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
    $out = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) return ['ok' => false, 'success' => false, 'description' => $err, 'message' => $err ?: 'tidak tersambung'];
    return json_decode((string)$out, true) ?: ['ok' => false, 'success' => false, 'description' => mb_substr((string)$out, 0, 200)];
}

function rl_tg(array $c, string $method, array $p): array {
    return rl_http('POST', RL_TG_API . "/bot{$c['bot_token']}/$method", $p);
}

function rl_gw(array $c, string $method, string $path, ?array $body = null, int $timeout = 180): array {
    return rl_http($method, $c['gateway_url'] . $path, $body, ['X-Gateway-Key: ' . $c['gateway_key']], $timeout);
}

function rl_state(): array { return json_decode((string)@file_get_contents(RL_STATE), true) ?: ['done' => [], 'coba' => []]; }
function rl_save(array $s): void {
    $s['done'] = array_slice($s['done'], -200, null, true);
    file_put_contents(RL_STATE, json_encode($s));
}

/** Satu pengecekan pesan tersemat. */
function rl_tick(array $c): void {
    $r = rl_tg($c, 'getChat', ['chat_id' => $c['chat_id']]);
    if (empty($r['ok'])) { rl_log('getChat gagal: ' . ($r['description'] ?? '?')); return; }
    $pm = $r['result']['pinned_message'] ?? null;
    if (!$pm) return;
    $id = (int)$pm['message_id'];
    $text = (string)($pm['text'] ?? '');
    $data = null;
    foreach ($pm['entities'] ?? [] as $e) {
        if (($e['type'] ?? '') === 'text_link' && str_starts_with((string)$e['url'], RL_MARK)) {
            $d = substr((string)$e['url'], strlen(RL_MARK));
            $data = json_decode((string)base64_decode(strtr($d, '-_', '+/')), true);
        }
    }
    $st = rl_state();
    if (!is_array($data) || isset($st['done'][$id]) || str_contains($text, RL_OK) || str_contains($text, RL_FAIL)) return;

    $body = rtrim(str_replace(["\u{200B}", "\u{2060}"], '', $text));
    $mentions = array_values(array_filter(array_map(fn($n) => preg_replace('/\D/', '', (string)$n), $data['m'] ?? [])));
    $done = $st['coba'][$id]['ok'] ?? [];
    $errors = [];
    foreach ((array)($data['to'] ?? []) as $to) {
        $to = (string)$to;
        if (in_array($to, $done, true)) continue;
        $jid = str_contains($to, '@') ? $to : (str_starts_with($d = preg_replace('/\D/', '', $to), '0') ? '62' . substr($d, 1) : $d);
        $g = rl_gw($c, 'POST', '/send', ['to' => $jid, 'text' => $body, 'mentions' => $mentions]);
        if (!empty($g['success'])) $done[] = $to; else $errors[] = $to . ': ' . ($g['message'] ?? 'gagal');
    }
    $coba = (int)($st['coba'][$id]['n'] ?? 0) + 1;
    $st['coba'][$id] = ['n' => $coba, 'ok' => $done];

    if (!$errors || $coba >= RL_MAX_COBA) {
        $mark = !$errors ? RL_OK . ' ' . date('H:i') . ' (' . count($done) . ' tujuan)' : RL_FAIL . ': ' . mb_substr(implode('; ', $errors), 0, 300);
        $e = rl_tg($c, 'editMessageText', ['chat_id' => $c['chat_id'], 'message_id' => $id, 'text' => mb_substr($body, 0, 3900) . "\n\n" . $mark,
            'disable_web_page_preview' => true]);
        if (empty($e['ok'])) rl_log('Gagal menandai pesan: ' . ($e['description'] ?? '?'));
        $st['done'][$id] = date('Y-m-d H:i:s');
        unset($st['coba'][$id]);
        rl_log(($data['k'] ?? "#$id") . ' → ' . $mark);
    } else {
        rl_log(($data['k'] ?? "#$id") . " percobaan $coba gagal: " . implode('; ', $errors));
    }
    rl_save($st);
}

$c = rl_config();
if (($argv[1] ?? '') === 'grup') {
    $g = rl_gw($c, 'GET', '/groups', null, 30);
    if (empty($g['success'])) { rl_log('Gagal: ' . ($g['message'] ?? '?')); exit(1); }
    foreach ($g['data'] ?? [] as $x) echo str_pad($x['id'], 32) . ' ' . $x['subject'] . PHP_EOL;
    exit(0);
}

$fp = fopen(RL_LOCK, 'c');
if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) exit(0);   // relay lain masih berjalan
$loop = ($argv[1] ?? '') === 'loop';
$until = time() + 55;
do {
    try { rl_tick($c); } catch (Throwable $e) { rl_log('Error: ' . $e->getMessage()); }
    sleep(5);
} while ($loop || time() < $until);
