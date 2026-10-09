<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who stands behind a tractor owner's account: a company (name + VÖEN) or a
 * person (FIN + ID card). `drives_self` means the owner drives their own
 * tractor, so offers default to "I'll drive it myself" (FLOWS.md "Traktor işi").
 */
class OwnerProfile extends Model
{
    public const COMPANY = 'company';

    public const PERSON = 'person';

    protected $fillable = ['user_id', 'kind', 'business_name', 'voen', 'fin', 'id_document_path', 'drives_self'];

    protected function casts(): array
    {
        return ['drives_self' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** The FIN with all but the last two characters hidden. */
    public function maskedFin(): ?string
    {
        return $this->fin ? str_repeat('•', max(strlen($this->fin) - 2, 0)).substr($this->fin, -2) : null;
    }
}
