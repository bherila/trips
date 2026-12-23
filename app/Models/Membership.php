<?php

namespace App\Models;

use App\Domain\Access\InvitationStatus;
use App\Domain\Access\Role;
use App\Jobs\RevokeAdmission;
use Illuminate\Database\Eloquent\Builder;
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
 * @property int|null $invited_by_id
 * @property Carbon|null $joined_at
 * @property int|null $provider_invitation_id
 * @property InvitationStatus|null $invitation_status
 * @property-read User|null $user
 */
class Membership extends Model
{
    protected $fillable = ['shareable_type', 'shareable_id', 'user_id', 'email', 'role', 'invited_by_id', 'joined_at', 'invitation_status'];

    protected function casts(): array
    {
        return ['role' => Role::class, 'joined_at' => 'datetime', 'invitation_status' => InvitationStatus::class];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Every invitation still waiting for this address to sign in.
     *
     * @return Builder<Membership>
     */
    public static function waitingFor(string $email): Builder
    {
        return self::query()->where('email', $email)->whereNull('user_id');
    }

    /** Call when this row is deleted, with the row as it was then. */
    public function endInvitation(): void
    {
        if ($this->user_id === null && $this->provider_invitation_id !== null && $this->invited_by_id !== null) {
            RevokeAdmission::dispatch($this->email, $this->provider_invitation_id, $this->invited_by_id)->afterCommit();
        }
    }

    public function shareable(): Trip|MergedTrip
    {
        return $this->shareable_type === 'merged'
            ? MergedTrip::query()->findOrFail($this->shareable_id)
            : Trip::query()->findOrFail($this->shareable_id);
    }
}
