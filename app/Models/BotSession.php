<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BotSession extends Model
{
    public const STATE_IDLE = 'IDLE';

    public const STATE_SELECT_GAME = 'SELECT_GAME';

    public const STATE_SELECT_PRODUCT = 'SELECT_PRODUCT';

    public const STATE_AWAITING_CHECK_ID = 'AWAITING_CHECK_ID';

    public const STATE_AWAITING_GAME_ID = 'AWAITING_GAME_ID';

    public const STATE_CONFIRM_ORDER = 'CONFIRM_ORDER';

    public const STATE_FAILED_ORDER_CHOICE = 'FAILED_ORDER_CHOICE';

    public const STATE_AWAITING_REFUND_ACCOUNT = 'AWAITING_REFUND_ACCOUNT';

    protected $fillable = [
        'phone',
        'customer_name',
        'state',
        'context',
        'is_bot_paused',
        'paused_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'is_bot_paused' => 'boolean',
            'paused_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function resetState(bool $preserveVerifiedAccount = false): void
    {
        $newContext = null;

        if ($preserveVerifiedAccount && is_array($this->context)) {
            $preserved = [];

            if (! empty($this->context['verified_account'])) {
                $preserved['verified_account'] = $this->context['verified_account'];
            }

            if (! empty($this->context['saved_accounts']) && is_array($this->context['saved_accounts'])) {
                $preserved['saved_accounts'] = $this->context['saved_accounts'];
            }

            if (! empty($this->context['last_order'])) {
                $preserved['last_order'] = $this->context['last_order'];
            }

            if ($preserved !== []) {
                $newContext = $preserved;
            }
        }

        $this->update([
            'state' => self::STATE_IDLE,
            'context' => $newContext,
            'expires_at' => $newContext !== null ? now()->addMinutes(30) : null,
        ]);
    }
}
