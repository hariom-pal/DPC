<?php

declare(strict_types=1);

namespace App\Domain\Import\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Models\DpcWorkingOfficer;
use App\Domain\Dpc\Services\DpcProposalService;
use App\Domain\Dpc\Services\EvaluationCandidateService;
use App\Domain\Dpc\Services\ProposalVacancyPosition;
use App\Domain\Dpc\Services\SanctionedStrengthSource;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Dpc\Validation\DpcRowRules;
use App\Domain\Import\Enums\ImportBatchStatus;
use App\Domain\Import\Enums\ImportTemplate;
use App\Domain\Import\Models\ImportBatch;
use App\Domain\Import\Support\RawSheetImport;
use App\Domain\Master\Models\ReservationCategory;
use App\Domain\Master\Support\ReservationMode;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Support\EnumLabel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Excel import for the three PPT upload templates (S16–S18) — M4 Phase 6.
 *
 * Implements the architect-directed pipeline: **Preview -> Validation ->
 * Error Report -> Commit**. Uploading parses and validates the file into an
 * `ImportBatch` of staged `ImportRow`s and writes nothing to the proposal;
 * only an explicit commit of a previewed batch does that, and it does so by
 * calling the existing `DpcProposalService` save methods — the same methods
 * manual entry uses. There is no second copy of the persistence logic, and
 * validation rules come from `DpcRowRules`, shared with the manual-entry Form
 * Requests (architect directive: never duplicate business logic).
 *
 * A commit is all-or-nothing on the *valid* rows: rejected rows are reported,
 * never silently dropped into a partial write. Because the underlying save
 * methods replace a section wholesale, committing a batch replaces that
 * section rather than appending to it — stated plainly on the preview screen,
 * since that is the one behaviour an officer could otherwise mistake.
 */
class ExcelImportService
{
    public function __construct(
        private readonly DpcProposalService $proposals,
        private readonly ActivityTimelineService $timeline,
        private readonly EvaluationCandidateService $candidates,
        private readonly ImportTemplateBuilder $templates,
    ) {}

    /**
     * Stage 1–3: parse the upload, validate every row, and stage the result
     * for review. Nothing reaches the proposal here.
     */
    public function preview(
        DpcProposal $proposal,
        ImportTemplate $template,
        UploadedFile $file,
        User $actor,
        ?Carbon $listAsOn = null,
    ): ImportBatch {
        $this->assertProposalEditable($proposal);

        // Rule 1.6: refused before anything is stored, so a list drawn up on the
        // wrong date never reaches a preview the officer might commit.
        if ($template === ImportTemplate::FinalSeniorityListUs) {
            $this->assertWorkingListReconciled($proposal);
            $this->assertListAsOn($proposal, $listAsOn);
        }

        // Hashed before storing: the digest identifies exactly the bytes the
        // department uploaded (architect directive — duplicate detection,
        // evidence, integrity, audit).
        $hash = hash_file('sha256', $file->getRealPath());

        $path = $file->store('imports/'.$proposal->id, config('dpc.imports.disk'));

        $batch = ImportBatch::query()->create([
            'dpc_proposal_id' => $proposal->id,
            'template' => $template->value,
            'status' => ImportBatchStatus::Pending->value,
            'original_filename' => $file->getClientOriginalName(),
            'stored_path' => (string) $path,
            'file_hash' => $hash === false ? null : $hash,
            'uploaded_by' => $actor->id,
            'list_as_on' => $template === ImportTemplate::FinalSeniorityListUs ? $listAsOn?->toDateString() : null,
        ]);

        // The columns of the template this proposal downloads, named when a file has none of them.
        $expected = $this->templates->headers($template, $proposal->dpc_year ?: $proposal->proposal_date->year, $proposal);

        try {
            $parsed = $this->parse($template, (string) $path, $expected);
        } catch (Throwable $e) {
            $batch->forceFill([
                'status' => ImportBatchStatus::Failed->value,
                'total_rows' => 0,
            ])->save();

            /*
             | Shown on the upload screen as it stands (2026-11-12). Our own reasons
             | are written for the officer; a reader library's message is not, so it
             | is replaced by what to do about it.
             */
            throw new WorkflowException($e instanceof WorkflowException
                ? (string) __('messages.errors.import_not_imported', ['reason' => $e->getMessage()])
                : (string) __('messages.errors.import_unreadable'));
        }

        if ($template === ImportTemplate::FinalSeniorityListUs) {
            $parsed = $this->checkSeniorityRows($proposal, $parsed);
        }

        if ($template === ImportTemplate::CurrentlyWorkingUs && $proposal->usesVacancyMaster()) {
            $parsed = $this->checkWorkingRows($proposal, $parsed);
        }

        $valid = 0;
        $rejected = 0;

        DB::transaction(function () use ($batch, $template, $parsed, &$valid, &$rejected): void {
            foreach ($parsed as $row) {
                $errors = $this->validateRow($template, $row['payload'], $row['errors']);
                $isValid = $errors === [];

                $batch->rows()->create([
                    'row_number' => $row['row_number'],
                    'payload' => $row['payload'],
                    'errors' => $isValid ? null : $errors,
                    'is_valid' => $isValid,
                ]);

                $isValid ? $valid++ : $rejected++;
            }

            $batch->forceFill([
                'status' => ImportBatchStatus::Previewed->value,
                'total_rows' => count($parsed),
                'imported_count' => 0,
                'rejected_count' => $rejected,
                'previewed_at' => now(),
            ])->save();
        });

        // Persisted at validation time, not rendered on demand: the officer
        // downloads the same artefact the batch was judged against, even if
        // validation rules change later (architect directive — preserve the
        // error report for every batch).
        if ($rejected > 0) {
            $reportPath = "imports/{$proposal->id}/error-report-batch-{$batch->id}.csv";
            Storage::disk(config('dpc.imports.disk'))->put($reportPath, $this->buildErrorReportCsv($batch->fresh(['rows']) ?? $batch));
            $batch->forceFill(['error_report_path' => $reportPath])->save();
        }

        $this->timeline->record(
            'dpc_proposal.import_previewed',
            $proposal,
            EnumLabel::english($template)." file previewed: {$valid} valid, {$rejected} rejected",
            ['batch_id' => $batch->id, 'template' => $template->value, 'valid' => $valid, 'rejected' => $rejected],
            $actor,
        );

        return $batch->fresh(['rows']) ?? $batch;
    }

