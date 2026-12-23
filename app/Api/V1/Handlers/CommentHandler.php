<?php

namespace App\Api\V1\Handlers;

use App\Domain\Trips\PostComment;
use App\Http\Requests\CommentRequest;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class CommentHandler
{
    public function store(CommentRequest $request, Trip $trip, PostComment $post, #[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(['data' => $post->handle($user, $trip, $request->validated('body'))->present($user)], 201);
    }
}
