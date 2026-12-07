<?php
/**
 * auto_report.php : Auto Report Request MPP & Realisasi (yang sudah hadir) ke Telegram, lalu diteruskan ke WhatsApp.
 *
 * Jadwal kirim mengikuti jam di Pengaturan → Shift & jam kirim WA:
 *   - "Kirim request"   → report Request MPP
 *   - "Kirim realisasi" → report Realisasi (karyawan yang sudah hadir di Absensi)
 * Gagal kirim dicoba ulang tiap menit sampai AR_WINDOW_MENIT setelah jam kirim.
 *
 * Dua cara meneruskan ke WhatsApp (pesan selalu ke Telegram dulu):
 *   - relay    : HRIS di hosting. Pesan Telegram disematkan (pin) dan membawa data tujuan WA tersembunyi.
 *                tg_wa_relay.php di PC WA Gateway membaca pesan tersemat itu, meneruskan ke WhatsApp,
 *                lalu menambahkan tanda "✅ Diteruskan ke WhatsApp" yang dibaca balik oleh HRIS.
 *   - langsung : HRIS jalan di PC yang sama dengan WA Gateway; HRIS memanggil gateway sendiri.
 *
 * Pengaturan & tombol kirim hanya untuk super admin.
 *
 * Penjadwal: Task Scheduler / cron tiap 1 menit menjalankan  php auto_report.php
 * Tanpa itu (mis. hosting gratis), pengecekan ikut berjalan saat aplikasi sedang dipakai (paling cepat tiap 1 menit).
 */

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

defined('AR_TG_API') || define('AR_TG_API', 'https://api.telegram.org');
const AR_WINDOW_MENIT = 60;           // batas coba ulang setelah jam kirim
const AR_RELAY_TUNGGU = 180;          // detik menunggu relay PC sebelum report berikutnya disematkan
const AR_GATEWAY_DEFAULT = 'http://127.0.0.1:3312';   // WA Gateway HRIS (IMS memakai 3311)
const AR_LOCK_FILE = __DIR__ . '/database/auto_report.lock';
// Data relay disisipkan sebagai tautan tak terlihat (domain contoh resmi, tidak pernah dibuka)
const AR_RELAY_URL = 'https://example.com/hris-relay?d=';
const AR_RELAY_OK = '✅ Diteruskan ke WhatsApp';
const AR_RELAY_FAIL = '⚠️ Gagal diteruskan ke WhatsApp';

/* ------------------------------ pengaturan ------------------------------ */

function ar_lines($v): array {
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string)$v)))));
}

function auto_report_cfg(): array {
    $s = settings_();
    return [
        'aktif'    => ($s['ar_aktif'] ?? '0') === '1',
        'req'      => ($s['ar_req'] ?? '1') === '1',
        'real'     => ($s['ar_real'] ?? '1') === '1',
        'tgAktif'  => ($s['ar_tg_aktif'] ?? '1') === '1',
        'tgToken'  => trim((string)($s['ar_tg_token'] ?? '')),
        'tgChatAll' => ar_lines($s['ar_tg_chat'] ?? ''),
        // Chat tujuan yang dipakai kirim: kosong bila Telegram dimatikan
        'tgChats'  => ($s['ar_tg_aktif'] ?? '1') === '1' ? ar_lines($s['ar_tg_chat'] ?? '') : [],
        'waAktif'  => ($s['ar_wa_aktif'] ?? '1') === '1',
        'waMode'   => ($s['ar_wa_mode'] ?? 'relay') === 'langsung' ? 'langsung' : 'relay',
        'waUrl'    => rtrim(trim((string)($s['ar_wa_url'] ?? '')) ?: AR_GATEWAY_DEFAULT, '/'),
        'waKey'    => trim((string)($s['ar_wa_key'] ?? '')),
        'waTarget' => ar_lines($s['ar_wa_target'] ?? ''),
        'waPhone'  => trim((string)($s['ar_wa_phone'] ?? '')),
        'waCc'     => array_values(array_filter(array_map('norm_hp', ar_lines($s['ar_wa_cc'] ?? '')), fn($n) => strlen($n) >= 10)),
        'waCcRaw'  => ar_lines($s['ar_wa_cc'] ?? ''),
        'botName'  => trim((string)($s['ar_wa_bot_name'] ?? '')),
        'botOn'    => ($s['ar_wa_bot_on'] ?? '0') === '1',
        'pins'     => json_decode((string)($s['ar_tg_pins'] ?? ''), true) ?: [],
        'cronAt'   => (int)($s['ar_cron_at'] ?? 0),
        'tickAt'   => (int)($s['ar_tick_at'] ?? 0),
    ];
}

/** Rahasia tidak pernah dikirim utuh ke browser. */
function ar_mask(string $v): string {
    return $v === '' ? '' : '••••••' . substr($v, -4);
}

function auto_report_get(array $u): array {
    require_super($u);
    $c = auto_report_cfg();
    $jadwal = [];
    foreach (shifts_() as $sh) {
        $jadwal[] = ['kode' => $sh['kode'], 'nama' => $sh['nama'], 'mulai' => $sh['mulai'], 'selesai' => $sh['selesai'],
            'kirimReq' => $sh['kirimReq'], 'kirim' => $sh['kirim']];
    }
    return [
        'aktif'      => $c['aktif'],
        'req'        => $c['req'],
        'real'       => $c['real'],
        'tgAktif'    => $c['tgAktif'],
        'tgToken'    => $c['tgToken'],
        'tgTokenAda' => $c['tgToken'] !== '',
        'tgChat'     => implode("\n", $c['tgChatAll']),
        'waPhone'    => $c['waPhone'],
        'waCc'       => implode("\n", $c['waCcRaw']),
        'botName'    => $c['botName'],
        'botOn'      => $c['botOn'],
        'waAktif'    => $c['waAktif'],
        'waMode'     => $c['waMode'],
        'waUrl'      => $c['waUrl'],
        'waKey'      => ar_mask($c['waKey']),
        'waKeyAda'   => $c['waKey'] !== '',
        'waKeyLokal' => ar_local_gateway_key() !== null,
        'waTarget'   => implode("\n", $c['waTarget']),
        'cronAt'     => $c['cronAt'] ? date('Y-m-d H:i:s', $c['cronAt']) : '',
        'cronOn'     => $c['cronAt'] > 0 && time() - $c['cronAt'] < 180,
        'jadwal'     => $jadwal,
        'log'        => db_all("SELECT * FROM log_auto_report ORDER BY updated_at DESC, id DESC LIMIT 30"),
        'phpCmd'     => '"' . PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php') . '" "' . __FILE__ . '"',
    ];
}

