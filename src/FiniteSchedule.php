<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class FiniteSchedule
{
    public function build(array $operations, array $equipment, array $occupied, int $start, int $end): array
    {
        usort($operations, static fn(array $a, array $b): int =>
            [$a['due'], -$a['priority'], $a['number'], $a['sequence'], $a['id']]
            <=> [$b['due'], -$b['priority'], $b['number'], $b['sequence'], $b['id']]);

        foreach ($operations as $operation) {
            if ($operation['fixed'] !== null) {
                $slot = $operation['fixed'];
                $occupied[$slot['machine_id']][] = [$slot['start'], $slot['end']];
            }
        }
        $completion = [];
        $lines = [];
        foreach ($operations as $operation) {
            $work = $operation['work_id'];
            $previous = array_key_exists($work, $completion) ? $completion[$work] : $start;
            $line = $this->schedule($operation, $equipment, $occupied, $start, $end, $previous);
            if ($line['end'] !== null && !$line['locked']) {
                $occupied[$line['machine_id']][] = [$line['start'], $line['end']];
            }
            $completion[$work] = $line['end'];
            $lines[$operation['id']] = $line;
        }
        return $lines;
    }

    private function schedule(array $operation, array $equipment, array $occupied, int $start, int $end, ?int $previous): array
    {
        $base = ['operation_id' => $operation['id'], 'work_id' => $operation['work_id'], 'locked' => false,
            'machine_id' => null, 'start' => null, 'end' => null, 'setup_seconds' => 0, 'late_minutes' => null, 'reason' => null];
        if ($operation['fixed'] !== null) {
            return $this->withPromise(['locked' => true] + $operation['fixed'] + $base, $operation['due']);
        }
        if ($previous === null) {
            return ['reason' => 'predecessor_unscheduled'] + $base;
        }
        if ($operation['material_ready'] === null) {
            return ['reason' => 'material_shortage'] + $base;
        }
        $earliest = max($start, $previous, $operation['not_before'], $operation['material_ready']);
        if ($operation['manual'] !== null) {
            $candidate = $this->manualSlot($operation, $equipment, $occupied, $earliest, $end, $previous);
            return $candidate['reason'] === null
                ? $this->withPromise($candidate + $base, $operation['due']) : ['reason' => $candidate['reason']] + $base;
        }
        $best = null;
        $compatible = false;
        foreach ($equipment as $machine => $versions) {
            foreach ($versions as $resource) {
                $setup = $resource['setup'][$operation['center_id']] ?? null;
                if ($setup === null) {
                    continue;
                }
                $compatible = true;
                $blocks = array_merge($resource['downtime'], $occupied[$machine] ?? []);
                $duration = $operation['seconds'] + $setup;
                $slot = $this->firstOpenSlot($resource['shifts'], $blocks, $earliest, $end, $duration);
                if ($slot === null) {
                    continue;
                }
                $candidate = ['machine_id' => $machine, 'start' => $slot, 'end' => $slot + $duration, 'setup_seconds' => $setup];
                if ($best === null || [$candidate['end'], $candidate['start'], $machine] < [$best['end'], $best['start'], $best['machine_id']]) {
                    $best = $candidate;
                }
            }
        }
        return $best === null
            ? ['reason' => $compatible ? 'no_open_shift' : 'no_compatible_machine'] + $base
            : $this->withPromise($best + $base, $operation['due']);
    }

    private function firstOpenSlot(array $shifts, array $blocks, int $earliest, int $horizon, int $duration): ?int
    {
        sort($shifts);
        sort($blocks);
        foreach ($shifts as [$opens, $closes]) {
            $start = max($opens, $earliest);
            $limit = min($closes, $horizon);
            foreach ($blocks as [$before, $after]) {
                if ($start + $duration <= $before) {
                    break;
                }
                if ($start < $after) {
                    $start = $after;
                }
            }
            if ($start + $duration <= $limit) {
                return $start;
            }
        }
        return null;
    }

    private function manualSlot(array $operation, array $equipment, array $occupied, int $earliest, int $end, int $previous): array
    {
        $slot = $operation['manual'];
        $machine = $slot['machine_id'];
        if ($slot['start'] < $operation['material_ready']) {
            return ['reason' => 'material_not_ready'];
        }
        if ($slot['start'] < $previous) {
            return ['reason' => 'predecessor_overlap'];
        }
        if ($slot['start'] < $earliest || $slot['start'] >= $end) {
            return ['reason' => 'outside_horizon'];
        }
        $resources = $equipment[$machine] ?? [];
        foreach ($resources as $resource) {
            if ($slot['start'] >= $resource['from'] && $slot['start'] < $resource['until']) {
                return $this->validateWindow($operation, $resource, $occupied[$machine] ?? [], $slot, $end);
            }
        }
        return ['reason' => 'no_compatible_machine'];
    }

    private function validateWindow(array $operation, array $resource, array $occupied, array $slot, int $end): array
    {
        $setup = $resource['setup'][$operation['center_id']] ?? null;
        if ($setup === null) {
            return ['reason' => 'no_compatible_machine'];
        }
        $duration = $operation['seconds'] + $setup;
        $finishes = $slot['start'] + $duration;
        if ($finishes > $end) {
            return ['reason' => 'outside_horizon'];
        }
        foreach (array_merge($resource['downtime'], $occupied) as [$before, $after]) {
            if ($slot['start'] < $after && $finishes > $before) {
                return ['reason' => 'machine_occupied'];
            }
        }
        foreach ($resource['shifts'] as [$opens, $closes]) {
            if ($slot['start'] >= $opens && $finishes <= $closes) {
                return ['end' => $finishes, 'setup_seconds' => $setup, 'reason' => null] + $slot;
            }
        }
        return ['reason' => 'outside_shift'];
    }

    private function withPromise(array $line, int $due): array
    {
        $line['late_minutes'] = intdiv(max(0, $line['end'] - $due) + 59, 60);
        return $line;
    }
}
