<?php

declare(strict_types=1);

namespace App\Domain\Notification\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something NEW for one user (2026-12-16): a Pre-DPC received, a DPC returned. It
 * stops being new when that user opens its detail page.
 *
 * @property int $id
 * @property int $user_id
 * @property string $subject_type
 * @property int $subject_id
 * @property string $event
 * @property string $revision_key
 * @property string $label
 * @property string $url
 * @property Carbon|null $seen_at
 * @property Carbon $created_at
 */
class UserNewItem extends Model
{
    public const PRE_DPC_RECEIVED = 'pre_dpc_received';

    public const DPC_RETURNED = 'dpc_returned';

    /** The AO sent an approved Pre-DPC back to the Department Admin for correction (2026-12-16). */
    public const PRE_DPC_CORRECTION = 'pre_dpc_correction';

    protected $fillable = ['user_id', 'subject_type', 'subject_id', 'event', 'revision_key', 'label', 'url', 'seen_at'];

    protected function casts(): array
    {
        return ['seen_at' => 'datetime', 'subject_id' => 'integer'];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUnseen(Builder $query): Builder
    {
        return $query->whereNull('seen_at');
    }
}
