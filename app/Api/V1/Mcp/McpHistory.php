<?php

namespace App\Api\V1\Mcp;

use App\Domain\Access\Viewer;
use App\Models\RequestHistory;
use App\Models\Trip;
use App\Models\User;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** One authenticated MCP request. Never copy the protocol envelope, credentials or response body. */
final class McpHistory
{
    private string $method = 'unknown';

    private ?string $operation = null;

    private ?string $tripId = null;

    private ?int $status = null;

    /** @var array<string, mixed> */
    private array $details = [];

    /** @param list<Operation> $available */
    public function begin(Request $request, User $user, array $available): void
    {
        if ($request->isMethod('DELETE')) {
            $this->method = 'disconnect';

            return;
        }
        $body = $request->getContent();
        if (strlen($body) > (int) config('agent_api.mcp_max_body_bytes')) {
            return;
        }
        $message = json_decode($body, true, 32);
        $method = $message['method'] ?? null;
        if (in_array($method, ['initialize', 'notifications/initialized', 'ping', 'tools/list', 'tools/call'], true)) {
            $this->method = $method;
        }
        if ($method !== 'tools/call') {
            return;
        }

        // The SDK can reject a call before dispatch. Keep only fields in this caller's tool schema.
        $name = $message['params']['name'] ?? null;
        $operation = array_find($available, fn (Operation $op): bool => $op->mcpName() === $name);
        if ($operation === null) {
            return;
        }
        $this->operation = $operation->id;
        $args = $message['params']['arguments'] ?? [];
        if (! is_array($args) || ! is_array($operation->input)) {
            return;
        }
        $this->details['arguments'] = self::fields($args, $operation->input);
        // Resolve before dispatch, since deleting a plan removes the path back to its trip.
        $key = $operation->rest?->pathParameters[0] ?? null;
        $id = $key === null ? null : ($args[$key] ?? null);
        if ($key !== null && is_string($id) && Str::isUlid($id)) {
            $edit = ! in_array($operation->id, ['trips.get', 'comments.create'], true);
            $this->tripId = self::tripId($user, $key, $id, $edit);
        }
    }

    private static function tripId(User $user, string $key, string $id, bool $edit): ?string
    {
        $relation = match ($key) {
            'plan' => 'plans', 'traveler' => 'travelers', 'part' => 'parts', 'item' => 'openItems', 'email' => 'emails',
            default => null,
        };
        $trip = match (true) {
            $key === 'trip' => Trip::query()->find($id),
            $relation !== null => Trip::query()->whereHas($relation, fn (Builder $children) => $children->whereKey($id))->first(),
            default => null,
        };
        if ($trip === null) {
            return null;
        }
        $viewer = Viewer::of($user, $trip);

        return ($edit ? $viewer->canEdit() : $viewer->membership !== null) ? $trip->id : null;
    }

    /** @param array<string, mixed> $schema */
    private static function fields(mixed $value, array $schema): mixed
    {
        if (isset($schema['properties'])) {
            $result = [];
            foreach ((array) $schema['properties'] as $key => $child) {
                if (is_array($value) && array_key_exists($key, $value)) {
                    $result[$key] = self::fields($value[$key], $child);
                }
            }

            return $result;
        }
        if (isset($schema['items'])) {
            return is_array($value) && array_is_list($value)
                ? array_map(fn (mixed $item): mixed => self::fields($item, $schema['items']), array_slice($value, 0, 100))
                : null;
        }

        return is_scalar($value) ? $value : null;
    }

    /** @param array{status: int, json: array<string, mixed>|null} $answer */
    public function answered(array $answer): void
    {
        $this->status = $answer['status'];
        $data = $answer['json']['data'] ?? [];
        if ($this->status === 422 && is_array($answer['json']['errors'] ?? null)) {
            $this->details['invalid_fields'] = array_keys($answer['json']['errors']);
        }
        if ($this->status >= 200 && $this->status < 300 && is_array($data)) {
            if ($this->operation === 'trips.create') {
                $this->tripId = $data['id'] ?? null;
            } elseif ($this->operation === 'plans.save') {
                $this->details['plan_ids'] = array_column($data, 'id');
            } elseif (in_array($this->operation, ['plans.create', 'plans.update'], true)) {
                $this->details['plan_ids'] = [$data['id'] ?? null];
            }
        }
    }

    public function finish(int $userId, int $httpStatus): void
    {
        $outcome = match (true) {
            $this->status !== null => 'tool:'.$this->status,
            $this->method === 'tools/call' => 'not_dispatched:'.$httpStatus,
            default => 'http:'.$httpStatus,
        };
        RequestHistory::record($userId, $this->tripId, 'mcp.'.($this->operation ?? $this->method), $outcome, $this->tripId === null ? null : $this->details);
    }
}
