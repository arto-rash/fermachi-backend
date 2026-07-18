<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A single admin-editable setting, stored as key + JSON value. Read through the
 * static helpers so callers never touch the row directly.
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    /** The stored value for a key, or $default when absent. */
    public static function getValue(string $key, mixed $default = null): mixed
    {
        return static::query()->where('key', $key)->first()?->value ?? $default;
    }

    /** Upsert a key's value. */
    public static function putValue(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
