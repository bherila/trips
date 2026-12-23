<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Http\Requests\CommentRequest;
use App\Models\Comment;
use App\Models\MergedTrip;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class CommentController extends Controller
{
    public function storeOnTrip(CommentRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        return $this->store($request, $trip, $user);
    }

    public function storeOnMerged(CommentRequest $request, MergedTrip $merged, #[CurrentUser] User $user): JsonResponse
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

    private function store(CommentRequest $request, Trip|MergedTrip $subject, User $user): JsonResponse
    {
        Viewer::of($user, $subject)->mustBeOnIt();
        $data = $request->validated();
        $comment = $subject->comments()->create(['author_id' => $user->id, 'body' => $data['body']]);

        return response()->json($comment->setRelation('author', $user)->present($user), 201);
    }
}
