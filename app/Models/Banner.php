<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Banner extends Model
{
    /** @use HasFactory<\Database\Factories\BannerFactory> */
    use HasFactory;

    protected $fillable = [
        'title',
        'show_title',
        'image_url',
        'image_width',
        'image_height',
        'crop_x',
        'crop_y',
        'crop_w',
        'crop_h',
        'link_url',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'show_title' => 'boolean',
            'sort_order' => 'integer',
            'image_width' => 'integer',
            'image_height' => 'integer',
            'crop_x' => 'float',
            'crop_y' => 'float',
            'crop_w' => 'float',
            'crop_h' => 'float',
        ];
    }

    /** Only banners that should currently be shown to members. */
    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    /** Carousel order: manual sort_order first, then newest. */
    public function scopeOrdered(Builder $q): Builder
    {
        return $q->orderBy('sort_order')->latest();
    }
}
