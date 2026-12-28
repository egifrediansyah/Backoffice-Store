<?php

namespace App\Http\Resources\V1;

use App\Models\AppSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BotSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Same rule as BotFlowService auto-resume.
        $minutes = $this->is_bot_paused && $this->paused_at
            ? (int) (AppSetting::getValue('bot_auto_resume_minutes') ?? config('services.whatsapp.bot_auto_resume_minutes', 120))
            : 0;

        return [
            'id' => $this->id,
            'phone' => $this->phone,
            'customer_name' => $this->customer_name,
            'state' => $this->state,
            'is_bot_paused' => (bool) $this->is_bot_paused,
            'paused_at' => $this->paused_at?->toIso8601String(),
            'bot_resumes_at' => $minutes > 0 ? $this->paused_at->copy()->addMinutes($minutes)->toIso8601String() : null,
            'selected_game' => is_array($this->context) ? ($this->context['selected_game'] ?? null) : null,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
