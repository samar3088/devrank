<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A platform limit changed by the super admin; config/devrank.php holds the defaults. */
class Setting extends Model
{
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['key', 'value', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    public static function limit(string $name): int
    {
        return static::whereKey($name)->value('value') ?? (int) config("devrank.limits.{$name}");
    }
}
