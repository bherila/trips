<?php

namespace App\Http\Controllers;

use App\Domain\Access\ConnectedApps;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Response;

final class ConnectedAppsController extends Controller
{
    public function destroy(ConnectedApps $apps, #[CurrentUser] User $user): Response
    {
        $apps->disconnect($user);

        return response()->noContent();
    }
}
