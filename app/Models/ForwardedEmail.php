<?php

namespace App\Models;

use App\Domain\Mail\EmailStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An email forwarded to a trip, and what came of it. Only people who can edit the trip see it.
 *
 * @property string $id
 * @property string $trip_id
 * @property int|null $actor_id
 * @property string $from_address
 * @property string $subject
 * @property EmailStatus $status
 * @property string|null $note
 * @property array{text: string, sent_at: string, attachments: list<array{name: string, token: string}>}|null $content
 * @property list<array{plan_id: string, before: array<string, mixed>|null, after: array<string, mixed>}>|null $changes
 * @property Carbon $updated_at
 * @property-read Trip $trip
 */
class ForwardedEmail extends Model
{
    use HasUlids;
    use MassPrunable;

    /** Days without a change until the row, and any content still on it, is deleted. */
    public const KEEP_DAYS = 30;

    /** A read that has not finished after this long was lost, and can be asked for again. */
    public const STUCK_MINUTES = 30;

    protected $fillable = ['trip_id', 'source_key', 'actor_id', 'from_address', 'subject', 'status', 'note', 'content', 'changes'];

    protected $hidden = ['content', 'changes'];

    protected function casts(): array
    {
        return ['status' => EmailStatus::class, 'content' => 'encrypted:array', 'changes' => 'encrypted:array'];
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('updated_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /**
     * Ends the read. The content is kept only while there is a reason to read it again.
     *
     * @param  list<array{plan_id: string, before: array<string, mixed>|null, after: array<string, mixed>}>  $changes
     * @param  array<string, mixed>  $diagnostics
     */
    public function finish(EmailStatus $status, ?string $note, array $changes = [], array $diagnostics = []): void
    {
        $this->fill(['status' => $status, 'note' => $note, 'changes' => $changes === [] ? null : $changes]);
        if ($status !== EmailStatus::Failed) {
            $this->content = null;
        }
        $this->save();
        RequestHistory::finishMail($this, $diagnostics);
    }

    public function canBeRead(): bool
    {
        return $this->status === EmailStatus::Held || $this->status === EmailStatus::Failed
            || ($this->status === EmailStatus::Reading && $this->updated_at->lt(now()->subMinutes(self::STUCK_MINUTES)));
    }

    /** @return list<self> what nobody has read yet, newest first */
    public static function waitingOn(Trip $trip): array
    {
        return array_values($trip->emails()->whereIn('status', [EmailStatus::Held, EmailStatus::Failed, EmailStatus::Reading])
            ->whereNotNull('content')->latest('id')->limit(50)->get()->filter->canBeRead()->all());
    }

    /** Takes it to be read as this person. False when someone else is reading it, or it needs no reading. */
    public function claimFor(User $reader): bool
    {
        return DB::transaction(function () use ($reader): bool {
            $email = self::query()->lockForUpdate()->findOrFail($this->id);

            return $email->canBeRead() && $email->fill(['status' => EmailStatus::Reading, 'actor_id' => $reader->id, 'note' => null])->touch();
        });
    }

    /** @return array{id: string, from: string, subject: string, status: string, note: string|null, can_read: bool} */
    public function present(): array
    {
        return ['id' => $this->id, 'from' => $this->from_address, 'subject' => $this->subject, 'status' => $this->status->value, 'note' => $this->note, 'can_read' => $this->canBeRead()];
    }
}
