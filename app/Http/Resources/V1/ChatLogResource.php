<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rawMedia = $this->media_url;
        $mediaType = 'none';
        $resolvedUrl = null;

        if (is_string($rawMedia) && $rawMedia !== '') {
            if ($rawMedia === 'pruned://expired') {
                $mediaType = 'pruned';
            } elseif (str_starts_with($rawMedia, 'baileys://')) {
                $mediaType = 'legacy_unavailable';
            } elseif (str_starts_with($rawMedia, '/storage/') || preg_match('/\.(jpg|jpeg|png|webp|gif)(\?|$)/i', $rawMedia) === 1) {
                $mediaType = 'image';
                $resolvedUrl = str_starts_with($rawMedia, '/') ? url($rawMedia) : $rawMedia;
            } else {
                $mediaType = 'link';
                $resolvedUrl = str_starts_with($rawMedia, '/') ? url($rawMedia) : $rawMedia;
            }
        }

        return [
            'id' => $this->id,
            'phone' => $this->phone,
            'direction' => $this->direction,
            'sender_type' => $this->sender_type,
            'message' => $this->message,
            'media_url' => $resolvedUrl,
            'media_type' => $mediaType,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
