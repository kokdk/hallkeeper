<?php
declare(strict_types=1);

/**
 * Bir program kaydının [from, to] aralığında hangi günlere düştüğünü verir.
 * Özel etkinlikte bitiş tarihi boşsa tek günlük sayılır (eskiden sonsuza kadar her gün sayılıyordu).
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
 * [from, to] aralığındaki tüm ders/etkinlik tekrarlarını, günübirlik istisnalar uygulanmış olarak döner.
 * Ana kaydı iptal edilenler hariçtir; o gün için iptal edilenler is_cancelled_today ile işaretli gelir.
 * Her elemana 'date' eklenir.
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
 * Verilen salon/gün/saat aralığıyla çakışan ilk kaydı döner (yoksa null).
 * $excludeId: kendisiyle çakışmasın diye hariç tutulacak program kaydı.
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
 * Aynı mekânda saat çakışması ('room') ve aynı hocanın iki yerde olması ('instructor').
 * İptal ve saati eksik kayıtlar hariç tutulur.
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
