<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $commentable_type
 * @property string $commentable_id
 * @property int|null $author_id
 * @property string $body
 * @property Carbon $created_at
 * @property-read User|null $author
 */
class Comment extends Model
{
    protected $fillable = ['commentable_type', 'commentable_id', 'author_id', 'body'];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subject(): Trip|MergedTrip
    {
        return $this->commentable_type === 'merged'
            ? MergedTrip::query()->findOrFail($this->commentable_id)
            : Trip::query()->findOrFail($this->commentable_id);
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
