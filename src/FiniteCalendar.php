<?php

declare(strict_types=1);

namespace ManufacturingErp;

use DateTimeImmutable;
use DateTimeZone;

final class FiniteCalendar extends Service
{
    public function sites(): array
    {
        $this->requireRole('planner', 'production');
        return $this->db->rows('SELECT s.id,s.code,s.name FROM network_sites s
            LEFT JOIN network_site_signers g ON g.org_id=s.org_id AND g.site_id=s.id AND g.user_id=? AND g.enabled=1
            WHERE s.org_id=? AND (?=1 OR g.site_id IS NOT NULL) AND (?=0 OR s.id=?) ORDER BY s.code',
            [$this->scope->user, $this->scope->org, (int) $this->scope->can('admin'), $this->scope->plant ?? 0, $this->scope->plant ?? 0]);
    }

    public function requireSite(int $site): void
    {
        Value::assert(in_array($site, array_map('intval', array_column($this->sites(), 'id')), true), '本账号没有此工厂的排产权。', 404);
    }

    public function publish(string $key, int $site, string $effective, string $zone, array $resources): array
    {
        Value::day($effective);
        Value::assert(in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true), '请选择工厂时区。');
        Value::assert(array_is_list($resources) && count($resources) >= 1 && count($resources) <= 100, '日历需包含 1 至 100 台设备。');
        return $this->mutate(function (int $org) use ($key, $site, $effective, $zone, $resources): array {
            $this->requireSite($site);
            return $this->replay('capacity.calendar.publish', $key, [$site, $effective, $zone, $resources],
                function () use ($org, $site, $effective, $zone, $resources): array {
                    $normalized = [];
                    foreach ($resources as $resource) {
                        Value::assert(is_array($resource), '设备日历格式无效。');
                        $id = WebInput::integer($resource['machine_id'] ?? null, '设备');
                        Value::assert(!isset($normalized[$id]), '设备在同一版本重复。');
                        $machine = $this->db->row('SELECT id,code,center_id FROM machines WHERE org_id=? AND id=?', [$org, $id]);
                        Value::assert($machine !== null, '设备不属于本法人。', 404);
                        $setup = [];
                        $capabilities = $resource['setup'] ?? [$machine['center_id'] => 0];
                        Value::assert(is_array($capabilities) && count($capabilities) >= 1 && count($capabilities) <= 32, '设备需配置可执行的工作中心。');
                        foreach ($capabilities as $center => $seconds) {
                            $center = WebInput::integer($center, '工作中心');
                            Value::assert($this->db->row('SELECT id FROM work_centers WHERE org_id=? AND id=?', [$org, $center]) !== null,
                                '能力对应的工作中心不属于本法人。', 404);
                            $seconds = WebInput::integer($seconds, '换型秒数', 0);
                            Value::assert($seconds <= 28_800, '一次换型最长 8 小时。');
                            $setup[$center] = $seconds;
                        }
                        $normalized[$id] = ['code' => $machine['code'], 'setup' => $setup,
                            'shifts' => $this->intervals($resource['shifts'] ?? [], $zone, 100, 86_400),
                            'downtime' => $this->intervals($resource['downtime'] ?? [], $zone, 100, 31 * 86_400)];
                    }
                    ksort($normalized, SORT_NUMERIC);
                    $version = $this->db->insert('INSERT INTO finite_calendars (org_id,site_id,effective_on,time_zone,resources,actor_id)
                        VALUES (?,?,?,?,?,?)', [$org, $site, $effective, $zone, Value::json($normalized), $this->scope->user]);
                    $this->audit('capacity.calendar.published', $version, ['site_id' => $site, 'effective_on' => $effective]);
                    return ['calendar_id' => $version, 'site_id' => $site, 'effective_on' => $effective];
                });
        }, 'planner');
    }

    public function versions(int $site): array
    {
        $this->requireSite($site);
        return $this->db->rows('SELECT id,effective_on,time_zone,published_at FROM finite_calendars WHERE org_id=? AND site_id=?
            ORDER BY effective_on DESC,id DESC LIMIT 50', [$this->scope->org, $site]);
    }

    public function forHorizon(int $site, int $start, int $end): array
    {
        $this->requireSite($site);
        $versions = $this->db->rows('SELECT id,effective_on,time_zone,resources FROM finite_calendars WHERE org_id=? AND site_id=?
            AND effective_on<=? ORDER BY effective_on DESC,id DESC LIMIT 100', [$this->scope->org, $site, gmdate('Y-m-d', $end + 86_400)]);
        $boundary = PHP_INT_MAX;
        $seen = [];
        $selected = [];
        foreach ($versions as $version) {
            if (isset($seen[$version['effective_on']])) {
                continue;
            }
            $seen[$version['effective_on']] = true;
            $from = self::localTime($version['effective_on'] . ' 00:00:00', $version['time_zone']);
            if ($from < $end && $boundary > $start) {
                $version['from'] = max($from, $start);
                $version['until'] = min($boundary, $end);
                $version['resources'] = Value::fromJson($version['resources']);
                $selected[] = $version;
            }
            if ($from <= $start) {
                break;
            }
            $boundary = min($boundary, $from);
        }
        Value::assert($selected !== [] && $selected[array_key_last($selected)]['from'] === $start, '排程开始日期没有已发布的工厂日历。', 409);
        return array_reverse($selected);
    }

    public static function localTime(string $value, string $zone): int
    {
        Value::timestamp($value);
        $parsed = new DateTimeImmutable($value, new DateTimeZone($zone));
        Value::assert($parsed->format('Y-m-d H:i:s') === $value, '该当地时间不存在，请检查时区与夏令时。');
        return $parsed->getTimestamp();
    }

    private function intervals(mixed $values, string $zone, int $limit, int $maxSeconds): array
    {
        Value::assert(is_array($values) && array_is_list($values) && count($values) <= $limit, '班次或停机窗口数量无效。');
        $intervals = [];
        foreach ($values as $value) {
            Value::assert(is_array($value) && array_is_list($value) && count($value) === 2 && is_string($value[0]) && is_string($value[1]),
                '班次或停机窗口须填写成对的当地起止时间。');
            $start = self::localTime($value[0], $zone);
            $end = self::localTime($value[1], $zone);
            Value::assert($end > $start && $end - $start <= $maxSeconds, '班次或停机窗口的时间跨度无效。');
            $intervals[] = [$start, $end];
        }
        sort($intervals);
        return $intervals;
    }
}
