<?php

namespace DirectoryTree\ImapEngine\Support;

class MessageSetMatcher
{
    /**
     * The individual message numbers in the set.
     */
    protected array $numbers = [];

    /**
     * The ranges of message numbers in the set.
     */
    protected array $ranges = [];

    /**
     * Whether the set can be filtered without server state.
     */
    protected bool $filterable = true;

    /**
     * Create a matcher from a validated IMAP message set.
     */
    public function __construct(string $set)
    {
        // Wildcards and saved searches require server state we do not have.
        // Do not discard potentially requested messages by guessing their bounds.
        if (str_contains($set, '*') || $set === '$') {
            $this->filterable = false;

            return;
        }

        foreach (explode(',', $set) as $sequence) {
            if (! str_contains($sequence, ':')) {
                $this->numbers[(int) $sequence] = true;

                continue;
            }

            [$start, $end] = array_map('intval', explode(':', $sequence, 2));

            $this->ranges[] = [min($start, $end), max($start, $end)];
        }

        $this->ranges = static::mergeRanges($this->ranges);
    }

    /**
     * Determine whether the set may contain the given message number or UID.
     */
    public function contains(int $number): bool
    {
        if (! $this->filterable || isset($this->numbers[$number])) {
            return true;
        }

        $index = static::lowerBound($this->ranges, $number);

        return isset($this->ranges[$index]) && $this->ranges[$index][0] <= $number;
    }

    /**
     * Intersect a numeric sequence set without expanding its ranges.
     */
    public function intersect(string $set): string
    {
        if (! $this->filterable) {
            return $set;
        }

        $intersection = [];

        foreach (explode(',', $set) as $sequence) {
            if (! str_contains($sequence, ':')) {
                $number = (int) $sequence;

                if ($this->contains($number)) {
                    $intersection[] = $number;
                }

                continue;
            }

            $ranges ??= $this->combinedRanges();

            [$start, $end] = array_map('intval', explode(':', $sequence, 2));
            $min = min($start, $end);
            $max = max($start, $end);
            $descending = $start > $end;

            $index = static::lowerBound($ranges, $min);
            $matches = [];

            while (isset($ranges[$index]) && $ranges[$index][0] <= $max) {
                [$lower, $upper] = $ranges[$index++];
                $lower = max($lower, $min);
                $upper = min($upper, $max);

                $matches[] = $descending ? [$upper, $lower] : [$lower, $upper];
            }

            foreach ($descending ? array_reverse($matches) : $matches as [$lower, $upper]) {
                $intersection[] = $lower === $upper ? (string) $lower : $lower.':'.$upper;
            }
        }

        return implode(',', $intersection);
    }

    /**
     * Include individual message numbers in the merged ranges.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    protected function combinedRanges(): array
    {
        if (empty($this->numbers)) {
            return $this->ranges;
        }

        return static::mergeRanges([
            ...$this->ranges,
            ...array_map(fn (int $number): array => [$number, $number], array_keys($this->numbers)),
        ]);
    }

    /**
     * Find the first range ending at or after the given number.
     *
     * @param  array<int, array{0: int, 1: int}>  $ranges
     */
    protected static function lowerBound(array $ranges, int $number): int
    {
        $start = 0;
        $end = count($ranges);

        while ($start < $end) {
            $middle = intdiv($start + $end, 2);

            if ($ranges[$middle][1] < $number) {
                $start = $middle + 1;
            } else {
                $end = $middle;
            }
        }

        return $start;
    }

    /**
     * Sort and merge overlapping or adjacent ranges.
     *
     * @param  array<int, array{0: int, 1: int}>  $ranges
     * @return array<int, array{0: int, 1: int}>
     */
    protected static function mergeRanges(array $ranges): array
    {
        usort($ranges, fn (array $left, array $right) => $left[0] <=> $right[0]);

        $merged = [];

        foreach ($ranges as [$start, $end]) {
            $last = count($merged) - 1;

            if ($last < 0 || $start > $merged[$last][1] + 1) {
                $merged[] = [$start, $end];

                continue;
            }

            $merged[$last][1] = max($merged[$last][1], $end);
        }

        return $merged;
    }
}
