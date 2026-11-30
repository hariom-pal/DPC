<?php

declare(strict_types=1);

namespace App\Domain\Proceeding\Models;

use App\Domain\Authentication\Models\User;
use App\Domain\Eligibility\Models\DpcCalculationRun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The DPC Chairman's "Karyawahi Vivran" on Generate Proceeding (MoM of 27 November
 * 2026, point 12).
 *
 * @property int $id
 * @property int $dpc_proceeding_id
 * @property int $dpc_calculation_run_id
 * @property list<array{id: int, text_en: string, text_hi: string}> $instructions
 * @property bool $none_of_the_above
 * @property string|null $remarks
 * @property int $requested_by
 * @property Carbon $requested_at
 * @property-read User|null $requester
 * @property-read DpcCalculationRun|null $run
 */
class DpcKaryavahiRequest extends Model
{
    protected $fillable = ['dpc_proceeding_id', 'dpc_calculation_run_id', 'instructions', 'none_of_the_above', 'remarks', 'requested_by', 'requested_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['instructions' => 'array', 'none_of_the_above' => 'boolean', 'requested_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<DpcCalculationRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(DpcCalculationRun::class, 'dpc_calculation_run_id');
    }
}
