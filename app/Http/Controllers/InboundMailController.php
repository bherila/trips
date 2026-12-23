<?php

namespace App\Http\Controllers;

use App\Domain\Mail\IncomingEmail;
use App\Domain\Mail\ReceiveEmail;
use App\Http\Requests\InboundMailRequest;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Mail for the trips' addresses, pushed by the mail provider. It retries only on 429 and gives up
 * on any other error, so a message that could not be stored answers 429. Repeats change nothing.
 */
final class InboundMailController extends Controller
{
    public function __invoke(InboundMailRequest $request, ReceiveEmail $receive): JsonResponse
    {
        $filed = $failed = 0;
        foreach ($request->array('items') as $item) {
            try {
                $email = is_array($item) ? IncomingEmail::fromBrevo($item) : null;
                $filed += $email === null ? 0 : $receive->handle($email);
            } catch (Throwable $problem) {
                report($problem);
                $failed++;
            }
        }

        return response()->json(['filed' => $filed, 'failed' => $failed], $failed > 0 ? 429 : 200, $failed > 0 ? ['Retry-After' => '600'] : []);
    }
}
