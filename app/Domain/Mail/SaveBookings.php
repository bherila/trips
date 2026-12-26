<?php

namespace App\Domain\Mail;

use App\Domain\Access\Viewer;
use App\Domain\Plans\Airports;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\SavePlan;
use App\Http\Requests\PlanRequest;
use App\Models\ForwardedEmail;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Puts the bookings an email held on its trip, as the person who sent or approved it: the same
 * rules, rights and limits as the plan form. A booking already there is updated, not repeated.
 * What changed is kept on the email, so it can be undone.
 */
final class SaveBookings
{
    public const MAX_BOOKINGS = 20;

    public function __construct(private readonly SavePlan $save) {}

    /** @param list<array<mixed>> $bookings from EmailReader, unchecked */
    public function save(ForwardedEmail $email, User $actor, array $bookings): void
    {
        DB::transaction(function () use ($email, $actor, $bookings): void {
            $email = ForwardedEmail::query()->lockForUpdate()->findOrFail($email->id);
            if ($email->status !== EmailStatus::Reading) {
                return;
            }
            $trip = $email->trip()->firstOrFail();
            $viewer = Viewer::of($actor, $trip)->mustEdit();
            // Before its plans, in the order everything else locks them.
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            $plans = $trip->plans()->with(['trip', 'travelers'])->orderBy('starts_at')->lockForUpdate()->get()->keyBy('id')->all();

            $results = $changes = $added = $changed = $cancelled = [];
            $unread = max(0, count($bookings) - self::MAX_BOOKINGS);
            foreach (array_slice($bookings, 0, self::MAX_BOOKINGS) as $index => $booking) {
                $results[$index] = ['outcome' => 'invalid'];
                foreach (['kind', 'start_date', 'start_place', 'end_place'] as $field) {
                    if (is_string($booking[$field] ?? null)) {
                        $results[$index][$field] = mb_substr(mb_scrub($booking[$field]), 0, 160);
                    }
                }
                $data = self::clean($booking);
                if ($data === null) {
                    $unread++;

                    continue;
                }
                $named = self::travelers($booking, $trip);
                $plan = self::match($data, $plans, $named['travelers'] ?? array_filter([$viewer->traveler()?->id]));
                if (($booking['cancelled'] ?? false) === true) {
                    $results[$index]['outcome'] = 'cancelled';
                    $cancelled[] = $plan->title ?? $data['title'];

                    continue;
                }

                try {
                    if ($plan === null) {
                        $changes[] = self::change($this->save->create($actor, $trip, $data + $named), $viewer, null);
                        $results[$index]['outcome'] = 'added';
                        $added[] = $data['title'];
                    } else {
                        // One booking per plan: two rooms under one number stay two plans.
                        unset($plans[$plan->id]);
                        $before = PlanRequest::of($plan, $viewer);
                        $after = self::merge($before, $data);
                        if ($after !== $before) {
                            $changes[] = self::change($this->save->update($actor, $plan, $after), $viewer, $before);
                            $results[$index]['outcome'] = 'updated';
                            $changed[] = $after['title'];
                        } else {
                            $results[$index]['outcome'] = 'unchanged';
                        }
                    }
                } catch (ValidationException $error) {
                    $results[$index]['invalid_fields'] = array_keys($error->errors());
                    $unread++;
                }
            }

            $email->finish(
                $changes === [] ? EmailStatus::Nothing : EmailStatus::Done,
                self::note($added, $changed, $cancelled, $unread, $bookings !== []),
                $changes,
                ['booking_count' => count($bookings), 'bookings' => $results, 'plan_ids' => array_column($changes, 'plan_id')],
            );
        });
    }

    /** Takes back what the email did, except to plans someone has changed or deleted since. */
    public function undo(ForwardedEmail $email, User $actor): void
    {
        DB::transaction(function () use ($email, $actor): void {
            $email = ForwardedEmail::query()->lockForUpdate()->findOrFail($email->id);
            $viewer = Viewer::of($actor, $email->trip()->firstOrFail())->mustEdit();
            if ($email->status !== EmailStatus::Done) {
                return;
            }
            $kept = [];
            foreach (array_reverse($email->changes ?? []) as $change) {
                $plan = Plan::query()->where('trip_id', $email->trip_id)->find($change['plan_id']);
                if ($plan === null) {
                    continue;
                }
                // An email read before plans had these fields does not say that it gave none.
                if (PlanRequest::of($plan, $viewer) != $change['after'] + ['renters' => [], 'part_id' => null]) {
                    $kept[] = $plan->title;

                    continue;
                }
                $change['before'] === null ? $this->save->delete($actor, $plan) : $this->save->update($actor, $plan, $change['before']);
            }
            $kept === []
                ? $email->finish(EmailStatus::Undone, null)
                : $email->finish(EmailStatus::Nothing, 'Undone, except '.self::names($kept).': changed since.');
        });
    }

    /** @return array<string, mixed> the plan form's rules for the plan itself */
    private static function rules(): array
    {
        return Arr::except((new PlanRequest)->rules(), ['travelers', 'travelers.*', 'renters', 'renters.*', 'part_id', 'decides']);
    }

