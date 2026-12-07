<?php

namespace App\Jobs;

use App\Services\BaileysService;
use App\Services\StarSenderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendWhatsappJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public string $phone,
        public string $message,
        public ?string $mediaUrl = null,
        public string $senderType = 'BOT',
    ) {}

    public function handle(StarSenderService $starSender, BaileysService $baileys): void
    {
        $driver = (string) config('services.whatsapp.driver', 'starsender');
        $gateway = $driver === 'baileys' ? $baileys : $starSender;

        if ($this->mediaUrl) {
            $gateway->sendMedia($this->phone, $this->mediaUrl, $this->message, null, $this->senderType);

            return;
        }

        $gateway->sendText($this->phone, $this->message, null, $this->senderType);
    }
}
