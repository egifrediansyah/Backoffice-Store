#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"

LOG_DIR="$ROOT_DIR/storage/logs"
mkdir -p "$LOG_DIR"

PHP_BIN="$(command -v php || true)"
if [[ -z "$PHP_BIN" && -x "$HOME/Library/Application Support/Herd/bin/php84" ]]; then
    PHP_BIN="$HOME/Library/Application Support/Herd/bin/php84"
fi

NODE_BIN="$(command -v node || true)"
if [[ -z "$NODE_BIN" && -x "/opt/homebrew/bin/node" ]]; then
    NODE_BIN="/opt/homebrew/bin/node"
elif [[ -z "$NODE_BIN" && -x "/usr/local/bin/node" ]]; then
    NODE_BIN="/usr/local/bin/node"
fi

CLOUDFLARED_BIN="$(command -v cloudflared || true)"
if [[ -z "$CLOUDFLARED_BIN" && -x "$HOME/.local/bin/cloudflared" ]]; then
    CLOUDFLARED_BIN="$HOME/.local/bin/cloudflared"
elif [[ -z "$CLOUDFLARED_BIN" && -x "/opt/homebrew/bin/cloudflared" ]]; then
    CLOUDFLARED_BIN="/opt/homebrew/bin/cloudflared"
fi

EXPOSE_BIN="$(command -v expose || true)"
if [[ -z "$EXPOSE_BIN" && -x "$HOME/Library/Application Support/Herd/bin/expose" ]]; then
    EXPOSE_BIN="$HOME/Library/Application Support/Herd/bin/expose"
fi

if [[ -z "$PHP_BIN" ]]; then
    echo "❌ PHP tidak ditemukan. Pastikan Laravel Herd terpasang dan aktif."
    exit 1
fi

if [[ -z "$NODE_BIN" ]]; then
    echo "❌ Node.js tidak ditemukan."
    exit 1
fi

echo "🔍 Mengecek koneksi database..."
if ! "$PHP_BIN" artisan migrate:status >/dev/null 2>&1; then
    echo "❌ Koneksi database gagal. Pastikan DBngin PostgreSQL sudah Running lalu jalankan ulang ./start-bot.sh"
    exit 1
fi

echo "🧹 Membersihkan proses lama (jika ada)..."
pkill -f "artisan queue:work" >/dev/null 2>&1 || true
pkill -f "artisan schedule:work" >/dev/null 2>&1 || true
pkill -f "node index\.mjs" >/dev/null 2>&1 || true
pkill -f "cloudflared tunnel --url http://127\.0\.0\.1:80 --http-host-header mlbb-wa-topup\.test" >/dev/null 2>&1 || true
pkill -f "expose share http://mlbb-wa-topup\.test" >/dev/null 2>&1 || true
sleep 1

PIDS=()

cleanup() {
    echo ""
    echo "🛑 Menghentikan seluruh layanan MYSTRÉ Store..."
    for pid in "${PIDS[@]:-}"; do
        if [[ -n "$pid" ]] && kill -0 "$pid" >/dev/null 2>&1; then
            pkill -P "$pid" >/dev/null 2>&1 || true
            kill "$pid" >/dev/null 2>&1 || true
        fi
    done
    wait >/dev/null 2>&1 || true
    echo "✅ Semua proses dihentikan dengan rapi."
}
trap cleanup EXIT INT TERM

run_queue_worker_loop() {
    local stopping=0
    local child_pid=""
    trap 'stopping=1; if [[ -n "$child_pid" ]]; then kill "$child_pid" >/dev/null 2>&1 || true; fi; exit 0' INT TERM
    : > "$LOG_DIR/queue.log"
    while [[ "$stopping" -eq 0 ]]; do
        "$PHP_BIN" artisan queue:work --tries=3 --timeout=90 >> "$LOG_DIR/queue.log" 2>&1 &
        child_pid=$!
        wait "$child_pid" || true
        child_pid=""
        if [[ "$stopping" -eq 1 ]]; then
            break
        fi
        sleep 2
    done
}

if command -v caffeinate >/dev/null 2>&1; then
    caffeinate -d -i -w $$ >/dev/null 2>&1 &
    PIDS+=($!)
