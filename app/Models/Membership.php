<?php

namespace App\Models;

use App\Domain\Access\InvitationStatus;
use App\Domain\Access\Role;
use App\Domain\Mail\ReplyAddress;
use App\Domain\Trips\RideNews;
use App\Jobs\RevokeAdmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @phpstan-import-type RideArray from RideNews
 *
 * @property int $id
 * @property string $trip_id
 * @property int|null $user_id
 * @property string $email
 * @property Role $role
 * @property int|null $invited_by_id
 * @property Carbon|null $joined_at
 * @property int|null $provider_invitation_id
 * @property InvitationStatus|null $invitation_status
 * @property bool $comment_emails whether they get emails about new comments
 * @property bool $ride_emails and about their own rides (App\Domain\Trips\RideNews)
 * @property array{known: array<string, RideArray>, unsent: array<string, RideArray>|null}|null $ride_news their rides as they last knew them, while an email about changes waits. While it is being sent, `unsent` is as they knew them before it, and `known` after
 * @property string|null $calendar_token part of the address of their calendar (App\Domain\Trips\CalendarLink)
 * @property string|null $reply_token part of the address their replies go to
 * @property-read Trip $trip
 * @property-read User|null $user
 */
class Membership extends Model
{
    protected $fillable = ['trip_id', 'user_id', 'email', 'role', 'invited_by_id', 'joined_at', 'invitation_status', 'comment_emails', 'ride_emails', 'ride_news'];

    protected $hidden = ['reply_token', 'ride_news', 'calendar_token', 'calendar_hash'];

    protected function casts(): array
    {
        return ['role' => Role::class, 'joined_at' => 'datetime', 'invitation_status' => InvitationStatus::class, 'comment_emails' => 'boolean', 'ride_emails' => 'boolean', 'ride_news' => 'array', 'calendar_token' => 'encrypted'];
    }

    protected static function booted(): void
    {
        static::creating(function (Membership $membership): void {
            $membership->reply_token ??= ReplyAddress::newToken();
        });
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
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
}
