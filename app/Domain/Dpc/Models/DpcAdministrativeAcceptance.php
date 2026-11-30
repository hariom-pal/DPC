<?php

declare(strict_types=1);

namespace App\Domain\Dpc\Models;

use App\Domain\Authentication\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The AH's Administrative Acceptance of a DPC (2026-11-30), uploaded before every
 * approval to the Secretary.
 *
 * @property int $id
 * @property string $uuid
 * @property int $dpc_proposal_id
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property int $size_bytes
 * @property string $sha256
 * @property int $uploaded_by
 * @property Carbon $uploaded_at
 * @property int|null $signature_id
 */
class DpcAdministrativeAcceptance extends Model
{
    use HasUuids;

    /** @var list<string> */
    protected $fillable = ['dpc_proposal_id', 'disk', 'path', 'original_name', 'size_bytes', 'sha256', 'uploaded_by', 'uploaded_at', 'signature_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime', 'size_bytes' => 'integer'];
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
