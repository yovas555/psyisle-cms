<?php
declare(strict_types=1);

namespace app\Services;

use app\Core\Database;

final class BookingSlots
{
    public static function label(string $start, string $end): string
    {
        return substr($start, 0, 5) . '-' . substr($end, 0, 5);
    }

    public static function isOnLeave(int $counselorId): bool
    {
        return (int)(Database::value('SELECT on_leave FROM counselors WHERE id=?', [$counselorId]) ?? 0) === 1;
    }

    /** @return array<string,array<string,mixed>> 日期 => 请假记录 */
    private static function leaveDates(int $counselorId): array
    {
        $rows = Database::fetchAll(
            'SELECT start_date, end_date, note FROM counselor_leaves WHERE counselor_id=? AND end_date>=? ORDER BY start_date, id',
            [$counselorId, date('Y-m-d')]
        );
        $out = [];
        foreach ($rows as $row) {
            $start = strtotime((string)$row['start_date']);
            $end = strtotime((string)$row['end_date']);
            if ($start === false || $end === false || $end < $start) continue;
            for ($ts = $start; $ts <= $end; $ts += 86400) {
                $out[date('Y-m-d', $ts)] = $row;
            }
        }
        return $out;
    }

    /** 服务优先查询：只返回实际提供该项目、支持该方式且当前可约的咨询师；面对面可按门店再筛一层 */
    public static function serviceDays(int $serviceId, string $method, int $days = 14, int $storeId = -1): array
    {
        if ($serviceId <= 0 || !in_array($method, CounselorProfile::MODES, true)) return [];
        $counselors = Database::fetchAll(
            'SELECT c.id, c.name, c.slug, c.title, c.avatar, c.service_modes
             FROM counselors c
             JOIN counselor_services cs ON cs.counselor_id=c.id AND cs.service_id=?
             JOIN services s ON s.id=cs.service_id AND s.status=1
             WHERE c.status=1
             ORDER BY c.sort, c.id',
            [$serviceId]
        );
        $out = [];
        foreach ($counselors as $counselor) {
            if (!CounselorProfile::allows($counselor, $method)) continue;
            $dayList = [];
            foreach (self::days((int)$counselor['id'], $days, 0, true, $method) as $day) {
                $slots = array_values(array_filter(
                    $day['slots'],
                    static function (array $slot) use ($serviceId, $method, $storeId): bool {
                        if ((int)($slot['service_id'] ?? 0) !== $serviceId
                            || (string)($slot['method'] ?? '') !== $method
                            || empty($slot['available'])) return false;
                        // 门店只在到院咨询里参与筛选；-1 表示尚未指定门店，线上方式恒为零门店
                        return $method !== '面对面' || $storeId < 0 || (int)($slot['store_id'] ?? 0) === $storeId;
                    }
                ));
                if (!$slots) continue;
                usort($slots, static function (array $a, array $b): int {
                    return strcmp((string)$a['start'], (string)$b['start']);
                });
                $dayList[] = array_replace($day, ['slots' => $slots]);
            }
            if (!$dayList) continue;
            $first = $dayList[0]['slots'][0];
            $out[] = [
                'counselor' => [
                    'id' => (int)$counselor['id'], 'name' => (string)$counselor['name'],
                    'slug' => (string)$counselor['slug'], 'title' => (string)($counselor['title'] ?? ''),
                    'avatar' => (string)($counselor['avatar'] ?? ''),
                ],
                'first_slot' => $first,
                'days' => $dayList,
            ];
        }
        usort($out, static function (array $a, array $b): int {
            return strcmp((string)$a['first_slot']['label'], (string)$b['first_slot']['label']);
        });
        return $out;
    }

    /** 到院咨询的门店选项：只列真正有可约时段的门店，门店 0 表示排班未指定、由机构安排 */
    public static function serviceStores(int $serviceId, string $method, int $days = 14): array
    {
        if ($method !== '面对面') return [];
        $agg = [];
        foreach (self::serviceDays($serviceId, $method, $days) as $group) {
            foreach ($group['days'] as $day) {
                foreach ($day['slots'] as $slot) {
                    $sid = (int)($slot['store_id'] ?? 0);
                    $stamp = (string)$day['ymd'] . ' ' . (string)$slot['start'];
                    if (!isset($agg[$sid])) {
                        $agg[$sid] = ['id' => $sid, 'slots' => 0, 'counselors' => [], 'stamp' => $stamp,
                            'first' => (string)$slot['label'], 'ymd' => (string)$day['ymd'],
                            'price_min' => (int)($slot['price_cents'] ?? 0), 'price_max' => (int)($slot['price_cents'] ?? 0)];
                    }
                    $agg[$sid]['slots']++;
                    $agg[$sid]['counselors'][(int)$group['counselor']['id']] = true;
                    if (strcmp($stamp, $agg[$sid]['stamp']) < 0) {
                        $agg[$sid]['stamp'] = $stamp;
                        $agg[$sid]['first'] = (string)$slot['label'];
                        $agg[$sid]['ymd'] = (string)$day['ymd'];
                    }
                    $cents = (int)($slot['price_cents'] ?? 0);
                    if ($cents > 0 && ($agg[$sid]['price_min'] <= 0 || $cents < $agg[$sid]['price_min'])) $agg[$sid]['price_min'] = $cents;
                    if ($cents > $agg[$sid]['price_max']) $agg[$sid]['price_max'] = $cents;
                }
            }
        }
        if (!$agg) return [];
        $names = [];
        foreach (Database::fetchAll('SELECT id, name FROM stores WHERE status=1') as $store) {
            $names[(int)$store['id']] = (string)$store['name'];
        }
        $out = [];
        foreach ($agg as $sid => $row) {
            $out[] = [
                'id' => $sid,
                'name' => $sid > 0 ? (string)($names[$sid] ?? ('门店 #' . $sid)) : '由机构安排门店',
                'slots' => $row['slots'],
                'counselors' => count($row['counselors']),
                'first' => $row['first'],
                'ymd' => $row['ymd'],
                'stamp' => $row['stamp'],
                'price_text' => \app\Services\BookingPricing::formatCents($row['price_min'])
                    . ($row['price_max'] > $row['price_min'] ? ' 起' : ''),
            ];
        }
        usort($out, static function (array $a, array $b): int {
            $c = strcmp($a['stamp'], $b['stamp']);
            return $c !== 0 ? $c : ($b['slots'] <=> $a['slots']);
        });
        foreach ($out as &$store) { unset($store['stamp']); }
        unset($store);
        return $out;
    }

