<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PollOption extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'poll_id',
        'option_text',
    ];

    /**
     * Get the poll that the poll option belongs to.
     *
     * @return BelongsTo<Poll, $this>
     */
    public function poll(): BelongsTo
    {
        return $this->belongsTo(Poll::class);
    }

    /**
     * Get the votes for the poll option.
     *
     * @return HasMany<PollVote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(PollVote::class);
    }

    /**
     * Get the latest 3 voters for the poll option.
     * Only selects the minimum user fields needed for display (privacy).
     *
     * @return HasMany<PollVote, $this>
     */
    public function latestVoters(): HasMany
    {
        return $this->hasMany(PollVote::class)->latest()->take(3)->with('user:id,uuid,name,surname,avatar');
    }

    /**
     * Get the user that created the poll option.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
