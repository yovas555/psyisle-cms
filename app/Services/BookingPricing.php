<?php
declare(strict_types=1);

namespace app\Services;

use app\Core\Database;

final class BookingPricing
{
    public static function forCounselor(int $counselorId): array
    {
        if ($counselorId <= 0) return [];
        return Database::fetchAll(
            'SELECT s.id, s.name, s.slug, s.summary, s.format, s.duration,
                    s.price_from AS service_price_from, s.price_to AS service_price_to, s.price_note, cs.price_cents, cs.online_price_cents, cs.offline_price_cents,
                    CASE WHEN cs.price_cents>0 THEN cs.price_cents/100 ELSE s.price_from END AS price_from,
                    CASE WHEN cs.price_cents>0 THEN cs.price_cents/100
                         WHEN s.price_to>0 THEN s.price_to WHEN s.price_from>0 THEN s.price_from END AS price_to,
                    GROUP_CONCAT(cs.counselor_id ORDER BY cs.counselor_id) AS counselor_ids
             FROM counselor_services cs
             JOIN services s ON s.id=cs.service_id AND s.status=1
             JOIN counselors c ON c.id=cs.counselor_id AND c.status=1
             WHERE cs.counselor_id=?
             GROUP BY s.id
             ORDER BY s.sort, s.id',
            [$counselorId]
        );
    }

    public static function serviceForCounselor(int $counselorId, int $serviceId): ?array
    {
        if ($counselorId <= 0 || $serviceId <= 0) return null;
        return Database::fetch(
            'SELECT s.id, s.name, s.price_from AS service_price_from, s.price_to AS service_price_to, cs.price_cents, cs.online_price_cents, cs.offline_price_cents,
                    CASE WHEN cs.price_cents>0 THEN cs.price_cents/100 ELSE s.price_from END AS price_from,
                    CASE WHEN cs.price_cents>0 THEN cs.price_cents/100
                         WHEN s.price_to>0 THEN s.price_to WHEN s.price_from>0 THEN s.price_from END AS price_to
             FROM counselor_services cs
             JOIN services s ON s.id=cs.service_id AND s.status=1
             JOIN counselors c ON c.id=cs.counselor_id AND c.status=1
             WHERE cs.counselor_id=? AND cs.service_id=?',
            [$counselorId, $serviceId]
        );
    }

    public static function offered(int $counselorId, int $serviceId): bool
    {
        return self::serviceForCounselor($counselorId, $serviceId) !== null;
    }

    public static function priceCents(int $counselorId, string $date, string $slotLabel, int $serviceId = 0): ?int
    {
        return self::legacyPriceCents($counselorId, $date, $slotLabel, $serviceId);
    }

