<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Http\Requests\CommentRequest;
use App\Models\Comment;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class CommentController extends Controller
{
    public function store(CommentRequest $request, Trip $trip, #[CurrentUser] User $user): JsonResponse
    {
        Viewer::of($user, $trip)->mustSee();
        $data = $request->validated();
        $comment = $trip->comments()->create(['author_id' => $user->id, 'body' => $data['body']]);

        return response()->json($comment->setRelation('author', $user)->present($user), 201);
    }

    /** Its author, or the trip's owner. */
    public function destroy(Comment $comment, #[CurrentUser] User $user): Response
    {
        $viewer = Viewer::of($user, $comment->trip)->mustSee();
        if ($comment->author_id !== $user->id && ! $viewer->isOwner()) {
            throw new AuthorizationException('You can only delete your own comments.');
        }
        $comment->delete();

        return response()->noContent();
    }
}
