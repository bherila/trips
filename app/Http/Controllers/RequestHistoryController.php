<?php

namespace App\Http\Controllers;

use App\Models\RequestHistory;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Response;

final class RequestHistoryController extends Controller
{
    public function destroy(#[CurrentUser] User $user): Response
    {
        RequestHistory::query()->where('user_id', $user->id)->delete();

        return response()->noContent();
    }
}
