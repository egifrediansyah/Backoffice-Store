<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

class ActivityLog extends Model
{
    protected $fillable = [
        'user_id',
        'user_name',
        'user_email',
        'action',
        'subject_type',
        'subject_id',
        'description',
        'properties',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Record an operator/owner audit event.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function record(
        string $action,
        string $description,
        ?string $subjectType = null,
        string|int|null $subjectId = null,
        array $properties = [],
    ): void {
        $actor = Auth::user();

        static::query()->create([
            'user_id' => $actor?->id,
            'user_name' => $actor?->name ?? 'System',
            'user_email' => $actor?->email,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId !== null ? (string) $subjectId : null,
            'description' => $description,
            'properties' => $properties !== [] ? $properties : null,
            'ip_address' => request()?->ip(),
        ]);
    }
}
