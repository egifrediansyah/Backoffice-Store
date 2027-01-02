<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isOwner = (bool) $request->user()?->isOwner();

        return [
            'id' => $this->id,
            'invoice_no' => $this->invoice_no,
            'customer_phone' => $this->customer_phone,
            'product_id' => $this->product_id,
            'product_code' => $this->product_code,
            'product_name' => $this->product_name,
            'game' => $this->whenLoaded('product', fn (): string => $this->product?->effectiveGameName() ?? 'Mobile Legends', 'Mobile Legends'),
            'quantity' => $this->effectiveQuantity(),
            'game_id' => $this->game_id,
            'server_id' => $this->server_id,
            'nickname' => $this->nickname,
            'account_label' => $this->formattedAccountLabel(),
            'sell_price' => (int) $this->sell_price,
            'unique_code' => (int) ($this->unique_code ?? 0),
            'cost_price' => $this->when($isOwner, (int) $this->cost_price),
            'payment_fee' => $this->when($isOwner, (int) $this->payment_fee),
            'net_profit' => $this->when($isOwner, (int) $this->net_profit),
            'payment_status' => $this->payment_status,
            'order_status' => $this->order_status,
            'supplier_trx_id' => $this->supplier_trx_id,
            'supplier_provider' => $this->supplier_provider,
            'serial_number' => $this->serial_number,
            'fail_reason' => $this->failureReasonForDisplay(),
            'unit_results' => $this->unit_results,
            'payment_expired_at' => $this->payment_expired_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'has_legacy_refund_request' => $this->hasLegacyRefundRequest(),
            'refund_status_label' => $this->refundStatusForDisplay(),
            'has_refund_destination' => $this->refundDestination() !== null,
            'refunded_at' => $this->refunded_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
