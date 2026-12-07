<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BotSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'phone' => $this->phone,
            'customer_name' => $this->customer_name,
            'state' => $this->state,
            'is_bot_paused' => (bool) $this->is_bot_paused,
            'paused_at' => $this->paused_at?->toIso8601String(),
            'selected_game' => is_array($this->context) ? ($this->context['selected_game'] ?? null) : null,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
