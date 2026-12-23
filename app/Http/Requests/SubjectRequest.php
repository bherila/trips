<?php

namespace App\Http\Requests;

use App\Domain\Access\Viewer;
use App\Models\Comment;
use App\Models\Membership;
use App\Models\MergedTrip;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Input about a trip, merged trip, plan or member named in the URL. Whoever may not see it gets the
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
        foreach (['trip', 'merged', 'plan', 'membership', 'comment'] as $name) {
            $record = $this->route($name);
            $viewer = match (true) {
                $record instanceof Trip, $record instanceof MergedTrip => Viewer::of($user, $record),
                $record instanceof Plan => Viewer::ofPlan($user, $record),
                $record instanceof Membership => Viewer::of($user, $record->shareable()),
                $record instanceof Comment => Viewer::of($user, $record->subject()),
                default => null,
            };
            $viewer?->mustSee();
        }

        return true;
    }
}
