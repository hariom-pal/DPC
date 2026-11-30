<?php

declare(strict_types=1);

namespace App\Domain\Master\Models;

use App\Domain\Master\Concerns\IsMaster;
use App\Enums\MasterStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * The Integrity (सत्यनिष्ठा) answer of one CR year (business decision, 2026-11-14):
 * chosen beside the year's grade, and whether the officer is Fit or Unfit on it is
 * the Administrator's, set on the option.
 *
 * @property int $id
 * @property string $uuid
 * @property string $code
 * @property string $name_en
 * @property string $name_hi
 * @property bool $fit
 * @property bool $needs_departmental_view
 * @property int $sort_order
 */
class IntegrityOption extends Model implements Auditable
{
    use HasUuids;
    use IsMaster;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name_en',
        'name_hi',
        'fit',
        // 2026-11-16: the answer asks for the Final Departmental View, which decides.
        'needs_departmental_view',
        // 2026-11-30: which of the three it is — certified, not_certified, not_mentioned.
        'certification',
        'sort_order',
    ];

    public const CERTIFIED = 'certified';

    public const NOT_CERTIFIED = 'not_certified';

    public const NOT_MENTIONED = 'not_mentioned';

    /**
     * Whether the Department's letter is asked (MoM 27-11-2026, point 5): Certified
     * decided Not certified, Not certified decided Certified, and Not mentioned decided
     * Certified. No other combination asks it. An option recorded before the three (no `certification`) asks it with
     * its departmental view, as it did.
     */
    public function letterRequired(?string $departmentalView): bool
    {
        return match ($this->certification) {
            self::NOT_MENTIONED => $departmentalView === 'certified',
            self::CERTIFIED => $departmentalView === 'not_certified',
            self::NOT_CERTIFIED => $departmentalView === 'certified',
            default => (bool) $this->needs_departmental_view,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fit' => 'boolean',
            'needs_departmental_view' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @param  Builder<IntegrityOption>  $query
     * @return Builder<IntegrityOption>
     */
    public function scopeSelectable(Builder $query): Builder
    {
        return $query
            ->where('status', MasterStatus::Active->value)
            ->orderBy('sort_order')
            ->orderBy('name_en');
    }

    public function label(): string
    {
        if (app()->getLocale() === 'hi' && $this->name_hi !== '') {
            return $this->name_hi;
        }

        return $this->name_en;
    }
}