function auto_report_save(array $p, array $u): array {
    require_super($u);
    $v = [
        'ar_aktif'     => !empty($p['aktif']) ? '1' : '0',
        'ar_req'       => !empty($p['req']) ? '1' : '0',
        'ar_real'      => !empty($p['real']) ? '1' : '0',
        'ar_wa_aktif'  => !empty($p['waAktif']) ? '1' : '0',
        'ar_wa_mode'   => ($p['waMode'] ?? 'relay') === 'langsung' ? 'langsung' : 'relay',
        'ar_tg_chat'   => mb_substr(trim((string)($p['tgChat'] ?? '')), 0, 1000),
        'ar_wa_target' => mb_substr(trim((string)($p['waTarget'] ?? '')), 0, 2000),
        'ar_tg_aktif'  => !empty($p['tgAktif']) ? '1' : '0',
        'ar_wa_phone'  => mb_substr(preg_replace('/[^\d+]/', '', (string)($p['waPhone'] ?? '')), 0, 20),
        'ar_wa_cc'     => mb_substr(trim((string)($p['waCc'] ?? '')), 0, 1000),
        'ar_wa_bot_name' => mb_substr(trim((string)($p['botName'] ?? '')), 0, 25),
        'ar_wa_bot_on' => !empty($p['botOn']) ? '1' : '0',
    ];
    $old = auto_report_cfg();
    $url = trim((string)($p['waUrl'] ?? ''));
    if ($url !== '' && !preg_match('#^https?://[^\s]+$#i', $url)) throw new InvalidArgumentException('URL WA Gateway tidak valid.');
    $v['ar_wa_url'] = $url;
    $tok = trim((string)($p['tgToken'] ?? ''));
    if ($tok !== '' && $tok !== $old['tgToken']) {
        if (!preg_match('/^\d{5,}:[A-Za-z0-9_-]{20,}$/', $tok)) throw new InvalidArgumentException('Format Token Bot Telegram tidak valid (contoh 123456789:AAH...).');
        $v['ar_tg_token'] = $tok;
    }
    $key = trim((string)($p['waKey'] ?? ''));
    if ($key !== '') $v['ar_wa_key'] = $key;
    if (!empty($p['waKeyLokal'])) {
        $lk = ar_local_gateway_key();
        if ($lk === null) throw new RuntimeException('Kunci WA Gateway lokal tidak ditemukan di PC ini.');
        $v['ar_wa_key'] = $lk['secret'];
        $v['ar_wa_url'] = 'http://127.0.0.1:' . $lk['port'];
    }
    foreach (ar_lines($v['ar_tg_chat']) as $c) {
        if (!preg_match('/^(-?\d{5,}|@[A-Za-z0-9_]{5,})$/', $c)) throw new InvalidArgumentException("Chat ID Telegram \"$c\" tidak valid.");
    }
    if ($tok === '' && isset($p['tgToken'])) $v['ar_tg_token'] = '';   // kolom token dikosongkan = hapus
    if ($v['ar_aktif'] === '1') {
        $tgOn = $v['ar_tg_aktif'] === '1';
        $tokAda = ($v['ar_tg_token'] ?? $old['tgToken']) !== '';
        if ($tgOn && (!$tokAda || !ar_lines($v['ar_tg_chat']))) throw new InvalidArgumentException('Isi Token Bot & Chat ID Telegram, atau matikan Telegram.');
        if (!$tgOn && $v['ar_wa_aktif'] !== '1') throw new InvalidArgumentException('Telegram & WhatsApp dua-duanya nonaktif.');
        if (!$tgOn && $v['ar_wa_mode'] === 'relay' && $v['ar_wa_aktif'] === '1') throw new InvalidArgumentException('Mode relay meneruskan dari Telegram: aktifkan Telegram, atau pilih mode Langsung.');
        if ($v['ar_wa_aktif'] === '1' && !ar_lines($v['ar_wa_target'])) throw new InvalidArgumentException('Isi Grup / tujuan WhatsApp, atau matikan WhatsApp.');
    }
    set_settings($v);
    // Nama Bot WA: dipasang di WA Gateway (berlaku untuk nomor bot yang sama dengan IMS)
    $note = '';
    $botChanged = $v['ar_wa_bot_on'] !== ($old['botOn'] ? '1' : '0') || ($v['ar_wa_bot_on'] === '1' && $v['ar_wa_bot_name'] !== $old['botName']);
    if ($botChanged && ($e = ar_apply_bot_name(auto_report_cfg())) !== null) $note = 'Nama Bot belum terpasang: ' . $e;
    audit_log($u['username'], 'AUTO_REPORT', ($v['ar_aktif'] === '1' ? 'Aktif' : 'Nonaktif') . ' · TG ' . ($v['ar_tg_aktif'] === '1' ? 'on' : 'off') . ' · WA ' . ($v['ar_wa_aktif'] === '1' ? $v['ar_wa_mode'] : 'off'));
    return auto_report_get($u) + ['note' => $note];
}

/**
 * Kunci WA Gateway HRIS di PC ini (wa-gateway/, nomor bot HRIS sendiri, terpisah dari IMS),
 * dibaca dari config/wa_gateway.json agar tidak perlu disalin manual.
 */
function ar_local_gateway_key(): ?array {
    $f = __DIR__ . '/config/wa_gateway.json';
    if (!is_file($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) && !empty($j['secret']) ? ['secret' => (string)$j['secret'], 'port' => (int)($j['port'] ?? 3311)] : null;
}

/* ------------------------------ HTTP ------------------------------ */

/** @return array{0:int,1:string,2:string} [kode HTTP, body, error] */
function ar_http(string $method, string $url, ?array $json = null, array $headers = [], int $timeout = 30): array {
    $headers[] = 'Content-Type: application/json';
    $body = $json === null ? null : json_encode($json, JSON_UNESCAPED_UNICODE);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$code, $out === false ? '' : (string)$out, $out === false ? ($err ?: 'tidak tersambung') : ''];
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '',
        'timeout' => $timeout, 'ignore_errors' => true]]);
    $out = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
    return [$code, $out === false ? '' : (string)$out, $out === false ? 'tidak tersambung' : ''];
}

