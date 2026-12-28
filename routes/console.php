<?php

use App\Models\ForwardedEmail;
use App\Models\PostedReply;
use App\Models\RequestHistory;
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [ForwardedEmail::class, PostedReply::class, RequestHistory::class]])->daily();

// AI apps that registered and were never used again, and tokens that ended (docs/AI_CONNECTION.md).
Schedule::command('bherila-auth:prune-dynamic-clients')->daily();
Schedule::command('bherila-auth:prune-refresh-token-families')->daily();
Schedule::command('passport:purge')->daily();

// Moves accounts here when two accounts of one person are merged at the identity provider.
Schedule::command('bherila-auth:consume-identity-merges')->everyFiveMinutes()->withoutOverlapping(30)->runInBackground();
