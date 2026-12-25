<?php

namespace App\Http\Requests;

use App\Domain\Access\Viewer;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Membership;
use App\Models\OpenItem;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\TripPart;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Input about a trip, or something on it, named in the URL. Whoever may not see it gets the
 * 404 before their input is checked, so a validation message never says that it exists. What they
 * may do with it is still decided in the action.
 */
abstract class SubjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }
        foreach (['trip', 'plan', 'traveler', 'membership', 'comment', 'email', 'part', 'item'] as $name) {
            $record = $this->route($name);
            $trip = match (true) {
                $record instanceof Trip => $record,
                $record instanceof Plan, $record instanceof Traveler, $record instanceof Membership, $record instanceof Comment, $record instanceof ForwardedEmail, $record instanceof TripPart, $record instanceof OpenItem => $record->trip,
                default => null,
            };
            if ($trip !== null) {
                Viewer::of($user, $trip)->mustSee();
            }
        }

        return true;
    }
}