/** Panggil Bot API Telegram. @return array{0:?array,1:?string} [result, error] */
function ar_tg(string $token, string $method, array $params): array {
    [, $out, $err] = ar_http('POST', AR_TG_API . "/bot{$token}/{$method}", $params);
    if ($err !== '') return [null, 'Telegram: ' . $err];
    $j = json_decode($out, true);
    if (!empty($j['ok'])) return [is_array($j['result'] ?? null) ? $j['result'] : ['ok' => true], null];
    return [null, 'Telegram: ' . (string)($j['description'] ?? mb_substr($out, 0, 200))];
}

/**
 * Kirim teks ke satu chat Telegram. $relay = data tujuan WA yang disisipkan sebagai tautan tak terlihat.
 * @return array{0:?int,1:?string} [message_id, error]
 */
function ar_tg_send(string $token, string $chat, string $text, ?array $relay = null): array {
    $p = ['chat_id' => $chat, 'disable_web_page_preview' => true];
    if ($relay !== null) {
        $d = rtrim(strtr(base64_encode(json_encode($relay, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $p['parse_mode'] = 'HTML';
        $p['text'] = htmlspecialchars(mb_substr($text, 0, 3500), ENT_NOQUOTES, 'UTF-8') . '<a href="' . AR_RELAY_URL . $d . '">&#8203;</a>';
    } else {
        $p['text'] = mb_substr($text, 0, 4096);
    }
    [$r, $e] = ar_tg($token, 'sendMessage', $p);
    return [$r ? (int)($r['message_id'] ?? 0) : null, $e];
}

/** Sematkan pesan report (tanpa notifikasi) dan lepas sematan report sebelumnya. */
function ar_tg_pin(array $c, string $chat, int $msgId): ?string {
    $old = (int)($c['pins'][$chat] ?? 0);
    if ($old && $old !== $msgId) ar_tg($c['tgToken'], 'unpinChatMessage', ['chat_id' => $chat, 'message_id' => $old]);
    [, $e] = ar_tg($c['tgToken'], 'pinChatMessage', ['chat_id' => $chat, 'message_id' => $msgId, 'disable_notification' => true]);
    if ($e !== null) return $e . ' (jadikan bot admin dengan izin "Sematkan pesan")';
    $pins = auto_report_cfg()['pins'];
    $pins[$chat] = $msgId;
    set_settings(['ar_tg_pins' => json_encode($pins)]);
    return null;
}

function ar_wa_call(array $c, string $method, string $path, ?array $body = null, int $timeout = 30): array {
    [, $out, $err] = ar_http($method, $c['waUrl'] . $path, $body, ['X-Gateway-Key: ' . $c['waKey']], $timeout);
    if ($err !== '') return ['success' => false, 'message' => 'WA Gateway tidak berjalan (' . $err . ').'];
    $j = json_decode($out, true);
    return is_array($j) ? $j : ['success' => false, 'message' => mb_substr($out, 0, 200)];
}

/** Kirim teks ke WhatsApp (ID grup ...@g.us atau nomor). null = berhasil. */
function ar_wa_send(array $c, string $target, string $text, array $mentions, bool $mentionAll = false): ?string {
    $to = str_contains($target, '@') ? $target : norm_hp($target);
    $body = ['to' => $to, 'text' => $text, 'mentions' => $mentions];
    if ($mentionAll) $body['mentionAll'] = true;   // tag semua anggota grup
    $r = ar_wa_call($c, 'POST', '/send', $body, 180);
    return !empty($r['success']) ? null : 'WhatsApp: ' . (string)($r['message'] ?? 'gagal');
}

/* ------------------------------ isi report ------------------------------ */

/**
 * Teks untuk Telegram: sama dengan pesan WhatsApp tetapi TANPA mention kontak (seperti bot IMS).
 * Placeholder {pic} {cc} {mention} dikosongkan, lalu sisa sapaan / baris "Cc :" yang jadi kosong dirapikan.
 */
function ar_tg_text(string $tipe, array $st, ?string $tpl = null): string {
    $s = settings_();
    $tpl ??= $tipe === 'REQ' ? ($s['wa_tpl_req'] ?? DEFAULT_TPL_REQ) : ($s['wa_tpl_real'] ?? DEFAULT_TPL_REAL);
    $tpl = str_replace(['{pic}', '{cc}', '{mention}'], '', $tpl);
    $t = order_text($tipe, $st, true, $tpl);
    $t = preg_replace('/^[ 	]*cc[ 	]*:?[ 	]*$/mi', '', $t);      // baris "Cc :" tanpa isi
    $t = preg_replace('/[ ]{2,}/', ' ', $t);                         // spasi ganda bekas placeholder
    $t = preg_replace('/
{3,}/', "

", $t);
    return trim($t);
}

/** Teks tampil (nama), teks WhatsApp (@nomor agar ter-tag) & nomor yang di-tag; null bila belum ada data. */
function ar_build(string $tanggal, string $kode, string $tipe, array $cc = []): ?array {
    $st = order_state_($tanggal, $kode);
    if ($tipe === 'REQ' && !$st['req'] && (int)$st['request'] <= 0) return null;
    if ($tipe === 'REAL' && !$st['realIds'] && (int)$st['request'] <= 0) return null;
    $wa = order_text($tipe, $st, false);
    $tampil = order_text($tipe, $st, true);
    // CC Kirim Otomatis (kartu Akun Bot): nomor yang belum di-tag ditambahkan di baris terakhir
    preg_match_all('/@(\d{10,15})\b/', $wa, $m);
    $extra = array_values(array_diff(array_unique($cc), $m[1]));
    if ($extra) {
        $line = "\n\nCC @" . implode(' @', $extra);
        $wa .= $line;
        $tampil .= $line;
    }
    return ['tampil' => $tampil, 'wa' => $wa, 'tg' => ar_tg_text($tipe, $st), 'mentions' => array_values(array_unique(array_merge($m[1], $extra)))];
}

/* ------------------------------ pengiriman ------------------------------ */

function ar_row(string $tanggal, string $kode, string $tipe): ?array {
    return db_row("SELECT * FROM log_auto_report WHERE tanggal = ? AND shift = ? AND tipe = ?", [$tanggal, $kode, $tipe]);
}

/** Mode relay: baca pesan tersemat di chat relay; tanda dari relay PC menentukan status WhatsApp. */
function ar_check_relay(array $c, array $row): array {
    $chat = $c['tgChats'][0] ?? '';
    $msgId = (int)((json_decode((string)$row['tg_ok'], true) ?: [])[$chat] ?? 0);
    if ($chat === '' || !$msgId || $c['tgToken'] === '') return $row;
    [$r] = ar_tg($c['tgToken'], 'getChat', ['chat_id' => $chat]);
    $pm = $r['pinned_message'] ?? null;
    if (!$pm || (int)($pm['message_id'] ?? 0) !== $msgId) return $row;
    $text = (string)($pm['text'] ?? '');
    $now = date('Y-m-d H:i:s');
    if (str_contains($text, AR_RELAY_OK)) {
        db_update('log_auto_report', ['status' => 'OK', 'wa_at' => $now, 'updated_at' => $now,
            'detail' => 'Telegram → diteruskan ke WhatsApp oleh relay PC'], 'id = ?', [$row['id']]);
        log_wa_entry($row['tanggal'], $row['shift'], 'AUTO REPORT ' . ($row['tipe'] === 'REQ' ? 'REQUEST' : 'REALISASI'), 'Terkirim: Telegram → WhatsApp (relay)', 'auto');
    } elseif (str_contains($text, AR_RELAY_FAIL)) {
        $why = trim(mb_substr($text, mb_strpos($text, AR_RELAY_FAIL)), " \n");
        // Gagal di relay: kirim ulang dari awal pada pengecekan berikutnya (masih dalam batas waktu)
        db_update('log_auto_report', ['status' => 'GAGAL', 'tg_ok' => '{}', 'updated_at' => $now, 'detail' => mb_substr($why, 0, 500)], 'id = ?', [$row['id']]);
    }
    return ar_row($row['tanggal'], $row['shift'], $row['tipe']);
}

/**
 * Kirim satu report (tanggal, shift, REQ/REAL): Telegram dulu, lalu WhatsApp (relay PC atau langsung).
 * Tujuan yang sudah berhasil tidak dikirim ulang; $force = kirim ulang semuanya (tombol Kirim sekarang).
 * Hasil: baris log + '_sent' (true bila ada pesan Telegram baru terkirim).
 */
function ar_process(array $c, string $tanggal, string $kode, string $tipe, string $via, bool $force = false): array {
    $row = ar_row($tanggal, $kode, $tipe);
    if ($row && !$force && $row['status'] === 'OK') return $row + ['_sent' => false];
    if ($row && !$force && $row['status'] === 'TERUSKAN') return ar_check_relay($c, $row) + ['_sent' => false];

    $now = date('Y-m-d H:i:s');
    $tgMsg = $force || !$row ? [] : (json_decode((string)$row['tg_ok'], true) ?: []);   // chat => message_id
    $waDone = $force || !$row ? [] : (json_decode((string)$row['wa_ok'], true) ?: []);
    if (isset($tgMsg[0])) $tgMsg = [];   // format lama (daftar), bukan chat => message_id
    $data = ['via' => $via, 'updated_at' => $now, 'percobaan' => (int)($row['percobaan'] ?? 0) + 1];
    $relay = $c['waAktif'] && $c['waMode'] === 'relay';
    $sent = false;

    $msg = ar_build($tanggal, $kode, $tipe, $c['waAktif'] ? $c['waCc'] : []);
    $errors = [];
    if ($msg === null) {
        $data['status'] = 'KOSONG';
        $data['detail'] = $tipe === 'REQ' ? 'Belum ada Request MPP untuk shift ini.' : 'Belum ada karyawan yang hadir / request untuk shift ini.';
    } elseif ($c['tgChats'] && $c['tgToken'] === '') {
        $data['status'] = 'GAGAL';
        $data['detail'] = 'Token Bot Telegram belum diisi.';
    } elseif (!$c['tgChats'] && ($relay || !$c['waAktif'])) {
        $data['status'] = 'GAGAL';
        $data['detail'] = $relay ? 'Mode relay butuh Telegram aktif (Token Bot & Chat ID).' : 'Telegram & WhatsApp nonaktif.';
    } else {
        // Pesan yang diteruskan ke WA = pesan Telegram yang sama (format @nomor agar ter-tag di WA)
        // Mode relay: relay PC meneruskan teks Telegram ke WA, jadi harus memuat @nomor.
        // Selain itu Telegram tanpa mention kontak (mention hanya di WhatsApp), seperti bot IMS.
        $text = $relay ? $msg['wa'] : $msg['tg'];

        // 1) Telegram. Mode relay: chat pertama membawa data tujuan WA & disematkan untuk relay PC.
        foreach ($c['tgChats'] as $i => $chat) {
            if (!empty($tgMsg[$chat])) continue;
            $payload = $relay && $i === 0 ? ['k' => "$tanggal|$kode|$tipe", 'to' => $c['waTarget'], 'm' => $msg['mentions']] : null;
            [$id, $e] = ar_tg_send($c['tgToken'], $chat, $text, $payload);
            if (!$id) { $errors[] = $e . " ($chat)"; continue; }
            $sent = true;
            if ($payload !== null && ($pe = ar_tg_pin($c, $chat, $id)) !== null) { $errors[] = $pe; continue; }
            $tgMsg[$chat] = $id;
        }
        $tgOk = !array_diff($c['tgChats'], array_keys($tgMsg));
        if ($tgOk && $c['tgChats']) $data['tg_at'] = $row && !$force && !empty($row['tg_at']) ? $row['tg_at'] : $now;

        // 2) WhatsApp: hanya setelah Telegram berhasil
        $waOk = !$c['waAktif'];
        if ($c['waAktif'] && $tgOk && $relay) {
            $data['status'] = 'TERUSKAN';
        } elseif ($c['waAktif'] && $tgOk) {
            if ($c['waKey'] === '' || !$c['waTarget']) {
                $errors[] = 'WhatsApp: kunci gateway / tujuan belum diisi.';
            } else {
                foreach ($c['waTarget'] as $t) {
                    if (in_array($t, $waDone, true)) continue;
                    $e = ar_wa_send($c, $t, $msg['wa'], $msg['mentions']);
                    if ($e === null) $waDone[] = $t; else $errors[] = $e . " ($t)";
                }
                $waOk = !array_diff($c['waTarget'], $waDone);
                if ($waOk) $data['wa_at'] = $now;
            }
        }
        $data['status'] ??= $tgOk && $waOk ? 'OK' : 'GAGAL';
        $data['detail'] = $errors ? mb_substr(implode(' · ', $errors), 0, 1000)
            : ($data['status'] === 'TERUSKAN' ? 'Terkirim ke Telegram, menunggu relay PC meneruskan ke WhatsApp'
                : 'Telegram ' . count($tgMsg) . ' chat' . ($c['waAktif'] ? ' → WhatsApp ' . count($waDone) . ' tujuan' : ''));
    }
    $data['tg_ok'] = json_encode((object)$tgMsg);
    $data['wa_ok'] = json_encode(array_values($waDone));

    if ($row) {
        db_update('log_auto_report', $data, 'id = ?', [$row['id']]);
    } else {
        db_insert('log_auto_report', $data + ['tanggal' => $tanggal, 'shift' => $kode, 'tipe' => $tipe, 'waktu' => $now]);
    }
    if (in_array($data['status'], ['OK', 'GAGAL'], true)) {
        log_wa_entry($tanggal, $kode, 'AUTO REPORT ' . ($tipe === 'REQ' ? 'REQUEST' : 'REALISASI'),
            ($data['status'] === 'OK' ? 'Terkirim: ' : 'Gagal: ') . $data['detail'], $via === 'manual' ? 'super admin' : 'auto');
    }
    return ar_row($tanggal, $kode, $tipe) + ['_sent' => $sent];
}

/**
 * Tanggal shift yang dilaporkan untuk jam kirim pada hari $d.
 * REQ: jam kirim ≥ jam mulai shift → request untuk shift BESOK (aturan di Pengaturan).
 * REAL: shift lewat tengah malam & jam kirim setelah 00:00 → realisasi shift yang mulai KEMARIN.
 */
function ar_shift_date(array $sh, string $tipe, string $d, int $kirimMin): string {
    if ($tipe === 'REQ') return $kirimMin >= $sh['startMin'] ? date('Y-m-d', strtotime($d . ' +1 day')) : $d;
    if ($sh['endMin'] > 1440 && $kirimMin < $sh['startMin'] && $kirimMin <= $sh['endMin'] - 1440) return date('Y-m-d', strtotime($d . ' -1 day'));
    return $d;
}

/** Jalankan pengecekan jadwal: dipanggil Task Scheduler / cron (cli) atau saat aplikasi dipakai (web). */
function auto_report_run(string $via): array {
    $c = auto_report_cfg();
    if ($via === 'cli') set_settings(['ar_cron_at' => (string)time()]);
    if (!$c['aktif']) return ['aktif' => false];

    $fp = @fopen(AR_LOCK_FILE, 'c');
    if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) return ['sibuk' => true];
    $done = [];
    try {
        $relay = $c['waAktif'] && $c['waMode'] === 'relay';
        // Mode relay: relay PC hanya melihat pesan tersemat terakhir, jadi satu report baru per giliran
        if ($relay) {
            $p = db_row("SELECT * FROM log_auto_report WHERE status = 'TERUSKAN' AND updated_at >= ? ORDER BY updated_at DESC",
                [date('Y-m-d H:i:s', time() - AR_RELAY_TUNGGU)]);
            if ($p && (ar_check_relay($c, $p)['status'] ?? '') === 'TERUSKAN') return ['aktif' => true, 'menunggu' => "{$p['tanggal']} {$p['shift']} {$p['tipe']}"];
        }
        $now = time();
        foreach (shifts_() as $sh) {
            foreach (['REQ' => $c['req'] ? $sh['kirimReq'] : '', 'REAL' => $c['real'] ? $sh['kirim'] : ''] as $tipe => $jam) {
                if (!preg_match('/^\d{2}:\d{2}$/', (string)$jam)) continue;
                $kirimMin = time_to_min($jam);
                foreach ([date('Y-m-d', $now), date('Y-m-d', $now - 86400)] as $d) {
                    $due = strtotime("$d $jam:00");
                    if ($now < $due || $now > $due + AR_WINDOW_MENIT * 60) continue;
                    $tgl = ar_shift_date($sh, $tipe, $d, $kirimMin);
                    $r = ar_process($c, $tgl, $sh['kode'], $tipe, $via);
                    $done[] = "$tgl {$sh['kode']} $tipe: " . ($r['status'] ?? '?');
                    if ($relay && !empty($r['_sent'])) return ['aktif' => true, 'diproses' => $done];
                }
            }
        }
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
    return ['aktif' => true, 'diproses' => $done];
}

/** Perlu cek jadwal dari request web? Hanya bila Task Scheduler tidak jalan & belum dicek 1 menit terakhir. */
function auto_report_should_tick(): bool {
    try {
        $c = auto_report_cfg();
        if (!$c['aktif'] || time() - $c['cronAt'] < 180 || time() - $c['tickAt'] < 60) return false;
        set_settings(['ar_tick_at' => (string)time()]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Kirim satu pesan Request (REQ) / Realisasi (REAL) ke grup lewat Akun Bot: Telegram lalu WhatsApp (mode langsung).
 * Caption = $tpl (placeholder sama dengan template di Pengaturan). Semua kontak bernomor
 * (PIC, CC, mention divisi, CC Kirim Otomatis) di-tag; yang tidak disebut di caption ditambahkan di baris CC.
 * @return array{ok:bool,detail:string,tg:int,wa:int}
 */
function ar_bot_notify(string $tanggal, string $kode, string $tipe, string $tpl, bool $mentionAll = false): array {
    $errors = [];
    $done = ['tg' => 0, 'wa' => 0];
    $mentions = [];
    try {
        $c = auto_report_cfg();
        $st = order_state_($tanggal, $kode);
        $wa = order_text($tipe, $st, false, $tpl);
        preg_match_all('/@(\d{10,15})\b/', order_text($tipe, $st, false, '{mention}'), $all);
        preg_match_all('/@(\d{10,15})\b/', $wa, $inText);
        $extra = array_values(array_diff(array_unique(array_merge($all[1], $c['waCc'])), $inText[1]));
        if ($extra) {
            $wa .= "\n\nCC @" . implode(' @', $extra);
        }
        $mentions = array_values(array_unique(array_merge($inText[1], $extra)));

        if ($c['tgChats']) {
            if ($c['tgToken'] === '') $errors[] = 'Token Bot Telegram belum diisi';
            else foreach ($c['tgChats'] as $chat) {
                [$id, $e] = ar_tg_send($c['tgToken'], $chat, ar_tg_text($tipe, $st, $tpl));   // tanpa mention
                if ($id) $done['tg']++; else $errors[] = $e;
            }
        }
        if ($c['waAktif']) {
            if ($c['waMode'] !== 'langsung') $errors[] = 'WhatsApp: mode relay tidak didukung untuk kirim otomatis ini, pakai mode langsung';
            elseif ($c['waKey'] === '' || !$c['waTarget']) $errors[] = 'WhatsApp: kunci gateway / grup tujuan belum diisi (Maintenance → Auto Report)';
            else foreach ($c['waTarget'] as $t) {
                $e = ar_wa_send($c, $t, $wa, $mentions, $mentionAll);
                if ($e === null) $done['wa']++; else $errors[] = $e;
            }
        }
        if (!$done['tg'] && !$done['wa'] && !$errors) $errors[] = 'Telegram & WhatsApp Akun Bot nonaktif';
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
    $ok = !$errors;
    $detail = $ok ? 'Terkirim ke ' . implode(' & ', array_filter([
            $done['wa'] ? 'WhatsApp ' . $done['wa'] . ' grup' : '',
            $done['tg'] ? 'Telegram ' . $done['tg'] . ' chat' : ''])) . ' (' . ($mentionAll ? 'semua anggota grup + ' : '') . count($mentions) . ' kontak di-tag)'
        : mb_substr(implode(' · ', $errors), 0, 500);
    return ['ok' => $ok, 'detail' => $detail] + $done;
}

/**
 * Tombol Submit di halaman Request OS: kirim Request MPP ke grup (Pengaturan → Kirim bot saat Submit Request MPP).
 * null = fitur dimatikan / belum ada request.
 */
function ar_submit_notify(string $tanggal, string $kode, string $who): ?array {
    $s = settings_();
    if (($s['ar_submit_on'] ?? '0') !== '1') return null;
    $st = order_state_($tanggal, $kode);
    if (!$st['req'] && (int)$st['request'] <= 0) return null;
    $tpl = trim((string)($s['ar_tpl_submit'] ?? '')) !== '' ? (string)$s['ar_tpl_submit'] : DEFAULT_TPL_SUBMIT;
    $r = ar_bot_notify($tanggal, $kode, 'REQ', $tpl);
    log_wa_entry($tanggal, $kode, 'SUBMIT REQUEST (BOT)', ($r['ok'] ? 'Terkirim: ' : 'Gagal: ') . $r['detail'], $who);
    return ['ok' => $r['ok'], 'detail' => fmt_tanggal($tanggal) . ' ' . (shift_map_()[$kode]['nama'] ?? $kode) . ': ' . $r['detail']];
}

/**
 * Request OS di-Approve Supervisor (manual atau approval otomatis): kirim ke grup dengan tag SEMUA anggota grup
 * (Pengaturan → Kirim bot saat Request MPP di-Approve). {approver} = nama yang meng-approve.
 * null = fitur dimatikan / belum ada request.
 */
function ar_approve_notify(string $tanggal, string $kode, string $approver, string $who): ?array {
    $s = settings_();
    if (($s['ar_approve_on'] ?? '0') !== '1') return null;
    $st = order_state_($tanggal, $kode);
    if (!$st['req'] && (int)$st['request'] <= 0) return null;
    $tpl = trim((string)($s['ar_tpl_approve'] ?? '')) !== '' ? (string)$s['ar_tpl_approve'] : DEFAULT_TPL_APPROVE;
    $r = ar_bot_notify($tanggal, $kode, 'REQ', str_replace('{approver}', $approver, $tpl), true);
    log_wa_entry($tanggal, $kode, 'APPROVED REQUEST (BOT)', ($r['ok'] ? 'Terkirim: ' : 'Gagal: ') . $r['detail'], $who);
    return ['ok' => $r['ok'], 'detail' => 'Approved ' . fmt_tanggal($tanggal) . ' ' . (shift_map_()[$kode]['nama'] ?? $kode) . ': ' . $r['detail']];
}

/**
 * Absensi Shift: setelah semua karyawan yang terjadwal (selain slot VACANT) sudah diberi status,
 * kirim realisasi ke grup satu kali per tanggal + shift (Pengaturan → Kirim bot saat Absensi Shift terisi semua).
 * Dicatat di log_auto_report tipe ABS; gagal kirim dicoba lagi saat absensi diubah berikutnya.
 * null = tidak ada yang dikirim.
 */
function ar_absen_notify(string $tanggal, string $kode, array $u): ?array {
    $s = settings_();
    if (($s['ar_abs_on'] ?? '0') !== '1') return null;
    $rows = array_filter(get_absensi(['tanggal' => $tanggal, 'shift' => $kode], $u)['rows'],
        fn($r) => $r['terjadwal'] && !$r['isVacant']);
    if (!$rows || array_filter($rows, fn($r) => $r['status'] === '')) return null;

    // Klaim pengiriman secara atomik (UNIQUE tanggal+shift+tipe) agar tidak terkirim dua kali
    $now = date('Y-m-d H:i:s');
    $row = ar_row($tanggal, $kode, 'ABS');
    if (!$row) {
        try {
            db_insert('log_auto_report', ['waktu' => $now, 'tanggal' => $tanggal, 'shift' => $kode, 'tipe' => 'ABS',
                'status' => 'PROSES', 'via' => 'absensi', 'updated_at' => $now, 'percobaan' => 1]);
        } catch (Throwable $e) {
            return null;   // sudah diklaim permintaan lain
        }
        $row = ar_row($tanggal, $kode, 'ABS');
    } elseif ($row['status'] !== 'GAGAL'
        || !db_update('log_auto_report', ['status' => 'PROSES', 'updated_at' => $now, 'percobaan' => (int)$row['percobaan'] + 1],
            "id = ? AND status = 'GAGAL'", [$row['id']])) {
        return null;
    }

    $tpl = trim((string)($s['ar_tpl_abs'] ?? '')) !== '' ? (string)$s['ar_tpl_abs'] : ($s['wa_tpl_real'] ?? DEFAULT_TPL_REAL);
    $r = ar_bot_notify($tanggal, $kode, 'REAL', $tpl);
    $done = date('Y-m-d H:i:s');
    db_update('log_auto_report', ['status' => $r['ok'] ? 'OK' : 'GAGAL', 'detail' => 'Absensi Shift terisi semua · ' . $r['detail'],
        'tg_at' => $r['tg'] ? $done : null, 'wa_at' => $r['wa'] ? $done : null, 'updated_at' => $done], 'id = ?', [$row['id']]);
    log_wa_entry($tanggal, $kode, 'ABSENSI LENGKAP (BOT)', ($r['ok'] ? 'Terkirim: ' : 'Gagal: ') . $r['detail'], $u['username']);
    return ['ok' => $r['ok'], 'detail' => 'Absensi ' . (shift_map_()[$kode]['nama'] ?? $kode) . ' sudah lengkap — ' . $r['detail']];
}

/** Tombol "Kirim sekarang" (super admin): kirim ulang report tanggal & shift tertentu. */
function auto_report_send_now(array $p, array $u): array {
    require_super($u);
    $tanggal = (string)($p['tanggal'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) throw new InvalidArgumentException('Tanggal tidak valid.');
    $kode = strtoupper(trim((string)($p['shift'] ?? '')));
    if (!isset(shift_map_()[$kode])) throw new InvalidArgumentException('Shift tidak dikenal.');
    $tipe = strtoupper((string)($p['tipe'] ?? 'REQ')) === 'REAL' ? 'REAL' : 'REQ';
    $r = ar_process(auto_report_cfg(), $tanggal, $kode, $tipe, 'manual', true);
    unset($r['_sent']);
    audit_log($u['username'], 'AUTO_REPORT_KIRIM', "$tanggal $kode $tipe: " . ($r['status'] ?? '?'));
    return ['hasil' => $r, 'cfg' => auto_report_get($u)];
}

/** Perbarui status relay (dipakai tombol Muat ulang riwayat). */
function auto_report_refresh(array $u): array {
    require_super($u);
    $c = auto_report_cfg();
    $p = db_row("SELECT * FROM log_auto_report WHERE status = 'TERUSKAN' ORDER BY updated_at DESC");
    if ($p) ar_check_relay($c, $p);
    return auto_report_get($u);
}

/** Tes koneksi: pesan uji ke Telegram, lalu WA Gateway (mode langsung) atau syarat relay. */
function auto_report_test(array $u): array {
    require_super($u);
    $c = auto_report_cfg();
    $out = ['tg' => [], 'wa' => null];
    if (!$c['tgAktif']) {
        $out['tg'][] = 'Telegram nonaktif.';
    } elseif ($c['tgToken'] === '' || !$c['tgChats']) {
        $out['tg'][] = 'Token Bot / Chat ID belum diisi.';
    } else {
        foreach ($c['tgChats'] as $chat) {
            [$id, $e] = ar_tg_send($c['tgToken'], $chat, "✅ Tes Auto Report HRIS\n" . date('d/m/Y H:i'));
            $out['tg'][] = $chat . ': ' . ($e ?? 'OK');
        }
    }
    if (!$c['waAktif']) return $out;
    if ($c['waMode'] === 'relay') {
        $chat = $c['tgChats'][0] ?? '';
        if ($chat === '' || $c['tgToken'] === '') {
            $out['wa'] = 'Lengkapi Telegram dulu.';
        } else {
            [$m] = ar_tg($c['tgToken'], 'getChatMember', ['chat_id' => $chat, 'user_id' => (int)explode(':', $c['tgToken'])[0]]);
            $st = (string)($m['status'] ?? '');
            $private = (bool)preg_match('/^\d+$/', $chat);   // chat pribadi: bot selalu boleh menyematkan
            $canPin = $private || $st === 'creator' || ($st === 'administrator' && !empty($m['can_pin_messages']));
            $out['wa'] = 'Mode relay: ' . ($canPin ? 'bot boleh menyematkan pesan di chat ' . $chat . '. ' : 'bot BELUM bisa menyematkan pesan di chat ' . $chat . ' — jadikan admin dengan izin "Sematkan pesan". ')
                . 'Pastikan tg_wa_relay.php berjalan di PC WA Gateway.';
        }
        return $out;
    }
    if ($c['waKey'] === '') {
        $out['wa'] = 'Kunci WA Gateway belum diisi.';
    } else {
        $r = ar_wa_call($c, 'GET', '/status', null, 10);
        $d = $r['data'] ?? [];
        $out['wa'] = !empty($r['success'])
            ? (($d['state'] ?? '') === 'open' ? 'Terhubung' . (!empty($d['me']['name']) ? ' sebagai ' . $d['me']['name'] : '') : 'Gateway jalan, WhatsApp belum terhubung (' . ($d['state'] ?? '?') . ').')
            : (string)($r['message'] ?? 'Gagal');
    }
    return $out;
}

/* ------------------------------ kotak pesan relay (perintah WA dari hosting) ------------------------------ */
/*
 * HRIS di hosting tidak bisa memanggil WA Gateway di PC. Perintah & status ditukar lewat akun bot Telegram
 * (bisa dibaca & ditulis HRIS maupun relay dengan token yang sama, tidak tampil di grup):
 *   HRIS → relay : deskripsi singkat bot, bahasa AR_MB_CMD  = JSON {id, a: pair|qr|logout|name|groups, p, n, t}
 *   relay → HRIS : daftar perintah bot, bahasa AR_MB_STAT = s0 (JSON status), q00.. (gambar QR base64), g00.. (grup)
 */
const AR_MB_CMD = 'xh';
const AR_MB_STAT = 'zu';
const AR_MB_HIDUP = 120;   // detik: status relay lebih tua dari ini = relay PC tidak aktif

/** Kirim perintah ke relay PC. null = berhasil. */
function ar_mb_send(array $c, array $cmd): ?string {
    $cmd = ['id' => bin2hex(random_bytes(4))] + $cmd + ['t' => time()];
    $json = json_encode($cmd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (mb_strlen($json) > 120) return 'Perintah terlalu panjang.';
    [, $e] = ar_tg($c['tgToken'], 'setMyShortDescription', ['short_description' => $json, 'language_code' => AR_MB_CMD]);
    return $e;
}

/** Status terakhir dari relay PC, dalam bentuk yang sama dengan /status gateway. */
function ar_mb_read(array $c): ?array {
    [$r, $e] = ar_tg($c['tgToken'], 'getMyCommands', ['language_code' => AR_MB_STAT]);
    if ($e !== null || !is_array($r)) return null;
    $m = [];
    foreach ($r as $x) if (isset($x['command'], $x['description'])) $m[$x['command']] = (string)$x['description'];
    $st = json_decode($m['s0'] ?? '', true);
    if (!is_array($st)) return null;
    ksort($m);
    $qr = '';
    $groups = [];
    foreach ($m as $k => $v) {
        if (preg_match('/^q\d+$/', $k)) $qr .= $v;
        if (preg_match('/^g\d+$/', $k)) {
            $g = explode('|', $v, 3);
            if (count($g) === 3) $groups[] = ['id' => $g[0], 'size' => (int)$g[1], 'subject' => $g[2]];
        }
    }
    return [
        't'      => (int)($st['t'] ?? 0),
        'cmd'    => (string)($st['c'] ?? ''),
        'hasil'  => (string)($st['r'] ?? ''),
        'groups' => $groups,
        'data'   => [
            'state' => (string)($st['st'] ?? 'idle'),
            'me' => !empty($st['p']) ? ['name' => $st['n'] ?? null, 'phone' => $st['p']] : null,
            'pairing_code' => $st['pc'] ?? null,
            'qr' => $qr !== '' ? 'data:image/png;base64,' . $qr : null,
            'error' => $st['e'] ?? null,
        ],
    ];
}

/**
 * Kartu Akun Bot → WhatsApp: status / pairing / QR / putuskan (sama seperti IMS).
 * Mode langsung: HRIS memanggil WA Gateway sendiri. Mode relay: lewat kotak pesan ke relay PC.
 */
function auto_report_wa(array $p, array $u): array {
    require_super($u);
    $c = auto_report_cfg();
    $aksi = (string)($p['aksi'] ?? 'status');
    if (!in_array($aksi, ['status', 'pair', 'qr', 'logout'], true)) throw new InvalidArgumentException('Aksi tidak dikenal.');
    $phone = '';
    if ($aksi === 'pair') {
        $phone = norm_hp((string)($p['phone'] ?? $c['waPhone']));
        if (strlen($phone) < 10) throw new InvalidArgumentException('Isi nomor WA pengirim dulu.');
        set_settings(['ar_wa_phone' => (string)($p['phone'] ?? $c['waPhone'])]);
    }
    if ($aksi === 'logout') audit_log($u['username'], 'AUTO_REPORT_WA', 'Putuskan WhatsApp');

    if ($c['waMode'] === 'relay') {
        if ($c['tgToken'] === '') return ['success' => false, 'relay' => true, 'message' => 'Isi & simpan Token Bot Telegram dulu (relay memakai bot yang sama).'];
        if ($aksi !== 'status') {
            $e = ar_mb_send($c, ['a' => $aksi] + ($phone !== '' ? ['p' => $phone] : []));
            if ($e !== null) return ['success' => false, 'relay' => true, 'message' => $e];
        }
        $mb = ar_mb_read($c);
        if (!$mb) return ['success' => false, 'relay' => true, 'pending' => $aksi !== 'status',
            'message' => 'Relay PC belum mengirim status. Pastikan tg_wa_relay.php berjalan di PC WA Gateway.'];
        if (time() - $mb['t'] > AR_MB_HIDUP) return ['success' => false, 'relay' => true, 'pending' => $aksi !== 'status',
            'message' => 'Relay PC tidak aktif (status terakhir ' . date('d/m H:i', $mb['t']) . '). Jalankan tg_wa_relay.php di PC WA Gateway.'];
        return ['success' => true, 'relay' => true, 'pending' => $aksi !== 'status', 'age' => time() - $mb['t'], 'hasil' => $mb['hasil'], 'data' => $mb['data']];
    }

    if ($c['waKey'] === '') return ['success' => false, 'unreachable' => true, 'message' => 'Kunci WA Gateway belum diisi (bagian Cara meneruskan).'];
    if ($aksi === 'pair') $r = ar_wa_call($c, 'POST', '/pair', ['phone' => $phone]);
    elseif ($aksi === 'qr') $r = ar_wa_call($c, 'POST', '/qr', []);
    elseif ($aksi === 'logout') $r = ar_wa_call($c, 'POST', '/logout', []);
    else $r = ar_wa_call($c, 'GET', '/status', null, 10);
    if (empty($r['success']) && str_starts_with((string)($r['message'] ?? ''), 'WA Gateway tidak berjalan')) $r['unreachable'] = true;
    return $r;
}

/** Nama Bot WA: langsung ke gateway, atau lewat relay PC. null = berhasil / sedang dikirim. */
function ar_apply_bot_name(array $c): ?string {
    $on = $c['botOn'] && $c['botName'] !== '';
    if ($c['waMode'] === 'relay') {
        if ($c['tgToken'] === '') return 'Token Bot Telegram belum diisi.';
        return ar_mb_send($c, $on ? ['a' => 'name', 'n' => $c['botName']] : ['a' => 'name', 'n' => '']);
    }
    $r = ar_wa_call($c, 'POST', '/profile-name', $on ? ['name' => $c['botName']] : ['enabled' => false]);
    return !empty($r['success']) ? null : (string)($r['message'] ?? 'gagal');
}

/** Daftar grup WhatsApp nomor bot, untuk dipilih sebagai tujuan. Mode relay: diminta ke relay PC. */
function auto_report_groups(array $u): array {
    require_super($u);
    $c = auto_report_cfg();
    if ($c['waMode'] === 'relay') {
        if ($c['tgToken'] === '') throw new RuntimeException('Isi & simpan Token Bot Telegram dulu.');
        $mb = ar_mb_read($c);
        if ($mb && $mb['groups'] && time() - $mb['t'] <= AR_MB_HIDUP) return $mb['groups'];
        $e = ar_mb_send($c, ['a' => 'groups']);
        if ($e !== null) throw new RuntimeException($e);
        throw new RuntimeException('Daftar grup sedang diminta ke relay PC. Klik "Ambil daftar grup" lagi dalam ±10 detik.');
    }
    if ($c['waKey'] === '') throw new RuntimeException('Isi & simpan kunci WA Gateway dulu.');
    $r = ar_wa_call($c, 'GET', '/groups', null, 30);
    if (empty($r['success'])) throw new RuntimeException((string)($r['message'] ?? 'Gagal mengambil grup.'));
    return $r['data'] ?? [];
}

/* ------------------------------ Task Scheduler (CLI) ------------------------------ */

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/auth.php';
    require_once __DIR__ . '/master.php';
    require_once __DIR__ . '/wa.php';
    $r = auto_report_run('cli');
    echo date('Y-m-d H:i:s') . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}