    /**
     * The booking as plan input, or null when it cannot be one. An optional field that is wrong is
     * left out rather than losing the booking.
     *
     * @param  array<mixed>  $booking
     * @return array<string, mixed>|null
     */
    private static function clean(array $booking): ?array
    {
        $rules = Arr::except(self::rules(), ['price_cents']);
        $data = [];
        foreach (array_keys($rules) as $field) {
            $value = $booking[$field] ?? null;
            $value = is_string($value) ? trim(mb_scrub($value)) : null;
            $data[$field] = $value === '' ? null : $value;
        }
        $data['title'] = $data['title'] === null ? null : Str::limit($data['title'], 157);
        $data['notes'] = $data['notes'] === null ? null : Str::limit($data['notes'], 500);
        $data['currency'] = $data['currency'] === null ? null : strtoupper($data['currency']);

        $wrong = array_keys(Validator::make($data, $rules)->errors()->messages());
        foreach ($wrong as $field) {
            $data[$field] = null;
        }
        if ($data['end_date'] === null) {
            $data['end_time'] = $data['end_zone'] = null;
        }
        $data = Airports::corrected($data);
        if (Validator::make($data, $rules)->fails()) {
            return null;
        }

        $price = $booking['price'] ?? null;
        $cents = is_int($price) || is_float($price) ? (int) round($price * 100) : null;
        $hasPrice = $cents !== null && $cents > 0 && $cents <= 1_000_000_000 && $data['currency'] !== null;

        return ['price_cents' => $hasPrice ? $cents : null, 'currency' => $hasPrice ? $data['currency'] : null] + $data;
    }

    /**
     * The travelers the booking names. When it names none, SavePlan picks the usual ones.
     *
     * @param  array<mixed>  $booking
     * @return array{travelers?: list<string>}
     */
    private static function travelers(array $booking, Trip $trip): array
    {
        $named = array_map(self::key(...), array_filter((array) ($booking['travelers'] ?? []), is_string(...)));
        $ids = $trip->travelers->filter(fn (Traveler $t): bool => in_array(self::key($t->name), $named, true))->pluck('id')->all();

        return $ids === [] ? [] : ['travelers' => array_values($ids)];
    }

    /**
     * The plan this booking is already on the trip as: the same confirmation number (and route, for
     * each leg of a flight or train), or, when either has no number, the same thing on the same day
     * for the same person: two travelers on one flight can have a booking each.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, Plan>  $plans
     * @param  array<string>  $for  the travelers it names, or else the one who sent it
     */
    private static function match(array $data, array $plans, array $for): ?Plan
    {
        $kind = PlanKind::from($data['kind']);
        $number = self::key($data['confirmation']);
        $loose = null;
        foreach ($plans as $plan) {
            if ($plan->kind !== $kind) {
                continue;
            }
            $sameRoute = self::key($plan->start_place) === self::key($data['start_place']) && self::key($plan->end_place) === self::key($data['end_place']);
            $sameDay = $plan->starts_local->format('Y-m-d') === $data['start_date'];
            $theirs = self::key($plan->confirmation);
            if ($number !== '' && $theirs !== '') {
                if ($number !== $theirs || ($kind->isTravel() && ! $sameRoute)) {
                    continue;
                }
                if ($sameDay) {
                    return $plan;
                }
                $loose ??= $plan;
            } elseif ($sameDay && ($for === [] || $plan->travelers->isEmpty() || $plan->travelers->whereIn('id', $for)->isNotEmpty()) && (self::key($plan->title) === self::key($data['title']) || ($kind->isTravel() && $sameRoute && self::key($data['start_place']) !== ''))) {
                $loose ??= $plan;
            }
        }

        return $loose;
    }

    private static function key(?string $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper($value ?? ''));
    }

    /**
     * What the email says replaces what was there; what it leaves out stays, and so do the
     * person's own title and notes.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function merge(array $before, array $data): array
    {
        $after = array_merge($before, array_filter($data, fn (mixed $value): bool => $value !== null));
        foreach (['start', 'end'] as $edge) {
            // A new day without a time does not keep the old day's time.
            if ($data[$edge.'_date'] !== null && $data[$edge.'_date'] !== $before[$edge.'_date']) {
                $after[$edge.'_time'] = $data[$edge.'_time'];
            }
        }
        if (! PlanKind::from($data['kind'])->isTravel()) {
            $after['title'] = $before['title'];
        }
        $after['notes'] = $before['notes'] ?? $data['notes'];

        return $after;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @return array{plan_id: string, before: array<string, mixed>|null, after: array<string, mixed>}
     */
    private static function change(Plan $plan, Viewer $viewer, ?array $before): array
    {
        return ['plan_id' => $plan->id, 'before' => $before, 'after' => PlanRequest::of($plan->refresh(), $viewer)];
    }

    /**
     * @param  list<string>  $added
     * @param  list<string>  $changed
     * @param  list<string>  $cancelled
     */
    private static function note(array $added, array $changed, array $cancelled, int $unread, bool $any): string
    {
        $parts = array_filter([
            $added === [] ? null : 'Added '.self::names($added).'.',
            $changed === [] ? null : 'Updated '.self::names($changed).'.',
            $cancelled === [] ? null : 'It says '.self::names($cancelled).' was cancelled. Nothing was deleted.',
            $unread === 0 ? null : ($unread === 1 ? '1 booking' : $unread.' bookings').' could not be added.',
        ]);
        if ($parts === []) {
            return $any ? 'Everything in it was already on the trip.' : 'No bookings were found in it.';
        }

        return Str::limit(implode(' ', $parts), 490);
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        $names = array_map(fn (string $name): string => Str::limit($name, 60), $names);
        $shown = array_slice($names, 0, 4);
        if (count($names) > 4) {
            $shown[] = (count($names) - 4).' more';
        }

        return Arr::join($shown, ', ', ' and ');
    }
}
