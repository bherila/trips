<?php

namespace App\Http\Controllers;

use App\Domain\Access\Viewer;
use App\Domain\Trips\PostComment;
use App\Http\Requests\NewCommentRequest;
use App\Models\Comment;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class CommentController extends Controller
{
    public function store(NewCommentRequest $request, Trip $trip, PostComment $post, #[CurrentUser] User $user): JsonResponse
    {
        // The browser names a comment, so that sending it twice posts it once.
        $id = $request->validated('id');

        return response()->json($post->handle($user, $trip, $request->validated('body'), $id === null ? null : hash('sha256', "web:{$trip->id}:{$user->id}:{$id}"))->present($user), 201);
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
