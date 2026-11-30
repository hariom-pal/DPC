<?php

declare(strict_types=1);

namespace App\Domain\Dpc\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\Dpc\Models\DpcAdministrativeAcceptance;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Shared\Services\ActivityTimelineService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The Administrative Acceptance (2026-11-30): before the AH approves a DPC and sends
 * it to the Secretary with the eSign, they upload it — afresh for every sending. One
 * uploaded after the DPC's latest submission is the current one; an earlier sending's
 * does not count again.
 */
final class AdministrativeAcceptanceService
{
    public function upload(DpcProposal $proposal, UploadedFile $file, User $ah): DpcAdministrativeAcceptance
    {
        $disk = (string) config('dpc.documents.disk', 'local');
        $contents = (string) file_get_contents((string) $file->getRealPath());
        $path = $file->store('private/administrative-acceptances/'.$proposal->uuid, $disk);

        $acceptance = DpcAdministrativeAcceptance::query()->create([
            'dpc_proposal_id' => $proposal->id,
            'disk' => $disk,
            'path' => (string) $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'size_bytes' => (int) $file->getSize(),
            'sha256' => hash('sha256', $contents),
            'uploaded_by' => $ah->id,
            'uploaded_at' => now(),
        ]);

        app(ActivityTimelineService::class)->record('dpc_proposal.administrative_acceptance', $proposal, sprintf('%s uploaded the Administrative Acceptance', $ah->name), [
            'acceptance_uuid' => $acceptance->uuid, 'sha256' => $acceptance->sha256,
        ], $ah);

        return $acceptance;
    }

    /** The one for this sending: uploaded after the latest submission. Null when none is. */
    public function current(DpcProposal $proposal): ?DpcAdministrativeAcceptance
    {
        return DpcAdministrativeAcceptance::query()
            ->where('dpc_proposal_id', $proposal->id)
            ->when($proposal->submitted_at !== null, fn ($query) => $query->where('uploaded_at', '>=', $proposal->submitted_at))
            ->whereNull('signature_id')
            ->latest('uploaded_at')->latest('id')
            ->first();
    }

    public function contents(DpcAdministrativeAcceptance $acceptance): string
    {
        return (string) Storage::disk($acceptance->disk)->get($acceptance->path);
    }
}
