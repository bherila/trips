<?php

namespace App\Http\Controllers;

use App\Domain\Mail\IncomingEmail;
use App\Domain\Mail\IncomingReply;
use App\Domain\Mail\PostReply;
use App\Domain\Mail\ReceiveEmail;
use App\Http\Requests\InboundMailRequest;
use App\Models\RequestHistory;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Mail for the trips' addresses and replies about their comments, pushed by the mail provider. It retries only on 429 and gives up
 * on any other error, so a message that could not be stored answers 429. Repeats change nothing.
 */
final class InboundMailController extends Controller
{
    public function __invoke(InboundMailRequest $request, ReceiveEmail $receive, PostReply $post): JsonResponse
    {
        $filed = $failed = 0;
        foreach ($request->array('items') as $item) {
            try {
                $email = is_array($item) ? IncomingEmail::fromBrevo($item) : null;
                $filed += $email === null ? 0 : $receive->handle($email);
                $reply = is_array($item) ? IncomingReply::fromBrevo($item) : null;
                $filed += $reply === null ? 0 : $post->handle($reply);
                if ($email === null && $reply === null) {
                    RequestHistory::record(null, null, 'mail.delivery', 'ignored');
                }
            } catch (Throwable $problem) {
                RequestHistory::record(null, null, 'mail.delivery', 'failed');
                report($problem);
                $failed++;
            }
        }

        return response()->json(['filed' => $filed, 'failed' => $failed], $failed > 0 ? 429 : 200, $failed > 0 ? ['Retry-After' => '600'] : []);
    }
}
