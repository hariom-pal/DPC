<?php

declare(strict_types=1);

namespace App\Domain\PreDpc\Models;

use App\Domain\Authentication\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The AO's Agree on one section of one send of a Pre-DPC (2026-12-16). Never
 * rewritten: a resend is a new `revision_key`, and asks for a new Agree.
 *
 * @property int $id
 * @property int $pre_dpc_proposal_id
 * @property int $user_id
 * @property int $version
 * @property string $revision_key
 * @property string $section
 * @property Carbon $agreed_at
 * @property-read User|null $user
 */
class PreDpcSectionAgreement extends Model
{
    public const DETAILS = 'details';

    public const VACANCY = 'vacancy';

    /** The sections the AO agrees to, in order. Not the AO / AH allotment. */
    public const SECTIONS = [self::DETAILS, self::VACANCY];

    protected $fillable = ['pre_dpc_proposal_id', 'user_id', 'version', 'revision_key', 'section', 'agreed_at'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'agreed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
