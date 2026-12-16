<?php

declare(strict_types=1);

namespace App\Domain\PreDpc\Models;

use App\Domain\Authentication\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The AO sends an approved Pre-DPC back to the Department Admin for correction
 * (confirmed workflow, 2026-12-16). Open until the corrected version is accepted
 * by the AO, or the AO withdraws it. Never deleted.
 *
 * @property int $id
 * @property int $pre_dpc_proposal_id
 * @property int $requested_by
 * @property string $reason
 * @property Carbon $requested_at
 * @property int|null $amendment_id
 * @property Carbon|null $closed_at
 * @property string|null $outcome
 * @property int|null $closed_by
 * @property-read User|null $requester
 * @property-read PreDpcProposal|null $amendment
 */
class PreDpcCorrectionRequest extends Model
{
    public const ACCEPTED = 'accepted';

    public const WITHDRAWN = 'withdrawn';

    protected $fillable = ['pre_dpc_proposal_id', 'requested_by', 'reason', 'requested_at', 'amendment_id'];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<PreDpcProposal, $this> */
    public function amendment(): BelongsTo
    {
        return $this->belongsTo(PreDpcProposal::class, 'amendment_id');
    }
}
