<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transaction extends Model
{
    public const PAY_UNPAID = 'UNPAID';

    public const PAY_PAID = 'PAID';

    public const PAY_EXPIRED = 'EXPIRED';

    public const PAY_FAILED = 'FAILED';

    public const PAY_REFUNDED = 'REFUNDED';

    public const ORDER_PENDING = 'PENDING';

    public const ORDER_PROCESSING = 'PROCESSING';

    public const ORDER_SUCCESS = 'SUCCESS';

    public const ORDER_FAILED = 'FAILED';

    protected $fillable = [
        'invoice_no',
        'customer_phone',
        'product_id',
        'product_code',
        'product_name',
        'quantity',
        'game_id',
        'server_id',
        'nickname',
        'sell_price',
        'unique_code',
        'cost_price',
        'payment_fee',
        'net_profit',
        'payment_status',
        'order_status',
        'tripay_reference',
        'tripay_qr_url',
        'tripay_checkout_url',
        'payment_expired_at',
        'paid_at',
        'supplier_trx_id',
        'supplier_provider',
        'supplier_ref_id',
        'unit_results',
        'serial_number',
        'fail_reason',
        'completed_at',
        'refund_destination',
        'refunded_at',
    ];

    protected $hidden = ['refund_destination'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'sell_price' => 'integer',
            'unique_code' => 'integer',
            'cost_price' => 'integer',
            'payment_fee' => 'integer',
            'net_profit' => 'integer',
            'unit_results' => 'array',
            'payment_expired_at' => 'datetime',
            'paid_at' => 'datetime',
            'completed_at' => 'datetime',
            'refund_destination' => 'encrypted:array',
            'refunded_at' => 'datetime',
        ];
    }

    /** @return array{provider: string, account_number: string, account_holder: string}|null */
    public function refundDestination(): ?array
    {
        $destination = $this->refund_destination;

        return ! empty($destination['provider']) && ! empty($destination['account_number']) && ! empty($destination['account_holder'])
            ? $destination
            : null;
    }

    public function canRequestFullRefund(): bool
    {
        if ($this->payment_status !== self::PAY_PAID || $this->order_status !== self::ORDER_FAILED) {
            return false;
        }

        if ($this->effectiveQuantity() === 1) {
            return true;
        }

        return ($this->unitSummary()['failed'] ?? 0) === $this->effectiveQuantity();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function recalculateProfit(): int
    {
        return (int) $this->sell_price - (int) $this->cost_price - (int) $this->payment_fee;
    }

    public function formattedAccountLabel(): string
    {
        return self::formatAccountLabel(
            (string) $this->game_id,
            $this->server_id,
            $this->nickname
        );
    }

    public static function formatAccountLabel(string $gameId, ?string $serverId = null, ?string $nickname = null): string
    {
        $cleanGameId = trim($gameId);
        $cleanServerId = trim((string) $serverId);
        $cleanNickname = trim((string) $nickname);

        if ($cleanNickname !== '') {
            return $cleanServerId !== ''
                ? "{$cleanNickname} ({$cleanGameId} - {$cleanServerId})"
                : "{$cleanNickname} ({$cleanGameId})";
        }

        return $cleanServerId !== ''
            ? "{$cleanGameId} ({$cleanServerId})"
            : $cleanGameId;
    }

    public function effectiveQuantity(): int
    {
        return max(1, (int) ($this->quantity ?? 1));
    }

    public function effectiveSupplierRefId(): string
    {
        return $this->supplier_ref_id ?: $this->invoice_no;
    }

    public function unitSupplierRefId(int $unitIndex): string
    {
        $base = $this->effectiveSupplierRefId();

        return $this->effectiveQuantity() <= 1 ? $base : "{$base}-U{$unitIndex}";
    }

    public function nextSupplierRefId(): string
    {
        $current = $this->effectiveSupplierRefId();

        if (preg_match('/^(.*)-R(\d+)$/', $current, $matches) === 1) {
            return $matches[1].'-R'.((int) $matches[2] + 1);
        }

        return "{$this->invoice_no}-R1";
    }

    /**
     * Summarize per-unit execution status when a transaction spans multiple units.
     *
     * @return array{total: int, success: int, failed: int, processing: int}|null
     */
    public function unitSummary(): ?array
    {
        if (! is_array($this->unit_results) || $this->unit_results === []) {
            return null;
        }

        $summary = [
            'total' => count($this->unit_results),
            'success' => 0,
            'failed' => 0,
            'processing' => 0,
        ];

        foreach ($this->unit_results as $unit) {
            $status = (string) ($unit['status'] ?? '');
            if ($status === self::ORDER_SUCCESS) {
                $summary['success']++;
            } elseif ($status === self::ORDER_FAILED) {
                $summary['failed']++;
            } else {
                $summary['processing']++;
            }
        }

        return $summary;
    }

    private const LegacyRefundMarker = '/\s*\|?\s*pembeli\s+minta\s+refund\b/iu';

    public function hasLegacyRefundRequest(): bool
    {
        return preg_match(self::LegacyRefundMarker, (string) $this->fail_reason) === 1;
    }

    public function failureReasonForDisplay(): ?string
    {
        $reason = trim(preg_split(self::LegacyRefundMarker, (string) $this->fail_reason, 2)[0]);

        return $reason !== '' ? $reason : null;
    }

    public function supplierFailureReasonWithLegacyRefund(?string $reason): ?string
    {
        if (preg_match(self::LegacyRefundMarker, (string) $this->fail_reason, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return $reason;
        }

        $legacyNote = ltrim(substr((string) $this->fail_reason, $matches[0][1]), " \t\n\r|");

        return $reason === null || trim($reason) === '' ? $legacyNote : $reason.' | '.$legacyNote;
    }

    /** @return array<string, string> */
    public function legacyRefundDestinationFields(): array
    {
        $parts = preg_split(self::LegacyRefundMarker, (string) $this->fail_reason, 2);
        $note = ltrim($parts[1] ?? '', " \t\n\r:");

        if ($note === '') {
            return [];
        }

        if (preg_match('/\A(.+?)\s+(\d+)\s+a\.?\s*n\.?\s*[:.]?\s*(.+)\z/iu', trim($note), $matches) === 1) {
            return ['Bank / E-Wallet' => $matches[1], 'Nomor rekening / HP' => $matches[2], 'Nama pemilik' => $matches[3]];
        }

        return ['Catatan tujuan dari pembeli' => $note];
    }

    public function refundStatusForDisplay(): ?string
    {
        if ($this->payment_status === self::PAY_REFUNDED) {
            return 'Refund selesai';
        }

        if ($this->payment_status === self::PAY_PAID && $this->order_status === self::ORDER_FAILED
            && ($this->hasLegacyRefundRequest() || $this->refundDestination() !== null)) {
            return 'Pembeli meminta pengembalian dana. Belum tercatat sebagai selesai.';
        }

        return null;
    }

    /**
     * Build a human-readable operational diagnosis for operator transaction tracking.
     *
     * @return array{
     *     level: 'danger'|'warning'|'info'|'success'|'muted',
     *     title: string,
     *     detail: string,
     *     recommendation: ?string,
     *     raw_reason: ?string,
     *     stage: int,
     * }
     */
    public function diagnosis(): array
    {
        $rawForDisplay = $this->failureReasonForDisplay();
        $rawReason = $rawForDisplay ?? '';

        if ($this->payment_status === self::PAY_REFUNDED) {
            return [
                'level' => 'warning',
                'title' => 'Transaksi Ditutup',
                'detail' => 'Pembayaran telah dikembalikan ke pembeli.',
                'recommendation' => null,
                'raw_reason' => $rawForDisplay,
                'stage' => 3,
            ];
        }

        if ($this->payment_status === self::PAY_FAILED) {
            return [
                'level' => 'danger',
                'title' => 'Gagal Membuat Tagihan Pembayaran',
                'detail' => $rawReason !== '' ? $rawReason : 'Terjadi kendala saat membuat QRIS / tagihan pembayaran.',
                'recommendation' => 'Minta pembeli ulangi order atau cek log payment gateway.',
                'raw_reason' => $rawForDisplay,
                'stage' => 1,
            ];
        }

        if ($this->payment_status === self::PAY_EXPIRED || ($this->payment_status === self::PAY_UNPAID && $this->payment_expired_at?->isPast())) {
            return [
                'level' => 'muted',
                'title' => 'Pembayaran Kedaluwarsa',
                'detail' => 'Batas waktu transfer QRIS sudah berakhir tanpa pembayaran yang terdeteksi masuk.',
                'recommendation' => 'Jika pembeli mengaku sudah bayar, wajib cek mutasi GoPay Merchant sebelum Konfirmasi Bayar.',
                'raw_reason' => $rawForDisplay,
                'stage' => 1,
            ];
        }

        if ($this->payment_status === self::PAY_UNPAID) {
            return [
                'level' => 'warning',
                'title' => 'Menunggu Pembayaran QRIS',
                'detail' => $this->unique_code > 0
                    ? "Menunggu transfer pas nominal (+kode unik {$this->unique_code}) ke GoPay Merchant."
                    : 'Pembeli belum menyelesaikan pembayaran QRIS.',
                'recommendation' => 'Otomatis berubah PAID saat notifikasi mutasi GoPay Merchant masuk.',
                'raw_reason' => $rawForDisplay,
                'stage' => 1,
            ];
        }

        if ($this->order_status === self::ORDER_SUCCESS) {
            return [
                'level' => 'success',
                'title' => 'Topup Berhasil Terkirim',
                'detail' => $this->serial_number
                    ? 'Transaksi selesai dengan SN/Ref dari supplier.'
                    : 'Pesanan selesai diproses oleh VIPayment.',
                'recommendation' => null,
                'raw_reason' => $rawForDisplay,
                'stage' => 3,
            ];
        }

        if ($this->order_status === self::ORDER_PENDING) {
            return [
                'level' => 'info',
                'title' => 'Menunggu Antrean Kirim ke Supplier',
                'detail' => 'Pembayaran diterima; order sedang menunggu worker antrean dikirim ke VIPayment.',
                'recommendation' => 'Jika tetap PENDING > 1 menit, klik Retry VIPayment.',
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        if ($this->order_status === self::ORDER_PROCESSING) {
            $elapsedMinutes = $this->paid_at ? (int) $this->paid_at->diffInMinutes(now()) : 0;

            return [
                'level' => $elapsedMinutes >= 5 ? 'warning' : 'info',
                'title' => $elapsedMinutes >= 5
                    ? "Menunggu Balasan Supplier ({$elapsedMinutes} mnt)"
                    : 'Sedang Diproses VIPayment',
                'detail' => 'Order sudah dikirim ke VIPayment dan sedang menunggu hasil final (Sukses / Gagal).',
                'recommendation' => $elapsedMinutes >= 5
                    ? 'Klik Cek Status VIPayment untuk menarik status terbaru.'
                    : 'Status dipantau otomatis tiap 1 menit.',
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        $reasonLower = mb_strtolower($rawReason);

        if (str_contains($reasonLower, 'purchase limit')) {
            return [
                'level' => 'danger',
                'title' => 'Top-up ditolak penyedia',
                'detail' => 'Penyedia melaporkan batas pembelian tercapai, tetapi tidak menyebutkan jenis batasnya.',
                'recommendation' => null,
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        if (str_contains($reasonLower, 'double_diamond_limit') || str_contains($reasonLower, 'first top up') || str_contains($reasonLower, 'kuota')) {
            return [
                'level' => 'danger',
                'title' => 'Kuota First Top Up Sudah Terpakai',
                'detail' => 'Akun MLBB ini pernah mengisi paket First Top Up sebelumnya (bonus 2x hanya berlaku 1x per akun).',
                'recommendation' => 'Alihkan ke Diamond Reguler, Tanya Pembeli (WA), atau Tandai Refund.',
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        if (str_contains($reasonLower, 'cross_border') || str_contains($reasonLower, 'region') || str_contains($reasonLower, 'country')) {
            return [
                'level' => 'danger',
                'title' => 'Akun Region Luar Indonesia',
                'detail' => 'Produk server ID ditolak supplier karena akun MLBB terdaftar di region luar Indonesia.',
                'recommendation' => 'Pilih produk Global di dropdown lalu klik Alihkan & Proses, atau kirim opsi ke WA pembeli.',
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        if (str_contains($reasonLower, 'saldo') || str_contains($reasonLower, 'balance') || str_contains($reasonLower, 'deposit') || str_contains($reasonLower, 'insufficient')) {
            return [
                'level' => 'danger',
                'title' => 'Saldo VIPayment Tidak Cukup',
                'detail' => 'Order ditolak karena saldo di akun VIPayment tidak mencukupi.',
                'recommendation' => 'Isi saldo di menu Saldo VIPayment lalu klik Retry VIPayment.',
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        if (str_contains($reasonLower, 'gangguan') || str_contains($reasonLower, 'maintenance') || str_contains($reasonLower, 'close') || str_contains($reasonLower, 'nonaktif') || str_contains($reasonLower, 'tutup') || str_contains($reasonLower, 'empty')) {
            return [
                'level' => 'danger',
                'title' => 'Produk Gangguan / Tutup di Supplier',
                'detail' => 'Item di VIPayment sedang mengalami gangguan atau stok kosong sementara.',
                'recommendation' => 'Alihkan ke produk alternatif yang aktif atau proses Refund ke pembeli.',
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        if (str_contains($reasonLower, 'salah') || str_contains($reasonLower, 'invalid') || str_contains($reasonLower, 'tidak ditemukan') || str_contains($reasonLower, 'wrong')) {
            return [
                'level' => 'danger',
                'title' => 'ID / Server Game Tidak Valid',
                'detail' => 'Supplier menolak transaksi karena User ID atau Server ID tidak valid / tidak ditemukan.',
                'recommendation' => 'Hubungi pembeli via Chat WA untuk cek ulang ID atau proses Refund.',
                'raw_reason' => $rawForDisplay,
                'stage' => 2,
            ];
        }

        return [
            'level' => 'danger',
            'title' => 'Topup Gagal di Supplier',
            'detail' => $rawReason !== '' ? $rawReason : 'VIPayment mengembalikan status gagal tanpa keterangan rinci.',
            'recommendation' => 'Buka Detail & Log untuk memeriksa respons supplier, coba Retry, atau proses Refund.',
            'raw_reason' => $rawForDisplay,
            'stage' => 2,
        ];
    }
}