    /**
     * Stage 4: hand the valid rows to the existing service layer.
     */
    public function commit(ImportBatch $batch, User $actor): ImportBatch
    {
        $proposal = $batch->proposal()->firstOrFail();
        $this->assertProposalEditable($proposal);

        if (! $batch->status->isCommittable()) {
            throw new WorkflowException((string) __('messages.errors.import_not_committable', ['status' => $batch->status->label()]));
        }

        /** @var list<array<string, mixed>> $payloads */
        $payloads = $batch->validRows()->get()
            ->map(fn ($row): array => $row->payload ?? [])
            ->all();

        if ($payloads === []) {
            throw new WorkflowException((string) __('messages.errors.import_no_valid_rows_commit'));
        }

        $template = $batch->template;

        if ($template === ImportTemplate::FinalSeniorityListUs) {
            /*
             | A Seniority List replaces the whole list, so it is committed whole or
             | not at all. Committing only the valid rows of a file with rejected ones
             | would silently drop those officers from the proposal — and every CR,
             | Property Return and PH detail recorded against them with it.
             */
            if ($batch->rejected_count > 0) {
                throw new WorkflowException(__('dpc.seniority_list.import_has_rejections', ['count' => $batch->rejected_count]));
            }

            // The DPC year may have been edited since the preview, and the Working
            // Officers List replaced.
            $this->assertWorkingListReconciled($proposal);
            $this->assertListAsOn($proposal, $batch->list_as_on);
        }

        $this->assertSectionInvariants($template, $proposal, $payloads);

        DB::transaction(function () use ($template, $proposal, $payloads, $actor, $batch): void {
            match ($template) {
                /*
                 | **The breakdown is derived here too** (business directive,
                 | 2026-09-02). Before it, committing a chart left the vacancy rows
                 | untouched — so an imported chart passed preview, wrote its
                 | officers, and still failed the section gate for a breakdown no
                 | upload had ever filled. Calling the same service method the
                 | manual screen calls closes that path.
                 */
                // A Vacancy Management proposal's list is reconciled, not calculated
                // from: its vacancy rows are written from the record at submission.
                ImportTemplate::CurrentlyWorkingUs => $proposal->usesVacancyMaster()
                    ? $this->proposals->saveWorkingOfficers($proposal, $payloads, $actor)
                    : $this->proposals->saveVacancies(
                        $this->proposals->saveWorkingOfficers($proposal, $payloads, $actor)->refresh(),
                        $actor,
                    ),
                ImportTemplate::FinalSeniorityListUs => $this->proposals->saveSeniorityEntries($proposal, $payloads, $actor, $batch->list_as_on),
                ImportTemplate::EvaluationChartUs => $this->proposals->saveEvaluationRows($proposal, $payloads, $actor),
            };

            $batch->forceFill([
                'status' => ImportBatchStatus::Committed->value,
                'imported_count' => count($payloads),
                'committed_by' => $actor->id,
                'committed_at' => now(),
            ])->save();
        });

        $this->timeline->record(
            'dpc_proposal.import_committed',
            $proposal,
            EnumLabel::english($template).' import committed: '.count($payloads).' rows',
            ['batch_id' => $batch->id, 'template' => $template->value, 'imported' => count($payloads), 'rejected' => $batch->rejected_count],
            $actor,
        );

        return $batch->refresh();
    }

    public function cancel(ImportBatch $batch, User $actor): ImportBatch
    {
        if ($batch->status->isTerminal()) {
            throw new WorkflowException((string) __('messages.errors.import_already', ['status' => $batch->status->label()]));
        }

        $batch->forceFill([
            'status' => ImportBatchStatus::Cancelled->value,
            'cancelled_at' => now(),
        ])->save();

        $this->timeline->record(
            'dpc_proposal.import_cancelled',
            $batch->proposal()->first(),
            EnumLabel::english($batch->template).' import cancelled',
            ['batch_id' => $batch->id],
            $actor,
        );

        return $batch;
    }

    /**
     * Stage 3 output: a CSV of every rejected row and why it was rejected.
     *
     * Cells are escaped against CSV/formula injection — an error report is a
     * file the officer opens in Excel, and it echoes back content that came
     * from an untrusted upload.
     */
    public function errorReportCsv(ImportBatch $batch): string
    {
        $disk = Storage::disk(config('dpc.imports.disk'));

        if ($batch->error_report_path !== null && $disk->exists($batch->error_report_path)) {
            return (string) $disk->get($batch->error_report_path);
        }

        // Batches created before the report was persisted, and batches with
        // nothing rejected, render from the retained import log.
        return $this->buildErrorReportCsv($batch);
    }