    public static function quote(array $context): array
    {
        $counselorId = (int)($context['counselor_id'] ?? 0);
        $serviceId = (int)($context['service_id'] ?? 0);
        $storeId = (int)($context['store_id'] ?? 0);
        $memberId = (int)($context['member_id'] ?? 0);
        $bookingId = (int)($context['booking_id'] ?? 0);
        $method = trim((string)($context['method'] ?? ''));
        $date = trim((string)($context['date'] ?? ''));
        $slot = trim((string)($context['slot'] ?? ''));
        $fail = static function (string $message) use ($context): array {
            return array_replace(['ok' => false, 'error' => $message, 'amount_cents' => null, 'promo_applied' => false], $context);
        };
        if ($counselorId <= 0 || $serviceId < 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            return $fail('预约项目或日期不正确');
        }
        if (!in_array($method, ['面对面', '视频', '电话'], true)) return $fail('咨询方式不正确');
        $channel = self::channel($method);
        if ($storeId < 0 || ($channel === 'online' && $storeId !== 0)) return $fail('线上咨询不能选择门店');
        $service = $serviceId > 0 ? self::serviceForCounselor($counselorId, $serviceId) : null;
        if ($serviceId > 0 && !$service) return $fail('该咨询师不提供所选服务或已停用');
        if ($storeId > 0) {
            $associated = Database::fetch('SELECT id FROM counselor_stores WHERE counselor_id=? AND store_id=? AND store_id IN (SELECT id FROM stores WHERE status=1)', [$counselorId, $storeId]);
            if (!$associated) return $fail('该咨询师未在该门店执业或门店已停用');
        }

        $base = 0;
        $source = 'service';
        $slotPrice = (int)($context['slot_price_cents'] ?? 0);
        if ($slotPrice > 0) {
            $base = $slotPrice;
            $source = 'slot';
        } elseif ($storeId > 0) {
            $storeService = Database::fetch('SELECT price_cents FROM counselor_store_services WHERE counselor_id=? AND store_id=? AND service_id=?', [$counselorId, $storeId, $serviceId]);
            if ((int)($storeService['price_cents'] ?? 0) > 0) {
                $base = (int)$storeService['price_cents'];
                $source = 'store_service';
            }
        }
        if ($base <= 0 && $slotPrice <= 0) {
            $legacy = self::legacyPriceCents($counselorId, $date, $slot, $serviceId, true);
            if ($legacy !== null && $legacy > 0) {
                $base = $legacy;
                $source = 'legacy_time_override';
            }
        }
        if ($base <= 0) {
            if ($service) {
                $channelPrice = $channel === 'online' ? (int)($service['online_price_cents'] ?? 0) : (int)($service['offline_price_cents'] ?? 0);
                if ($channelPrice > 0) {
                    $base = $channelPrice;
                    $source = 'counselor_service_' . $channel;
                } elseif ((int)($service['price_cents'] ?? 0) > 0) {
                    $base = (int)$service['price_cents'];
                    $source = 'counselor_service';
                } else {
                    $base = (int)round((float)($service['price_from'] ?? 0) * 100);
                }
            } else {
                $base = self::legacyPriceCents($counselorId, $date, $slot, 0) ?? 0;
                if ($base > 0) $source = 'legacy_counselor';
            }
        }

        $dayClass = self::dayClass($date);
        $weekday = (int)date('N', strtotime($date));
        $start = substr($slot, 0, 5);
        $rules = Database::fetchAll('SELECT * FROM booking_price_rules WHERE counselor_id=? AND status=1 ORDER BY priority DESC, id DESC', [$counselorId]);
        $normal = $source === 'slot' ? null : self::selectRule($rules, 'normal', $serviceId, $storeId, $channel, $dayClass, $weekday, $date, $start);
        $beforePromo = self::applyRule($base, $normal);
        $amount = $beforePromo;
        $promoApplied = false;
        $weekStart = BookingWeeklyPromo::weekStart($date);
        $promo = null;
        if ($memberId > 0 && $dayClass === 'workday' && $weekStart !== '') {
            $member = Database::fetch('SELECT id FROM members WHERE id=? AND status="active"', [$memberId]);
            if ($member) {
                $weekly = Database::fetch('SELECT booking_id, status, hold_expires_at FROM member_weekly_promos WHERE member_id=? AND week_start=?', [$memberId, $weekStart]);
                $promoBlocked = $weekly && (int)$weekly['booking_id'] !== $bookingId
                    && ((string)$weekly['status'] === 'consumed'
                        || ((string)$weekly['status'] === 'held' && strtotime((string)$weekly['hold_expires_at']) > time()));
                $candidate = $promoBlocked ? null : self::selectRule($rules, 'promo', $serviceId, $storeId, $channel, $dayClass, $weekday, $date, $start);
                if ($candidate !== null) {
                    $promoAmount = self::applyRule($beforePromo, $candidate);
                    if ($promoAmount > 0 && $promoAmount < $amount) {
                        $amount = $promoAmount;
                        $promoApplied = true;
                        $promo = $candidate;
                    }
                }
            }
        }
        if ($amount <= 0) return $fail('该时段尚未设置有效价格，请联系机构后再预约');
        $snapshot = [
            'version' => 1, 'captured_at' => date('Y-m-d H:i:s'),
            'counselor_id' => $counselorId, 'service_id' => $serviceId, 'store_id' => $storeId,
            'method' => $method, 'channel' => $channel, 'date' => $date, 'slot' => $slot,
            'day_class' => $dayClass, 'weekday' => $weekday, 'week_start' => $weekStart,
            'base_cents' => $base, 'base_source' => $source,
            'normal_rule_id' => $normal ? (int)$normal['id'] : null,
            'before_promo_cents' => $beforePromo,
            'promo_rule_id' => $promo ? (int)$promo['id'] : null,
            'promo_applied' => $promoApplied, 'amount_cents' => $amount,
            'member_id' => $memberId > 0 ? $memberId : null,
        ];
        return [
            'ok' => true, 'error' => '', 'amount_cents' => $amount, 'base_cents' => $base,
            'before_promo_cents' => $beforePromo, 'promo_applied' => $promoApplied,
            'week_start' => $weekStart, 'price_snapshot' => $snapshot,
            'counselor_id' => $counselorId, 'service_id' => $serviceId, 'store_id' => $storeId,
            'method' => $method, 'date' => $date, 'slot' => $slot, 'member_id' => $memberId,
        ];
    }

