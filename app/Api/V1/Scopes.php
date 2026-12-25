<?php

namespace App\Api\V1;

/** What a person can let an app do. Each line is shown on the page where they approve it. */
final class Scopes
{
    /** Opening an MCP connection. Only the MCP endpoint takes it. */
    public const MCP_USE = 'mcp:use';

    public const TRIPS_READ = 'trips:read';

    public const TRIPS_WRITE = 'trips:write';

    public const COMMENTS_WRITE = 'comments:write';

    public const EMAILS_READ = 'emails:read';

    private const REST = [
        self::TRIPS_READ => 'See your trips: plans, travelers and comments, as you see them.',
        self::TRIPS_WRITE => 'Create trips, and add, change and delete plans and travelers on trips you can edit.',
        self::COMMENTS_WRITE => 'Post comments on your trips as you.',
        self::EMAILS_READ => 'Read the emails waiting on trips you can edit.',
    ];

    /** @return list<string> */
    public static function rest(): array
    {
        return array_keys(self::REST);
    }

    /** @return list<string> */
    public static function mcp(): array
    {
        return [self::MCP_USE, ...self::rest()];
    }

    /** @return array<string, string> */
    public static function descriptions(): array
    {
        return [self::MCP_USE => 'Connect an AI app to Trips.', ...self::REST];
    }
}
