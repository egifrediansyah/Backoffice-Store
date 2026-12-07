<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ActivityLogResource;
use App\Http\Resources\V1\UserResource;
use App\Http\Resources\V1\WebhookLogResource;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\TokovoucherDeposit;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\BaileysService;
use App\Services\TokovoucherService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class ManagementController extends Controller
{
    public function reports(Request $request): JsonResponse
    {
        $monthInput = $request->string('month')->toString() ?: now()->format('Y-m');
        $targetMonth = preg_match('/^\d{4}-\d{2}$/', $monthInput) === 1
            ? Carbon::createFromFormat('Y-m', $monthInput)->startOfMonth()
            : now()->startOfMonth();

        $start = $targetMonth->copy()->startOfMonth();
        $end = $targetMonth->copy()->endOfMonth();

        $monthPaid = Transaction::query()
            ->with('product:id,operator_name,region')
            ->where('payment_status', Transaction::PAY_PAID)
            ->whereBetween('created_at', [$start, $end])
            ->get();

        $successRows = $monthPaid->where('order_status', Transaction::ORDER_SUCCESS);

        return response()->json([
            'ok' => true,
            'month' => $targetMonth->format('Y-m'),
            'month_label' => $targetMonth->translatedFormat('F Y'),
            'summary' => [
                'gross_revenue' => (int) $successRows->sum('sell_price'),
                'net_profit' => (int) $successRows->sum('net_profit'),
                'total_cost' => (int) $successRows->sum('cost_price'),
                'success_count' => $successRows->count(),
                'failed_count' => $monthPaid->where('order_status', Transaction::ORDER_FAILED)->count(),
                'refunded_count' => Transaction::query()
                    ->where('payment_status', Transaction::PAY_REFUNDED)
                    ->whereBetween('created_at', [$start, $end])
                    ->count(),
            ],
            'by_brand' => $successRows
                ->groupBy(fn (Transaction $trx): string => $trx->product?->effectiveGameName() ?? 'Mobile Legends')
                ->map(fn ($group, string $brand): array => [
                    'brand' => $brand,
                    'count' => $group->count(),
                    'revenue' => (int) $group->sum('sell_price'),
                    'profit' => (int) $group->sum('net_profit'),
                ])
                ->sortByDesc('revenue')
                ->values(),
        ]);
    }

    public function deposit(Request $request, TokovoucherService $tokovoucher): JsonResponse
    {
        $balanceInfo = $tokovoucher->getCachedBalance($request->boolean('refresh'));

        return response()->json([
            'ok' => true,
            'balance' => $balanceInfo,
            'presets' => $tokovoucher->depositMethodPresets(),
            'deposits' => TokovoucherDeposit::query()->latest()->limit(15)->get(),
        ]);
    }

    public function createDeposit(Request $request, TokovoucherService $tokovoucher): JsonResponse
    {
        $data = $request->validate([
            'nominal' => ['required', 'integer', 'min:1000', 'max:100000000'],
            'kode' => ['required', 'string', 'max:32', 'regex:/^[a-zA-Z0-9_-]+$/'],
        ]);

        $result = $tokovoucher->createDeposit((int) $data['nominal'], strtolower(trim($data['kode'])));

        if (! ($result['ok'] ?? false)) {
            return response()->json([
                'ok' => false,
                'message' => $result['message'] ?? 'Gagal membuat tiket deposit.',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Tiket deposit berhasil dibuat.',
            'deposit' => $result['deposit'] ?? null,
        ]);
    }

    public function whatsappStatus(BaileysService $baileys): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'driver' => (string) config('services.whatsapp.driver', 'starsender'),
            'gateway' => $baileys->getStatus(),
        ]);
    }

    public function whatsappRestart(BaileysService $baileys): JsonResponse
    {
        $res = $baileys->restart();
        ActivityLog::record('whatsapp.restart', 'Me-restart koneksi WhatsApp Gateway (Baileys) via API');

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function whatsappLogout(BaileysService $baileys): JsonResponse
    {
        $res = $baileys->logout();
        ActivityLog::record('whatsapp.logout', 'Logout perangkat WhatsApp Gateway (Baileys) via API');

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $logs = ActivityLog::query()
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = '%'.mb_strtolower($request->string('search')->trim()->toString()).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->whereRaw('LOWER(description) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(action) LIKE ?', [$term])
                        ->orWhereRaw("LOWER(COALESCE(user_name, '')) LIKE ?", [$term]);
                });
            })
            ->latest('id')
            ->paginate(30);

        return response()->json([
            'ok' => true,
            'data' => ActivityLogResource::collection($logs->getCollection()),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    public function settings(): JsonResponse
    {
        $defaultAdminPhones = config('services.whatsapp.admin_phones', '');
        if (is_array($defaultAdminPhones)) {
            $defaultAdminPhones = implode(',', array_filter(array_map('strval', $defaultAdminPhones)));
        }

        return response()->json([
            'ok' => true,
            'settings' => [
                'store_name' => AppSetting::getValue('store_name', (string) config('app.name', 'MYSTRÉ Store')),
                'bot_maintenance_mode' => AppSetting::getValue('bot_maintenance_mode', '0') === '1',
                'bot_maintenance_message' => AppSetting::getValue(
                    'bot_maintenance_message',
                    '🛠️ Maaf kak, sistem topup otomatis sedang dalam pemeliharaan sebentar. Silakan coba beberapa menit lagi atau hubungi *admin* ya 🙏'
                ),
                'admin_whatsapp_phones' => AppSetting::getValue('admin_whatsapp_phones', (string) $defaultAdminPhones),
                'bot_auto_resume_minutes' => (int) AppSetting::getValue('bot_auto_resume_minutes', (string) config('services.whatsapp.bot_auto_resume_minutes', 120)),
                'id_check_max_attempts' => (int) AppSetting::getValue('id_check_max_attempts', (string) config('services.whatsapp.id_check_max_attempts', 5)),
                'id_check_decay_minutes' => (int) AppSetting::getValue('id_check_decay_minutes', (string) config('services.whatsapp.id_check_decay_minutes', 15)),
                'mobile_latest_version' => AppSetting::getValue('mobile_latest_version', '1.0.1'),
                'mobile_min_version' => AppSetting::getValue('mobile_min_version', '1.0.0'),
                'mobile_apk_url' => AppSetting::getValue('mobile_apk_url', ''),
                'mobile_release_notes' => AppSetting::getValue('mobile_release_notes', 'Perbaikan tampilan tombol dan notifikasi operator.'),
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_name' => ['required', 'string', 'max:80'],
            'bot_maintenance_mode' => ['nullable', 'boolean'],
            'bot_maintenance_message' => ['required', 'string', 'max:500'],
            'admin_whatsapp_phones' => ['nullable', 'string', 'max:500'],
            'bot_auto_resume_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'id_check_max_attempts' => ['required', 'integer', 'min:1', 'max:50'],
            'id_check_decay_minutes' => ['required', 'integer', 'min:1', 'max:120'],
            'mobile_latest_version' => ['nullable', 'string', 'max:20'],
            'mobile_min_version' => ['nullable', 'string', 'max:20'],
            'mobile_apk_url' => ['nullable', 'string', 'max:500'],
            'mobile_release_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        AppSetting::setMany([
            'store_name' => trim($data['store_name']),
            'bot_maintenance_mode' => $request->boolean('bot_maintenance_mode') ? '1' : '0',
            'bot_maintenance_message' => trim($data['bot_maintenance_message']),
            'admin_whatsapp_phones' => trim((string) ($data['admin_whatsapp_phones'] ?? '')),
            'bot_auto_resume_minutes' => (string) $data['bot_auto_resume_minutes'],
            'id_check_max_attempts' => (string) $data['id_check_max_attempts'],
            'id_check_decay_minutes' => (string) $data['id_check_decay_minutes'],
            'mobile_latest_version' => trim((string) ($data['mobile_latest_version'] ?? '1.0.1')),
            'mobile_min_version' => trim((string) ($data['mobile_min_version'] ?? '1.0.0')),
            'mobile_apk_url' => trim((string) ($data['mobile_apk_url'] ?? '')),
            'mobile_release_notes' => trim((string) ($data['mobile_release_notes'] ?? '')),
        ]);

        ActivityLog::record('settings.update', 'Memperbarui pengaturan toko & bot WA via API');

        return $this->settings();
    }

    public function users(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'data' => UserResource::collection(User::query()->orderBy('id')->get()),
            'roles' => User::ROLE_LABELS,
            'available_permissions' => User::AVAILABLE_PERMISSIONS,
            'role_presets' => User::ROLE_PRESETS,
        ]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_OPERATOR, User::ROLE_CS, User::ROLE_FINANCE])],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(User::AVAILABLE_PERMISSIONS))],
        ]);

        $permissions = $data['permissions'] ?? (User::ROLE_PRESETS[$data['role']] ?? ['dashboard']);

        $created = User::query()->create([
            'name' => trim($data['name']),
            'email' => mb_strtolower(trim($data['email'])),
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
            'permissions' => array_values(array_unique($permissions)),
            'is_active' => true,
        ]);

        ActivityLog::record('user.create', "Membuat user {$created->email} via API", 'User', (string) $created->id);

        return response()->json([
            'ok' => true,
            'message' => "User {$created->name} berhasil dibuat.",
            'data' => new UserResource($created),
        ], 201);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        if ($user->isOwner()) {
            return response()->json([
                'ok' => false,
                'message' => 'Akun Owner utama dilindungi dan tidak dapat diubah.',
            ], 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:6'],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_OPERATOR, User::ROLE_CS, User::ROLE_FINANCE])],
            'is_active' => ['required', 'boolean'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(User::AVAILABLE_PERMISSIONS))],
        ]);

        $payload = [
            'name' => trim($data['name']),
            'email' => mb_strtolower(trim($data['email'])),
            'role' => $data['role'],
            'permissions' => array_values(array_unique($data['permissions'] ?? [])),
            'is_active' => (bool) $data['is_active'],
        ];

        if (! empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
        }

        $user->update($payload);

        if (! $user->is_active) {
            $user->tokens()->delete();
        }

        ActivityLog::record('user.update', "Memperbarui user {$user->email} via API", 'User', (string) $user->id);

        return response()->json([
            'ok' => true,
            'message' => "User {$user->name} diperbarui.",
            'data' => new UserResource($user->fresh()),
        ]);
    }

    public function destroyUser(User $user): JsonResponse
    {
        if ($user->isOwner()) {
            return response()->json([
                'ok' => false,
                'message' => 'Akun Owner utama dilindungi dan tidak dapat dihapus.',
            ], 403);
        }

        $email = $user->email;
        $user->tokens()->delete();
        $user->delete();

        ActivityLog::record('user.delete', "Menghapus user {$email} via API", 'User');

        return response()->json([
            'ok' => true,
            'message' => "User {$email} berhasil dihapus.",
        ]);
    }

    public function webhooks(Request $request): JsonResponse
    {
        $source = $request->string('source')->trim()->toString();

        $logs = WebhookLog::query()
            ->when($source !== '', fn ($q) => $q->where('source', $source))
            ->latest('id')
            ->paginate(25);

        $sources = WebhookLog::query()
            ->select('source')
            ->distinct()
            ->orderBy('source')
            ->pluck('source')
            ->values();

        return response()->json([
            'ok' => true,
            'data' => WebhookLogResource::collection($logs->getCollection()),
            'sources' => $sources,
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    public function notifications(Request $request, BaileysService $baileys): JsonResponse
    {
        $user = $request->user();
        $items = [];

        $attentionCount = 0;
        $unpaidCount = 0;
        $pausedChatsCount = 0;
        $waDisconnected = false;

        if ($user?->hasPermission('transactions.view')) {
            $attentionTrxs = Transaction::query()
                ->with('product:id,operator_name')
                ->where('payment_status', Transaction::PAY_PAID)
                ->whereIn('order_status', [Transaction::ORDER_FAILED, Transaction::ORDER_PROCESSING])
                ->latest('id')
                ->limit(15)
                ->get();

            $attentionCount = Transaction::query()
                ->where('payment_status', Transaction::PAY_PAID)
                ->whereIn('order_status', [Transaction::ORDER_FAILED, Transaction::ORDER_PROCESSING])
                ->count();

            $unpaidCount = Transaction::query()
                ->where('payment_status', Transaction::PAY_UNPAID)
                ->count();

            foreach ($attentionTrxs as $trx) {
                $isFailed = $trx->order_status === Transaction::ORDER_FAILED;
                $items[] = [
                    'id' => 'trx_'.$trx->id,
                    'type' => $isFailed ? 'transaction_failed' : 'transaction_processing',
                    'severity' => $isFailed ? 'danger' : 'warning',
                    'title' => $isFailed
                        ? "Order Gagal: {$trx->invoice_no}"
                        : "Order Masih Proses: {$trx->invoice_no}",
                    'subtitle' => "{$trx->product_name} · ".($trx->fail_reason ?: $trx->formattedAccountLabel()),
                    'target' => 'transaction',
                    'target_id' => $trx->id,
                    'created_at' => $trx->updated_at?->toIso8601String(),
                ];
            }

            $recentNewTrxs = Transaction::query()
                ->where('created_at', '>=', now()->subMinutes(10))
                ->latest('id')
                ->limit(5)
                ->get();

            foreach ($recentNewTrxs as $trx) {
                $existingId = 'trx_'.$trx->id;
                if (collect($items)->contains('id', $existingId)) {
                    continue;
                }
                $items[] = [
                    'id' => 'new_trx_'.$trx->id,
                    'type' => 'transaction_new',
                    'severity' => 'info',
                    'title' => "Order Masuk: {$trx->invoice_no}",
                    'subtitle' => "{$trx->product_name} · Rp ".number_format((int) $trx->sell_price, 0, ',', '.'),
                    'target' => 'transaction',
                    'target_id' => $trx->id,
                    'created_at' => $trx->created_at?->toIso8601String(),
                ];
            }
        }

        if ($user?->hasPermission('inbox')) {
            $pausedSessions = BotSession::query()
                ->where('is_bot_paused', true)
                ->orderByDesc('updated_at')
                ->limit(15)
                ->get();

            $pausedChatsCount = BotSession::query()
                ->where('is_bot_paused', true)
                ->count();

            foreach ($pausedSessions as $session) {
                $name = $session->customer_name ?: $session->phone;
                $items[] = [
                    'id' => 'inbox_'.$session->phone,
                    'type' => 'inbox_manual',
                    'severity' => 'warning',
                    'title' => "Chat CS Manual: {$name}",
                    'subtitle' => "{$session->phone} · Bot sedang dijeda",
                    'target' => 'inbox',
                    'target_phone' => $session->phone,
                    'created_at' => $session->updated_at?->toIso8601String(),
                ];
            }

            $recentIncomingChats = ChatLog::query()
                ->where('direction', 'IN')
                ->where('created_at', '>=', now()->subMinutes(10))
                ->latest('id')
                ->limit(5)
                ->get();

            foreach ($recentIncomingChats as $chat) {
                $items[] = [
                    'id' => 'chat_in_'.$chat->id,
                    'type' => 'chat_incoming',
                    'severity' => 'info',
                    'title' => "Pesan WA Masuk ({$chat->phone})",
                    'subtitle' => mb_strimwidth((string) $chat->message, 0, 90, '...'),
                    'target' => 'inbox',
                    'target_phone' => $chat->phone,
                    'created_at' => $chat->created_at?->toIso8601String(),
                ];
            }
        }

        if ($user?->hasPermission('whatsapp')) {
            $waStatus = $baileys->getStatus();
            $status = strtolower((string) ($waStatus['status'] ?? 'offline'));
            if (! in_array($status, ['open', 'connected'], true)) {
                $waDisconnected = true;
                $items[] = [
                    'id' => 'wa_gateway_status',
                    'type' => 'whatsapp_disconnected',
                    'severity' => 'danger',
                    'title' => 'WhatsApp Gateway Terputus',
                    'subtitle' => "Status saat ini: {$status}".(! empty($waStatus['last_error']) ? " ({$waStatus['last_error']})" : ''),
                    'target' => 'whatsapp',
                    'created_at' => now()->toIso8601String(),
                ];
            }
        }

        $totalBadge = $attentionCount + $pausedChatsCount + ($waDisconnected ? 1 : 0);

        return response()->json([
            'ok' => true,
            'counts' => [
                'attention_transactions' => $attentionCount,
                'unpaid_transactions' => $unpaidCount,
                'paused_chats' => $pausedChatsCount,
                'wa_disconnected' => $waDisconnected ? 1 : 0,
                'total' => $totalBadge,
            ],
            'items' => $items,
        ]);
    }

    public function appVersion(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'latest_version' => AppSetting::getValue('mobile_latest_version', '1.0.1'),
            'min_version' => AppSetting::getValue('mobile_min_version', '1.0.0'),
            'download_url' => AppSetting::getValue('mobile_apk_url', ''),
            'release_notes' => AppSetting::getValue('mobile_release_notes', 'Perbaikan tampilan tombol dan notifikasi operator.'),
        ]);
    }
}
