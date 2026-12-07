import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import makeWASocket, {
    Browsers,
    DisconnectReason,
    downloadMediaMessage,
    fetchLatestBaileysVersion,
    useMultiFileAuthState,
} from '@whiskeysockets/baileys';
import pino from 'pino';
import QRCode from 'qrcode';
import qrcodeTerminal from 'qrcode-terminal';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..');

function loadRootEnv(envPath) {
    if (!fs.existsSync(envPath)) {
        return {};
    }

    const result = {};
    const lines = fs.readFileSync(envPath, 'utf8').split(/\r?\n/);

    for (const rawLine of lines) {
        const line = rawLine.trim();
        if (!line || line.startsWith('#')) {
            continue;
        }

        const eqIndex = line.indexOf('=');
        if (eqIndex === -1) {
            continue;
        }

        const key = line.slice(0, eqIndex).trim();
        let value = line.slice(eqIndex + 1).trim();

        if ((value.startsWith('"') && value.endsWith('"')) || (value.startsWith("'") && value.endsWith("'"))) {
            value = value.slice(1, -1);
        }

        result[key] = value;
    }

    return result;
}

const rootEnv = loadRootEnv(path.join(projectRoot, '.env'));
const getConfig = (key, fallback = '') => process.env[key] ?? rootEnv[key] ?? fallback;

const PORT = Number(getConfig('BAILEYS_PORT', '3100'));
const HOST = getConfig('BAILEYS_HOST', '127.0.0.1');
const GATEWAY_SECRET = getConfig('BAILEYS_SECRET', '');
const WEBHOOK_SECRET = getConfig('BAILEYS_WEBHOOK_SECRET', '');
const APP_URL = getConfig('APP_URL', 'http://mlbb-wa-topup.test').replace(/\/+$/, '');
const WEBHOOK_URL = getConfig('BAILEYS_WEBHOOK_URL', `${APP_URL}/api/webhooks/baileys`);
const AUTH_DIR = path.resolve(projectRoot, getConfig('BAILEYS_AUTH_DIR', 'storage/app/baileys-auth'));
const JID_MAP_FILE = path.join(AUTH_DIR, 'jid-map.json');
const PUBLIC_DIR = path.join(projectRoot, 'public');

fs.mkdirSync(AUTH_DIR, { recursive: true });

const logger = pino({ level: getConfig('BAILEYS_LOG_LEVEL', 'silent') });

const state = {
    status: 'connecting',
    phone: null,
    name: null,
    qrDataUrl: null,
    lastError: null,
    updatedAt: new Date().toISOString(),
};

let sock = null;
let reconnectTimer = null;
let isShuttingDown = false;
const jidMap = loadJidMap();
const botSentMessageIds = new Map();

function trackBotSentId(id) {
    if (!id) {
        return;
    }
    const now = Date.now();
    botSentMessageIds.set(id, now);
    for (const [key, ts] of botSentMessageIds.entries()) {
        if (now - ts > 120_000) {
            botSentMessageIds.delete(key);
        }
    }
}

function loadJidMap() {
    try {
        if (fs.existsSync(JID_MAP_FILE)) {
            return JSON.parse(fs.readFileSync(JID_MAP_FILE, 'utf8')) || {};
        }
    } catch {
        // ignore corrupt cache
    }
    return {};
}

function saveJidMap(key, jid) {
    if (!key || !jid || jidMap[key] === jid) {
        return;
    }
    jidMap[key] = jid;
    try {
        fs.writeFileSync(JID_MAP_FILE, JSON.stringify(jidMap, null, 2));
    } catch {
        // ignore write errors
    }
}

function normalizeDigits(raw) {
    const clean = String(raw || '').split('@')[0].split(':')[0];
    const digits = clean.replace(/\D+/g, '');
    if (digits.startsWith('0')) {
        return `62${digits.slice(1)}`;
    }
    return digits;
}

function resolveTargetJid(to) {
    const trimmed = String(to || '').trim();
    if (trimmed.includes('@')) {
        return trimmed;
    }

    const digits = normalizeDigits(trimmed);
    if (jidMap[digits]) {
        return jidMap[digits];
    }

    return `${digits}@s.whatsapp.net`;
}

