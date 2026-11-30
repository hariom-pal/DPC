<?php

declare(strict_types=1);

namespace App\Domain\Master\Models;

use App\Enums\MasterStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One pre-written instruction offered to the DPC Chairman on Generate Proceeding (MoM
 * of 27 November 2026, point 12), kept by the CGPSC Admin. The wording is the
 * Commission's; nothing is seeded.
 *
 * @property int $id
 * @property int $sort_order
 * @property string $text_en
 * @property string $text_hi
 * @property MasterStatus $status
 */
class ProceedingInstruction extends Model
{
    use SoftDeletes;

    protected $fillable = ['sort_order', 'text_en', 'text_hi', 'status'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => MasterStatus::class, 'sort_order' => 'integer'];
    }

    /**
     * @param  Builder<ProceedingInstruction>  $query
     * @return Builder<ProceedingInstruction>
     */
    public function scopeOffered(Builder $query): Builder
    {
        return $query->where('status', MasterStatus::Active->value)->orderBy('sort_order')->orderBy('id');
    }

    public function text(): string
    {
        return app()->getLocale() === 'hi' && trim($this->text_hi) !== '' ? $this->text_hi : $this->text_en;
    }
}
