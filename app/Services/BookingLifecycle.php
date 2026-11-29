<?php
declare(strict_types=1);

namespace app\Services;

use app\Core\Database;

final class BookingLifecycle
{
    public const STATUSES = ['pending', 'confirmed', 'rescheduled', 'completed', 'cancelled'];
    public const HOLD_MINUTES = 15;

    public static function holdExpiresAt(): string
    {
        return date('Y-m-d H:i:s', time() + self::HOLD_MINUTES * 60);
    }

    private static function lockBooking(int $bookingId): ?array
    {
        $counselorId = (int)(Database::value('SELECT counselor_id FROM bookings WHERE id=?', [$bookingId]) ?? 0);
        if ($counselorId > 0) Database::fetch('SELECT id FROM counselors WHERE id=? FOR UPDATE', [$counselorId]);
        return Database::fetch('SELECT * FROM bookings WHERE id=? FOR UPDATE', [$bookingId]);
    }

    private const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['rescheduled', 'completed', 'cancelled'],
        'rescheduled' => ['rescheduled', 'completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function startTs(array $booking): ?int
    {
        $date = trim((string)($booking['prefer_date'] ?? ''));
        if ($date === '') return null;
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) return null;
        $slot = trim((string)($booking['prefer_slot'] ?? ''));
        $time = preg_match('/^([01]\d|2[0-3]):([0-5]\d)/', $slot, $m) ? $m[1] . ':' . $m[2] : '00:00';
        $ts = strtotime($date . ' ' . $time);
        return $ts === false ? null : $ts;
    }

    public static function cancellationHours(array $booking): int
    {
        $snapshot = json_decode((string)($booking['rule_snapshot'] ?? ''), true);
        $hours = (int)($snapshot['rules']['cancel_hours'] ?? setting('booking.cancel_hours', '24'));
        return max(0, min(720, $hours));
    }

    public static function cancellationBlockReason(array $booking, ?int $now = null): ?string
    {
        if (!in_array((string)($booking['status'] ?? ''), ['pending', 'confirmed', 'rescheduled'], true)) {
            return '当前状态不可取消';
        }
        $start = self::startTs($booking);
        $now = $now ?? time();
        $hours = self::cancellationHours($booking);
        if ($start !== null && $hours > 0 && $start - $now < $hours * 3600) {
            return "距咨询开始不足 {$hours} 小时，请直接联系机构取消";
        }
        return null;
    }

    public static function snapshot(array $booking): array
    {
        return [
            'version' => 1,
            'captured_at' => date('Y-m-d H:i:s'),
            'rules' => [
                'cancel_hours' => max(0, min(720, (int)setting('booking.cancel_hours', '24'))),
                'lead_hours' => max(0, (int)setting('sched.lead_hours', '2')),
                'buffer_minutes' => max(0, (int)setting('sched.buffer_minutes', '0')),
                'max_per_day' => max(0, (int)setting('sched.max_per_day', '0')),
                'timezone' => date_default_timezone_get(),
            ],
            'slot' => [
                'counselor_id' => (int)($booking['counselor_id'] ?? 0) ?: null,
                'service_id' => (int)($booking['service_id'] ?? 0) ?: null,
                'date' => (string)($booking['prefer_date'] ?? '') ?: null,
                'label' => (string)($booking['prefer_slot'] ?? '') ?: null,
                'method' => (string)($booking['method'] ?? '') ?: null,
            ],
            'pricing' => [
                'amount_cents' => isset($booking['amount_cents']) ? (int)$booking['amount_cents'] : null,
                'pay_status' => (string)($booking['pay_status'] ?? 'unpaid'),
            ],
            'channel' => (string)($booking['source'] ?? 'web') ?: 'web',
        ];
    }

