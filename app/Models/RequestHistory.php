<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Private diagnostic copies, never an input to an import or a connected app.
 *
 * @property int|null $user_id
 * @property string|null $trip_id
 * @property string $operation
 * @property string $outcome
 * @property array<string, mixed>|null $payload
 */
final class RequestHistory extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'trip_id', 'forwarded_email_id', 'operation', 'outcome', 'payload'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array'];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<=', now()->subMonthsNoOverflow(12));
    }

    /** @param array<string, mixed>|null $payload */
    public static function record(?int $userId, ?string $tripId, string $operation, string $outcome, ?array $payload = null, ?string $emailId = null): void
    {
        self::attempt(fn () => self::query()->create([
            'user_id' => $userId, 'trip_id' => $tripId, 'operation' => $operation, 'outcome' => $outcome,
            'forwarded_email_id' => $emailId, 'payload' => $userId === null ? null : $payload,
        ]));
    }

    /**
     * Never recreate a copy that someone has cleared while the reader was working.
     *
     * @param  array<string, mixed>  $diagnostics
     */
    public static function finishMail(ForwardedEmail $email, array $diagnostics): void
    {
        self::attempt(function () use ($email, $diagnostics): void {
            $entry = self::query()->where('forwarded_email_id', $email->id)->first();
            if ($entry === null) {
                return;
            }
            $entry->outcome = $email->status->value;
            if ($diagnostics !== [] || $email->note !== null) {
                $entry->payload = array_merge($entry->payload ?? [], $diagnostics, ['note' => $email->note]);
            }
            $entry->save();
        });
    }

    /** A diagnostic failure must never cause a successful write to be retried. */
    private static function attempt(callable $write): void
    {
        try {
            $write();
        } catch (Throwable $problem) {
            // Exception messages can contain SQL bindings. Never log those or the request.
            rescue(fn () => Log::warning('Could not save request history.', ['type' => $problem::class]), report: false);
        }
    }
}
