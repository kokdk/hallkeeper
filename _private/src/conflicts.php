<?php
declare(strict_types=1);

/**
 * Returns the days in [from, to] on which a schedule record takes place.
 * An event with no end date counts as a single day (it used to count as every day forever).
 */
function entry_dates(array $r, DateTimeImmutable $from, DateTimeImmutable $to): array {
    $isEvent = ($r['kind'] === 'event');
    if ($isEvent && empty($r['start_date'])) return [];
    if (!$isEvent && empty($r['weekday'])) return [];

    $endDate = $r['end_date'] ?? null;
    if ($isEvent && empty($endDate)) $endDate = $r['start_date'];

    $a = !empty($r['start_date']) ? max($from, new DateTimeImmutable($r['start_date'])) : $from;
    $b = !empty($endDate) ? min($to, new DateTimeImmutable($endDate)) : $to;
    $o = [];
    for ($d = $a; $d <= $b; $d = $d->modify('+1 day')) {
        if ($isEvent || (int)$d->format('N') === (int)$r['weekday']) {
            $o[] = $d->format('Y-m-d');
        }
    }
    return $o;
}

/**
 * Returns every class/event occurrence in [from, to] with one-day exceptions applied.
 * Records whose main entry is cancelled are left out; those cancelled for that day come marked with is_cancelled_today.
 * 'date' is added to every item.
 */
function schedule_occurrences(PDO $db, DateTimeImmutable $from, DateTimeImmutable $to): array {
    $rows = $db->query("SELECT s.*, r.name AS room FROM schedule s JOIN rooms r ON r.id = s.room_id WHERE s.status <> 'cancelled'")->fetchAll();

    $overridesByDate = [];
    $st = $db->prepare("
        SELECT o.*, nr.name AS new_room_name
        FROM schedule_overrides o
        LEFT JOIN rooms nr ON nr.id = o.new_room_id
        WHERE o.override_date BETWEEN ? AND ?
    ");
    $st->execute([$from->format('Y-m-d'), $to->format('Y-m-d')]);
    foreach ($st->fetchAll() as $ov) {
        $overridesByDate[$ov['override_date']][(int)$ov['schedule_id']] = $ov;
    }

    $out = [];
    foreach ($rows as $r) {
        foreach (entry_dates($r, $from, $to) as $d) {
            $occ = apply_schedule_override($r, $overridesByDate[$d][(int)$r['id']] ?? null);
            $occ['date'] = $d;
            $out[] = $occ;
        }
    }
    return $out;
}

/**
 * Returns the first record that clashes with the given hall/day/time range (or null).
 * $excludeId: schedule record to leave out, so that it does not clash with itself.
 */
function find_room_clash(PDO $db, int $roomId, string $date, string $start, string $end, int $excludeId = 0): ?array {
    $day = new DateTimeImmutable($date);
    foreach (schedule_occurrences($db, $day, $day) as $o) {
        if ((int)$o['id'] === $excludeId || !empty($o['is_cancelled_today'])) continue;
        if ((int)$o['room_id'] !== $roomId || empty($o['start_time']) || empty($o['end_time'])) continue;
        if ($o['start_time'] < $end && $o['end_time'] > $start) {
            return $o;
        }
    }
    return null;
}

function same_instructor(?string $a, ?string $b): bool {
    $a = mb_strtolower(trim((string)$a));
    return $a !== '' && $a === mb_strtolower(trim((string)$b));
}

/**
 * Time clash in the same place ('room') and the same teacher in two places ('instructor').
 * Cancelled records and records without a time are left out.
 */
function find_conflicts(PDO $db, DateTimeImmutable $from, DateTimeImmutable $to): array {
    $by = [];
    foreach (schedule_occurrences($db, $from, $to) as $o) {
        if (!empty($o['is_cancelled_today']) || empty($o['start_time']) || empty($o['end_time'])) continue;
        $by[$o['date']][] = $o;
    }

    $out = [];
    foreach ($by as $d => $list) {
        $n = count($list);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                [$a, $b] = [$list[$i], $list[$j]];
                $s = max($a['start_time'], $b['start_time']);
                $e = min($a['end_time'], $b['end_time']);
                if ($s >= $e) continue;
                $type = ((int)$a['room_id'] === (int)$b['room_id']) ? 'room' : (same_instructor($a['instructor'], $b['instructor']) ? 'instructor' : null);
                if (!$type) continue;
                $k = min($a['id'], $b['id']) . '-' . max($a['id'], $b['id']) . '-' . $type;
                $out[$k] ??= [
                    'type'  => $type,
                    'a'     => $a,
                    'b'     => $b,
                    'time'  => substr($s, 0, 5) . ' – ' . substr($e, 0, 5),
                    'dates' => []
                ];
                $out[$k]['dates'][] = $d;
            }
        }
    }
    return array_values($out);
}
