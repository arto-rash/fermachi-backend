<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiMessage extends Model
{
    /** @use HasFactory<\Database\Factories\AiMessageFactory> */
    use HasFactory;

    protected $fillable = [
        'ai_conversation_id',
        'role',
        'content',
        'attachment_url',
        'meta',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    /** @return list<array<string, mixed>> */
    public function cards(): array
    {
        return array_values((array) ($this->meta['cards'] ?? []));
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }
}
