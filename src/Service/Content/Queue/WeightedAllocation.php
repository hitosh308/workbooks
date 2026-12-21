<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use InvalidArgumentException;

/** Smooth weighted round-robin with an optional preference for the least represented item. */
final class WeightedAllocation
{
    /**
     * @var array<int,int>
     */
    private array $scores;
    private int $total;

    /** @param array<int,int> $weights Positive weights in configured order. */
    public function __construct(private readonly array $weights)
    {
        $this->scores = array_fill_keys(array_keys($weights), 0);
        $this->total = array_sum($weights);
    }

    /** @param array<int,int> $counts Current representation of each candidate. */
    public function next(array $counts = [], int $size = 1): int
    {
        $best = array_key_first($this->weights) ?? throw new InvalidArgumentException('Missing allocation weights.');
        foreach ($this->weights as $index => $weight) {
            $this->scores[$index] += $weight;
            if (
                $this->scores[$index] > $this->scores[$best]
                || ($this->scores[$index] === $this->scores[$best] && ($counts[$index] ?? 0) < ($counts[$best] ?? 0))
            ) {
                $best = $index;
            }
        }
        $this->scores[$best] -= $this->total;
        if ($size > 1) {
            foreach ($this->weights as $index => $weight) {
                $this->scores[$index] += ($size - 1) * $weight;
            }
            $this->scores[$best] -= ($size - 1) * $this->total;
        }

        return $best;
    }
}
