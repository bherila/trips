<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $trip_id
 * @property int|null $author_id
 * @property string $body
 * @property string|null $source_key the email it came from, or the browser's id for it
 * @property Carbon $created_at
 * @property-read Trip $trip
 * @property-read User|null $author
 */
class Comment extends Model
{
    protected $fillable = ['trip_id', 'author_id', 'body', 'source_key'];

    protected $hidden = ['source_key'];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return array{id: int, author: string, mine: bool, body: string, at: string} */
    public function present(User $viewer): array
    {
        return [
            'id' => $this->id,
            'author' => $this->author->name ?? 'Someone who left',
            'mine' => $this->author_id === $viewer->id,
            'body' => $this->body,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
