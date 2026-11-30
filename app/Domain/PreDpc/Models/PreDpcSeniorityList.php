<?php

declare(strict_types=1);

namespace App\Domain\PreDpc\Models;

use App\Domain\Master\Models\DepartmentPost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One seniority list uploaded on a Pre-DPC (MoM of 27 November 2026, point 1): of the
 * post promoted to (`to`), or of one post promoted from (`from`). Both are required
 * before the Pre-DPC is submitted, and the candidates read them in their login.
 *
 * @property int $id
 * @property int $pre_dpc_proposal_id
 * @property string $kind
 * @property int $department_post_id
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $sha256
 * @property int|null $uploaded_by
 * @property-read DepartmentPost|null $post
 */
class PreDpcSeniorityList extends Model
{
    public const TO = 'to';

    public const FROM = 'from';

    protected $fillable = ['pre_dpc_proposal_id', 'kind', 'department_post_id', 'disk', 'path', 'original_name', 'sha256', 'uploaded_by'];

    /** @return BelongsTo<DepartmentPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(DepartmentPost::class, 'department_post_id');
    }

    /** @return BelongsTo<PreDpcProposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(PreDpcProposal::class, 'pre_dpc_proposal_id');
    }
}
