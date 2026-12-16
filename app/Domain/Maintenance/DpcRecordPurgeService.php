<?php

declare(strict_types=1);

namespace App\Domain\Maintenance;

use App\Domain\Authentication\Models\User;
use App\Domain\Authentication\Services\SecurityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Admin → Clear DPC data → one record (2026-12-16): ONE DPC or Pre-DPC and
 * everything about it, instead of every record.
 *
 * Business decision (2026-12-16): "DPC delete kare to preDPC bhi delete ho jaaye aur
 * sab kuch related to that particular DPC". So the set that goes is a family:
 *
 *  - the chosen DPC's Pre-DPC, with every version of it (an amendment and the
 *    version it amends);
 *  - every DPC drawn from those versions — a DPC cannot stay pointing at a Pre-DPC
 *    that is gone — and therefore every row below each of them;
 *  - every row of {@see DpcDataPurgePlan::TABLES} whose foreign key points at a row
 *    that goes (Vacancy Management, allotments, charts, sittings, orders …);
 *  - the entries of the shared tables (workflow, signatures, audits, timeline,
 *    notifications, NEW badges) whose subject is one of those rows.
 *
 * What stays: the number series (a deleted number is never issued again), the
 * Recruitment Rules (written per post, not per Pre-DPC), offline previous DPCs,
 * masters and users. A row that stays and points at a row that goes blocks the
 * delete, unless its key is ON DELETE SET NULL — the same preflight as the full purge.
 *
 * Same guard as the full purge: never in production, only in the allowed
 * environments, one at a time, and the record's own number typed to confirm.
 */
final class DpcRecordPurgeService
{
    public const DPC = 'dpc';

    public const PRE_DPC = 'pre-dpc';

    /**
     * A row that goes takes these PARENTS with it: a DPC its Pre-DPC, an amendment
     * the version it amends, a Vacancy Management revision the record it replaced.
     * Every other key is followed the usual way, parent to child.
     *
     * @var list<array{0: string, 1: string, 2: string}> [child table, column, parent table]
     */
    private const PULLS_PARENT = [
        ['dpc_proposals', 'pre_dpc_proposal_id', 'pre_dpc_proposals'],
        ['pre_dpc_proposals', 'parent_version_id', 'pre_dpc_proposals'],
        ['vacancy_positions', 'supersedes_id', 'vacancy_positions'],
    ];

    /** Kept even when reached: numbers are never reissued, rules belong to the post. */
    private const NEVER = ['dpc_id_sequences', 'recruitment_rules', 'recruitment_rule_sources', 'rr_source_qualifications', 'previous_dpc_records'];

    private const CHUNK = 500;

    public function __construct(
        private readonly DpcDataPurgeService $purge,
        private readonly SecurityLog $securityLog,
        private readonly ForeignKeyGraph $graph = new ForeignKeyGraph,
    ) {}

    public function allowed(): bool
    {
        return $this->purge->allowed();
    }

    /**
     * DPCs and Pre-DPCs whose number contains the text, deleted drafts included.
     *
     * @return list<array{kind: string, id: int, number: string, label: string}>
     */
    public function search(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text).'%';
        $found = [];

        foreach (DB::table('dpc_proposals')->where('dpc_code', 'like', $like)->orderByDesc('id')->limit(25)->get(['id']) as $row) {
            $found[] = $this->describe(self::DPC, (int) $row->id);
        }

        foreach (DB::table('pre_dpc_proposals')->where('pre_dpc_number', 'like', $like)->orderByDesc('id')->limit(25)->get(['id']) as $row) {
            $found[] = $this->describe(self::PRE_DPC, (int) $row->id);
        }

