<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LegalDocument extends Model
{
    protected $fillable = [
        'slug',
        'locale',
        'title',
        'intro',
        'sections',
        'body',
    ];

    protected function casts(): array
    {
        return [
            'sections' => 'array',
        ];
    }
}
