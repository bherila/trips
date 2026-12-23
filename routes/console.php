<?php

use App\Models\ForwardedEmail;
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [ForwardedEmail::class]])->daily();