function extractMessageContent(msg) {
    const content = msg.message || {};
    const inner = content.ephemeralMessage?.message
        || content.viewOnceMessage?.message
        || content.viewOnceMessageV2?.message
        || content.documentWithCaptionMessage?.message
        || content;

    const text = inner.conversation
        || inner.extendedTextMessage?.text
        || inner.imageMessage?.caption
        || inner.videoMessage?.caption
        || inner.documentMessage?.caption
        || inner.buttonsResponseMessage?.selectedDisplayText
        || inner.listResponseMessage?.title
        || inner.templateButtonReplyMessage?.selectedDisplayText
        || '';

    const docMime = String(inner.documentMessage?.mimetype || '');
    const isImageDocument = docMime.startsWith('image/');
    const hasImage = Boolean(inner.imageMessage || isImageDocument);

    const hasMedia = Boolean(
        inner.imageMessage
        || inner.videoMessage
        || inner.documentMessage
    );

    const contextInfo = inner.extendedTextMessage?.contextInfo
        || inner.imageMessage?.contextInfo
        || inner.videoMessage?.contextInfo
        || inner.documentMessage?.contextInfo
        || null;
    const quotedRaw = contextInfo?.quotedMessage || null;
    const quotedInner = quotedRaw?.ephemeralMessage?.message
        || quotedRaw?.viewOnceMessage?.message
        || quotedRaw?.viewOnceMessageV2?.message
        || quotedRaw
        || null;
    const quotedText = quotedInner
        ? (quotedInner.conversation
            || quotedInner.extendedTextMessage?.text
            || quotedInner.imageMessage?.caption
            || quotedInner.videoMessage?.caption
            || quotedInner.documentMessage?.caption
            || '')
        : '';

    return {
        text: String(text || ''),
        hasMedia,
        hasImage,
        imageMime: String(inner.imageMessage?.mimetype || (isImageDocument ? docMime : 'image/jpeg')),
        quotedText: String(quotedText || ''),
    };
}

async function resolveIncomingSender(key) {
    const remoteJid = String(key.remoteJid || '');
    const remoteJidAlt = String(key.remoteJidAlt || '');

    if (remoteJid.endsWith('@s.whatsapp.net')) {
        return { phone: normalizeDigits(remoteJid), replyJid: remoteJid };
    }

    if (remoteJidAlt.endsWith('@s.whatsapp.net')) {
        const pn = normalizeDigits(remoteJidAlt);
        saveJidMap(pn, remoteJidAlt);
        return { phone: pn, replyJid: remoteJidAlt };
    }

    if (remoteJid.endsWith('@lid')) {
        try {
            const pnJid = await sock?.signalRepository?.lidMapping?.getPNForLID(remoteJid);
            if (pnJid) {
                const pn = normalizeDigits(pnJid);
                saveJidMap(pn, remoteJid);
                return { phone: pn, replyJid: remoteJid };
            }
        } catch {
            // fallback to LID digits
        }

        const lidKey = normalizeDigits(remoteJid);
        saveJidMap(lidKey, remoteJid);
        return { phone: lidKey, replyJid: remoteJid };
    }

    return { phone: normalizeDigits(remoteJid), replyJid: remoteJid };
}

function resolveImagePayload(fileRef) {
    const raw = String(fileRef || '').trim();
    if (!raw) {
        return null;
    }

    const candidates = [];

    if (!raw.startsWith('http://') && !raw.startsWith('https://')) {
        candidates.push(path.isAbsolute(raw) ? raw : path.join(PUBLIC_DIR, raw.replace(/^\/+/, '')));
    } else {
        try {
            const parsedUrl = new URL(raw);
            const relPath = decodeURIComponent(parsedUrl.pathname).replace(/^\/+/, '');
            const localPublicPath = path.resolve(PUBLIC_DIR, relPath);
            if (relPath && localPublicPath.startsWith(PUBLIC_DIR + path.sep)) {
                candidates.push(localPublicPath);
            }
        } catch {
            // ignore URL parse failure
        }
    }

    for (const localPath of candidates) {
        if (fs.existsSync(localPath) && fs.statSync(localPath).isFile()) {
            return fs.readFileSync(localPath);
        }
    }

    return { url: raw };
}

async function forwardToWebhook(payload) {
    const headers = {
        'Content-Type': 'application/json',
        Accept: 'application/json',
    };

    if (WEBHOOK_SECRET) {
        headers['X-Webhook-Secret'] = WEBHOOK_SECRET;
    }

    const response = await fetch(WEBHOOK_URL, {
        method: 'POST',
        headers,
        body: JSON.stringify(payload),
    });

    if (!response.ok) {
        const errText = await response.text().catch(() => '');
        console.error(`[Baileys] Webhook error HTTP ${response.status}: ${errText}`);
    }
}