    /**
     * Verify a retained upload still matches the SHA-256 recorded when it was
     * received (architect directive — file integrity / evidence).
     */
    public function verifyStoredFileIntegrity(ImportBatch $batch): bool
    {
        $disk = Storage::disk(config('dpc.imports.disk'));

        if ($batch->file_hash === null || ! $disk->exists($batch->stored_path)) {
            return false;
        }

        return hash('sha256', (string) $disk->get($batch->stored_path)) === $batch->file_hash;
    }

    /**
     * Earlier batches of the same template whose uploaded bytes are identical
     * (architect directive — duplicate detection). Surfaced on the preview
     * screen rather than blocking: re-uploading the same file is sometimes
     * deliberate, but doing it unknowingly is the mistake worth catching.
     *
     * @return Collection<int, ImportBatch>
     */
    public function duplicatesOf(ImportBatch $batch): Collection
    {
        if ($batch->file_hash === null) {
            return ImportBatch::query()->whereRaw('1 = 0')->get();
        }

        return ImportBatch::query()
            ->where('dpc_proposal_id', $batch->dpc_proposal_id)
            ->where('template', $batch->template->value)
            ->where('file_hash', $batch->file_hash)
            ->where('id', '!=', $batch->id)
            ->with('uploader')
            ->orderBy('id')
            ->get();
    }

