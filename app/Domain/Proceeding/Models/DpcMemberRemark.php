<?php

declare(strict_types=1);

namespace App\Domain\Proceeding\Models;

use App\Domain\Authentication\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A committee member's Remark on one candidate, for the DPC Chairman (MoM of
 * 27 November 2026, point 8). It does not hold the DPC up. Kept as written: a member
 * adds another rather than changing one.
 *
 * @property int $id
 * @property int $dpc_proposal_id
 * @property int $dpc_evaluation_row_id
 * @property int $user_id
 * @property string $remarks
 * @property Carbon $created_at
 * @property-read User|null $user
 */
class DpcMemberRemark extends Model
{
    protected $fillable = ['dpc_proposal_id', 'dpc_evaluation_row_id', 'user_id', 'remarks'];

    protected static function booted(): void
    {
        static::updating(fn (): bool => false);
        static::deleting(fn (): bool => false);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
