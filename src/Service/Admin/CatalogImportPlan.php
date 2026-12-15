<?php
declare(strict_types=1);

namespace App\Service\Admin;

use Cake\Database\Connection;

final class CatalogImportPlan
{
    /**
     * @var array<string,array<string,mixed>>
     */
    private array $details = [];

    /**
     * @var list<string>
     */
    private array $observations = [];

    /** Use locking reads only when rebuilding the plan for confirmation. */
    public function __construct(private readonly Connection $db, public readonly bool $lock)
    {
    }

    /**
     * Record the rows used to validate the plan, including empty results for new keys.
     *
     * @param list<mixed> $params Bound values for the fixed SQL.
     * @return list<array<string,mixed>>
     */
    public function rows(string $sql, array $params): array
    {
        $rows = array_values($this->db->execute($sql . ($this->lock ? ' FOR UPDATE' : ''), $params)->fetchAll('assoc'));
        $this->observe([$sql, $params, $rows]);

        return $rows;
    }

    /** Bind a snapshot prepared by the shared presentation planner. */
    public function observe(mixed $state): void
    {
        $this->observations[] = PresentationCatalog::digest($state);
    }

    /**
     * @param array<string,mixed>|null $before Current values for the planned fields.
     * @param array<string,mixed> $after Candidate values for the same fields.
     * @param list<array<string,mixed>> $impact Affected certification or edition codes and names.
     * @param list<string> $warnings Non-blocking issues.
     * @param list<string> $holds Conditions for individual publication.
     * @param array<string,mixed>|null $relationOwner Code, name and status of each owning master.
     */
    public function detail(
        string $path,
        string $type,
        string $code,
        ?string $name,
        string $destination,
        ?array $before,
        array $after,
        array $impact = [],
        array $warnings = [],
        array $holds = [],
        ?array $relationOwner = null,
    ): void {
        $changes = [];
        foreach ($after as $field => $value) {
            if ($before === null || $before[$field] !== $value) {
                $changes[$field] = ['before' => $before[$field] ?? null, 'after' => $value];
            }
        }
        $operation = $before === null ? 'NEW' : ($changes ? 'UPDATE' : 'UNCHANGED');
        $this->details[$path] = compact(
            'path',
            'type',
            'code',
            'name',
            'destination',
            'operation',
            'changes',
            'impact',
            'warnings',
            'holds',
        ) + ['errors' => []] + ($relationOwner === null ? [] : ['relation_owner' => $relationOwner]);
    }

    /** Attach a validation failure to the input row. */
    public function error(
        string $path,
        string $type,
        string $code,
        string $reason,
        string $rule = 'business',
        ?int $byteOffset = null,
    ): void {
        $detail = $this->details[$path] ?? [
            'path' => $path, 'type' => $type, 'code' => $code, 'name' => null, 'destination' => null,
            'changes' => [], 'impact' => [], 'warnings' => [], 'holds' => [], 'errors' => [],
        ];
        $detail['operation'] = 'ERROR';
        $detail['errors'][] = ['rule' => $rule, 'reason' => $reason] +
            ($byteOffset === null ? [] : ['byte_offset' => $byteOffset]);
        $this->details[$path] = $detail;
    }

    /** @return array{counts:array<string,int>,details:list<array<string,mixed>>} */
    public function result(): array
    {
        $counts = ['new' => 0, 'update' => 0, 'unchanged' => 0, 'errors' => 0, 'warnings' => 0];
        foreach ($this->details as $detail) {
            if ($detail['operation'] !== 'ERROR') {
                $counts[strtolower($detail['operation'])]++;
            }
            $counts['errors'] += count($detail['errors']);
            $counts['warnings'] += count($detail['warnings']);
        }

        return ['counts' => $counts, 'details' => array_values($this->details)];
    }

    /** Bind the complete plan, including unchanged dependencies, to the reviewed input. */
    public function digest(string $inputHash): string
    {
        return PresentationCatalog::digest([$inputHash, $this->observations, $this->result()]);
    }
}