    public static function ensureSnapshot(int $bookingId): void
    {
        Database::run('UPDATE bookings SET rule_snapshot=? WHERE id=? AND rule_snapshot IS NULL', [
            json_encode(self::snapshot(Database::fetch('SELECT * FROM bookings WHERE id=?', [$bookingId]) ?: []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $bookingId,
        ]);
    }

    /** @return array{0:bool,1:string,2:?array,3:bool} */
    public static function transition(int $bookingId, string $to, int $actorId = 0, string $actorName = '系统', string $note = '', bool $enforceCancelHours = false, ?callable $afterUpdate = null, bool $fromRefund = false): array
    {
        if (!in_array($to, self::STATUSES, true)) return [false, '状态不合法', null, false];
        $note = mb_substr(trim($note), 0, 500);
        $result = Database::transaction(function () use ($bookingId, $to, $actorId, $actorName, $note, $enforceCancelHours, $afterUpdate, $fromRefund): array {
            $booking = self::lockBooking($bookingId);
            if (!$booking) return [false, '预约不存在', null, false];
            $from = (string)$booking['status'];
            if ($from === $to) return [true, '状态未变化', $booking, false];
            if (!self::canTransition($from, $to)) return [false, "预约不能从 {$from} 变更为 {$to}", $booking, false];
            $payStatus = (string)($booking['pay_status'] ?? '');
            if ($to === 'confirmed' && $payStatus !== 'paid') {
                return [false, '预约必须在线支付成功后才能确认', $booking, false];
            }
            if ((string)($booking['source'] ?? '') === 'slot' && in_array($to, ['rescheduled', 'completed'], true) && $payStatus !== 'paid') {
                return [false, '预约必须在线支付成功后才能变更或完成', $booking, false];
            }
            if ($to === 'cancelled' && (string)($booking['source'] ?? '') === 'slot'
                && !$fromRefund && in_array($payStatus, ['paid', 'refunding'], true)) {
                return [false, '已支付预约须先完成全额退款，不能直接取消', $booking, false];
            }
            if ($to === 'cancelled' && $enforceCancelHours) {
                $reason = self::cancellationBlockReason($booking);
                if ($reason !== null) return [false, $reason, $booking, false];
            }
            if ($booking['rule_snapshot'] === null) {
                Database::update('bookings', ['rule_snapshot' => json_encode(self::snapshot($booking), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], 'id=?', [$bookingId]);
            }
            $changed = Database::run(
                'UPDATE bookings SET status=?, admin_note=?, updated_at=? WHERE id=? AND status=?',
                [$to, $note !== '' ? $note : $booking['admin_note'], date('Y-m-d H:i:s'), $bookingId, $from]
            );
            if ($changed->rowCount() !== 1) return [false, '预约状态已变化，请刷新后重试', $booking, false];
            if ($afterUpdate !== null) $afterUpdate($booking);
            if ($to === 'cancelled') {
                BookingWeeklyPromo::release($bookingId);
                Database::update('bookings', ['hold_expires_at' => null], 'id=?', [$bookingId]);
            }
            Database::insert('booking_status_events', [
                'booking_id' => $bookingId,
                'from_status' => $from,
                'to_status' => $to,
                'event_type' => 'status_change',
                'actor_id' => $actorId > 0 ? $actorId : null,
                'actor_name' => mb_substr($actorName !== '' ? $actorName : '系统', 0, 80),
                'note' => $note !== '' ? $note : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if ($to === 'completed') PostSessionService::onCompleted($bookingId);
            $booking['status'] = $to;
            if ($note !== '') $booking['admin_note'] = $note;
            return [true, '预约状态已更新', $booking, true];
        });
        return $result;
    }

    /** @return array{0:bool,1:string,2:?array,3:bool} */
    public static function confirmPaid(int $bookingId, ?callable $beforeUpdate = null): array
    {
        return Database::transaction(function () use ($bookingId, $beforeUpdate): array {
            $booking = self::lockBooking($bookingId);
            if (!$booking) return [false, '预约不存在', null, false];
            if (!in_array((string)$booking['status'], ['pending', 'confirmed', 'rescheduled', 'completed'], true)) {
                return [false, '预约已关闭或已取消，不能按支付成功处理', $booking, false];
            }
            if ((string)$booking['pay_status'] === 'paid') return [true, '已支付', $booking, false];
            if ((string)$booking['source'] !== 'slot' || (string)$booking['status'] !== 'pending' || (string)$booking['pay_status'] !== 'unpaid') {
                return [false, '预约当前状态不能自动确认', $booking, false];
            }
            if ($beforeUpdate === null) return [false, '缺少支付订单入账校验，不能确认预约', $booking, false];
            $snapshot = json_decode((string)($booking['price_snapshot'] ?? ''), true);
            $quoted = (int)($snapshot['amount_cents'] ?? 0);
            if ($quoted <= 0 || $quoted !== (int)($booking['amount_cents'] ?? 0)) {
                return [false, '预约价格快照不完整，已停止自动确认', $booking, false];
            }
            if ($booking['rule_snapshot'] === null) {
                Database::update('bookings', ['rule_snapshot' => json_encode(self::snapshot($booking), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], 'id=?', [$bookingId]);
            }
            if ($beforeUpdate !== null && !$beforeUpdate($booking)) {
                return [false, '支付订单状态已变化，请刷新后重试', $booking, false];
            }
            [$promoOk, $promoMessage] = BookingWeeklyPromo::consume($bookingId);
            if (!$promoOk) return [false, $promoMessage, $booking, false];
            $changed = Database::run(
                "UPDATE bookings SET pay_status='paid', status='confirmed', hold_expires_at=NULL, updated_at=? WHERE id=? AND source='slot' AND status='pending' AND pay_status='unpaid'",
                [date('Y-m-d H:i:s'), $bookingId]
            );
            if ($changed->rowCount() !== 1) return [false, '预约状态已变化，请刷新后重试', $booking, false];
            Database::insert('booking_status_events', [
                'booking_id' => $bookingId, 'from_status' => 'pending', 'to_status' => 'confirmed',
                'event_type' => 'payment_confirmation', 'actor_id' => null, 'actor_name' => '支付系统',
                'note' => '在线支付到账后自动确认', 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $booking['pay_status'] = 'paid';
            $booking['status'] = 'confirmed';
            $booking['hold_expires_at'] = null;
            return [true, '支付已入账并确认预约', $booking, true];
        });
    }

    public static function isUnpaidExpired(array $booking, ?int $now = null): bool
    {
        if ((string)($booking['source'] ?? '') !== 'slot'
            || (string)($booking['status'] ?? '') !== 'pending'
            || (string)($booking['pay_status'] ?? '') !== 'unpaid') return false;
        $deadline = trim((string)($booking['hold_expires_at'] ?? ''));
        if ($deadline === '') {
            $created = trim((string)($booking['created_at'] ?? ''));
            if ($created === '') return false;
            $deadline = date('Y-m-d H:i:s', strtotime($created) + self::HOLD_MINUTES * 60);
        }
        $ts = strtotime($deadline);
        return $ts !== false && $ts <= ($now ?? time());
    }

    /** @return array{0:bool,1:string,2:?array,3:bool} */
    public static function closeExpiredUnpaid(int $bookingId, string $reason, int $actorId = 0, string $actorName = '系统', ?callable $paymentGuard = null): array
    {
        try {
            return Database::transaction(function () use ($bookingId, $reason, $actorId, $actorName, $paymentGuard): array {
                $booking = self::lockBooking($bookingId);
                if (!$booking) return [false, '预约不存在', null, false];
                if (!self::isUnpaidExpired($booking)) return [false, '仅已到期的未支付预约可关闭', $booking, false];
                $activeOrders = (int)(Database::value('SELECT COUNT(*) FROM wechat_pay_orders WHERE booking_id=? AND status<>"closed"', [$bookingId]) ?? 0);
                if ($activeOrders > 0 && $paymentGuard === null) {
                    return [false, '存在未关闭支付订单，须先核查微信支付结果', $booking, false];
                }
                if ($paymentGuard !== null && !$paymentGuard($booking)) {
                    return [false, '支付结果尚未确认，已保留预约占位', $booking, false];
                }
                return self::transition($bookingId, 'cancelled', $actorId, $actorName, $reason);
            });
        } catch (\RuntimeException $e) {
            return [false, $e->getMessage(), null, false];
        }
    }

    public static function expireUnpaidWithoutActiveOrders(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $rows = Database::fetchAll(
            "SELECT id FROM bookings WHERE source='slot' AND status='pending' AND pay_status='unpaid'
             AND COALESCE(hold_expires_at, DATE_ADD(created_at, INTERVAL 15 MINUTE))<=NOW()
             ORDER BY COALESCE(hold_expires_at, created_at) LIMIT ?", [$limit]
        );
        $closed = 0; $skipped = 0;
        foreach ($rows as $row) {
            $r = self::closeExpiredUnpaid((int)$row['id'], '未支付占位已到期，系统自动关闭');
            if ($r[0] && $r[3]) $closed++; else $skipped++;
        }
        return ['checked' => count($rows), 'closed' => $closed, 'skipped' => $skipped];
    }

    public static function closeUnpaid(int $bookingId, string $reason, ?callable $closeOrders = null): array
    {
        try {
            return Database::transaction(function () use ($bookingId, $reason, $closeOrders): array {
                $booking = self::lockBooking($bookingId);
                if (!$booking) return [false, '预约不存在', null, false];
                if ((string)$booking['pay_status'] === 'paid') return [false, '预约已支付，不能按未支付关单', $booking, false];
                if (!in_array((string)$booking['status'], ['pending', 'cancelled'], true)) return [false, '当前预约状态不能关单', $booking, false];
                if ((string)$booking['status'] === 'pending') {
                    $result = self::transition($bookingId, 'cancelled', 0, '支付系统', $reason);
                    if (!$result[0]) return $result;
                    $booking = $result[2];
                }
                if ($closeOrders !== null && !$closeOrders($booking)) throw new \RuntimeException('支付订单关闭失败，预约已回滚保留');
                BookingWeeklyPromo::release($bookingId);
                return [true, '未支付预约已关闭并释放时段', $booking, true];
            });
        } catch (\RuntimeException $e) {
            return [false, $e->getMessage(), null, false];
        }
    }

    public static function refundApplied(int $bookingId, int $refundCents, ?callable $beforeUpdate = null): array
    {
        return Database::transaction(function () use ($bookingId, $refundCents, $beforeUpdate): array {
            $booking = self::lockBooking($bookingId);
            if (!$booking) return [false, '预约不存在', null, false];
            if ((string)$booking['pay_status'] !== 'paid' && (string)$booking['pay_status'] !== 'refunding') {
                return [false, '预约未支付或已全额退款，不能重复记退款', $booking, false];
            }
            $paid = (int)($booking['amount_cents'] ?? 0);
            $refunded = (int)(Database::value('SELECT COALESCE(SUM(amount_cents),0) FROM wechat_refund_orders WHERE booking_id=? AND status="success"', [$bookingId]) ?? 0);
            if ($refundCents <= 0 || $refunded + $refundCents > $paid) return [false, '退款金额超出已支付金额', $booking, false];
            if ($beforeUpdate !== null && !$beforeUpdate($booking)) return [false, '退款单状态已变化，请刷新后重试', $booking, false];
            $full = $refunded + $refundCents === $paid;
            if ($full) {
                if (in_array((string)$booking['status'], ['pending', 'confirmed', 'rescheduled'], true)) {
                    $result = self::transition($bookingId, 'cancelled', 0, '微信退款', '微信全额退款到账', false, null, true);
                    if (!$result[0]) return $result;
                    $booking = $result[2];
                }
                Database::update('bookings', ['pay_status' => 'refunded', 'hold_expires_at' => null], 'id=?', [$bookingId]);
                $booking['pay_status'] = 'refunded';
            } else {
                Database::update('bookings', ['pay_status' => 'refunding'], 'id=?', [$bookingId]);
                $booking['pay_status'] = 'refunding';
            }
            BookingWeeklyPromo::release($bookingId);
            return [true, $full ? '全额退款已入账，预约已取消' : '部分退款已入账，预约仍保留', $booking, true];
        });
    }
}
