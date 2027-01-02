<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformSetting extends Model
{
    protected $fillable = ['preference_matching', 'limits', 'mail_settings'];

    protected $hidden = ['mail_settings'];

    protected function casts(): array
    {
        return [
            'preference_matching' => 'boolean',
            'limits' => 'array',
            'mail_settings' => 'encrypted:array',
        ];
    }

    public static function current(): self
    {
        return static::query()->firstOrCreate([]);
    }
}
