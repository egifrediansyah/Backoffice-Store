<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sellPrice = (int) $this->sell_price;
        $costPrice = (int) $this->cost_price;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'provider_code' => $this->provider_code,
            'service_type' => $this->service_type ?: 'game',
            'game' => $this->effectiveGameName(),
            'operator_id' => $this->operator_id,
            'jenis_name' => $this->jenis_name,
            'name' => $this->name,
            'category' => $this->category,
            'region' => strtoupper($this->region ?: 'ID'),
            'cost_price' => $costPrice,
            'sell_price' => $sellPrice,
            'profit' => $sellPrice - $costPrice,
            'is_active' => (bool) $this->is_active,
            'show_in_bot' => (bool) $this->show_in_bot,
            'show_in_web' => (bool) ($this->show_in_web ?? true),
            'has_manual_price' => (bool) ($this->has_manual_price ?? false),
            'has_custom_name' => (bool) ($this->has_custom_name ?? false),
            'image_url' => $this->image_url,
            'supplier_active' => (bool) $this->supplier_active,
            'sort_order' => (int) $this->sort_order,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