    public static function channel(string $method): string
    {
        return in_array($method, ['视频', '电话'], true) ? 'online' : 'offline';
    }

    public static function dayClass(string $date): string
    {
        $calendar = Database::fetch('SELECT day_class FROM booking_calendar_days WHERE date=?', [$date]);
        $class = (string)($calendar['day_class'] ?? '');
        if (in_array($class, ['workday', 'weekend', 'holiday'], true)) return $class;
        return in_array((int)date('N', strtotime($date)), [6, 7], true) ? 'weekend' : 'workday';
    }

    private static function selectRule(array $rules, string $purpose, int $serviceId, int $storeId, string $channel, string $dayClass, int $weekday, string $date, string $start): ?array
    {
        $best = null;
        $bestScore = -1;
        foreach ($rules as $rule) {
            if ((string)($rule['purpose'] ?? 'normal') !== $purpose || (int)($rule['status'] ?? 0) !== 1) continue;
            $ruleService = (int)($rule['service_id'] ?? 0);
            $ruleStore = (int)($rule['store_id'] ?? 0);
            $ruleMethod = (string)($rule['method'] ?? 'all');
            $ruleDay = (string)($rule['day_class'] ?? 'any');
            $ruleWeekday = (int)($rule['weekday'] ?? 0);
            if ($ruleService > 0 && $ruleService !== $serviceId) continue;
            if ($ruleStore > 0 && $ruleStore !== $storeId) continue;
            if ($ruleMethod !== 'all' && $ruleMethod !== $channel) continue;
            if ($purpose === 'promo' && $dayClass !== 'workday') continue;
            if ($ruleDay !== 'any' && $ruleDay !== $dayClass) continue;
            if ($ruleWeekday > 0 && $ruleWeekday !== $weekday) continue;
            if (($rule['start_date'] ?? '') !== '' && $date < (string)$rule['start_date']) continue;
            if (($rule['end_date'] ?? '') !== '' && $date > (string)$rule['end_date']) continue;
            if (($rule['start_time'] ?? '') !== '' && $start < substr((string)$rule['start_time'], 0, 5)) continue;
            if (($rule['end_time'] ?? '') !== '' && $start >= substr((string)$rule['end_time'], 0, 5)) continue;
            $score = ($ruleService > 0 ? 64 : 0) + ($ruleStore > 0 ? 32 : 0) + ($ruleMethod !== 'all' ? 16 : 0)
                + ($ruleDay !== 'any' ? 8 : 0) + ($ruleWeekday > 0 ? 4 : 0)
                + (($rule['start_date'] ?? '') !== '' || ($rule['end_date'] ?? '') !== '' ? 2 : 0)
                + (($rule['start_time'] ?? '') !== '' || ($rule['end_time'] ?? '') !== '' ? 1 : 0);
            $score = $score * 1000 + (int)($rule['priority'] ?? 0);
            if ($score >= $bestScore) {
                $bestScore = $score;
                $best = $rule;
            }
        }
        return $best;
    }

    private static function applyRule(int $base, ?array $rule): int
    {
        if (!$rule || $base <= 0) return $base;
        if ((string)($rule['rule_type'] ?? 'fixed') === 'percent_off') {
            $percent = max(1, min(99, (int)($rule['percent_off'] ?? 0)));
            return max(1, (int)floor($base * (100 - $percent) / 100));
        }
        return max(0, (int)($rule['value_cents'] ?? 0));
    }

    private static function legacyPriceCents(int $counselorId, string $date, string $slotLabel, int $serviceId = 0, bool $overrideOnly = false): ?int
    {
        $service = null;
        if ($serviceId > 0) {
            $service = self::serviceForCounselor($counselorId, $serviceId);
            if (!$service) return null;
        }
        $c = Database::fetch('SELECT fee_from, fee_override FROM counselors WHERE id=? AND status=1', [$counselorId]);
        if (!$c) return null;
        $weekday = (int)date('N', strtotime($date));
        $start5 = substr($slotLabel, 0, 5);
        $override = json_decode((string)($c['fee_override'] ?? ''), true);
        $genericOverride = 0;
        if (is_array($override)) {
            foreach ($override as $row) {
                if ((int)($row['weekday'] ?? 0) !== $weekday || (string)($row['slot'] ?? '') !== $start5) continue;
                $cents = (int)($row['price_cents'] ?? 0);
                if ($cents <= 0) continue;
                if ($serviceId > 0 && (int)($row['service_id'] ?? 0) === $serviceId) return $cents;
                if ((int)($row['service_id'] ?? 0) === 0) $genericOverride = $cents;
            }
        }
        if ($overrideOnly) return $genericOverride > 0 ? $genericOverride : null;
        if ($service !== null && (int)($service['price_cents'] ?? 0) > 0) return (int)$service['price_cents'];
        if ($genericOverride > 0) return $genericOverride;
        $fee = $service !== null ? (float)($service['price_from'] ?? 0) : (float)($c['fee_from'] ?? 0);
        return $fee > 0 ? (int)round($fee * 100) : null;
    }

