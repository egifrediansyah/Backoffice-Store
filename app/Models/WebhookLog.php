<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookLog extends Model
{
    protected $fillable = [
        'source',
        'event',
        'reference',
        'payload',
        'http_status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'http_status' => 'integer',
        ];
    }
}
