<?php

namespace App\Models;

use App\Domain\Access\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $shareable_type
 * @property string $shareable_id
 * @property int|null $user_id
 * @property string $email
 * @property Role $role
 * @property Carbon|null $joined_at
 * @property-read User|null $user
 */
class Membership extends Model
{
    protected $fillable = ['shareable_type', 'shareable_id', 'user_id', 'email', 'role', 'invited_by_id', 'joined_at'];

    protected function casts(): array
    {
        return ['role' => Role::class, 'joined_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shareable(): Trip|MergedTrip
    {
        return $this->shareable_type === 'merged'
            ? MergedTrip::query()->findOrFail($this->shareable_id)
            : Trip::query()->findOrFail($this->shareable_id);
    }
}