fi

echo "🚀 Menjalankan Queue Worker (auto-restart)..."
run_queue_worker_loop &
QUEUE_PID=$!
PIDS+=("$QUEUE_PID")

echo "⏰ Menjalankan Laravel Scheduler..."
"$PHP_BIN" artisan schedule:work > "$LOG_DIR/schedule.log" 2>&1 &
SCHED_PID=$!
PIDS+=("$SCHED_PID")

echo "📱 Menjalankan WhatsApp Gateway (Baileys)..."
(cd "$ROOT_DIR/wa-gateway" && exec "$NODE_BIN" index.mjs) > "$LOG_DIR/baileys.log" 2>&1 &
WA_PID=$!
PIDS+=("$WA_PID")

TUNNEL_URL=""
if [[ -n "$CLOUDFLARED_BIN" ]]; then
    echo "🌐 Menjalankan Cloudflare Quick Tunnel..."
    "$CLOUDFLARED_BIN" tunnel --url http://127.0.0.1:80 --http-host-header mlbb-wa-topup.test --metrics 127.0.0.1:20241 > "$LOG_DIR/tunnel.log" 2>&1 &
    TUNNEL_PID=$!
    PIDS+=("$TUNNEL_PID")

    for _ in $(seq 1 20); do
        if grep -qE "https://[a-z0-9-]+\.trycloudflare\.com" "$LOG_DIR/tunnel.log"; then
            TUNNEL_URL="$(grep -oE "https://[a-z0-9-]+\.trycloudflare\.com" "$LOG_DIR/tunnel.log" | head -n 1)"
            break
        fi
        sleep 1
    done
else
    echo "⚠️ cloudflared tidak ditemukan — tunnel webhook GoPay Merchant dilewati."
fi

EXPOSE_URL=""
if [[ -n "$EXPOSE_BIN" ]]; then
    echo "🔗 Menjalankan Herd Expose (http://mlbb-wa-topup.test)..."
    "$EXPOSE_BIN" share http://mlbb-wa-topup.test > "$LOG_DIR/expose.log" 2>&1 &
    EXPOSE_PID=$!
    PIDS+=("$EXPOSE_PID")

    for _ in $(seq 1 15); do
        if grep -qE "https://[a-z0-9-]+\.sharedwithexpose\.com" "$LOG_DIR/expose.log"; then
            EXPOSE_URL="$(grep -oE "https://[a-z0-9-]+\.sharedwithexpose\.com" "$LOG_DIR/expose.log" | head -n 1)"
            break
        fi
        sleep 1
    done
else
    echo "⚠️ Herd Expose tidak ditemukan — expose dilewati."
fi

sleep 2
WA_HEALTH="$(curl -s http://127.0.0.1:3100/health || echo '{"ok":false}')"

echo ""
echo "=============================================================="
echo " ✅ MYSTRÉ Store Bot & Layanan Pendukung Aktif!"
echo "=============================================================="
echo " 🖥️  Web Admin          : http://mlbb-wa-topup.test/admin"
echo " 📱  WA Gateway         : $WA_HEALTH"
if [[ -n "$TUNNEL_URL" ]]; then
    echo " 🔗  MacroDroid Webhook : ${TUNNEL_URL}/api/webhooks/qris-mutation"
    echo " 📲  Mobile API (CF)    : ${TUNNEL_URL}"
else
    echo " ⚠️  MacroDroid Webhook : Belum terbaca, cek $LOG_DIR/tunnel.log"
fi
if [[ -n "$EXPOSE_URL" ]]; then
    echo " 🌐  Mobile API (Expose): ${EXPOSE_URL}"
else
    echo " ⚠️  Herd Expose        : Belum terbaca, cek $LOG_DIR/expose.log"
fi
echo " 📁  Log Files          : storage/logs/{queue,schedule,baileys,tunnel,expose}.log"
echo "--------------------------------------------------------------"
echo " Biarkan terminal ini terbuka selama toko beroperasi."
echo " Tekan Ctrl+C untuk menghentikan semua layanan dengan rapi."
echo "=============================================================="
echo ""

wait
