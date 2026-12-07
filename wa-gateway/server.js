// wa-gateway/server.js - Gateway WhatsApp lokal (Baileys) untuk Auto Report HRIS (salinan gateway IMS, nomor & sesi terpisah).
//
// Hanya mendengar di 127.0.0.1 dan setiap request wajib header X-Gateway-Key = secret di
// ../config/wa_gateway.json (dibuat otomatis oleh IMS / server ini, tidak di-commit).
// Sesi login WhatsApp disimpan di ./auth (tidak di-commit). Dijalankan Task Scheduler
// "IMS WA Gateway" saat login Windows lewat start-gateway.cmd (restart otomatis bila berhenti).
//
// Endpoint (JSON):
//   GET  /status          state: idle | connecting | qr | pairing | open | logged_out, me, qr (data URL), pairing_code
//   POST /pair  {phone}   putus sesi lama, minta kode pairing untuk nomor pengirim (diketik di HP)
//   POST /qr              putus sesi lama, login lewat scan QR
//   POST /logout          putuskan & hapus sesi
//   GET  /groups          grup yang diikuti nomor ini: [{id, subject, size}]
//   POST /send  {to,text,images?} to = ID grup (...@g.us) atau nomor 62xxx;
//               images = [base64 JPEG], teks jadi caption foto pertama
//   POST /profile-name {name} nama profil WA (yang tampil di penerima yang belum menyimpan nomor ini);
//               disimpan di config dan dipasang ulang tiap tersambung
//               {enabled:false, restore?} matikan nama bot & kembalikan nama asli (restore / yang diingat)
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import pino from 'pino';
import QRCode from 'qrcode';
import makeWASocket, { useMultiFileAuthState, DisconnectReason, fetchLatestBaileysVersion, fetchLatestWaWebVersion, Browsers, jidNormalizedUser } from '@whiskeysockets/baileys';

const DIR = path.dirname(fileURLToPath(import.meta.url));
const CONFIG = path.join(DIR, '..', 'config', 'wa_gateway.json');
const AUTH = path.join(DIR, 'auth');
const logger = pino({ level: 'silent' });

function loadConfig() {
  let c = {};
  try { c = JSON.parse(fs.readFileSync(CONFIG, 'utf8')); } catch { /* belum ada */ }
  let changed = false;
  if (!c.secret) { c.secret = crypto.randomBytes(24).toString('hex'); changed = true; }
  if (!c.port) { c.port = 3311; changed = true; }
  if (changed) fs.writeFileSync(CONFIG, JSON.stringify(c, null, 2));
  return c;
}
const cfg = loadConfig();
const saveConfig = () => fs.writeFileSync(CONFIG, JSON.stringify(cfg, null, 2));

// Nama profil WA = nama bot (bukan nama kontak pemilik nomor). Nama asli selalu dicatat (original_name)
// agar bisa dikembalikan otomatis saat nama bot dimatikan / gateway restart.
const isBotName = (n) => [cfg.profile_name, cfg.last_bot_name, 'IMS Bot'].filter(Boolean).includes(n);
// Nama asli hanya berlaku untuk nomor yang mencatatnya
const ownName = () => (cfg.original_name && (!cfg.original_phone || cfg.original_phone === st.me?.phone) ? cfg.original_name : '');
function setOwnName(name) {
  cfg.original_name = name;
  cfg.original_phone = st.me?.phone || cfg.original_phone || '';
}
function trackName(name) {
  name = String(name || '').trim();
  if (!name || isBotName(name) || ownName() === name) return;
  setOwnName(name);
  saveConfig();
}

async function applyProfileName(s) {
  const name = String(cfg.profile_name || '').trim();
  if (!s) return;
  if (!name) {
    // Nama bot mati: kembalikan nama asli bila masih tertinggal nama bot (mis. dimatikan saat gateway putus)
    const cur = s.user?.name || '';
    const own = ownName();
    if (own && (cfg.restore_pending || isBotName(cur)) && cur !== own) {
      try {
        await s.updateProfileName(own);
        if (st.me) st.me.name = own;
        cfg.restore_pending = false;
        saveConfig();
      } catch (e) {
        st.error = `Gagal kembalikan nama: ${e.message}`;
      }
    } else if (cfg.restore_pending && cur === own) {
      cfg.restore_pending = false;
      saveConfig();
    }
    return;
  }
  if (s.user?.name === name) return;
  trackName(s.user?.name);
  try {
    await s.updateProfileName(name);
    if (st.me) st.me.name = name;
    cfg.last_bot_name = name;
    saveConfig();
  } catch (e) {
    st.error = `Gagal ganti nama profil: ${e.message}`;
  }
}

