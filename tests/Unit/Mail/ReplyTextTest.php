<?php

namespace Tests\Unit\Mail;

use App\Domain\Mail\ReplyText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplyTextTest extends TestCase
{
    /** @return array<string, array{array<string, string>, string|null}> */
    public static function replies(): array
    {
        $text = fn (string $body): array => ['RawTextBody' => $body];

        return [
            'Gmail, with its header wrapped' => [$text("I'm in for \$40 too!\n\nOn Mon, Nov 30, 2026 at 11:02 AM Mary via Trips <\nhello@example.test> wrote:\n\n> Write your reply above this line.\n>\n> Mary commented"), "I'm in for \$40 too!"],
            'Apple Mail on a phone' => [$text("Does the 5 pm train work?\r\n\r\nSent from my iPhone\r\n\r\n> On Nov 30, 2026, at 11:02 AM, Mary via Trips <hello@example.test> wrote:\r\n> \r\n> Hi"), 'Does the 5 pm train work?'],
            'Outlook, only HTML' => [['RawHtmlBody' => '<html><head><style>p{margin:0}</style></head><body><p>Morgan &amp; I will.</p><p>Thanks!</p><div id="appendonsend"></div><hr><div id="divRplyFwdMsg"><b>From:</b> Mary</div></body></html>'], "Morgan & I will.\nThanks!"],
            'Outlook, plain text' => [$text("Works for me.\n\nFrom: Mary via Trips <hello@example.test>\nSent: Monday, November 30, 2026 11:02 AM\nTo: Pat\nSubject: New comment\n\nHi"), 'Works for me.'],
            'German' => [$text("Passt.\n\nAm Mo., 30. Nov. 2026 um 11:02 Uhr schrieb Mary via Trips <\nhello@example.test>:\n\n> Hi"), 'Passt.'],
            'the earlier email not marked at all' => [$text("Yes\n\nWrite your reply above this line.\n\nMary commented"), 'Yes'],
            'an answer under the quote' => [$text("> Who drives?\n\nI can."), 'I can.'],
            'a signature' => [$text("Yes\n-- \nPat, Example Ltd"), 'Yes'],
            'a line that only looks like a header' => [$text("Got it.\nFrom: the shop on Main St.\nOn Friday I'm late.\nOn we go"), "Got it.\nFrom: the shop on Main St.\nOn Friday I'm late.\nOn we go"],
            'a first line before a header with no blank line' => [$text("On Friday I land.\nOn Mon, Nov 30, 2026 at 11:02 AM Mary wrote:\n> Hi"), 'On Friday I land.'],
            'control characters' => [$text("a\x00b\x07c"), 'abc'],
            'nothing new' => [$text("> only a quote\n>\n"), null],
            'nothing at all' => [[], null],
        ];
    }

    /** @param array<string, string> $item */
    #[DataProvider('replies')]
    public function test_only_what_the_person_typed_is_kept(array $item, ?string $expected): void
    {
        self::assertSame($expected, ReplyText::fromBrevo($item));
    }

    public function test_it_is_never_longer_than_a_comment(): void
    {
        self::assertSame(ReplyText::MAX, mb_strlen((string) ReplyText::strip(str_repeat('é', 5000))));
    }
}