    /**
     * 咨询师页「先选时间」时用：给出该时间点真正可约的项目 → 方式 → 门店树。
     * 时段模板 service_mode=all 会展开成面对面与视频两份报价，这里按方式归组，
     * 界面上才不会出现两条一模一样的项目。
     */
    public static function timeOptions(int $counselorId, string $date, string $start): array
    {
        $tree = ['services' => [], 'offers' => 0, 'label' => ''];
        if ($counselorId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $start)) {
            return $tree;
        }
        $storeNames = [];
        foreach (Database::fetchAll('SELECT id, name FROM stores WHERE status=1') as $row) {
            $storeNames[(int)$row['id']] = (string)$row['name'];
        }
        $grouped = [];
        // slotsFor 返回的是「某一天」而不是天数组
        foreach ((array)(self::slotsFor($counselorId, $date, true, '')['slots'] ?? []) as $slot) {
            if ((string)($slot['start'] ?? '') !== $start || empty($slot['available'])) continue;
            $method = (string)($slot['method'] ?? '');
            if ($method === '' || !in_array($method, CounselorProfile::MODES, true)) continue;
            $tree['offers']++;
            if ($tree['label'] === '') $tree['label'] = (string)($slot['label'] ?? $start);
            $sid = (int)($slot['service_id'] ?? 0);
            $storeId = (int)($slot['store_id'] ?? 0);
            $cents = (int)($slot['price_cents'] ?? 0);
            if (!isset($grouped[$sid])) {
                $grouped[$sid] = ['id' => $sid, 'name' => (string)($slot['service_name'] ?? '通用咨询'),
                    'methods' => [], 'min' => $cents, 'max' => $cents];
            }
            $grouped[$sid]['min'] = min($grouped[$sid]['min'], $cents);
            $grouped[$sid]['max'] = max($grouped[$sid]['max'], $cents);
            if (!isset($grouped[$sid]['methods'][$method])) {
                $grouped[$sid]['methods'][$method] = ['method' => $method, 'stores' => []];
            }
            $grouped[$sid]['methods'][$method]['stores'][$storeId] = [
                'id' => $storeId,
                'name' => $storeId > 0 ? (string)($storeNames[$storeId] ?? ('门店 #' . $storeId)) : '',
                'price_cents' => $cents,
                'price_text' => BookingPricing::formatCents($cents),
            ];
        }
        $services = [];
        foreach ($grouped as $sid => $service) {
            $methods = [];
            foreach (CounselorProfile::MODES as $mode) {
                if (!isset($service['methods'][$mode])) continue;
                $stores = array_values($service['methods'][$mode]['stores']);
                usort($stores, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
                $methods[] = ['method' => $mode, 'stores' => $stores,
                    'price_text' => $stores ? $stores[0]['price_text'] : ''];
            }
            $services[] = ['id' => $sid, 'name' => $service['name'], 'methods' => $methods,
                'price_text' => BookingPricing::formatCents($service['min'])
                    . ($service['max'] > $service['min'] ? ' 起' : '')];
        }
        usort($services, static function (array $a, array $b): int {
            $aGeneric = (int)$a['id'] === 0;
            $bGeneric = (int)$b['id'] === 0;
            if ($aGeneric !== $bGeneric) return $aGeneric ? 1 : -1;
            return $a['id'] <=> $b['id'];
        });
        $tree['services'] = $services;
        return $tree;
    }