const st = { state: 'idle', me: null, qr: null, pairingCode: null, phone: null, mode: 'qr', error: null, since: Date.now() };
let sock = null;
let starting = false;
let retry = 0;

const setState = (s, extra = {}) => Object.assign(st, { state: s, since: Date.now(), error: null }, extra);
const normPhone = (p) => {
  let d = String(p || '').replace(/\D/g, '');
  if (d.startsWith('0')) d = '62' + d.slice(1);
  return d;
};
const toJid = (to) => (String(to).includes('@') ? String(to) : `${normPhone(to)}@s.whatsapp.net`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const rand = (a, b) => a + Math.floor(Math.random() * (b - a + 1));
// Kirim seperti manusia (anti deteksi / banned): satu per satu lewat antrean, jeda acak antar pesan,
// status "mengetik..." / "mengirim foto" sebelum tiap pesan.
let sendChain = Promise.resolve();
let lastSentAt = 0;
function queueSend(fn) {
  const run = sendChain.then(fn, fn);
  sendChain = run.catch(() => {});
  return run;
}
async function humanSend(jid, content, typingMs) {
  const gap = rand(4000, 9000) - (Date.now() - lastSentAt);
  if (gap > 0) await sleep(gap);
  try {
    await sock.presenceSubscribe(jid);
    await sock.sendPresenceUpdate(content.image ? 'recording' : 'composing', jid);
  } catch (_) {}
  await sleep(typingMs);
  try { await sock.sendPresenceUpdate('paused', jid); } catch (_) {}
  const r = await sock.sendMessage(jid, content);
  lastSentAt = Date.now();
  return r;
}
// Lama "mengetik" sebanding panjang teks (1,5 - 7 detik)
const typingFor = (text) => Math.min(7000, rand(1500, 2500) + String(text || '').length * rand(8, 14));

async function closeSock() {
  const s = sock;
  sock = null;
  if (s) {
    s.ev.removeAllListeners();
    try { s.end(undefined); } catch { /* sudah tertutup */ }
  }
}

function clearAuth() {
  fs.rmSync(AUTH, { recursive: true, force: true });
}

async function start() {
  if (starting) return;
  starting = true;
  try {
    await closeSock();
    const { state, saveCreds } = await useMultiFileAuthState(AUTH);
    let version;
    // Versi WA Web terbaru (versi dari repo Baileys sering tertinggal -> ditolak WA dengan 405)
    try { ({ version } = await fetchLatestWaWebVersion()); } catch { /* coba sumber lain */ }
    if (!version) { try { ({ version } = await fetchLatestBaileysVersion()); } catch { /* pakai bawaan */ } }
    setState('connecting', { qr: null, pairingCode: null });
    const s = makeWASocket({
      ...(version ? { version } : {}),
      auth: state,
      logger,
      browser: Browsers.windows('IMS Notifikasi'),
      markOnlineOnConnect: false,
      syncFullHistory: false,
    });
    sock = s;
    s.ev.on('creds.update', (u) => {
      saveCreds();
      // Nama profil berubah (mis. diganti di HP): catat sebagai nama asli bila bukan nama bot
      if (u?.me?.name) {
        trackName(u.me.name);
        if (st.me) st.me.name = u.me.name;
      }
    });

    let pairRequested = false;
    s.ev.on('connection.update', async (u) => {
      if (sock !== s) return;
      const { connection, lastDisconnect, qr } = u;
      if (qr && !state.creds.registered) {
        if (st.mode === 'pair' && st.phone) {
          if (!pairRequested) {
            pairRequested = true;
            try {
              const code = await s.requestPairingCode(st.phone);
              setState('pairing', { pairingCode: code, qr: null });
            } catch (e) {
              setState('logged_out', { error: `Gagal minta kode pairing: ${e.message}` });
            }
          }
        } else {
          setState('qr', { qr: await QRCode.toDataURL(qr, { margin: 1, width: 280 }), pairingCode: null });
        }
      }
      if (connection === 'open') {
        console.log(`[${new Date().toISOString()}] WhatsApp terhubung`);
        retry = 0;
        const id = s.user?.id || '';
        setState('open', { me: { id, phone: id.split(':')[0].split('@')[0], name: s.user?.name || null }, qr: null, pairingCode: null });
        trackName(s.user?.name);
        applyProfileName(s);
      }
      if (connection === 'close') {
        const code = lastDisconnect?.error?.output?.statusCode;
        console.log(`[${new Date().toISOString()}] koneksi putus: ${code ?? '-'} ${lastDisconnect?.error?.message || ''} (retry ${retry})`);
        if (code === DisconnectReason.loggedOut) {
          await closeSock();
          clearAuth();
          setState('logged_out', { me: null, error: 'Sesi WhatsApp keluar (logout dari HP). Hubungkan ulang.' });
          return;
        }
        // QR / kode pairing kedaluwarsa tanpa login: berhenti, tunggu admin menekan Hubungkan lagi
        if (!state.creds.registered && (st.state === 'qr' || st.state === 'pairing') && retry >= 3) {
          await closeSock();
          setState('logged_out', { error: 'QR / kode pairing kedaluwarsa. Tekan Hubungkan lagi.' });
          return;
        }
        retry++;
        await sleep(Math.min(30000, 2000 * retry));
        if (sock === s) { starting = false; start(); }
      }
    });
  } catch (e) {
    setState('logged_out', { error: e.message });
  } finally {
    starting = false;
  }
}

// Baileys menyimpan permintaan media_conn yang gagal (mis. koneksi putus sesaat) selamanya di socket itu:
// semua kirim foto gagal "reading 'attrs'". Cek dulu; bila rusak, sambung ulang (socket baru) lalu cek lagi.
async function ensureMediaConn() {
  try { await sock.refreshMediaConn(); return; } catch (e) {
    console.log(`[${new Date().toISOString()}] media_conn rusak (${e.message}), sambung ulang`);
  }
  retry = 0;
  starting = false;
  await start();
  for (let i = 0; i < 180 && !(st.state === 'open' && sock); i++) await sleep(250);
  if (st.state !== 'open' || !sock) throw new Error('WhatsApp belum terhubung.');
  await sock.refreshMediaConn(true);
}

async function relogin(mode, phone) {
  await closeSock();
  clearAuth();
  retry = 0;
  Object.assign(st, { mode, phone: phone || null, me: null });
  start();
  // tunggu sebentar agar QR / kode pairing sudah tersedia untuk respons pertama
  for (let i = 0; i < 40 && !['qr', 'pairing', 'open', 'logged_out'].includes(st.state); i++) await sleep(250);
}

function publicStatus() {
  return { state: st.state, me: st.me, qr: st.qr, pairing_code: st.pairingCode, phone: st.phone, mode: st.mode, error: st.error, since: st.since, original_name: ownName() || null };
}

const send = (res, code, obj) => {
  res.writeHead(code, { 'Content-Type': 'application/json; charset=utf-8' });
  res.end(JSON.stringify(obj));
};

const server = http.createServer(async (req, res) => {
  const key = req.headers['x-gateway-key'] || '';
  const ok = key.length === cfg.secret.length && crypto.timingSafeEqual(Buffer.from(key), Buffer.from(cfg.secret));
  if (!ok) return send(res, 401, { success: false, message: 'Kunci gateway salah.' });

  let body = {};
  if (req.method === 'POST') {
    // Batas 60 MB: share bisa membawa sampai 10 foto (base64)
    const chunks = [];
    let size = 0;
    for await (const chunk of req) {
      size += chunk.length;
      if (size > 60e6) return send(res, 413, { success: false, message: 'Data terlalu besar.' });
      chunks.push(chunk);
    }
    const raw = Buffer.concat(chunks).toString('utf8');
    try { body = raw ? JSON.parse(raw) : {}; } catch { return send(res, 400, { success: false, message: 'JSON tidak valid.' }); }
  }
  const url = new URL(req.url, 'http://localhost');
  try {
    if (req.method === 'GET' && url.pathname === '/status') return send(res, 200, { success: true, data: publicStatus() });
    if (req.method === 'POST' && url.pathname === '/pair') {
      const phone = normPhone(body.phone);
      if (phone.length < 10) return send(res, 400, { success: false, message: 'Nomor pengirim tidak valid.' });
      await relogin('pair', phone);
      return send(res, 200, { success: true, data: publicStatus() });
    }
    if (req.method === 'POST' && url.pathname === '/qr') {
      await relogin('qr', null);
      return send(res, 200, { success: true, data: publicStatus() });
    }
    if (req.method === 'POST' && url.pathname === '/logout') {
      const s = sock;
      if (s && st.state === 'open') { try { await s.logout(); } catch { /* abaikan */ } }
      await closeSock();
      clearAuth();
      setState('logged_out', { me: null, qr: null, pairingCode: null });
      return send(res, 200, { success: true, data: publicStatus() });
    }
    if (req.method === 'POST' && url.pathname === '/profile-name' && body.enabled === false) {
      // Nama bot dimatikan: berhenti memasang ulang & kembalikan nama asli
      if (cfg.profile_name) cfg.last_bot_name = cfg.profile_name;
      cfg.profile_name = '';
      const restore = String(body.restore || ownName() || '').trim().slice(0, 25);
      if (restore) setOwnName(restore);
      // Gateway belum tersambung: kembalikan otomatis saat tersambung berikutnya
      const curName = st.me?.name || sock?.user?.name || '';
      cfg.restore_pending = !!restore && curName !== restore;
      saveConfig();
      if (restore && st.state === 'open' && sock && curName !== restore) {
        try {
          await sock.updateProfileName(restore);
          if (st.me) st.me.name = restore;
          cfg.restore_pending = false;
          saveConfig();
        } catch (e) {
          return send(res, 500, { success: false, message: `Gagal kembalikan nama: ${e.message}` });
        }
      }
      return send(res, 200, { success: true, restored: restore || null, data: publicStatus() });
    }
    if (req.method === 'POST' && url.pathname === '/profile-name') {
      cfg.profile_name = String(body.name || '').trim().slice(0, 25);
      saveConfig();
      if (st.state === 'open' && sock) {
        await applyProfileName(sock);
        if (st.error) return send(res, 500, { success: false, message: st.error });
      }
      return send(res, 200, { success: true, data: publicStatus() });
    }
    if (st.state !== 'open' || !sock) return send(res, 409, { success: false, message: 'WhatsApp belum terhubung.' });
    if (req.method === 'GET' && url.pathname === '/groups') {
      const groups = Object.values(await sock.groupFetchAllParticipating())
        .map((g) => ({ id: g.id, subject: g.subject, size: (g.participants || []).length }))
        .sort((a, b) => a.subject.localeCompare(b.subject));
      return send(res, 200, { success: true, data: groups });
    }
    if (req.method === 'POST' && url.pathname === '/send') {
      const text = String(body.text || '');
      const images = Array.isArray(body.images) ? body.images.slice(0, 10) : [];
      if (!body.to || (!text && !images.length)) return send(res, 400, { success: false, message: 'Tujuan / teks kosong.' });
      const jid = toJid(body.to);
      // Tag kontak: nomor 62xxx -> JID; teks harus memuat "@62xxx" agar tampil sebagai tag
      const mentions = (Array.isArray(body.mentions) ? body.mentions : [])
        .map((n) => String(n).replace(/\D/g, ''))
        .filter((n) => n.length >= 10)
        .map((n) => `${n}@s.whatsapp.net`);
      // mentionAll: tag semua anggota grup (notifikasi ke semua orang di grup)
      if (body.mentionAll && jid.endsWith('@g.us')) {
        const meta = await sock.groupMetadata(jid);
        const me = jidNormalizedUser(sock.user?.id || '');
        const meLid = sock.user?.lid ? jidNormalizedUser(sock.user.lid) : '';
        for (const p of meta.participants || []) {
          if (p.id && p.id !== me && p.id !== meLid && !mentions.includes(p.id)) mentions.push(p.id);
        }
      }
      const tag = mentions.length ? { mentions } : {};
      if (!images.length) {
        const r = await queueSend(() => humanSend(jid, { text, ...tag }, typingFor(text)));
        return send(res, 200, { success: true, id: r?.key?.id || null });
      }
      const first = await queueSend(async () => {
        await ensureMediaConn();
        let id = null;
        for (const [i, b64] of images.entries()) {
          const cap = i === 0 && text ? { caption: text, ...tag } : {};
          const r = await humanSend(jid, { image: Buffer.from(String(b64), 'base64'), ...cap }, i === 0 ? typingFor(text) : rand(1200, 3000));
          id ??= r?.key?.id || null;
        }
        return id;
      });
      return send(res, 200, { success: true, id: first });
    }
    return send(res, 404, { success: false, message: 'Endpoint tidak dikenal.' });
  } catch (e) {
    console.log(`[${new Date().toISOString()}] ${req.method} ${req.url} gagal: ${e?.stack || e}`);
    return send(res, 500, { success: false, message: e.message });
  }
});

server.listen(cfg.port, '127.0.0.1', () => {
  console.log(`[${new Date().toISOString()}] HRIS WA Gateway di http://127.0.0.1:${cfg.port}`);
  // Sudah pernah login: sambung ulang otomatis
  if (fs.existsSync(path.join(AUTH, 'creds.json'))) start();
});
