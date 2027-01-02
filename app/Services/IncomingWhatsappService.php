<?php

namespace App\Services;

use App\Models\BotSession;
use App\Models\ChatLog;
use App\Models\WebhookLog;
use App\Support\PhoneHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class IncomingWhatsappService
{
    public function __construct(private BotFlowService $botFlow, private BotIntentParser $intent) {}

    public function handleWebhook(
        Request $request,
        string $source,
        string $expectedSecret,
        string $configuredBotPhone,
    ): JsonResponse {
        $decoded = json_decode($request->getContent(), true);
        $payload = is_array($decoded) && $decoded !== [] ? $decoded : $request->all();

        $rawMediaBase64 = is_string($payload['media_base64'] ?? null) ? $payload['media_base64'] : null;
        $mediaMime = is_string($payload['media_mime'] ?? null) ? $payload['media_mime'] : 'image/jpeg';
        unset($payload['media_base64']);

        if ($expectedSecret !== '' && ! hash_equals($expectedSecret, (string) ($request->header('X-Webhook-Secret') ?? $request->query('secret', '')))) {
            return response()->json(['status' => false, 'message' => 'Unauthorized webhook'], 403);
        }

        $rawFrom = (string) ($payload['from'] ?? data_get($payload, 'sender') ?? '');
        $message = (string) ($payload['message'] ?? data_get($payload, 'body') ?? '');
        $quotedMessage = trim((string) ($payload['quoted_message'] ?? $payload['quotedText'] ?? ''));
        $messageId = $payload['id'] ?? $payload['message_id'] ?? null;
        $isGroup = (bool) ($payload['isGroup'] ?? false) || str_contains($rawFrom, '@g.us');
        $fromMe = (bool) ($payload['fromMe'] ?? false);
        $isManualAdminReply = (bool) ($payload['isManualAdminReply'] ?? false);

        $phone = PhoneHelper::normalize($rawFrom);
        $botPhone = PhoneHelper::normalize($configuredBotPhone);
        $mediaUrl = $this->storeIncomingMedia($rawMediaBase64, $mediaMime) ?? ($payload['file'] ?? null);
        $targetInvoiceNo = $this->extractTargetInvoice($message, $quotedMessage);

        $isRefundDestinationMessage = ! $fromMe && ! $isGroup
            && ($this->intent->parseRefundDestination($message) !== null
                || (substr_count($message, '|') >= 2 && preg_match('/\|\s*\+?[0-9][0-9 .-]*\s*\|/', $message) === 1)
                || preg_match('/\h\+?[0-9][0-9 .-]{5,}\h+a\.n\.?(?=\h|\s*\z)/iu', $message) === 1);
        $loggedMessage = $isRefundDestinationMessage ? '[Data tujuan refund disembunyikan]' : $message;
        $loggedPayload = $isRefundDestinationMessage ? ['message' => $loggedMessage] : $payload;

        WebhookLog::query()->create([
            'source' => $source,
            'event' => $isManualAdminReply ? 'manual_admin_reply' : 'incoming_message',
            'reference' => $phone ?: null,
            'payload' => $loggedPayload,
            'http_status' => 200,
        ]);

        if ($isGroup || $phone === '' || ($botPhone !== '' && $phone === $botPhone)) {
            return response()->json(['status' => true, 'ignored' => true]);
        }

        if ($fromMe) {
            if (! $isManualAdminReply || (trim($message) === '' && $mediaUrl === null)) {
                return response()->json(['status' => true, 'ignored' => true]);
            }

            if ($messageId && ChatLog::query()->where('external_message_id', $messageId)->exists()) {
                return response()->json(['status' => true, 'duplicate' => true]);
            }

            ChatLog::query()->create([
                'phone' => $phone,
                'direction' => 'OUT',
                'sender_type' => 'ADMIN',
                'message' => $message,
                'media_url' => $mediaUrl,
                'external_message_id' => $messageId,
                'raw_payload' => $payload,
            ]);

            $shouldResumeBot = preg_match('/(?:^|\s)(?:#bot|#resume|#selesai|\/bot|\/resume)(?=$|\s|[!.,])/i', $message) === 1;

            BotSession::query()->updateOrCreate(
                ['phone' => $phone],
                [
                    'is_bot_paused' => ! $shouldResumeBot,
                    'paused_at' => $shouldResumeBot ? null : now(),
                ],
            );

            return response()->json([
                'status' => true,
                'manual_admin_reply' => true,
                'bot_resumed' => $shouldResumeBot,
            ]);
        }

        if ($messageId && ChatLog::query()->where('external_message_id', $messageId)->exists()) {
            return response()->json(['status' => true, 'duplicate' => true]);
        }

        ChatLog::query()->create([
            'phone' => $phone,
            'direction' => 'IN',
            'sender_type' => 'USER',
            'message' => $loggedMessage,
            'media_url' => $mediaUrl,
            'external_message_id' => $messageId,
            'raw_payload' => $loggedPayload,
        ]);

        BotSession::query()->where('phone', $phone)->update(['updated_at' => now()]);

        $customerName = $payload['pushName'] ?? $payload['name'] ?? null;

        if ($mediaUrl !== null) {
            $this->botFlow->handleIncomingMedia(
                $phone,
                (string) $mediaUrl,
                trim($message) !== '' ? $message : null,
                $targetInvoiceNo,
                is_string($customerName) ? $customerName : null,
            );
        } elseif (trim($message) !== '') {
            $this->botFlow->handleIncomingMessage(
                $phone,
                $message,
                is_string($customerName) ? $customerName : null,
                $targetInvoiceNo,
                authenticatedGateway: $expectedSecret !== '' && $source === config('services.whatsapp.driver', 'starsender'),
            );
        }

        return response()->json(['status' => true]);
    }

    private function storeIncomingMedia(?string $base64, string $mime): ?string
    {
        if ($base64 === null || trim($base64) === '') {
            return null;
        }

        $decoded = base64_decode($base64, true);
        if ($decoded === false || $decoded === '' || strlen($decoded) > 10 * 1024 * 1024) {
            return null;
        }

        $ext = match (strtolower(trim($mime))) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'jpg',
        };

        $compressed = $this->compressImageBytes($decoded);
        if ($compressed !== null) {
            $decoded = $compressed;
            $ext = 'jpg';
        }

        $path = 'chat-media/'.now()->format('Ymd').'/'.Str::random(16).'.'.$ext;
        Storage::disk('public')->put($path, $decoded);

        return '/storage/'.$path;
    }

    /**
     * Resize oversized incoming chat images to max 1280px and compress as JPEG to save disk space.
     */
    private function compressImageBytes(string $rawBytes): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return null;
        }

        $source = @imagecreatefromstring($rawBytes);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);

        if ($width <= 0 || $height <= 0) {
            imagedestroy($source);

            return null;
        }

        $maxSide = 1280;
        $targetWidth = $width;
        $targetHeight = $height;

        if ($width > $maxSide || $height > $maxSide) {
            $ratio = min($maxSide / $width, $maxSide / $height);
            $targetWidth = max(1, (int) round($width * $ratio));
            $targetHeight = max(1, (int) round($height * $ratio));
        }

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($canvas === false) {
            imagedestroy($source);

            return null;
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, 78);
        $jpegBytes = ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($source);

        if (! is_string($jpegBytes) || $jpegBytes === '') {
            return null;
        }

        if ($targetWidth === $width && $targetHeight === $height && strlen($jpegBytes) >= strlen($rawBytes)) {
            return null;
        }

        return $jpegBytes;
    }

    private function extractTargetInvoice(string $message, string $quotedMessage): ?string
    {
        foreach ([$message, $quotedMessage] as $text) {
            if ($text !== '' && preg_match('/\b(INV-\d{8}-[A-Z0-9]+)\b/i', $text, $matches) === 1) {
                return strtoupper($matches[1]);
            }
        }

        return null;
    }
}
