# MLBB WhatsApp Topup Bot & Backoffice (Laravel)

Project Laravel untuk bot WhatsApp topup Mobile Legends terintegrasi dengan **StarSender**, **Tripay (QRIS)**, dan **Bangjeff API**, dilengkapi Admin Backoffice untuk tracking transaksi, profit, live chat inbox, dan log webhook.

## Setup Cepat

1. Salin konfigurasi `.env` dari `.env.example` dan isi kredensial:
   - `STARSENDER_API_KEY`, `STARSENDER_BOT_PHONE`
   - `TRIPAY_API_KEY`, `TRIPAY_PRIVATE_KEY`, `TRIPAY_MERCHANT_CODE`
   - `BANGJEFF_API_KEY`, `BANGJEFF_API_SECRET`, `BANGJEFF_CALLBACK_SECRET`
2. Jalankan migrasi & seeder:
   ```bash
   php artisan migrate --seed
   ```
3. Jalankan server & queue worker:
   ```bash
   php artisan serve
   php artisan queue:work
   ```
4. Login Admin Backoffice di `/login`:
   - Email: `admin@topup.local`
   - Password: `password`

## Endpoint Webhook

Daftarkan URL publik (atau Ngrok/Expose saat local development) ke masing-masing dashboard:
- **StarSender Webhook:** `POST /api/webhooks/starsender`
- **Tripay Callback:** `POST /api/webhooks/tripay`
- **Bangjeff Callback:** `POST /api/webhooks/bangjeff`

> **Catatan Bangjeff:** Sesuaikan path endpoint (`/api/v4/check-nickname`, `/api/v4/order`, `/api/v4/balance`) dan format signature di `app/Services/BangjeffService.php` mengikuti dokumentasi Postman Workspace Bangjeff yang aktif di akun partner Anda.