    private function buildErrorReportCsv(ImportBatch $batch): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new WorkflowException((string) __('messages.errors.could_not_generate_error_report'));
        }

        fputcsv($handle, ['Row Number', 'Name', 'Errors']);

        foreach ($batch->rejectedRows()->get() as $row) {
            $payload = $row->payload ?? [];

            fputcsv($handle, [
                $this->csvSafe((string) $row->row_number),
                $this->csvSafe((string) ($payload['name'] ?? '')),
                $this->csvSafe(implode(' | ', $row->errorMessages())),
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * A leading =, +, -, @ or control character makes a spreadsheet treat the
     * cell as a formula when the report is opened. Prefixing with a single
     * quote neutralises that without changing the visible text.
     */
    private function csvSafe(string $value): string
    {
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * The section invariants that a Form Request would have applied, on the
     * import path (business directives, 2026-08-22).
     *
     * **This is here because an import does not pass through a Form Request.**
     * `commit()` hands its rows straight to the Domain Service, so
     * `SaveWorkingOfficersRequest` and `SaveSeniorityEntriesRequest` never see
     * them. Without this, uploading a 12-officer chart against a sanctioned
     * strength of 10 would succeed — and the rule that a manual save refuses
     * would be one file upload away from being bypassed entirely.
     *
     * Refused *before* the transaction that writes the rows, so a rejected
     * import leaves the proposal exactly as it was rather than half-replaced.
     *
     * All three sections are checked, each by its own rule: the officer chart
     * against the sanctioned strength, the Seniority List against the Zone of
     * Consideration, and the Evaluation Chart against the Seniority List.
     *
     * @param  list<array<string, mixed>>  $payloads
     */
    private function assertSectionInvariants(ImportTemplate $template, DpcProposal $proposal, array $payloads): void
    {
        match ($template) {
            ImportTemplate::CurrentlyWorkingUs => $this->assertWithinSanctionedStrength($proposal, count($payloads)),
            // Longer than the zone is no longer refused (2026-11-13): every officer
            // is kept, the result lists only those within the zone, and a PH
            // candidate beyond it is still considered for the PH seat (MoM).
            ImportTemplate::FinalSeniorityListUs => null,
            // The officer set must be the Seniority List's (business directive,
            // 2026-08-22). Asserted here, before the transaction, because the
            // service would throw inside it and roll the whole commit back with a
            // less specific message — and because a count check alone would let a
            // renumbered spreadsheet through.
            ImportTemplate::EvaluationChartUs => $this->candidates->assertMatchesCandidates($proposal, $payloads),
        };
    }

    /**
     * A Vacancy Management proposal takes its Seniority List only once the Working
     * Officers List agrees with the finalized record (step 1 before step 2).
     */
    private function assertWorkingListReconciled(DpcProposal $proposal): void
    {
        if ($proposal->usesVacancyMaster() && ! app(ProposalVacancyPosition::class)->reconcile($proposal)['matches']) {
            throw new WorkflowException(__('vacancymaster.proposal.working_list.seniority_blocked'));
        }
    }

    private function assertWithinSanctionedStrength(DpcProposal $proposal, int $incoming): void
    {
        if (! (bool) config('dpc.vacancy.enforce_sanctioned_ceiling', true)) {
            return;
        }

        // A Vacancy Management proposal: the finalized record's sanctioned strength.
        $sanctioned = $proposal->usesVacancyMaster()
            ? app(ProposalVacancyPosition::class)->for($proposal)?->sanctioned_strength
            : app(SanctionedStrengthSource::class)->forProposal($proposal) ?? $proposal->sanctioned_post_count;

        if ($sanctioned !== null && $incoming > $sanctioned) {
            throw new WorkflowException((string) __('messages.errors.working_officers_exceed_sanctioned', ['incoming' => $incoming, 'sanctioned' => $sanctioned]));
        }
    }

    /**
     * Rule 1.6: the list must be drawn up as on 1 April of the year before the DPC
     * year. The date is derived from the proposal's DPC year alone, and the date the
     * officer states for the list must be exactly it.
     */
    public function assertListAsOn(DpcProposal $proposal, ?Carbon $listAsOn): void
    {
        if (! (bool) config('dpc.seniority.require_as_on_date', true)) {
            return;
        }

        $required = $proposal->seniorityReferenceDate();

        if ($listAsOn === null) {
            throw new WorkflowException(__('dpc.seniority_list.as_on_missing', ['date' => $required->format('d-m-Y')]));
        }

        if (! $listAsOn->isSameDay($required)) {
            throw new WorkflowException(__('dpc.seniority_list.as_on_mismatch', [
                'date' => $required->format('d-m-Y'),
                'year' => $proposal->dpc_year ?: $proposal->proposal_date->year,
                'stated' => $listAsOn->format('d-m-Y'),
            ]));
        }
    }

    /**
     * What committing this Seniority List would change, by officer.
     *
     * Officers are matched on Employee ID — the same key the projection keeps their
     * details by — so the preview says exactly whose recorded CR, Property Return,
     * PH and document details are kept, and whose would be detached because they are
     * no longer on the list.
     *
     * @return array{kept: int, added: list<string>, removed: list<string>, removed_with_details: list<string>}
     */
    public function seniorityChanges(ImportBatch $batch): array
    {
        $proposal = $batch->proposal()->firstOrFail();

        $incoming = $batch->validRows()->get()
            ->map(fn ($row): string => mb_strtolower(trim((string) (($row->payload ?? [])['employee_number'] ?? ''))))
            ->filter()
            ->all();

        $existing = $proposal->evaluationRows()
            ->withCount(['documents', 'crGrades', 'propertyFlags', 'recordGaps'])
            ->get();

        $kept = 0;
        $removed = [];
        $removedWithDetails = [];
        $known = [];

        foreach ($existing as $row) {
            $key = mb_strtolower(trim((string) $row->employee_number));
            $known[] = $key;

            if ($key !== '' && in_array($key, $incoming, true)) {
                $kept++;

                continue;
            }

            $label = trim(($row->employee_number ?? '').' '.$row->name);
            $removed[] = $label;

            $hasDetails = $row->documents_count + $row->cr_grades_count + $row->property_flags_count + $row->record_gaps_count > 0
                || $row->is_ph !== null;

            if ($hasDetails) {
                $removedWithDetails[] = $label;
            }
        }

        $added = array_values(array_diff($incoming, $known));

        return [
            'kept' => $kept,
            'added' => $added,
            'removed' => $removed,
            'removed_with_details' => $removedWithDetails,
        ];
    }

    /**
     * The checks a Seniority List row cannot make on its own (business decision of
     * 2026-10-17): duplicate seniority numbers and duplicate Employee IDs within the
     * file, and the Current Post against this proposal.
     *
     * Reported on every row involved, so the error report names each line to fix.
     * The Promotion To Post, constant for the whole DPC, is filled from the
     * proposal rather than asked for.
     *
     * @param  list<array{row_number: int, payload: array<string, mixed>, errors: array<string, list<string>>}>  $parsed
     * @return list<array{row_number: int, payload: array<string, mixed>, errors: array<string, list<string>>}>
     */
    private function checkSeniorityRows(DpcProposal $proposal, array $parsed): array
    {
        $bySeniority = [];
        $byEmployee = [];

        foreach ($parsed as $index => $row) {
            $number = $row['payload']['seniority_number'] ?? null;

            if (is_numeric($number)) {
                $bySeniority[(int) $number][] = $index;
            }

            $employee = mb_strtolower(trim((string) ($row['payload']['employee_number'] ?? '')));

            if ($employee !== '') {
                $byEmployee[$employee][] = $index;
            }
        }

        foreach ($bySeniority as $number => $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            $lines = implode(', ', array_map(fn (int $i): int => $parsed[$i]['row_number'], $indexes));

            foreach ($indexes as $i) {
                $parsed[$i]['errors']['seniority_number'][] = __('dpc.seniority_list.duplicate_seniority_number', ['number' => $number, 'rows' => $lines]);
            }
        }

        foreach ($byEmployee as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            $lines = implode(', ', array_map(fn (int $i): int => $parsed[$i]['row_number'], $indexes));
            $shown = (string) $parsed[$indexes[0]]['payload']['employee_number'];

            foreach ($indexes as $i) {
                $parsed[$i]['errors']['employee_number'][] = __('dpc.seniority_list.duplicate_employee', ['employee' => $shown, 'rows' => $lines]);
            }
        }

        $allowed = $this->templates->currentPostNames($proposal);
        $normalise = static fn (string $name): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));
        $canonical = [];

        foreach ($allowed as $name) {
            $canonical[$normalise($name)] = $name;
        }

        foreach ($parsed as $index => $row) {
            $post = trim((string) ($row['payload']['promotion_from_post'] ?? ''));

            if ($post === '') {
                $parsed[$index]['errors']['promotion_from_post'][] = __('dpc.seniority_list.current_post_required');
            } elseif ($canonical !== [] && ! isset($canonical[$normalise($post)])) {
                $parsed[$index]['errors']['promotion_from_post'][] = __('dpc.seniority_list.current_post_mismatch', [
                    'post' => $post,
                    'allowed' => implode(' | ', $allowed),
                ]);
            } elseif ($canonical !== []) {
                $parsed[$index]['payload']['promotion_from_post'] = $canonical[$normalise($post)];
            }

            if (trim((string) ($row['payload']['promotion_to_post'] ?? '')) === '' && $proposal->promotionToPost !== null) {
                $parsed[$index]['payload']['promotion_to_post'] = $proposal->promotionToPost->name;
            }
        }

        return $parsed;
    }

    /**
     * The simple Working Officers List of a Vacancy Management proposal, row by row
     * (2026-11-01): each officer's EMPLOYEE NO is required and appears once, and each
     * row marked HERE or OUT ON DEPUTATION is matched with its officer in the
     * finalized record's B1/B2 — by number before name, never silently. A row that
     * does not agree is refused with the reason; a B1/B2 officer the file leaves out
     * is reported on the reconciliation after the commit.
     *
     * @param  list<array{row_number: int, payload: array<string, mixed>, errors: array<string, list<string>>}>  $parsed
     * @return list<array{row_number: int, payload: array<string, mixed>, errors: array<string, list<string>>}>
     */
    private function checkWorkingRows(DpcProposal $proposal, array $parsed): array
    {
        $isOfficer = fn (array $row): bool => ($row['payload']['status'] ?? DpcWorkingOfficer::STATUS_WORKING) === DpcWorkingOfficer::STATUS_WORKING;
        $number = fn (array $row): string => mb_strtoupper((string) preg_replace('/\s+/u', '', (string) ($row['payload']['employee_number'] ?? '')));

        $counts = array_count_values(array_filter(array_map(
            fn (array $row): string => $isOfficer($row) ? $number($row) : '',
            $parsed,
        )));

        foreach ($parsed as $i => $row) {
            if (! $isOfficer($row)) {
                continue;
            }

            if ($number($row) === '') {
                $parsed[$i]['errors']['employee_number'][] = 'EMPLOYEE ID is required: it is how the officer is identified and matched.';
            } elseif (($counts[$number($row)] ?? 0) > 1) {
                $parsed[$i]['errors']['employee_number'][] = 'EMPLOYEE ID '.$row['payload']['employee_number'].' appears more than once in this file.';
            }
        }

        // Every officer says how they were recruited (2026-12-16); an empty chair does not.
        foreach ($parsed as $i => $row) {
            $type = $row['payload']['recruitment_type'] ?? null;

            if ($isOfficer($row) && $type === null && ! isset($row['errors']['recruitment_type'])) {
                $parsed[$i]['errors']['recruitment_type'][] = 'RECRUITMENT TYPE is required: Direct or Promotion.';
            } elseif (! $isOfficer($row) && $type !== null) {
                $parsed[$i]['errors']['recruitment_type'][] = 'RECRUITMENT TYPE is for an officer: leave it blank on a vacant row.';
            }
        }

        $frozen = app(ProposalVacancyPosition::class)->for($proposal)?->breakdown;

        if (! VacancyMasterService::isPerPreDpc($frozen)) {
            return $parsed;
        }

        $officerRows = array_values(array_filter(array_keys($parsed), fn (int $i): bool => $isOfficer($parsed[$i])));
        $match = app(ProposalVacancyPosition::class)->matchDeputation($frozen, array_map(fn (int $i): array => [
            'employee_number' => isset($parsed[$i]['payload']['employee_number']) ? (string) $parsed[$i]['payload']['employee_number'] : null,
            'name' => isset($parsed[$i]['payload']['name']) ? (string) $parsed[$i]['payload']['name'] : null,
            'here' => ($parsed[$i]['payload']['source'] ?? null) === DpcWorkingOfficer::SOURCE_DEPUTATION,
            'out' => ($parsed[$i]['payload']['out_on_deputation'] ?? null) === true,
            'dob' => isset($parsed[$i]['payload']['dob']) && is_string($parsed[$i]['payload']['dob']) ? $parsed[$i]['payload']['dob'] : null,
        ], $officerRows));

        foreach ($match['rows'] as $position => $message) {
            if ($message !== null) {
                $parsed[$officerRows[$position]]['errors']['deputation'][] = (string) $message;
            }
        }

        return $parsed;
    }

    /** Direct or Promotion as a department writes it; null for anything else. */
    private static function recruitmentType(string $value): ?string
    {
        $value = mb_strtolower(trim($value));

        return match (true) {
            in_array($value, ['direct', 'direct recruitment', 'd', 'सीधी भर्ती', 'सीधी'], true) => DpcWorkingOfficer::RECRUITMENT_DIRECT,
            in_array($value, ['promotion', 'p', 'पदोन्नति'], true) => DpcWorkingOfficer::RECRUITMENT_PROMOTION,
            default => null,
        };
    }

    private function assertProposalEditable(DpcProposal $proposal): void
    {
        if (! $proposal->status->isEditable()) {
            throw new WorkflowException((string) __('messages.errors.proposal_can_no_longer_edited'));
        }
    }

    /**
     * Validate one mapped row against the shared per-row rules, merging in any
     * errors the parser already found (an unknown category code, a date it
     * could not read).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, list<string>>  $parseErrors
     * @return array<string, list<string>>
     */
    private function validateRow(ImportTemplate $template, array $payload, array $parseErrors): array
    {
        $validator = Validator::make($payload, $template->rowRules());
        /** @var array<string, list<string>> $errors */
        $errors = $validator->errors()->toArray();

        if ($template->hasYearColumns()) {
            foreach (['cr_grades' => 'CR', 'loyalty_flags' => 'Integrity', 'property_flags' => 'Immovable Property'] as $key => $label) {
                $yearRules = $key === 'cr_grades'
                    ? DpcRowRules::evaluationCrGrade()
                    : DpcRowRules::evaluationYearFlag();

                foreach ($payload[$key] ?? [] as $index => $yearRow) {
                    $yearValidator = Validator::make($yearRow, $yearRules);

                    if ($yearValidator->fails()) {
                        /** @var array<string, list<string>> $yearErrors */
                        $yearErrors = $yearValidator->errors()->toArray();
                        foreach ($yearErrors as $field => $messages) {
                            $errors["{$key}.{$index}.{$field}"] = array_map(
                                static fn (string $message): string => "{$label} column: {$message}",
                                $messages,
                            );
                        }
                    }
                }
            }

            $maxCrYears = (int) config('dpc.evaluation.max_cr_years');
            if (count($payload['cr_grades'] ?? []) > $maxCrYears) {
                $errors['cr_grades'] = ["The chart scores at most {$maxCrYears} CR years per officer (PPT S18)."];
            }
        }

        // Parse errors win on a shared key. When a category code is unknown the
        // parser leaves `reservation_category_id` unset, so the validator also
        // reports a generic "field is required" — but "Unknown category code
        // \"BOGUS\"" is the message that actually tells the officer what to fix
        // in their spreadsheet.
        return array_merge($errors, $parseErrors);
    }

    /**
     * Read the sheet and map every data row onto the service-layer array
     * shape. Returns parse-time errors per row rather than throwing, so one
     * bad cell rejects one row instead of the whole file.
     *
     * @param  list<string>  $expectedHeaders
     * @return list<array{row_number: int, payload: array<string, mixed>, errors: array<string, list<string>>}>
     */
    private function parse(ImportTemplate $template, string $storedPath, array $expectedHeaders = []): array
    {
        $reader = new RawSheetImport;
        Excel::import($reader, $storedPath, config('dpc.imports.disk'));

        $sheet = $reader->rows;
        if ($sheet === []) {
            throw new WorkflowException((string) __('messages.errors.file_empty'));
        }

        $headerRow = array_shift($sheet);
        $map = $this->buildHeaderMap($template, $headerRow, $expectedHeaders);

        $categories = ReservationCategory::query()->pluck('id', 'code');
        $maxRows = (int) config('dpc.imports.max_rows');

        $parsed = [];
        $lineNumber = 1; // header consumed above

        foreach ($sheet as $rawRow) {
            $lineNumber++;

            if ($this->isBlank($rawRow) || $this->isGuidance($rawRow)) {
                continue;
            }

            if (count($parsed) >= $maxRows) {
                throw new WorkflowException((string) __('messages.errors.import_too_many_rows', ['max' => $maxRows]));
            }

            $parsed[] = $this->mapRow($template, $map, $rawRow, $lineNumber, $categories->all());
        }

        if ($parsed === []) {
            throw new WorkflowException((string) __('messages.errors.column_headings_but_no_officer'));
        }

        return $parsed;
    }

    /**
     * @param  array<int, mixed>  $headerRow
     * @param  list<string>  $expectedHeaders
     * @return array{fields: array<int, string>, years: array<int, array{type: string, year: int}>}
     */
    private function buildHeaderMap(ImportTemplate $template, array $headerRow, array $expectedHeaders = []): array
    {
        $columnMap = $template->columnMap();
        $fields = [];
        $years = [];

        foreach ($headerRow as $index => $heading) {
            $normalized = $this->normalizeHeading((string) $heading);

            if ($normalized === '') {
                continue;
            }

            if (isset($columnMap[$normalized])) {
                $fields[$index] = $columnMap[$normalized];

                continue;
            }

            if ($template->hasYearColumns()) {
                $year = $this->matchYearColumn($normalized);
                if ($year !== null) {
                    $years[$index] = $year;
                }
            }
        }

        if ($fields === []) {
            throw new WorkflowException((string) __('messages.errors.import_no_headings', ['headers' => implode(', ', $expectedHeaders !== [] ? $expectedHeaders : $template->expectedHeaders())]));
        }

        return ['fields' => $fields, 'years' => $years];
    }

    /**
     * S18 per-year columns: "CR 2012", "LOYALTY 2013", "IMMOVABLE PROPERTY
     * 2013" and the like.
     *
     * @return array{type: string, year: int}|null
     */
    private function matchYearColumn(string $normalized): ?array
    {
        /*
         | `tribal_area` is matched **before** the CR pattern.
         |
         | "TRIBAL AREA 2015" must not fall through to anything else, and putting it
         | first also documents that it is an attribute *of* the CR year rather than
         | a fourth per-year record — it is merged onto the CR entry below, not
         | appended as its own (change register of 2026-08-27, item 18).
         */
        $patterns = [
            'cr_tribal' => '/^tribal_?(?:area_?)?(?:service_?)?(\d{4})$/',
            'cr_grades' => '/^(?:year_wise_)?cr_?(\d{4})$/',
            'loyalty_flags' => '/^loyalty_?(\d{4})$/',
            'property_flags' => '/^(?:immovable_)?(?:property|property_details|immovable_property_details)_?(\d{4})$/',
        ];

        foreach ($patterns as $type => $pattern) {
            if (preg_match($pattern, $normalized, $matches) === 1) {
                return ['type' => $type, 'year' => (int) $matches[1]];
            }
        }

        return null;
    }

    /**
     * @param  array{fields: array<int, string>, years: array<int, array{type: string, year: int}>}  $map
     * @param  array<int, mixed>  $rawRow
     * @param  array<string, int>  $categories
     * @return array{row_number: int, payload: array<string, mixed>, errors: array<string, list<string>>}
     */
    private function mapRow(ImportTemplate $template, array $map, array $rawRow, int $lineNumber, array $categories): array
    {
        $payload = [];
        $errors = [];
        $categoryWise = app(ReservationMode::class)->categoryWise();

        // No category-wise reservation: a category column is ignored, and a row
        // that needs a category belongs to the one pool.
        if (! $categoryWise && $template !== ImportTemplate::FinalSeniorityListUs) {
            $payload['reservation_category_id'] = app(ReservationMode::class)->poolCategoryId();
        }

        foreach ($map['fields'] as $index => $field) {
            $value = $this->cell($rawRow, $index);

            if (! $categoryWise && in_array($field, ['reservation_category', 'seat_reservation_category'], true)) {
                continue;
            }

            if ($field === 'reservation_category') {
                $code = strtoupper(trim((string) $value));
                if ($code === '') {
                    // Optional on the simplified Seniority List: the category is
                    // recorded on each employee's details instead.
                    if ($template !== ImportTemplate::FinalSeniorityListUs) {
                        $errors['reservation_category_id'] = ['The Category column is required.'];
                    }

                    continue;
                }
                if (! isset($categories[$code])) {
                    $errors['reservation_category_id'] = ["Unknown category code \"{$code}\"."];

                    continue;
                }
                $payload['reservation_category_id'] = $categories[$code];

                continue;
            }

            /*
             | The seat's category (business instruction, 2026-09-07).
             |
             | **Optional where `CAT` is required**, and the asymmetry is deliberate:
             | every officer has a category, but not every department records which
             | roster point its officers sit on — and a blank means *"not recorded"*,
             | which must not be guessed at as "a point of their own category".
             |
             | A code that matches nothing is still refused. A silent drop would put
             | an officer on no roster point at all, and the row would look complete.
             */
            if ($field === 'seat_reservation_category') {
                $code = strtoupper(trim((string) $value));

                if ($code === '') {
                    continue;
                }

                if (! isset($categories[$code])) {
                    $errors['seat_reservation_category_id'] = ["Unknown seat category code \"{$code}\"."];

                    continue;
                }

                $payload['seat_reservation_category_id'] = $categories[$code];

                continue;
            }

            /*
             | A mobile number arrives as a **number**, not as text.
             |
             | A spreadsheet stores `9425012345` in a numeric cell, and the reader
             | hands it back as an integer — so the value reaching validation was not
             | a string and the row was rejected with *"the mobile field must be a
             | string"*, which tells a department nothing about what is wrong with
             | their file.
             |
             | Cast rather than relaxed, because the *shape* still has to be checked:
             | ten digits beginning 6 to 9. Casting also recovers the case a
             | spreadsheet mangles worst — a number stored numerically loses nothing
             | here, and the validator then judges the digits it actually has.
             */
            /*
             | An Employee ID may be letters, digits or both (2026-11-12). One of
             | digits only arrives from a numeric cell as a number, and the row was
             | refused as "must be a string"; it is the ID as text either way.
             */
            if ($field === 'employee_number') {
                $id = is_float($value) && floor($value) === $value ? (string) (int) $value : trim((string) $value);

                if ($id !== '') {
                    $payload['employee_number'] = $id;
                }

                continue;
            }

            if ($field === 'mobile') {
                $mobile = trim((string) $value);

                if ($mobile === '') {
                    continue;
                }

                $payload['mobile'] = $mobile;

                continue;
            }

            if (str_starts_with($field, 'date_') || $field === 'dob' || str_starts_with($field, 'deputation_')) {
                if ($value === null || $value === '') {
                    continue;
                }
                $date = $this->parseDate($value);
                if ($date === null) {
                    $errors[$field] = ["Could not read \"{$value}\" as a date. Use DD-MM-YYYY."];

                    continue;
                }
                $payload[$field] = $date;

                continue;
            }

            if ($value === null || $value === '') {
                continue;
            }

            $payload[$field] = is_string($value) ? trim($value) : $value;
        }

        /*
         | A chart row with no STATUS column is an officer (business directive,
         | 2026-09-02) — which is what every file written before the directive is,
         | and what a department exporting from Excel will keep producing.
         | Defaulted here rather than relaxing the rule, so an explicitly wrong
         | value is still reported.
         */
        if ($template === ImportTemplate::CurrentlyWorkingUs) {
            // The simple list's two Y/N columns: HERE ON DEPUTATION is an officer of
            // another department here (B1), OUT ON DEPUTATION one of ours away at
            // another department (B2). Never both; blank or N, neither.
            $here = $out = null;

            foreach (['here_on_deputation' => 'HERE ON DEPUTATION', 'out_on_deputation' => 'OUT ON DEPUTATION'] as $field => $label) {
                if (! array_key_exists($field, $payload)) {
                    continue;
                }

                $flag = $this->parseFlag((string) $payload[$field]);
                unset($payload[$field]);

                if ($flag === null) {
                    $errors[$field] = ["{$label}: expected Y or N."];
                } elseif ($field === 'here_on_deputation') {
                    $here = $flag;
                } else {
                    $out = $flag;
                }
            }

            if ($here === true && $out === true) {
                $errors['out_on_deputation'] = ['An officer cannot be both HERE ON DEPUTATION and OUT ON DEPUTATION: mark only one of them Y.'];
            } else {
                if ($here === true) {
                    $payload['source'] = DpcWorkingOfficer::SOURCE_DEPUTATION;
                }

                if ($out !== null) {
                    $payload['out_on_deputation'] = $out;
                }
            }

            if (($payload['status'] ?? '') === '') {
                $payload['status'] = DpcWorkingOfficer::STATUS_WORKING;
            }

            // RECRUITMENT TYPE (2026-12-16): Direct or Promotion, read as written in
            // either language; anything else is refused, never guessed.
            if (array_key_exists('recruitment_type', $payload)) {
                $type = self::recruitmentType((string) $payload['recruitment_type']);

                if ($type === null) {
                    $errors['recruitment_type'] = ['RECRUITMENT TYPE: expected Direct or Promotion, not "'.$payload['recruitment_type'].'".'];
                    unset($payload['recruitment_type']);
                } else {
                    $payload['recruitment_type'] = $type;
                }
            } elseif (in_array(strtolower(trim((string) ($payload['source'] ?? ''))), [DpcWorkingOfficer::SOURCE_DIRECT, DpcWorkingOfficer::SOURCE_PROMOTION], true)) {
                // A file with a SOURCE column and no RECRUITMENT TYPE: a SOURCE the
                // file itself states as Direct or Promotion says the same. Never the
                // default SOURCE below, and never Deputation, which says neither.
                $payload['recruitment_type'] = strtolower(trim((string) $payload['source']));
            }

            /*
             | And `promotion` for a working row that names no source. Every chart
             | written before the directive belongs to a 100%-promotion post, where
             | it is the only value the Recruitment Rule permits — so this is the
             | reading that leaves those files meaning what they meant, rather than
             | refusing them over a column that did not exist when they were made.
             */
            if ($payload['status'] === DpcWorkingOfficer::STATUS_WORKING && ($payload['source'] ?? '') === '') {
                $payload['source'] = DpcWorkingOfficer::SOURCE_PROMOTION;
            }

            if (isset($payload['source'])) {
                $payload['source'] = strtolower(trim((string) $payload['source']));
            }
        }

        if ($template->hasYearColumns()) {
            /** @var array<int, bool> $tribalByYear */
            $tribalByYear = [];

            foreach ($map['years'] as $index => $meta) {
                $value = $this->cell($rawRow, $index);
                if ($value === null || trim((string) $value) === '') {
                    continue;
                }

                if ($meta['type'] === 'cr_tribal') {
                    $flag = $this->parseFlag((string) $value);
                    if ($flag === null) {
                        $errors["cr_tribal.{$meta['year']}"] = [
                            "Tribal Area column for {$meta['year']}: expected Y or N, got \"{$value}\".",
                        ];

                        continue;
                    }
                    $tribalByYear[$meta['year']] = $flag;

                    continue;
                }

                $entry = ['year' => $meta['year']];

                if ($meta['type'] === 'cr_grades') {
                    $entry['grade'] = trim((string) $value);
                } else {
                    $flag = $this->parseFlag((string) $value);
                    if ($flag === null) {
                        $errors["{$meta['type']}.{$meta['year']}"] = ["Column for {$meta['year']}: expected Y or N, got \"{$value}\"."];

                        continue;
                    }
                    $entry['flag'] = $flag;
                }

                $payload[$meta['type']][] = $entry;
            }

            /*
             | Merged onto the CR entry for the same year (item 18).
             |
             | A tribal flag on a year with **no CR column** is dropped rather than
             | creating a grade-less CR row: item 18 links the benefit to a CR year,
             | so a year with no CR has no benefit to attribute, and inventing an
             | empty CR row there would add a year to the officer's chart that the
             | department never reported.
             */
            if ($tribalByYear !== [] && isset($payload['cr_grades'])) {
                foreach ($payload['cr_grades'] as $i => $entry) {
                    if (array_key_exists($entry['year'], $tribalByYear)) {
                        $payload['cr_grades'][$i]['tribal_area'] = $tribalByYear[$entry['year']];
                    }
                }
            }
        }

        return ['row_number' => $lineNumber, 'payload' => $payload, 'errors' => $errors];
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function cell(array $row, int $index): mixed
    {
        return $row[$index] ?? null;
    }

    /**
     * @param  array<int, mixed>  $row
     */
    /**
     * A guidance line rather than an officer: the first cell starts with `#`.
     *
     * **Introduced 2026-09-06** so a template can explain itself. Business asked
     * what goes in `DATE OF POSTING ON PROMOTION FROM POST`, when, and in what
     * format — and answered their own question by saying they did not know either.
     * The place that answer belongs is the file being filled in, beside the column
     * it describes, not in a manual somebody has to find.
     *
     * **A convention rather than a delete-me row.** `ImportTemplateBuilder` writes
     * the guidance and a worked example as `#` lines, so a department that fills the
     * file underneath them and forgets to remove them uploads successfully anyway —
     * which is precisely what a plain sample row cannot promise, and why this
     * builder refused to emit one until now.
     *
     * `#` and not a blank first cell: a real row with a missing serial number is a
     * data fault worth reporting, and silently skipping it would hide it.
     *
     * @param  array<int, mixed>  $row
     */
    private function isGuidance(array $row): bool
    {
        $first = trim((string) ($row[0] ?? ''));

        return str_starts_with($first, '#');
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function isBlank(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function normalizeHeading(string $heading): string
    {
        $normalized = strtolower(trim($heading));
        $normalized = (string) preg_replace('/[^a-z0-9]+/', '_', $normalized);

        return trim($normalized, '_');
    }

    /**
     * Spreadsheets hand dates over in three shapes: an Excel serial number, a
     * DateTime the reader already resolved, or free text the department typed.
     * The PPT's own tables use DD-MM-YYYY, so that is tried first — otherwise
     * "01-02-2012" would silently parse as 2 January.
     */
    private function parseDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->format('Y-m-d');
        }

        if (is_numeric($value)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('Y-m-d');
            } catch (Throwable) {
                return null;
            }
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        foreach (['d-m-Y', 'd/m/Y', 'Y-m-d', 'd.m.Y', 'd-m-y', 'd/m/y'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $text);
            } catch (Throwable) {
                continue;
            }

            // Round-tripping the value rejects near-misses Carbon would
            // otherwise coerce (e.g. "32-01-2012" rolling into February).
            if ($parsed !== null && $parsed->format($format) === $text) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    private function parseFlag(string $value): ?bool
    {
        return match (strtoupper(trim($value))) {
            'Y', 'YES', '1', 'TRUE' => true,
            'N', 'NO', '0', 'FALSE' => false,
            default => null,
        };
    }
}
