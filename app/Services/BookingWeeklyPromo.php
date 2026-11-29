<?php
declare(strict_types=1);

namespace app\Services;

use app\Core\Database;
use PDOException;

final class BookingWeeklyPromo
{
    public static function weekStart(string $serviceDate): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $serviceDate)) return '';
        $date = \DateTime::createFromFormat('!Y-m-d', $serviceDate);
        if (!$date || $date->format('Y-m-d') !== $serviceDate) return '';
        $date->modify('-' . (((int)$date->format('N') - 1) % 7) . ' days');
        return $date->format('Y-m-d');
    }

    public static function claim(int $bookingId, int $memberId, string $serviceDate, string $holdExpiresAt): array
    {
        $week = self::weekStart($serviceDate);
        if ($bookingId <= 0 || $memberId <= 0 || $week === '' || $holdExpiresAt === '') {
            return [false, '引流价资格信息不完整'];
        }
        return Database::transaction(static function () use ($bookingId, $memberId, $week, $holdExpiresAt): array {
            $member = Database::fetch('SELECT id FROM members WHERE id=? AND status="active" FOR UPDATE', [$memberId]);
            if (!$member) return [false, '会员状态异常，不能使用引流价'];
            $existing = Database::fetch('SELECT * FROM member_weekly_promos WHERE member_id=? AND week_start=? FOR UPDATE', [$memberId, $week]);
            $now = date('Y-m-d H:i:s');
            if ($existing && (string)$existing['status'] === 'consumed') {
                return [false, '本周引流价已使用；退款不会退回该资格'];
            }
            if ($existing && (int)$existing['booking_id'] === $bookingId && (string)$existing['status'] === 'held') {
                return [true, '引流价资格已保留', (int)$existing['id']];
            }
            if ($existing && (string)$existing['status'] === 'held' && strtotime((string)$existing['hold_expires_at']) > strtotime($now)) {
                return [false, '本周引流价已被另一笔待支付预约保留'];
            }
            if ($existing) {
                Database::run(
                    "UPDATE member_weekly_promos SET booking_id=?, status='held', hold_expires_at=?, consumed_at=NULL, updated_at=? WHERE id=? AND status='held'",
                    [$bookingId, $holdExpiresAt, $now, (int)$existing['id']]
                );
                return [true, '引流价资格已保留', (int)$existing['id']];
            }
            try {
                $id = Database::insert('member_weekly_promos', [
                    'member_id' => $memberId, 'week_start' => $week, 'booking_id' => $bookingId,
                    'status' => 'held', 'hold_expires_at' => $holdExpiresAt,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                return [true, '引流价资格已保留', $id];
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) return [false, '本周引流价刚被其他预约占用，请刷新后重试'];
                throw $e;
            }
        });
    }

    public static function consume(int $bookingId): array
    {
        return Database::transaction(static function () use ($bookingId): array {
            $row = Database::fetch('SELECT * FROM member_weekly_promos WHERE booking_id=? FOR UPDATE', [$bookingId]);
            if (!$row) return [true, '未使用引流价'];
            if ((string)$row['status'] === 'consumed') return [true, '引流价已核销'];
            if ((string)$row['status'] !== 'held') return [false, '引流价账本状态异常'];
            Database::run(
                "UPDATE member_weekly_promos SET status='consumed', consumed_at=?, hold_expires_at=NULL, updated_at=? WHERE id=? AND status='held'",
                [date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), (int)$row['id']]
            );
            return [true, '引流价已核销'];
        });
    }

    public static function consumeAt(int $bookingId, int $memberId, string $serviceDate): array
    {
        $week = self::weekStart($serviceDate);
        $existing = Database::fetch('SELECT id, status, week_start FROM member_weekly_promos WHERE booking_id=? AND member_id=? AND week_start=?', [$bookingId, $memberId, $week]);
        if ($existing && (string)$existing['status'] === 'consumed') return [true, '该周引流价已由本预约核销'];
        [$claimed, $message] = self::claim($bookingId, $memberId, $serviceDate, BookingLifecycle::holdExpiresAt());
        if (!$claimed) return [$claimed, $message];
        $changed = Database::run(
            "UPDATE member_weekly_promos SET status='consumed', consumed_at=?, hold_expires_at=NULL, updated_at=? WHERE booking_id=? AND member_id=? AND week_start=? AND status='held'",
            [date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $bookingId, $memberId, $week]
        );
        return $changed->rowCount() === 1 ? [true, '引流价已核销'] : [false, '引流价账本状态已变化，请刷新后重试'];
    }

    public static function release(int $bookingId): void
    {
        Database::transaction(static function () use ($bookingId): void {
            $row = Database::fetch('SELECT id, status FROM member_weekly_promos WHERE booking_id=? FOR UPDATE', [$bookingId]);
            if (!$row || (string)$row['status'] !== 'held') return;
            Database::delete('member_weekly_promos', 'id=? AND status=\'held\'', [(int)$row['id']]);
        });
    }
}