    public static function days(int $counselorId, int $days = 14, int $startOffset = 1, bool $markAvailable = true, string $method = '', int $ignoreBookingId = 0): array
    {
        $tpl = Database::fetchAll(
            'SELECT weekday, start_time, end_time, slot_minutes, service_mode, store_id, service_id, price_cents FROM counselor_slots
             WHERE counselor_id=? AND status=1 ORDER BY weekday, start_time', [$counselorId]);
        $overrides = Database::fetchAll(
            'SELECT date, status, start_time, end_time, note FROM schedule_overrides
             WHERE counselor_id=? AND date >= ?', [$counselorId, date('Y-m-d')]);
        $taken = $markAvailable
            ? static function (string $ymd, string $start, string $end, string $label) use ($counselorId, $ignoreBookingId): bool {
                return self::isTaken($counselorId, $ymd, $start, $label, $end, $ignoreBookingId);
            }
            : null;

        $calendar = self::computeDays(
            $days,
            $startOffset,
            self::isOnLeave($counselorId),
            $tpl,
            $overrides,
            $taken,
            max(0, (int)setting('sched.lead_hours', '2')) * 3600,
            max(0, (int)setting('sched.buffer_minutes', '0')),
            (int)setting('sched.max_per_day', 0),
            self::leaveDates($counselorId),
            $method
        );
        return self::attachServiceOffers($calendar, self::servicesFor([$counselorId])[$counselorId] ?? [], $counselorId, $method);
    }

    /** @return array<int,?string> 咨询师 ID => 最早真实可约时间（Y-m-d H:i） */
    public static function firstAvailableBatch(array $counselorIds, int $days = 14): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $counselorIds))));
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $templates = Database::fetchAll(
            "SELECT counselor_id, weekday, start_time, end_time, slot_minutes, service_mode, store_id, service_id, price_cents FROM counselor_slots
             WHERE counselor_id IN ($marks) AND status=1 ORDER BY counselor_id, weekday, start_time", $ids);
        $overrides = Database::fetchAll(
            "SELECT counselor_id, date, status, start_time, end_time, note FROM schedule_overrides
             WHERE counselor_id IN ($marks) AND date >= ? ORDER BY counselor_id, date", array_merge($ids, [date('Y-m-d')]));
        $bookings = Database::fetchAll(
            "SELECT counselor_id, prefer_date, prefer_slot FROM bookings
             WHERE counselor_id IN ($marks) AND prefer_date >= ?
               AND (status IN ('confirmed','rescheduled') OR (status='pending' AND (pay_status='paid' OR (source='slot' AND hold_expires_at > NOW()))))",
            array_merge($ids, [date('Y-m-d', strtotime('+1 day'))])
        );
        $leaveRows = Database::fetchAll("SELECT id, on_leave FROM counselors WHERE id IN ($marks)", $ids);
        $leaveByCounselor = [];
        foreach ($ids as $id) $leaveByCounselor[$id] = self::leaveDates($id);

        $tplById = $ovById = $leaveById = [];
        foreach ($templates as $r) $tplById[(int)$r['counselor_id']][] = $r;
        foreach ($overrides as $r) $ovById[(int)$r['counselor_id']][] = $r;
        foreach ($leaveRows as $r) $leaveById[(int)$r['id']] = (int)$r['on_leave'] === 1;
        $taken = [];
        foreach ($bookings as $r) {
            if (preg_match('/^(\d{2}:\d{2})-(\d{2}:\d{2})$/', (string)$r['prefer_slot'], $m)) {
                $taken[(int)$r['counselor_id'] . '|' . (string)$r['prefer_date']][] = [$m[1], $m[2]];
            } else {
                $taken[(int)$r['counselor_id'] . '|' . (string)$r['prefer_date']][] = [(string)$r['prefer_slot'], (string)$r['prefer_slot']];
            }
        }

        $leadSec = max(0, (int)setting('sched.lead_hours', '2')) * 3600;
        $buffer = max(0, (int)setting('sched.buffer_minutes', '0'));
        $maxPerDay = (int)setting('sched.max_per_day', 0);
        $servicesByCounselor = self::servicesFor($ids);
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = null;
            $isTaken = static function (string $ymd, string $start, string $end, string $label) use ($id, $taken): bool {
                foreach ($taken[$id . '|' . $ymd] ?? [] as [$takenStart, $takenEnd]) {
                    if ($start < $takenEnd && $end > $takenStart) return true;
                }
                return false;
            };
            $calendar = self::attachServiceOffers(self::computeDays(
                $days,
                1,
                $leaveById[$id] ?? false,
                $tplById[$id] ?? [],
                $ovById[$id] ?? [],
                $isTaken,
                $leadSec,
                $buffer,
                $maxPerDay,
                $leaveByCounselor[$id] ?? []
            ), $servicesByCounselor[$id] ?? [], $id);
            foreach ($calendar as $day) {
                foreach ($day['slots'] as $slot) {
                    if ($slot['available']) {
                        $out[$id] = $day['ymd'] . ' ' . $slot['start'];
                        break 2;
                    }
                }
            }
        }
        return $out;
    }

    public static function slotsFor(int $counselorId, string $date, bool $markAvailable = true, string $method = '', int $ignoreBookingId = 0): array
    {
        $empty = ['leave' => self::isOnLeave($counselorId), 'closed_note' => null, 'slots' => []];
        $ts = strtotime($date);
        if ($ts === false) return $empty;
        $offset = (int)round(($ts - strtotime(date('Y-m-d'))) / 86400);
        if ($offset < 0 || $offset > 60) return $empty;
        foreach (self::days($counselorId, 1, $offset, $markAvailable, $method, $ignoreBookingId) as $d) {
            if ($d['ymd'] === $date) return ['leave' => $d['leave'], 'closed_note' => $d['closed_note'], 'slots' => $d['slots']];
        }
        return ['leave' => self::isOnLeave($counselorId), 'closed_note' => null, 'slots' => []];
    }

    public static function isTaken(int $counselorId, string $date, string $start, string $label, string $end = '', int $ignoreBookingId = 0): bool
    {
        if ($end === '') $end = substr($label, 6, 5);
        $occupied = "(status IN ('confirmed','rescheduled') OR (status='pending' AND (pay_status='paid' OR (source='slot' AND hold_expires_at > NOW()))))";
        $ignore = $ignoreBookingId > 0 ? ' AND id<>?' : '';
        $ignoreParams = $ignoreBookingId > 0 ? [$ignoreBookingId] : [];
        if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
            return (int)Database::value(
                "SELECT COUNT(*) FROM bookings WHERE counselor_id=? AND prefer_date=? AND prefer_slot=? AND $occupied $ignore",
                array_merge([$counselorId, $date, $label], $ignoreParams)
            ) > 0;
        }
        return (int)Database::value(
            "SELECT COUNT(*) FROM bookings
             WHERE counselor_id=? AND prefer_date=? AND $occupied
               AND prefer_slot REGEXP '^[0-9]{2}:[0-9]{2}-[0-9]{2}:[0-9]{2}$'
               AND SUBSTRING_INDEX(prefer_slot,'-',1) < ?
               AND SUBSTRING_INDEX(prefer_slot,'-',-1) > ? $ignore",
            array_merge([$counselorId, $date, $end, $start], $ignoreParams)
        ) > 0;
    }

    public static function checkAvailable(int $counselorId, string $date, string $start, string $method = '', int $serviceId = 0, ?int $storeId = null, int $memberId = 0, int $ignoreBookingId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $start)) {
            return [false, '时间参数不正确', null];
        }
        $day = self::slotsFor($counselorId, $date, true, $method, $ignoreBookingId);
        if ($day['leave']) return [false, '该咨询师当前请假暂停接单，请选择其他时间或提交预约申请', null];
        if ($day['closed_note'] !== null) return [false, $day['closed_note'], null];
        $timeMatched = false;
        $serviceMatched = false;
        foreach ($day['slots'] as $s) {
            if ($s['start'] !== $start) continue;
            $timeMatched = true;
            if ((int)($s['service_id'] ?? 0) !== $serviceId) continue;
            if ($storeId !== null && (int)($s['store_id'] ?? 0) !== $storeId) continue;
            $serviceMatched = true;
            if (!$s['available']) continue;
            $quote = self::quoteSlot($counselorId, $date, $s, $serviceId, $memberId, $ignoreBookingId);
            if (!$quote['ok']) return [false, $quote['error'], null];
            $s['quote'] = $quote;
            return [true, self::label($s['start'], $s['end']), $s];
        }
        if ($serviceMatched) return [false, '该时段刚被约满，请选择其他时间', null];
        return [false, $timeMatched ? '该时段不支持所选咨询项目' : '该时段不在可约范围内，请从日历中重新选择', null];
    }

    public static function reserve(int $counselorId, string $date, string $start, callable $insert, int $serviceId = 0, string $method = '', int $memberId = 0, ?int $storeId = null): array
    {
        try {
            return Database::transaction(static function () use ($counselorId, $date, $start, $insert, $serviceId, $method, $memberId, $storeId): array {
                $counselor = Database::fetch(
                    'SELECT id, service_modes FROM counselors WHERE id=? AND status=1 FOR UPDATE',
                    [$counselorId]
                );
                if (!$counselor) return [false, '咨询师不存在或已停用，请重新选择时段', null];
                if ($method === '' || !CounselorProfile::allows($counselor, $method)) {
                    return [false, '请选择该咨询师支持的咨询方式', null];
                }
                if ($serviceId < 0) return [false, '咨询项目参数不正确', null];
            if ($serviceId === 0 && BookingPricing::forCounselor($counselorId)) {
                return [false, '请选择具体咨询项目后提交预约', null];
            }
                [$ok, $label, $slot] = self::checkAvailable($counselorId, $date, $start, $method, $serviceId, $storeId, $memberId);
                if (!$ok) return [false, $label, null];
                $quote = BookingPricing::quote([
                    'counselor_id' => $counselorId, 'service_id' => $serviceId,
                    'store_id' => (int)$slot['store_id'], 'method' => $method,
                    'date' => $date, 'slot' => $label, 'member_id' => $memberId,
                    'slot_price_cents' => (int)($slot['slot_price_cents'] ?? $slot['price_cents'] ?? 0),
                ]);
                if (!$quote['ok']) return [false, $quote['error'], null];
                $slot['quote'] = $quote;
                $slot['hold_expires_at'] = BookingLifecycle::holdExpiresAt();
                $id = $insert($label, $slot);
                if ((int)$id <= 0) return [false, '预约写入失败，请稍后重试', null];
                $saved = Database::fetch('SELECT * FROM bookings WHERE id=? FOR UPDATE', [(int)$id]);
                $snapshot = $saved ? json_decode((string)($saved['price_snapshot'] ?? ''), true) : null;
                if (!$saved || (string)$saved['status'] !== 'pending' || (string)$saved['pay_status'] !== 'unpaid'
                    || (string)$saved['source'] !== 'slot' || (int)$saved['member_id'] !== $memberId
                    || (int)$saved['service_id'] !== $serviceId || (int)$saved['counselor_id'] !== $counselorId
                    || (string)$saved['method'] !== $method || (string)$saved['prefer_date'] !== $date
                    || (string)$saved['prefer_slot'] !== $label
                    || (int)$saved['amount_cents'] !== $quote['amount_cents']
                    || (int)($snapshot['amount_cents'] ?? 0) !== $quote['amount_cents']
                    || (int)($snapshot['store_id'] ?? -1) !== (int)$slot['store_id']
                    || (int)($saved['slot_store_id'] ?? 0) !== (int)$slot['store_id']
                    || (int)($saved['store_id'] ?? 0) !== (int)$slot['store_id']
                    || (string)($saved['hold_expires_at'] ?? '') !== $slot['hold_expires_at']) {
                    throw new \RuntimeException('预约写入未保留待支付时段，请重新提交');
                }
                if ($quote['promo_applied']) {
                    [$claimed, $message] = BookingWeeklyPromo::claim((int)$id, $memberId, $date, $slot['hold_expires_at']);
                    if (!$claimed) throw new \RuntimeException($message);
                }
                return [true, $label, (int)$id, $slot];
            });
        } catch (\RuntimeException $e) {
            return [false, $e->getMessage(), null];
        }
    }

    public static function reschedule(
        int $bookingId,
        int $counselorId,
        string $date,
        string $start,
        string $method,
        int $serviceId,
        int $storeId,
        int $actorId,
        string $actorName,
        string $note = ''
    ): array {
        $eventNote = mb_substr(trim($note), 0, 500);
        try {
            return Database::transaction(function () use ($bookingId, $counselorId, $date, $start, $method, $serviceId, $storeId, $actorId, $actorName, $eventNote): array {
                $current = Database::fetch('SELECT counselor_id FROM bookings WHERE id=?', [$bookingId]);
                if (!$current) return [false, '预约不存在', null, false];
                $lockIds = array_values(array_unique(array_filter([(int)$current['counselor_id'], $counselorId])));
                sort($lockIds, SORT_NUMERIC);
                $marks = implode(',', array_fill(0, count($lockIds), '?'));
                Database::fetchAll("SELECT id FROM counselors WHERE id IN ($marks) ORDER BY id FOR UPDATE", $lockIds);
                $booking = Database::fetch('SELECT * FROM bookings WHERE id=? FOR UPDATE', [$bookingId]);
                if (!$booking || (string)$booking['source'] !== 'slot' || (string)$booking['pay_status'] !== 'paid'
                    || !in_array((string)$booking['status'], ['confirmed', 'rescheduled'], true)) {
                    return [false, '仅已支付且生效的预约可改期', $booking, false];
                }
                if ((int)Database::value('SELECT COUNT(*) FROM wechat_refund_orders WHERE booking_id=? AND status="processing"', [$bookingId]) > 0) {
                    return [false, '退款处理中，暂不能改期', $booking, false];
                }
                if ((int)Database::value('SELECT COUNT(*) FROM wechat_pay_orders WHERE booking_id=? AND status="created"', [$bookingId]) > 0) {
                    return [false, '仍有未关闭支付订单，暂不能改期', $booking, false];
                }
                $counselor = Database::fetch('SELECT id, service_modes FROM counselors WHERE id=? AND status=1', [$counselorId]);
                if (!$counselor || !CounselorProfile::allows($counselor, $method)) return [false, '咨询师或咨询方式不可用', $booking, false];
                [$ok, $label, $slot] = self::checkAvailable(
                    $counselorId, $date, $start, $method, $serviceId, $storeId,
                    (int)$booking['member_id'], $bookingId
                );
                if (!$ok) return [false, $label, $booking, false];
                $quote = BookingPricing::quote([
                    'counselor_id' => $counselorId, 'service_id' => $serviceId,
                    'store_id' => (int)$slot['store_id'], 'method' => $method,
                    'date' => $date, 'slot' => $label, 'member_id' => (int)$booking['member_id'],
                    'booking_id' => $bookingId,
                    'slot_price_cents' => (int)($slot['slot_price_cents'] ?? $slot['price_cents'] ?? 0),
                ]);
                if (!$quote['ok']) return [false, $quote['error'], $booking, false];
                if ($quote['amount_cents'] > (int)$booking['amount_cents']) {
                    return [false, '新时段价格高于原支付金额，请先取消退款并重新预约，不能直接改期', $booking, false];
                }
                $unchanged = (int)$booking['counselor_id'] === $counselorId
                    && (int)$booking['service_id'] === $serviceId
                    && (int)$booking['slot_store_id'] === (int)$slot['store_id']
                    && (string)$booking['method'] === $method
                    && (string)$booking['prefer_date'] === $date
                    && (string)$booking['prefer_slot'] === $label
                    && (int)$booking['amount_cents'] === $quote['amount_cents'];
                if (!$unchanged) {
                    if ($quote['promo_applied']) {
                        [$promoOk, $promoMessage] = BookingWeeklyPromo::consumeAt($bookingId, (int)$booking['member_id'], $date);
                        if (!$promoOk) return [false, $promoMessage, $booking, false];
                    }
                    $snapshot = BookingLifecycle::snapshot(array_merge($booking, [
                        'counselor_id' => $counselorId, 'service_id' => $serviceId,
                        'prefer_date' => $date, 'prefer_slot' => $label, 'method' => $method,
                        'amount_cents' => $quote['amount_cents'],
                    ]));
                    $snapshot['pricing']['amount_cents'] = $quote['amount_cents'];
                    $snapshot['pricing']['pay_status'] = 'paid';
                    $snapshot['previous'] = [
                        'counselor_id' => (int)$booking['counselor_id'], 'service_id' => (int)$booking['service_id'],
                        'store_id' => (int)$booking['slot_store_id'], 'date' => (string)$booking['prefer_date'],
                        'slot' => (string)$booking['prefer_slot'], 'amount_cents' => (int)$booking['amount_cents'],
                    ];
                    Database::run(
                        'UPDATE bookings SET counselor_id=?, service_id=?, slot_store_id=?, method=?, prefer_date=?, prefer_slot=?, amount_cents=?, price_snapshot=?, rule_snapshot=?, status="rescheduled", admin_note=?, updated_at=? WHERE id=? AND status IN ("confirmed","rescheduled") AND pay_status="paid"',
                        [$counselorId, $serviceId, (int)$slot['store_id'], $method, $date, $label,
                            $quote['amount_cents'], json_encode($quote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            $eventNote !== '' ? $eventNote : $booking['admin_note'], date('Y-m-d H:i:s'), $bookingId]
                    );
                    Database::insert('booking_status_events', [
                        'booking_id' => $bookingId, 'from_status' => (string)$booking['status'], 'to_status' => 'rescheduled',
                        'event_type' => 'reschedule', 'actor_id' => $actorId > 0 ? $actorId : null,
                        'actor_name' => mb_substr($actorName ?: '系统', 0, 80), 'note' => $eventNote ?: null,
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                    $booking = array_merge($booking, [
                        'counselor_id' => $counselorId, 'service_id' => $serviceId,
                        'slot_store_id' => (int)$slot['store_id'], 'method' => $method,
                        'prefer_date' => $date, 'prefer_slot' => $label,
                        'amount_cents' => $quote['amount_cents'], 'status' => 'rescheduled',
                        'price_snapshot' => json_encode($quote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }
                return $unchanged
                    ? [true, '改期信息未变化', $booking, false]
                    : [true, '改期已生效，新价格不高于原支付金额', $booking, true];
            });
        } catch (\Throwable $e) {
            return [false, '改期失败：' . $e->getMessage(), null, false];
        }
    }

    public static function quoteSlot(int $counselorId, string $date, array $slot, int $serviceId = 0, int $memberId = 0, int $bookingId = 0): array
    {
        $method = (string)($slot['method'] ?? '');
        if ($method === '') {
            $mode = (string)($slot['service_mode'] ?? 'all');
            $method = $mode === 'offline' ? '面对面' : ($mode === 'online' ? '视频' : '面对面');
        }
        return BookingPricing::quote([
            'counselor_id' => $counselorId, 'service_id' => $serviceId,
            'store_id' => (int)($slot['store_id'] ?? 0), 'method' => $method,
            'date' => $date, 'slot' => (string)($slot['label'] ?? ''), 'member_id' => $memberId,
            'booking_id' => $bookingId,
            'slot_price_cents' => (int)($slot['slot_price_cents'] ?? $slot['price_cents'] ?? 0),
        ]);
    }

    public static function slotPriceCents(int $counselorId, string $date, string $slotLabel, int $serviceId = 0): ?int
    {
        return BookingPricing::priceCents($counselorId, $date, $slotLabel, $serviceId);
    }

    public static function modeAllows(string $slotMode, string $method): bool
    {
        if ($slotMode === '' || $slotMode === 'all') return true;
        if ($slotMode === 'offline') return $method === '面对面';
        if ($slotMode === 'online') return in_array($method, ['视频', '电话'], true);
        return false;
    }

    private static function computeDays(
        int $days,
        int $startOffset,
        bool $leave,
        array $tpl,
        array $overrides,
        ?callable $taken,
        int $leadSec,
        int $buffer,
        int $maxPerDay,
        array $leaveDates = [],
        string $method = ''
    ): array {
        $ovByDate = [];
        foreach ($overrides as $o) $ovByDate[(string)$o['date']] = $o;
        $out = [];
        for ($i = $startOffset; $i < $startOffset + $days; $i++) {
            $ts = strtotime("+{$i} days");
            if ($ts === false) continue;
            $ymd = date('Y-m-d', $ts);
            $wd = (int)date('N', $ts);
            $ov = $ovByDate[$ymd] ?? null;
            $dateLeave = $leaveDates[$ymd] ?? null;
            $dayLeave = $leave || $dateLeave !== null;
            $closedNote = null;
            if ($dateLeave !== null) {
                $closedNote = trim((string)($dateLeave['note'] ?? '')) !== '' ? (string)$dateLeave['note'] : '该日请假暂停接单';
            } elseif ($ov !== null && in_array((string)$ov['status'], ['closed', 'off'], true)) {
                $closedNote = trim((string)($ov['note'] ?? '')) !== '' ? (string)$ov['note'] : '该日停诊';
            }
            $ranges = [];
            if ($ov !== null && in_array((string)$ov['status'], ['open', 'on'], true) && $ov['start_time'] && $ov['end_time']) {
                $matched = false;
                foreach ($tpl as $t) {
                    if ((int)$t['weekday'] !== $wd) continue;
                    $matched = true;
                    $ranges[] = [
                        (string)$ov['start_time'], (string)$ov['end_time'], (int)$t['slot_minutes'],
                        (string)($t['service_mode'] ?? 'all'), (int)($t['store_id'] ?? 0), (int)($t['service_id'] ?? 0),
                        (int)($t['price_cents'] ?? 0),
                    ];
                }
                if (!$matched) {
                    $ranges[] = [(string)$ov['start_time'], (string)$ov['end_time'], 50, 'all', 0, 0, 0];
                }
            } elseif ($ov === null || !in_array((string)$ov['status'], ['closed', 'off'], true)) {
                foreach ($tpl as $t) {
                    if ((int)$t['weekday'] !== $wd) continue;
                    $ranges[] = [
                        (string)$t['start_time'], (string)$t['end_time'], (int)$t['slot_minutes'],
                        (string)($t['service_mode'] ?? 'all'), (int)($t['store_id'] ?? 0), (int)($t['service_id'] ?? 0),
                        (int)($t['price_cents'] ?? 0),
                    ];
                }
            }
            $dayTaken = 0;
            $takenLabels = [];
            $slots = [];
            if ($closedNote === null && !$dayLeave && $ranges) {
                foreach ($ranges as [$rs, $re, $slotMin, $slotMode, $storeId, $rangeServiceId, $fixedPrice]) {
                    if ($slotMin <= 0) $slotMin = 50;
                    foreach (self::slice($rs, $re, $slotMin, $buffer) as [$s, $e]) {
                        $label = self::label($s, $e);
                        $startTs = strtotime($ymd . ' ' . $s);
                        if ($startTs === false || $startTs - time() < $leadSec) continue;
                        $isTaken = $taken !== null && $taken($ymd, $s, $e, $label);
                        if ($isTaken && !isset($takenLabels[$label])) {
                            $takenLabels[$label] = true;
                            $dayTaken++;
                        }
                        if ($method !== '' && !self::modeAllows($slotMode, $method)) continue;
                        $slots[] = [
                            'start' => $s, 'end' => $e, 'label' => $label, 'available' => !$isTaken,
                            'service_mode' => $slotMode, 'store_id' => $storeId, 'service_id' => $rangeServiceId,
                            'slot_price_cents' => $fixedPrice,
                        ];
                    }
                }
            }
            if ($maxPerDay > 0 && $dayTaken >= $maxPerDay) {
                foreach ($slots as &$s2) { $s2['available'] = false; }
                unset($s2);
            }
            if ($slots || $closedNote !== null || $dayLeave) {
                $out[] = [
                    'ymd' => $ymd, 'md' => date('m-d', $ts),
                    'week' => '周' . mb_substr('一二三四五六日', $wd - 1, 1),
                    'leave' => $dayLeave, 'closed_note' => $closedNote, 'slots' => $slots,
                ];
            }
        }
        return $out;
    }

    /** @return array<int,array<int,array<string,mixed>>> */
    private static function servicesFor(array $counselorIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $counselorIds))));
        $out = [];
        foreach ($ids as $id) $out[$id] = [];
        if (!$ids) return $out;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            "SELECT cs.counselor_id, s.id, s.name
             FROM counselor_services cs
             JOIN services s ON s.id=cs.service_id AND s.status=1
             JOIN counselors c ON c.id=cs.counselor_id AND c.status=1
             WHERE cs.counselor_id IN ($marks)
             ORDER BY cs.counselor_id, s.sort, s.id",
            $ids
        );
        foreach ($rows as $row) {
            $out[(int)$row['counselor_id']][] = [
                'id' => (int)$row['id'], 'name' => (string)$row['name'],
            ];
        }
        return $out;
    }

    private static function attachServiceOffers(array $calendar, array $services, int $counselorId, string $method = ''): array
    {
        $serviceMap = [];
        foreach ($services as $service) $serviceMap[(int)$service['id']] = $service;
        $defaultStore = (int)(Database::value('SELECT store_id FROM counselor_stores WHERE counselor_id=? AND is_default=1 AND store_id IN (SELECT id FROM stores WHERE status=1) ORDER BY id LIMIT 1', [$counselorId]) ?? 0);
        $counselor = Database::fetch('SELECT service_modes FROM counselors WHERE id=? AND status=1', [$counselorId]);
        foreach ($calendar as &$day) {
            $offers = [];
            $seen = [];
            foreach ($day['slots'] as $slot) {
                $serviceId = (int)($slot['service_id'] ?? 0);
                if ($serviceId > 0) {
                    if (!isset($serviceMap[$serviceId])) continue;
                    $serviceIds = [$serviceId];
                } elseif ($services) {
                    $serviceIds = array_keys($serviceMap);
                } else {
                    $serviceIds = [0];
                }
                $slotMode = (string)($slot['service_mode'] ?? 'all');
                foreach ($serviceIds as $offerServiceId) {
                    $modes = $slotMode === 'all' ? ['offline', 'online'] : [$slotMode];
                    foreach ($modes as $mode) {
                        $offerMethod = $mode === 'online' ? ($method === '电话' ? '电话' : '视频') : '面对面';
                        // 模板行 service_mode=all 时 modeAllows 对任何方式都放行，必须按展开出的方式自身收敛，
                        // 否则选了「视频」还会同时列出同一时间的「面对面」报价
                        if ($method !== '' && ($offerMethod !== $method || !self::modeAllows($slotMode, $method))) continue;
                        if (!$counselor || !CounselorProfile::allows($counselor, $offerMethod)) continue;
                        $storeId = $mode === 'online' ? 0 : ((int)($slot['store_id'] ?? 0) ?: $defaultStore);
                        $key = $slot['label'] . '|' . $offerServiceId . '|' . $storeId . '|' . $mode;
                        if (isset($seen[$key])) continue;
                        $seen[$key] = true;
                        $offer = array_replace($slot, [
                            'service_id' => $offerServiceId, 'service_mode' => $mode, 'method' => $offerMethod,
                            'store_id' => $storeId, 'slot_price_cents' => (int)($slot['slot_price_cents'] ?? 0),
                            'service_name' => $offerServiceId > 0 ? $serviceMap[$offerServiceId]['name'] : '通用咨询',
                        ]);
                        $quote = self::quoteSlot($counselorId, $day['ymd'], $offer, $offerServiceId);
                        $offer['available'] = !empty($slot['available']) && $quote['ok'];
                        $offer['price_cents'] = $quote['ok'] ? $quote['amount_cents'] : null;
                        $offer['price_text'] = BookingPricing::formatCents($offer['price_cents']);
                        $offer['promo_applied'] = $quote['promo_applied'] ?? false;
                        $offers[] = $offer;
                    }
                }
            }
            $day['slots'] = $offers;
        }
        unset($day);
        return $calendar;
    }

    public static function parseSlotText(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($text)) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) < 6 || count($parts) > 8) return [[], '排班格式应为：星期|开始|结束|单次分钟|方式|门店|项目|固定价（后两项可省略）'];
            $parts[] = $parts[6] ?? '0';
            $price = trim((string)($parts[7] ?? ''));
            if ($price !== '' && (!is_numeric($price) || (float)$price < 0 || (float)$price > 1000000)) {
                return [[], '排班固定价须为 0–1,000,000 之间的数字'];
            }
            $rows[] = [
                'weekday' => $parts[0], 'start_time' => $parts[1], 'end_time' => $parts[2],
                'slot_minutes' => $parts[3], 'service_mode' => $parts[4], 'store_id' => $parts[5],
                'service_id' => $parts[6],
                'price_cents' => $price === '' ? 0 : (int)round((float)$price * 100),
            ];
        }
        return [$rows, ''];
    }

    public static function validateSlotRows(array $rows, int $counselorId, ?array $allowedServiceIds = null, ?array $allowedStoreIds = null): array
    {
        if (count($rows) > 200) return [[], '排班行数不能超过 200 行'];
        if ($allowedServiceIds === null) {
            $offered = [];
            foreach (self::servicesFor([$counselorId])[$counselorId] ?? [] as $service) $offered[(int)$service['id']] = true;
        } else {
            $offered = array_fill_keys(array_map('intval', $allowedServiceIds), true);
        }
        if ($allowedStoreIds === null) {
            $validStores = [];
            foreach (Database::fetchAll('SELECT s.id FROM stores s JOIN counselor_stores cs ON cs.store_id=s.id WHERE s.status=1 AND cs.counselor_id=?', [$counselorId]) as $store) $validStores[(int)$store['id']] = true;
        } else {
            $validStores = array_fill_keys(array_map('intval', $allowedStoreIds), true);
        }
        $clean = [];
        $seen = [];
        $identities = [];
        foreach (array_values($rows) as $index => $row) {
            if (!is_array($row)) return [[], '第 ' . ($index + 1) . ' 行排班格式不正确'];
            if (trim((string)($row['start_time'] ?? '')) === '' && trim((string)($row['end_time'] ?? '')) === '') continue;
            $weekday = (int)($row['weekday'] ?? 0);
            $start = substr((string)($row['start_time'] ?? ''), 0, 5);
            $end = substr((string)($row['end_time'] ?? ''), 0, 5);
            $minutes = (int)($row['slot_minutes'] ?? 0);
            $mode = (string)($row['service_mode'] ?? 'all');
            $storeId = (int)($row['store_id'] ?? 0);
            $serviceId = (int)($row['service_id'] ?? 0);
            $startTs = strtotime('2000-01-01 ' . $start);
            $endTs = strtotime('2000-01-01 ' . $end);
            if ($weekday < 1 || $weekday > 7 || $startTs === false || $endTs === false || !preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end) || $endTs <= $startTs) {
                return [[], '第 ' . ($index + 1) . ' 行星期或起止时间不正确'];
            }
            if ($minutes < 10 || $minutes > 240) return [[], '第 ' . ($index + 1) . ' 行单次时长须为 10–240 分钟'];
            if (!in_array($mode, ['all', 'offline', 'online'], true)) return [[], '第 ' . ($index + 1) . ' 行咨询方式不正确'];
            if ($storeId < 0 || $serviceId < 0 || ($serviceId > 0 && !isset($offered[$serviceId]))) {
                return [[], '第 ' . ($index + 1) . ' 行所选项目未关联该咨询师或已停用'];
            }
            $priceCents = (int)($row['price_cents'] ?? 0);
            if ($priceCents < 0 || $priceCents > 10000000) return [[], '第 ' . ($index + 1) . ' 行固定价格不正确'];
            if ($mode === 'online' && $storeId !== 0) return [[], '第 ' . ($index + 1) . ' 行线上咨询不能选择门店'];
            if ($storeId > 0 && !isset($validStores[$storeId])) return [[], '第 ' . ($index + 1) . ' 行门店未关联该咨询师或已停用'];
            $key = implode('|', [$weekday, $start, $end, $minutes, $mode, $storeId, $serviceId]);
            if (isset($seen[$key])) return [[], '第 ' . ($index + 1) . ' 行与已有排班重复'];
            $seen[$key] = true;
            $offerServiceIds = $serviceId > 0 ? [$serviceId] : ($offered ? array_keys($offered) : [0]);
            $effectiveModes = $mode === 'all' ? ['offline', 'online'] : [$mode];
            foreach ($offerServiceIds as $offerServiceId) {
                foreach ($effectiveModes as $effectiveMode) {
                    $identity = implode('|', [$weekday, $start, $offerServiceId, $effectiveMode]);
                    if (isset($identities[$identity])) {
                        return [[], '第 ' . ($index + 1) . ' 行与已有排班在同一项目、开始时间和咨询方式上重叠'];
                    }
                    $identities[$identity] = true;
                }
            }
            $clean[] = [
                'counselor_id' => $counselorId, 'weekday' => $weekday,
                'start_time' => $start, 'end_time' => $end, 'slot_minutes' => $minutes,
                'service_mode' => $mode, 'store_id' => $storeId, 'service_id' => $serviceId, 'price_cents' => $priceCents, 'status' => 1,
            ];
        }
        return [$clean, ''];
    }

    private static function slice(string $start, string $end, int $slotMinutes, int $buffer): array
    {
        $s0 = strtotime('2000-01-01 ' . substr($start, 0, 5));
        $e0 = strtotime('2000-01-01 ' . substr($end, 0, 5));
        if ($s0 === false || $e0 === false || $e0 <= $s0) return [];
        $dur = max(10, $slotMinutes) * 60;
        $step = (max(10, $slotMinutes) + max(0, $buffer)) * 60;
        $out = [];
        for ($t = $s0; $t + $dur <= $e0; $t += $step) {
            $out[] = [date('H:i', $t), date('H:i', $t + $dur)];
        }
        return $out;
    }
}
