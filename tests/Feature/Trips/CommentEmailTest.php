<?php

namespace Tests\Feature\Trips;

use App\Domain\Mail\PostReply;
use App\Domain\Mail\ReplyAddress;
use App\Domain\Mail\TripAddress;
use App\Domain\Trips\PostComment;
use App\Jobs\EmailAboutComment;
use App\Mail\CommentMail;
use App\Mail\SharedWithYouMail;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Membership;
use App\Models\PostedReply;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** Emails about comments, and comments that arrive as replies to them. */
final class CommentEmailTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private User $owner;

    private User $mary;

    private Trip $trip;

    private Membership $marys;

    protected function setUp(): void
    {
        parent::setUp();
        config(['trip_mail.domain' => 'trips.example.test', 'trip_mail.brevo.token' => 'secret', 'mail.from.address' => 'hello@example.test', 'app.name' => 'Trips']);
        Http::preventStrayRequests();
        [$this->owner, $this->mary] = [$this->person('Benjamin'), $this->person('Mary')];
        $this->trip = $this->trip($this->owner);
        $this->marys = $this->share($this->trip, $this->mary);
    }

    private function comment(User $by, string $body = 'Who drives?'): Comment
    {
        return app(PostComment::class)->handle($by, $this->trip, $body);
    }

    /** The one email sent to this person. */
    private function sentTo(User $person): Email
    {
        $transport = Mail::getFacadeRoot()->mailer()->getSymfonyTransport();
        self::assertInstanceOf(ArrayTransport::class, $transport);
        $sent = array_values(array_filter(
            $transport->messages()->all(),
            fn ($message): bool => $message->getEnvelope()->getRecipients()[0]->getAddress() === $person->email,
        ));
        self::assertCount(1, $sent);
        $email = $sent[0]->getOriginalMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function stopPath(): string
    {
        return Str::match('#/comment-emails/\S+#', (string) $this->sentTo($this->mary)->getTextBody());
    }

    /**
     * @param  array<string, mixed>  $more
     * @return TestResponse<JsonResponse>
     */
    private function reply(array $more = []): TestResponse
    {
        return $this->postJson('/api/inbound-mail/brevo', ['items' => [$more + [
            'MessageId' => '<r1@example.test>', 'From' => ['Name' => 'Mary', 'Address' => 'Mary@Example.test'], 'Recipients' => [(string) ReplyAddress::of($this->marys)],
            'Subject' => 'Re: New comment', 'RawTextBody' => "I can.\n\nOn Mon, Dec 21, 2026 at 9:00 AM Benjamin via Trips <hello@example.test> wrote:\n> Who drives?",
        ]]], ['Authorization' => 'Bearer secret']);
    }

    public function test_everyone_else_who_has_joined_gets_the_comment(): void
    {
        Mail::fake();
        $katherine = $this->person('Katherine');
        $this->share($this->trip, $katherine);
        $this->person('Stranger');
        $this->trip->memberships()->create(['email' => 'invited@example.test', 'role' => 'viewer']);

        $this->actingAs($this->mary)->postJson("/trips/{$this->trip->id}/comments", ['body' => 'Hi'])->assertCreated()->assertJson(['author' => 'Mary', 'mine' => true]);

        Mail::assertSentCount(2);
        Mail::assertSent(CommentMail::class, fn (CommentMail $mail): bool => $mail->hasTo('benjamin@example.test'));
        Mail::assertSent(CommentMail::class, fn (CommentMail $mail): bool => $mail->hasTo('katherine@example.test'));
    }

    public function test_the_email_says_who_wrote_what_and_how_to_answer_or_stop(): void
    {
        $this->comment($this->owner, "Who drives?\n\nTom & \"Al\" <can't>");
        $email = $this->sentTo($this->mary);
        $text = (string) $email->getTextBody();

        self::assertSame("New comment on Benjamin's Christmas", $email->getSubject());
        self::assertSame(['hello@example.test', 'Benjamin via Trips'], [$email->getFrom()[0]->getAddress(), $email->getFrom()[0]->getName()]);
        self::assertSame(ReplyAddress::of($this->marys), $email->getReplyTo()[0]->getAddress());
        self::assertStringStartsWith(CommentMail::REPLY_ABOVE, $text);
        self::assertStringContainsString("Benjamin commented on \"Benjamin's Christmas\":\n\nWho drives?\n\nTom & \"Al\" <can't>\n", $text);
        self::assertStringContainsString("/trips/{$this->trip->id}#comments", $text);
        self::assertNull($email->getHtmlBody());
        self::assertSame('List-Unsubscribe=One-Click', $email->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());
        self::assertStringContainsString($this->stopPath(), (string) $email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
        self::assertSame('auto-generated', $email->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
    }

    public function test_without_inbound_mail_it_does_not_offer_replies(): void
    {
        config(['trip_mail.brevo.token' => null]);
        $this->comment($this->owner);
        $email = $this->sentTo($this->mary);
        self::assertSame([], $email->getReplyTo());
        self::assertStringNotContainsString('reply', strtolower((string) $email->getTextBody()));
    }

    public function test_a_name_or_title_cannot_add_a_header(): void
    {
        $this->owner->forceFill(['name' => "Ben\r\nBcc: x@example.test"])->save();
        $this->trip->update(['title' => "Trip\r\nBcc: x@example.test\u{2028}now"]);
        $this->comment($this->owner);
        $email = $this->sentTo($this->mary);

        self::assertSame('New comment on Trip Bcc: x@example.test now', $email->getSubject());
        self::assertSame('Ben Bcc: x@example.test via Trips', $email->getFrom()[0]->getName());
        self::assertNull($email->getHeaders()->get('Bcc'));
        self::assertSame('A Bcc: x shared "T U" with you', (new SharedWithYouMail("A\nBcc: x", "T\r\nU", 'https://example.test', 'a@example.test'))->envelope()->subject);
    }

    public function test_what_changed_before_it_was_sent_counts(): void
    {
        Mail::fake();
        Queue::fake();
        $comment = $this->comment($this->owner);
        Queue::assertPushed(EmailAboutComment::class, 1);
        $send = fn () => (new EmailAboutComment($comment->id, $this->marys->id))->handle();

        $this->mary->forceFill(['disabled_at' => now()])->save();
        $send();
        $this->mary->forceFill(['disabled_at' => null])->save();
        $this->marys->update(['comment_emails' => false]);
        $send();
        $this->marys->update(['comment_emails' => true]);
        $elsewhere = $this->share($this->trip($this->person('Other')), $this->mary);
        (new EmailAboutComment($comment->id, $elsewhere->id))->handle();
        Mail::assertNothingSent();

        $send();
        Mail::assertSentCount(1);
        $this->marys->delete();
        $send();
        $comment->delete();
        $send();
        Mail::assertSentCount(1);
    }

    /** As in production, where a worker sends what the request left in the database. */
    public function test_the_request_only_queues_and_a_worker_sends(): void
    {
        config(['queue.default' => 'database']);
        $this->share($this->trip, $this->person('Katherine'));
        $this->comment($this->owner);
        self::assertSame(2, DB::table('jobs')->count());
        self::assertSame(0, Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]));
        self::assertSame(0, DB::table('jobs')->count() + DB::table('failed_jobs')->count());
        $this->sentTo($this->mary);
    }

    public function test_a_comment_is_posted_even_when_nobody_can_be_told(): void
    {
        Queue::shouldReceive('bulk')->once()->andThrow(new RuntimeException('The queue is down.'));
        $this->actingAs($this->owner)->postJson("/trips/{$this->trip->id}/comments", ['body' => 'Hi'])->assertCreated();
        self::assertSame(1, Comment::query()->count());
    }

    public function test_one_trip_or_one_person_can_only_cause_so_many_emails(): void
    {
        Mail::fake();
        foreach (['comment-emails:trip:'.$this->trip->id => PostComment::EMAILS_PER_TRIP, 'comment-emails:person:'.$this->owner->id => PostComment::EMAILS_PER_PERSON] as $key => $most) {
            RateLimiter::increment($key, 86400, $most - RateLimiter::attempts($key) - 1);
            $this->comment($this->owner);
            $this->comment($this->owner);
            RateLimiter::clear($key);
        }
        Mail::assertSentCount(2);
        self::assertSame(4, Comment::query()->count());
    }

    public function test_people_turn_the_emails_off_and_on_for_themselves(): void
    {
        Mail::fake();
        $url = "/trips/{$this->trip->id}";
        $this->actingAs($this->mary)->get($url)->assertSee('data-emails="true"', false);
        $this->putJson("{$url}/comment-emails", [])->assertJsonValidationErrors('on');
        $this->putJson("{$url}/comment-emails", ['on' => false])->assertOk();
        $this->get($url)->assertSee('data-emails="false"', false);
        $this->comment($this->owner);
        Mail::assertNothingSent();

        $this->comment($this->mary);
        Mail::assertSentCount(1);
        $this->putJson("{$url}/comment-emails", ['on' => true])->assertOk();
        $this->comment($this->owner);
        Mail::assertSentCount(2);
    }

    public function test_the_link_in_the_email_stops_them_without_signing_in(): void
    {
        $this->comment($this->owner);
        $stop = $this->stopPath();

        $this->get($stop)->assertOk()->assertSee('Stop emails')->assertHeader('Referrer-Policy', 'no-referrer');
        self::assertTrue($this->marys->refresh()->comment_emails, 'Opening the link changes nothing.');
        foreach ([$stop.'x', str_replace("/{$this->marys->id}/", '/'.($this->marys->id - 1).'/', $stop)] as $forged) {
            $this->post($forged)->assertForbidden();
        }
        $this->post($stop, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('Emails stopped');
        self::assertFalse($this->marys->refresh()->comment_emails);
        self::assertSame(1, Membership::query()->where('comment_emails', true)->count());

        $this->marys->delete();
        $this->post($stop)->assertOk()->assertDontSee('Christmas');
    }

    /** Laravel skips this check in tests, so ask the route. */
    public function test_a_mail_programs_button_needs_no_csrf_token(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $checked = in_array(PreventRequestForgery::class, app(Router::class)->gatherRouteMiddleware($route), true);
            if (preg_match('#^(comment|ride)-emails/#', $route->uri()) === 1 && in_array('POST', $route->methods(), true)) {
                self::assertFalse($checked);
            } elseif (in_array($route->getName(), ['trips.comment-emails', 'trips.ride-emails'], true)) {
                self::assertTrue($checked);
            }
        }
    }

    public function test_a_reply_becomes_a_comment_and_the_others_hear_of_it(): void
    {
        $this->reply()->assertOk()->assertExactJson(['filed' => 1, 'failed' => 0]);
        $comment = Comment::query()->sole();
        self::assertSame(['I can.', $this->mary->id, $this->trip->id], [$comment->body, $comment->author_id, $comment->trip_id]);
        self::assertStringContainsString('I can.', (string) $this->sentTo($this->owner)->getTextBody());

        // The provider delivering it again changes nothing.
        $this->reply()->assertExactJson(['filed' => 0, 'failed' => 0]);
        self::assertSame(1, Comment::query()->count());
        $this->sentTo($this->owner);
        $this->reply(['MessageId' => '<r2@example.test>'])->assertJson(['filed' => 1]);
    }

    public function test_a_deleted_reply_stays_deleted_when_it_is_delivered_again(): void
    {
        $this->reply()->assertJson(['filed' => 1]);
        $this->actingAs($this->mary)->deleteJson('/comments/'.Comment::query()->sole()->id)->assertNoContent();
        $this->reply()->assertExactJson(['filed' => 0, 'failed' => 0]);
        self::assertSame(0, Comment::query()->count());

        $this->travel(PostedReply::KEEP_DAYS - 1)->days();
        Artisan::call('model:prune', ['--model' => [PostedReply::class]]);
        self::assertSame(1, PostedReply::query()->count());
        $this->travel(2)->days();
        Artisan::call('model:prune', ['--model' => [PostedReply::class]]);
        self::assertSame(0, PostedReply::query()->count());
    }

    public function test_a_reply_that_cannot_be_trusted_posts_nothing_and_gets_no_answer(): void
    {
        Mail::fake();
        $refused = [
            'someone else, even the owner' => ['From' => ['Address' => 'benjamin@example.test']],
            'nobody' => ['From' => []],
            'an unknown address' => ['Recipients' => ['reply-'.str_repeat('a', 26).'@trips.example.test']],
            'another domain' => ['Recipients' => [str_replace('trips.', 'other.', (string) ReplyAddress::of($this->marys))]],
            'an out-of-office answer' => ['Headers' => ['Auto-Submitted' => 'auto-replied']],
            'an older kind of one' => ['Headers' => ['X-Autoreply' => 'yes']],
            'another' => ['Headers' => ['Precedence' => ['bulk', 'auto_reply']]],
            'a bounce' => ['Headers' => ['Return-Path' => '<>']],
            'a delivery report' => ['Headers' => ['Content-Type' => 'multipart/report; report-type=delivery-status']],
            'only the earlier email' => ['RawTextBody' => "> Who drives?\n"],
        ];
        foreach ($refused as $why => $more) {
            $this->reply($more)->assertOk()->assertExactJson(['filed' => 0, 'failed' => 0]);
            self::assertSame(0, Comment::query()->count(), $why);
        }

        $this->mary->forceFill(['disabled_at' => now()])->save();
        $this->reply()->assertJson(['filed' => 0]);
        $this->mary->forceFill(['disabled_at' => null])->save();
        $address = ReplyAddress::of($this->marys);
        $this->marys->delete();
        $this->reply(['Recipients' => [$address]])->assertJson(['filed' => 0]);

        self::assertSame(0, Comment::query()->count());
        self::assertSame(0, ForwardedEmail::query()->count());
        Mail::assertNothingSent();
    }

    public function test_a_person_who_typed_it_is_not_mistaken_for_a_machine(): void
    {
        $this->reply(['Headers' => ['Auto-Submitted' => 'no', 'Precedence' => 'bulk', 'Return-Path' => '<mary@example.test>', 'Content-Type' => 'multipart/alternative']])->assertJson(['filed' => 1]);
    }

    public function test_replies_are_limited_for_each_person(): void
    {
        for ($i = 0; $i < PostReply::PER_HOUR; $i++) {
            RateLimiter::hit('comment-replies:'.$this->mary->id, 3600);
        }
        $this->reply()->assertExactJson(['filed' => 0, 'failed' => 0]);
        self::assertSame(0, Comment::query()->count());
    }

    /** A confirmation can hold numbers that viewers may not see, so it never becomes a comment. */
    public function test_an_email_to_both_kinds_of_address_is_only_a_confirmation(): void
    {
        $owners = Membership::query()->where('user_id', $this->owner->id)->sole();
        $this->reply([
            'From' => ['Address' => 'benjamin@example.test'], 'Recipients' => [TripAddress::of($this->trip), ReplyAddress::of($owners)],
            'RawTextBody' => 'United 1234, confirmation ABC123',
        ])->assertExactJson(['filed' => 1, 'failed' => 0]);
        self::assertSame(1, ForwardedEmail::query()->count());
        self::assertSame(0, Comment::query()->count());
    }

    public function test_the_reply_address_is_only_in_the_email_to_its_owner(): void
    {
        self::assertMatchesRegularExpression('/^reply-[a-z2-7]{26}@trips\.example\.test$/', (string) ReplyAddress::of($this->marys));
        self::assertStringNotContainsString((string) $this->marys->reply_token, (string) json_encode($this->marys));
        $page = $this->actingAs($this->mary)->get("/trips/{$this->trip->id}")->getContent().$this->getJson("/trips/{$this->trip->id}/members")->getContent();
        self::assertStringNotContainsString((string) $this->marys->reply_token, $page);
    }
}
