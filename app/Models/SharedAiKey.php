<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The site's own AI key, for people who have not added theirs. There is one row, or none.
 *
 * @property string $provider
 * @property string $key
 * @property int $daily_limit_cents what each person may spend with it in a day (UTC)
 */
class SharedAiKey extends Model
{
    public const ID = 1;

    public $incrementing = false;

    protected $table = 'shared_ai_key';

    protected $fillable = ['id', 'provider', 'key', 'daily_limit_cents'];

    protected $hidden = ['key'];

    protected function casts(): array
    {
        return ['key' => 'encrypted', 'daily_limit_cents' => 'integer'];
    }

    public static function current(): ?self
    {
        return self::query()->find(self::ID);
    }
}
