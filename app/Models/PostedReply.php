<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An emailed reply that became a comment (App\Domain\Mail\PostReply). It stays when the comment is
 * deleted, so that the same email delivered again does not bring the comment back.
 *
 * @property string $source_key
 * @property Carbon $created_at
 */
class PostedReply extends Model
{
    use MassPrunable;

    /** Longer than any mail provider tries to deliver an email. */
    public const KEEP_DAYS = 30;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'source_key';

    protected $keyType = 'string';

    protected $fillable = ['source_key'];

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