async function connectWhatsApp() {
    if (reconnectTimer) {
        clearTimeout(reconnectTimer);
        reconnectTimer = null;
    }

    state.status = 'connecting';
    state.qrDataUrl = null;
    state.updatedAt = new Date().toISOString();

    const { state: authState, saveCreds } = await useMultiFileAuthState(AUTH_DIR);

    let version;
    try {
        const fetched = await fetchLatestBaileysVersion();
        version = fetched.version;
    } catch {
        version = undefined;
    }

    sock = makeWASocket({
        version,
        logger,
        auth: authState,
        browser: Browsers.macOS('MYSTRE Store'),
        markOnlineOnConnect: false,
        syncFullHistory: false,
    });

    sock.ev.on('creds.update', saveCreds);

    sock.ev.on('connection.update', async (update) => {
        const { connection, lastDisconnect, qr } = update;

        if (qr) {
            state.status = 'qr';
            state.lastError = null;
            state.updatedAt = new Date().toISOString();
            try {
                state.qrDataUrl = await QRCode.toDataURL(qr, { width: 320, margin: 1 });
            } catch {
                state.qrDataUrl = null;
            }
            console.log('\n[Baileys] Scan QR WhatsApp berikut dari HP (Perangkat Tertaut):');
            qrcodeTerminal.generate(qr, { small: true });
        }

        if (connection === 'open') {
            state.status = 'open';
            state.qrDataUrl = null;
            state.lastError = null;
            state.phone = sock.user?.id ? normalizeDigits(sock.user.id) : null;
            state.name = sock.user?.name || null;
            state.updatedAt = new Date().toISOString();
            console.log(`[Baileys] Terhubung sebagai ${state.phone || '-'} (${state.name || 'WhatsApp'})`);
        }

        if (connection === 'close') {
            const statusCode = lastDisconnect?.error?.output?.statusCode;
            const loggedOut = statusCode === DisconnectReason.loggedOut;

            state.status = 'close';
            state.qrDataUrl = null;
            state.lastError = lastDisconnect?.error?.message || `Disconnected (${statusCode || 'unknown'})`;
            state.updatedAt = new Date().toISOString();

            if (isShuttingDown) {
                return;
            }

            if (loggedOut) {
                console.log('[Baileys] Sesi logged out. Membersihkan auth dan membuat QR baru...');
                fs.rmSync(AUTH_DIR, { recursive: true, force: true });
                fs.mkdirSync(AUTH_DIR, { recursive: true });
            } else {
                console.log(`[Baileys] Koneksi terputus (${state.lastError}). Menyambung ulang dalam 3 detik...`);
            }

            reconnectTimer = setTimeout(() => {
                connectWhatsApp().catch((err) => {
                    console.error('[Baileys] Gagal reconnect:', err);
                });
            }, 3000);
        }
    });

    sock.ev.on('messages.upsert', async ({ messages, type }) => {
        if (type !== 'notify' || !Array.isArray(messages)) {
            return;
        }

        for (const msg of messages) {
            try {
                const remoteJid = String(msg.key?.remoteJid || '');
                if (!remoteJid) {
                    continue;
                }

                if (
                    remoteJid === 'status@broadcast'
                    || remoteJid.endsWith('@g.us')
                    || remoteJid.endsWith('@newsletter')
                ) {
                    continue;
                }

                const fromMe = Boolean(msg.key?.fromMe);
                if (fromMe) {
                    await new Promise((resolve) => setTimeout(resolve, 350));
                    if (msg.key?.id && botSentMessageIds.has(msg.key.id)) {
                        continue;
                    }
                }

                const { text, hasMedia, hasImage, imageMime, quotedText } = extractMessageContent(msg);
                if (!text.trim() && !hasMedia) {
                    continue;
                }

                const { phone, replyJid } = await resolveIncomingSender(msg.key);
                if (!phone) {
                    continue;
                }

                let mediaBase64 = null;
                if (hasImage) {
                    try {
                        const buffer = await downloadMediaMessage(
                            msg,
                            'buffer',
                            {},
                            { logger, reuploadRequest: sock.updateMediaMessage }
                        );
                        if (Buffer.isBuffer(buffer) && buffer.length > 0 && buffer.length <= 10 * 1024 * 1024) {
                            mediaBase64 = buffer.toString('base64');
                        }
                    } catch (mediaErr) {
                        console.warn('[Baileys] Gagal unduh media masuk:', mediaErr?.message || mediaErr);
                    }
                }

                await forwardToWebhook({
                    id: msg.key?.id || null,
                    from: phone,
                    jid: replyJid,
                    message: text,
                    quoted_message: quotedText || null,
                    pushName: msg.pushName || null,
                    isGroup: false,
                    fromMe,
                    isManualAdminReply: fromMe,
                    file: hasMedia ? `baileys://media/${msg.key?.id || Date.now()}` : null,
                    media_base64: mediaBase64,
                    media_mime: mediaBase64 ? imageMime : null,
                });
            } catch (err) {
                console.error('[Baileys] Gagal memproses pesan masuk:', err);
            }
        }
    });
}

function readJsonBody(req) {
    return new Promise((resolve, reject) => {
        let data = '';
        req.on('data', (chunk) => {
            data += chunk;
            if (data.length > 2_000_000) {
                reject(new Error('Payload too large'));
            }
        });
        req.on('end', () => {
            if (!data.trim()) {
                resolve({});
                return;
            }
            try {
                resolve(JSON.parse(data));
            } catch {
                reject(new Error('Invalid JSON'));
            }
        });
        req.on('error', reject);
    });
}

