<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Models\Comment;
use App\Models\MergedTrip;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class CommentController extends Controller
{
    public function storeOnTrip(Request $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return $this->store($request, $trip, $user);
    }

    public function storeOnMerged(Request $request, MergedTrip $merged, #[CurrentUser] User $user): JsonResponse
    {
        return $this->store($request, $merged, $user);
    }

    /** Its author, or the trip's owner. */
    public function destroy(Comment $comment, #[CurrentUser] User $user): Response
    {
        $viewer = Viewer::of($user, $comment->subject())->mustBeOnIt();
        if ($comment->author_id !== $user->id && ! $viewer->isOwner()) {
            throw new AuthorizationException('You can only delete your own comments.');
        }
        $comment->delete();

        return response()->noContent();
    }

    private function store(Request $request, Trip|MergedTrip $subject, User $user): JsonResponse
    {
        Viewer::of($user, $subject)->mustBeOnIt();
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $comment = $subject->comments()->create(['author_id' => $user->id, 'body' => $data['body']]);

        return response()->json($comment->setRelation('author', $user)->present($user), 201);
    }
}
