<?php

declare(strict_types=1);

namespace App\Domain\Proceeding\Models;

use App\Domain\Authentication\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The DPC Chairman's remark on one candidate the calculation placed in CIR (MoM of
 * 27 November 2026, point 10).
 *
 * @property int $id
 * @property int $dpc_proposal_id
 * @property int $dpc_calculation_run_id
 * @property int $dpc_calculation_result_id
 * @property string $remarks
 * @property int $user_id
 * @property-read User|null $user
 */
class DpcCirRemark extends Model
{
    protected $fillable = ['dpc_proposal_id', 'dpc_calculation_run_id', 'dpc_calculation_result_id', 'remarks', 'user_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