function sendJson(res, statusCode, payload) {
    res.writeHead(statusCode, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(payload));
}

const server = http.createServer(async (req, res) => {
    const reqUrl = new URL(req.url || '/', `http://${req.headers.host || '127.0.0.1'}`);

    if (GATEWAY_SECRET && reqUrl.pathname !== '/health') {
        const providedSecret = req.headers['x-gateway-secret'] || '';
        if (providedSecret !== GATEWAY_SECRET) {
            sendJson(res, 403, { success: false, message: 'Invalid gateway secret' });
            return;
        }
    }

    if (req.method === 'GET' && (reqUrl.pathname === '/status' || reqUrl.pathname === '/health')) {
        sendJson(res, 200, {
            ok: true,
            status: state.status,
            phone: state.phone,
            name: state.name,
            qr_data_url: state.qrDataUrl,
            last_error: state.lastError,
            webhook_url: WEBHOOK_URL,
            updated_at: state.updatedAt,
        });
        return;
    }

    if (req.method === 'POST' && reqUrl.pathname === '/send') {
        try {
            if (!sock || state.status !== 'open') {
                sendJson(res, 503, {
                    success: false,
                    message: 'WhatsApp Baileys belum terhubung. Scan QR terlebih dahulu.',
                });
                return;
            }

            const body = await readJsonBody(req);
            const targetJid = resolveTargetJid(body.to || '');
            const textBody = String(body.body ?? body.message ?? '');
            const delaySeconds = Math.min(Math.max(Number(body.delay ?? 1), 0), 10);

            if (!targetJid || targetJid === '@s.whatsapp.net') {
                sendJson(res, 422, { success: false, message: 'Nomor tujuan wajib diisi.' });
                return;
            }

            if (delaySeconds > 0) {
                await sock.sendPresenceUpdate('composing', targetJid).catch(() => {});
                await new Promise((resolve) => setTimeout(resolve, delaySeconds * 1000));
                await sock.sendPresenceUpdate('paused', targetJid).catch(() => {});
            }

            let sent;
            if (body.messageType === 'media' && body.file) {
                const image = resolveImagePayload(body.file);
                try {
                    sent = await sock.sendMessage(targetJid, {
                        image,
                        caption: textBody,
                    });
                } catch (mediaErr) {
                    console.error('[Baileys] Gagal kirim media, fallback ke teks:', mediaErr?.message || mediaErr);
                    sent = await sock.sendMessage(targetJid, {
                        text: `${textBody}\n\n🖼️ Link Gambar QR: ${body.file}`,
                    });
                }
            } else {
                sent = await sock.sendMessage(targetJid, {
                    text: textBody,
                });
            }

            trackBotSentId(sent?.key?.id || null);

            sendJson(res, 200, {
                success: true,
                message: 'Success sent message',
                data: {
                    id: sent?.key?.id || null,
                    jid: targetJid,
                },
            });
        } catch (err) {
            sendJson(res, 500, {
                success: false,
                message: err?.message || 'Gagal mengirim pesan via Baileys.',
            });
        }
        return;
    }

    if (req.method === 'POST' && reqUrl.pathname === '/logout') {
        try {
            if (sock) {
                await sock.logout().catch(() => {});
            }
            fs.rmSync(AUTH_DIR, { recursive: true, force: true });
            fs.mkdirSync(AUTH_DIR, { recursive: true });
            Object.keys(jidMap).forEach((key) => delete jidMap[key]);
            await connectWhatsApp();
            sendJson(res, 200, { success: true, message: 'Sesi WhatsApp di-reset, QR baru sedang dibuat.' });
        } catch (err) {
            sendJson(res, 500, { success: false, message: err?.message || 'Gagal logout Baileys.' });
        }
        return;
    }

    if (req.method === 'POST' && reqUrl.pathname === '/restart') {
        try {
            sock?.end?.(undefined);
            await connectWhatsApp();
            sendJson(res, 200, { success: true, message: 'Koneksi Baileys dimulai ulang.' });
        } catch (err) {
            sendJson(res, 500, { success: false, message: err?.message || 'Gagal restart Baileys.' });
        }
        return;
    }

    sendJson(res, 404, { success: false, message: 'Not found' });
});

server.listen(PORT, HOST, () => {
    console.log(`[Baileys] Gateway berjalan di http://${HOST}:${PORT}`);
    console.log(`[Baileys] Webhook Laravel: ${WEBHOOK_URL}`);
    connectWhatsApp().catch((err) => {
        console.error('[Baileys] Gagal memulai koneksi:', err);
    });
});

process.on('SIGINT', () => {
    isShuttingDown = true;
    sock?.end?.(undefined);
    server.close(() => process.exit(0));
});
