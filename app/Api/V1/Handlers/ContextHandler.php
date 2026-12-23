<?php

namespace App\Api\V1\Handlers;

use App\Api\V1\Auth\CurrentCaller;
use App\Models\User;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who is connected, and what their connection may and may not do. */
final class ContextHandler
{
    public function show(Request $request, CurrentCaller $current, Availability $availability, #[CurrentUser] User $user): JsonResponse
    {
        $caller = $current->principal($request);
        $report = $availability->evaluate($caller);

        return new JsonResponse(['data' => [
            'user' => ['name' => $user->name, 'email' => $user->email],
            'today' => now()->format('Y-m-d'),
            'scopes' => $caller->scopes,
            'available' => $report->availableIds(),
            'withheld' => $report->withheldArray(),
        ]]);
    }
}