        return array_values(array_filter($found));
    }

    /**
     * One record as the screen names it, or null when there is no such record.
     *
     * @return array{kind: string, id: int, number: string, label: string}|null
     */
    public function describe(string $kind, int $id): ?array
    {
        if ($kind === self::DPC) {
            $row = DB::table('dpc_proposals')->where('id', $id)->first(['id', 'dpc_code', 'dpc_year', 'status', 'revision_number', 'deleted_at']);

            if ($row === null) {
                return null;
            }

            $number = (string) ($row->dpc_code ?? '#'.$row->id);

            return ['kind' => $kind, 'id' => $id, 'number' => $number, 'label' => sprintf(
                'DPC %s · %s · %s · revision %d%s', $number, (string) $row->dpc_year, (string) $row->status, (int) $row->revision_number, $row->deleted_at !== null ? ' · deleted' : '',
            )];
        }

        if ($kind === self::PRE_DPC) {
            $row = DB::table('pre_dpc_proposals')->where('id', $id)->first(['id', 'pre_dpc_number', 'dpc_year', 'status', 'version', 'deleted_at']);

            if ($row === null) {
                return null;
            }

            $number = (string) ($row->pre_dpc_number ?? '#'.$row->id);

            return ['kind' => $kind, 'id' => $id, 'number' => $number, 'label' => sprintf(
                'Pre-DPC %s · %s · %s · version %d%s', $number, (string) $row->dpc_year, (string) $row->status, (int) $row->version, $row->deleted_at !== null ? ' · deleted' : '',
            )];
        }

        return null;
    }

    /**
     * Everything deleting this record would do, without doing it.
     *
     * @return array{
     *   record: array{kind: string, id: int, number: string, label: string},
     *   records: list<string>,
     *   tables: list<array{table: string, what: string, rows: int}>,
     *   set_null: list<array{table: string, column: string, references: string, rows: int}>,
     *   blockers: list<string>,
     *   total: int,
     *   files: int,
     *   dpcs: int,
     *   scope: string
     * }
     */
    public function plan(string $kind, int $id): array
    {
        $record = $this->describe($kind, $id) ?? throw new RuntimeException('No such record.');
        $doomed = $this->family($kind, $id);
        [$setNull, $blockers] = $this->preflight($doomed);

        $tables = [];

        foreach ($doomed as $table => $ids) {
            $tables[] = [
                'table' => $table,
                'what' => DpcDataPurgePlan::TABLES[$table] ?? 'Entries about these records',
                'rows' => count($ids),
            ];
        }

        $records = [];

        foreach ($doomed['pre_dpc_proposals'] ?? [] as $preDpc) {
            $records[] = $this->describe(self::PRE_DPC, $preDpc)['label'] ?? '';
        }

        foreach ($doomed['dpc_proposals'] ?? [] as $dpc) {
            $records[] = $this->describe(self::DPC, $dpc)['label'] ?? '';
        }

        return [
            'record' => $record,
            'records' => array_values(array_filter($records)),
            'tables' => $tables,
            'set_null' => $setNull,
            'blockers' => $blockers,
            'total' => array_sum(array_column($tables, 'rows')),
            'files' => count($this->collectFiles($doomed)),
            'dpcs' => count($doomed['dpc_proposals'] ?? []),
            'scope' => $this->scope($doomed),
        ];
    }

    /**
     * What the preview showed, as one value: every row and file that goes. The
     * delete is refused when it no longer matches, so nothing is deleted on the
     * strength of a preview the data has since moved past.
     *
     * @param  array<string, list<int>>  $doomed
     */
    private function scope(array $doomed): string
    {
        return hash('sha256', (string) json_encode([$doomed, $this->collectFiles($doomed)]));
    }

    /**
     * Do it. `$confirmation` must be the record's own number as the screen shows it,
     * `$scope` the preview's {@see plan()} scope, and `$allDpcs` ticked when more than
     * one DPC goes (2026-12-16: the whole deletion confirmed, not only the one chosen).
     *
     * @return array{deleted: array<string, int>, total: int, records: list<string>, files: array{deleted: int, kept_shared: int, missing: int}}
     */
    public function apply(string $kind, int $id, string $confirmation, string $scope, bool $allDpcs = false, ?User $actor = null): array
    {
        if (! $this->allowed()) {
            throw new RuntimeException('Refused: deleting DPC data is not allowed in the '.app()->environment().' environment.');
        }

        $record = $this->describe($kind, $id) ?? throw new RuntimeException('No such record.');

        if (trim($confirmation) !== $record['number']) {
            throw new RuntimeException("Refused: the confirmation did not match the number ({$record['number']}).");
        }

        $lock = fopen(storage_path('framework/cache/dpc-data-purge.lock'), 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Refused: another purge is running.');
        }

        try {
            $plan = $this->plan($kind, $id);

            if ($plan['blockers'] !== []) {
                throw new RuntimeException('Blocked: '.implode(' ', $plan['blockers']));
            }

            if ($plan['dpcs'] > 1 && ! $allDpcs) {
                throw new RuntimeException("Refused: {$plan['dpcs']} DPCs would be deleted; confirm all of them.");
            }

            $deleted = [];
            $files = [];

            DB::transaction(function () use ($kind, $id, $scope, &$deleted, &$files): void {
                // Read again inside the transaction and held to the preview.
                $doomed = $this->family($kind, $id);

                if (! hash_equals($this->scope($doomed), $scope)) {
                    throw new RuntimeException('Refused: the data changed after the preview. Open the preview again.');
                }

                $files = $this->collectFiles($doomed);

                // A key between two rows that both go, nullable, is emptied first so a
                // cycle (or a row pointing at its own table) cannot stop the delete.
                foreach ($doomed as $table => $ids) {
                    foreach ($this->graph->foreignKeys($table) as $fk) {
                        if (isset($doomed[$fk['foreign_table']]) && $this->graph->nullable($table, $fk['columns'][0])) {
                            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                                DB::table($table)->whereIn('id', $chunk)->update([$fk['columns'][0] => null]);
                            }
                        }
                    }
                }

                foreach ($this->deleteOrder($doomed) as $table) {
                    $deleted[$table] = 0;

                    foreach (array_chunk($doomed[$table], self::CHUNK) as $chunk) {
                        $deleted[$table] += DB::table($table)->whereIn('id', $chunk)->delete();
                    }
                }
            });
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        Cache::forget('portal.statistics');

        $result = [
            'deleted' => array_filter($deleted),
            'total' => array_sum($deleted),
            'records' => $plan['records'],
            'files' => $this->graph->deleteFiles($files, DpcDataPurgePlan::FILE_REFERENCES),
        ];

        $this->securityLog->record('dpc_data.record_purged', $actor, null, [
            'database' => $this->purge->database(),
            'record' => $record['label'],
            'records' => implode('; ', $result['records']),
            'rows' => $result['total'],
            'files' => $result['files']['deleted'],
        ], $actor);

        return $result;
    }

    /**
     * Every row that goes with the record: table => ids. Grown until nothing new is
     * reached, so the order the keys are followed in does not matter.
     *
     * @return array<string, list<int>>
     */
    public function family(string $kind, int $id): array
    {
        $root = match ($kind) {
            self::DPC => 'dpc_proposals',
            self::PRE_DPC => 'pre_dpc_proposals',
            default => throw new RuntimeException('Unknown record kind.'),
        };

        $tables = array_values(array_filter(
            [...array_keys(DpcDataPurgePlan::TABLES), ...array_keys(DpcDataPurgePlan::SHARED)],
            fn (string $t): bool => ! in_array($t, self::NEVER, true) && Schema::hasTable($t),
        ));

        $edges = [];

        foreach ($tables as $table) {
            foreach ($this->graph->foreignKeys($table) as $fk) {
                if (in_array($fk['foreign_table'], $tables, true)) {
                    $edges[] = [$table, $fk['columns'][0], $fk['foreign_table'], $fk['foreign_columns'][0]];
                }
            }
        }

        $morphTables = $this->morphTables();

        /** @var array<string, array<int, true>> $set */
        $set = [$root => [$id => true]];

        do {
            $grew = false;

            $add = function (string $table, iterable $ids) use (&$set, &$grew): void {
                foreach ($ids as $value) {
                    $value = (int) $value;

                    if ($value > 0 && ! isset($set[$table][$value])) {
                        $set[$table][$value] = true;
                        $grew = true;
                    }
                }
            };

            // Parents a row takes with it (a DPC its Pre-DPC …).
            foreach (self::PULLS_PARENT as [$child, $column, $parent]) {
                if (isset($set[$child]) && Schema::hasTable($child)) {
                    $add($parent, $this->pluckIn($child, 'id', array_keys($set[$child]), $column));
                }
            }

            // Children: a row of the plan pointing at a row that goes, goes.
            foreach ($edges as [$child, $column, $parent, $parentColumn]) {
                if (! isset($set[$parent])) {
                    continue;
                }

                $values = $parentColumn === 'id'
                    ? array_keys($set[$parent])
                    : $this->pluckIn($parent, 'id', array_keys($set[$parent]), $parentColumn);

                $add($child, $this->pluckIn($child, $column, $values, 'id'));
            }

            // Shared tables: the entries whose subject goes.
            foreach (DpcDataPurgePlan::SHARED as $shared => $typeColumn) {
                if (! in_array($shared, $tables, true)) {
                    continue;
                }

                $idColumn = substr($typeColumn, 0, -5).'_id';

                foreach ($morphTables[$shared] ?? [] as $type => $table) {
                    if (isset($set[$table])) {
                        $add($shared, $this->pluckIn($shared, $idColumn, array_keys($set[$table]), 'id', [$typeColumn => $type]));
                    }
                }
            }
        } while ($grew);

        $family = [];

        foreach ($set as $table => $ids) {
            $ids = array_keys($ids);
            sort($ids);
            $family[$table] = $ids;
        }

        ksort($family);

        return $family;
    }

    /**
     * For each shared table: stored morph type => the table of its model, for the
     * types whose model lives in a table of the plan.
     *
     * @return array<string, array<string, string>>
     */
    private function morphTables(): array
    {
        $map = [];

        foreach (DpcDataPurgePlan::SHARED as $shared => $typeColumn) {
            if (! Schema::hasTable($shared)) {
                continue;
            }

            foreach (DB::table($shared)->distinct()->pluck($typeColumn) as $type) {
                $class = Relation::getMorphedModel((string) $type) ?? (string) $type;

                if (class_exists($class) && is_subclass_of($class, Model::class)) {
                    $table = (new $class)->getTable();

                    if (array_key_exists($table, DpcDataPurgePlan::TABLES)) {
                        $map[$shared][(string) $type] = $table;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * `$select` of the rows of `$table` whose `$column` is one of `$values`.
     *
     * @param  list<int|string>  $values
     * @param  array<string, string>  $where
     * @return list<int|string>
     */
    private function pluckIn(string $table, string $column, array $values, string $select, array $where = []): array
    {
        $found = [];

        foreach (array_chunk($values, self::CHUNK) as $chunk) {
            $query = DB::table($table)->whereIn($column, $chunk)->whereNotNull($select);

            foreach ($where as $key => $value) {
                $query->where($key, $value);
            }

            foreach ($query->pluck($select) as $value) {
                $found[] = $value;
            }
        }

        return $found;
    }

    /**
     * Every foreign key from a row that STAYS into a row that goes.
     *
     * @param  array<string, list<int>>  $doomed
     * @return array{0: list<array{table: string, column: string, references: string, rows: int}>, 1: list<string>}
     */
    private function preflight(array $doomed): array
    {
        $setNull = [];
        $blockers = [];

        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), false) as $table) {
            foreach ($this->graph->foreignKeys($table) as $fk) {
                $target = $fk['foreign_table'];

                if (! isset($doomed[$target]) || $fk['foreign_columns'][0] !== 'id') {
                    continue;
                }

                $column = $fk['columns'][0];
                $rows = 0;

                foreach (array_chunk($doomed[$target], self::CHUNK) as $chunk) {
                    $query = DB::table($table)->whereIn($column, $chunk);

                    if (isset($doomed[$table])) {
                        $query->whereNotIn('id', $doomed[$table]);
                    }

                    $rows += $query->count();
                }

                if ($rows === 0) {
                    continue;
                }

                if (strtolower((string) $fk['on_delete']) === 'set null') {
                    $setNull[] = ['table' => $table, 'column' => $column, 'references' => $target, 'rows' => $rows];
                } else {
                    $blockers[] = "{$table}.{$column} ({$rows} row(s) that stay) references {$target} with ON DELETE {$fk['on_delete']}.";
                }
            }
        }

        return [$setNull, $blockers];
    }

    /**
     * The tables in an order where no row is deleted before a row that goes with
     * it and still points at it. Read off the rows that go only: a row that stays
     * may point anywhere without making a cycle here.
     *
     * @param  array<string, list<int>>  $doomed
     * @return list<string>
     */
    private function deleteOrder(array $doomed): array
    {
        $before = [];   // $before[$parent][$child]: $child must go first

        foreach ($doomed as $table => $ids) {
            foreach ($this->graph->foreignKeys($table) as $fk) {
                $parent = $fk['foreign_table'];

                if ($parent === $table || ! isset($doomed[$parent])) {
                    continue;
                }

                foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                    if (DB::table($table)->whereIn('id', $chunk)->whereNotNull($fk['columns'][0])->exists()) {
                        $before[$parent][$table] = true;
                        break;
                    }
                }
            }
        }

        $order = [];
        $remaining = array_keys($doomed);

        while ($remaining !== []) {
            $ready = array_values(array_filter(
                $remaining,
                fn (string $t): bool => array_intersect(array_keys($before[$t] ?? []), $remaining) === [],
            ));

            if ($ready === []) {
                throw new RuntimeException('Foreign keys form a cycle among: '.implode(', ', $remaining));
            }

            $order = [...$order, ...$ready];
            $remaining = array_values(array_diff($remaining, $ready));
        }

        return $order;
    }

    /**
     * Files named by the rows that go.
     *
     * @param  array<string, list<int>>  $doomed
     * @return list<array{disk: string, path: string}>
     */
    private function collectFiles(array $doomed): array
    {
        $files = [];

        foreach (DpcDataPurgePlan::FILE_REFERENCES as $table => $pairs) {
            foreach (array_chunk($doomed[$table] ?? [], self::CHUNK) as $chunk) {
                $files = [...$files, ...$this->graph->filesOf(DB::table($table)->whereIn('id', $chunk), $pairs)];
            }
        }

        return array_values(array_unique($files, SORT_REGULAR));
    }
}
