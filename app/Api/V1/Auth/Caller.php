<?php

namespace App\Api\V1\Auth;

use App\Models\User;
use Bherila\McpLaravelBridge\Capabilities\AuthenticatedPrincipal;

/**
 * Who is calling /api/v1 or the MCP endpoint, and what their token allows. What they may do with
 * any one trip is App\Domain\Access\Viewer's business.
 */
final readonly class Caller implements AuthenticatedPrincipal
{
    /** @param list<string> $scopes */
    public function __construct(public ?User $user = null, public array $scopes = [], public bool $viaMcp = false) {}

    /** @param list<string> $known only these scopes count */
    public static function withTokenOf(User $user, array $known, bool $viaMcp): self
    {
        return new self($user, array_values(array_filter($known, $user->tokenCan(...))), $viaMcp);
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }

    public function hasScope(string $scope): bool
    {
        return $this->user !== null && in_array($scope, $this->scopes, true);
    }

    public function can(string $permission): bool
    {
        return false;
    }

    public function allowsGroup(?string $group): bool
    {
        return $group === null;
    }
}
