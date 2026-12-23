<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A person's own key for an AI provider. It reads the emails forwarded to trips they own, and
 * never leaves the server again.
 *
 * @property int $user_id
 * @property string $provider
 * @property string $key
 */
class AiKey extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'user_id';

    protected $fillable = ['user_id', 'provider', 'key'];

    protected $hidden = ['key'];

    protected function casts(): array
    {
        return ['key' => 'encrypted'];
    }
}