    /** @return array<int,array{from:?float,to:?float,source:string,service_count:int}> */
    public static function ranges(array $counselorIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $counselorIds), static fn(int $id): bool => $id > 0)));
        if (!$ids) return [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            "SELECT cs.counselor_id,
                    MIN(CASE WHEN cs.price_cents>0 THEN cs.price_cents/100 WHEN s.price_from>0 THEN s.price_from END) AS price_from,
                    MAX(CASE WHEN cs.price_cents>0 THEN cs.price_cents/100
                             WHEN s.price_to>0 THEN s.price_to WHEN s.price_from>0 THEN s.price_from END) AS price_to,
                    COUNT(*) AS service_count
             FROM counselor_services cs
             JOIN services s ON s.id=cs.service_id AND s.status=1
             WHERE cs.counselor_id IN ($placeholders)
             GROUP BY cs.counselor_id",
            $ids
        );
        $ranges = [];
        foreach ($rows as $row) {
            $id = (int)$row['counselor_id'];
            $ranges[$id] = [
                'from' => $row['price_from'] === null ? null : (float)$row['price_from'],
                'to' => $row['price_to'] === null ? null : (float)$row['price_to'],
                'source' => 'service',
                'service_count' => (int)$row['service_count'],
            ];
        }
        $missing = array_values(array_diff($ids, array_keys($ranges)));
        if ($missing) {
            $placeholders = implode(',', array_fill(0, count($missing), '?'));
            $fallback = Database::fetchAll("SELECT id, fee_from, fee_to FROM counselors WHERE id IN ($placeholders) AND status=1", $missing);
            foreach ($fallback as $row) {
                $ranges[(int)$row['id']] = [
                    'from' => (float)$row['fee_from'] > 0 ? (float)$row['fee_from'] : null,
                    'to' => (float)($row['fee_to'] ?? 0) > 0 ? (float)$row['fee_to'] : null,
                    'source' => 'counselor',
                    'service_count' => 0,
                ];
            }
        }
        return $ranges;
    }

    public static function offeredServices(): array
    {
        return Database::fetchAll(
            'SELECT s.id, s.name, s.price_from, s.price_to,
                    GROUP_CONCAT(DISTINCT cs.counselor_id ORDER BY cs.counselor_id) AS counselor_ids
             FROM services s
             JOIN counselor_services cs ON cs.service_id=s.id
             JOIN counselors c ON c.id=cs.counselor_id AND c.status=1
             WHERE s.status=1
             GROUP BY s.id
             ORDER BY s.sort, s.id'
        );
    }

    public static function counselorsForService(int $serviceId): array
    {
        if ($serviceId <= 0) return [];
        return Database::fetchAll(
            'SELECT c.name, c.slug, c.title
             FROM counselor_services cs
             JOIN counselors c ON c.id=cs.counselor_id AND c.status=1
             JOIN services s ON s.id=cs.service_id AND s.status=1
             WHERE cs.service_id=?
             ORDER BY c.sort, c.id LIMIT 12',
            [$serviceId]
        );
    }

    public static function formatRange(?float $from, ?float $to): string
    {
        if ($from === null || $from <= 0) return '收费面议';
        $text = '¥' . rtrim(rtrim(number_format($from, 2, '.', ''), '0'), '.');
        if ($to !== null && $to > 0 && abs($to - $from) > 0.001) $text .= '–' . rtrim(rtrim(number_format($to, 2, '.', ''), '0'), '.');
        return $text;
    }

    public static function formatCents(?int $cents): string
    {
        return $cents !== null && $cents > 0
            ? '¥' . rtrim(rtrim(number_format($cents / 100, 2, '.', ''), '0'), '.')
            : '收费面议';
    }
}
