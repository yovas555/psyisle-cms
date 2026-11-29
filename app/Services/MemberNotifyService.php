<?php
declare(strict_types=1);

namespace app\Services;

use app\Core\Database;
use app\Core\Hook;
use app\Core\Logger;
use app\Core\Mailer;

/**
 * 会员通知总线（v2.9.0，v2.17.0 通道定位与短信兜底重构）
 *
 * 定位（2026-11-19 用户拍板）：
 *  - **站内信**：事实台账，恒发，全部事件落一条（会员中心可查、可标记已读）；
 *  - **微信服务号**：会员信息推送的主力通道（wxhub 中台 / wechat-login 直连）；
 *  - **邮件**：定位收敛——网站敏感信息与系统信息送管理员邮箱（NotifyService/mail-notify 负责）；
 *    会员侧邮件只用于：帐号密码重置、预约成功、咨询开始前提醒（MAIL_EVENTS 矩阵）；
 *  - **短信**：兜底通道——微信与邮件推送后**至少 30 分钟未被查阅**才补发（notify_escalations 台账 +
 *    Cron 每分钟 sweep）；时间敏感事件（session_starting/session_room_open）例外直发。
 *
 * 事件清单（与中台事件名对齐）：booking_new / booking_confirm / booking_cancel / booking_reschedule /
 * booking_remind / order_created / order_paid / order_confirmed / ledger_change / assess_report。
 */
class MemberNotifyService
{
    /** 事件中文名（台账与邮件标题用） */
    public const EVENTS = [
        'booking_new' => '预约已提交',
        'booking_confirm' => '预约已确认',
        'booking_cancel' => '预约已取消',
        'booking_reschedule' => '预约改期申请',
        'booking_completed' => '咨询已完成',
        'booking_refund' => '咨询退款',
        'booking_remind' => '咨询提醒',
        'order_created' => '咨询套餐下单成功',
        'order_paid' => '支付成功',
        'order_confirmed' => '套餐开通成功',
        'ledger_change' => '咨询套餐变动',
        'assess_report' => '测评报告',
        'session_starting' => '咨询即将开始',
        'session_room_open' => '咨询室已开启',
    ];
    /**
     * 事件 → 是否发邮件（v2.17.0 定位收敛）：会员侧邮件只用于
     * 预约成功（confirm）、咨询开始前提醒（remind/session_starting/room_open）；
     * 密码重置邮件在 MemberService 独立发送，不属事件矩阵；
     * 管理员系统/敏感信息邮件走 NotifyService（mail-notify），不经本服务。
     */
    public const MAIL_EVENTS = [
        'booking_confirm' => true,
        'booking_cancel' => false,    // 取消/改期走微信+站内，邮件不发（减少噪音）
        'booking_reschedule' => false,
        'booking_completed' => false,
        'booking_remind' => true,
        'session_starting' => true,
        'session_room_open' => true,
    ];

    /**
     * 事件 → 短信通道语义（v2.17.0 短信兜底制）：
     *  - instant：时间敏感，推送即发短信（咨询开始/进房类，等不了 30 分钟）；
     *  - fallback：站内+微信+邮件先推，30 分钟无查阅回执由 Cron sweep 补发短信；
     *  - 其余事件不发短信。
     */
    // v2.20.1 用户拍板：咨询开始类提醒只保留「开始前 2 小时」一条短信（Cron sessionReminders），
    // session_starting/session_room_open 不再即时短信（微信推送+站内信足够）
    public const INSTANT_SMS_EVENTS = [];
    public const FALLBACK_SMS_EVENTS = [
        'booking_confirm',
        'booking_cancel',
        'booking_reschedule',
        'booking_completed',
        'booking_remind',
        'order_paid',
        'ledger_change',
    ];
    /** 兼容旧引用：任意会发短信的事件（即时+兜底） */
    public const SMS_EVENTS = [
        'booking_confirm' => 'fallback',
        'booking_cancel' => 'fallback',
        'booking_reschedule' => 'fallback',
        'booking_completed' => 'fallback',
        'booking_remind' => 'fallback',
        'order_paid' => 'fallback',
        'ledger_change' => 'fallback',
        'session_starting' => 'instant',
        'session_room_open' => 'instant',
    ];

    /** 按手机号找会员 id（通知集成用）；找不到返回 0 */
    public static function memberIdByPhone(string $phone): int
    {
        if (!preg_match('/^1[3-9]\d{9}$/', trim($phone))) return 0;
        try {
            return (int)(Database::value('SELECT id FROM members WHERE phone=? AND status="active"', [trim($phone)]) ?: 0);
        } catch (\Throwable $t) {
            return 0;
        }
    }

    /** 会员通知总入口
     * @param int $memberId
     * @param string $event 事件名（见 EVENTS）
     * @param array $data 字段：title(必传)、lines[][k,v]（键值对）、url、note、inapp_url、ref_type/ref_id
     */
    public static function push(int $memberId, string $event, array $data = []): void
    {
        try {
            self::ensureEscalationTable();
            $m = Database::fetch('SELECT * FROM members WHERE id=?', [$memberId]);
            if (!$m || ($m['status'] ?? '') !== 'active') return;
            $title = (string)($data['title'] ?? (self::EVENTS[$event] ?? $event));
            $prefs = MemberService::notifyPrefs($memberId);
            $smsMode = self::SMS_EVENTS[$event] ?? null;   // instant | fallback | null

            // 0. 站内信（事实台账，恒发；拿 id 供查阅回执关联）
            $inappId = self::inApp($memberId, $event, $title, $data);

            // 0.5 兜底台账（v2.17.0：fallback 事件登记，30 分钟无查阅 → Cron sweep 补短信）
            $escToken = null; $escId = 0;
            if ($smsMode === 'fallback') {
                $esc = self::registerEscalation((int)$m['id'], $event, $data, $inappId);
                $escToken = $esc['token'] ?? null;
                $escId = (int)($esc['id'] ?? 0);
            }
            $clickUrl = $escToken !== null ? rtrim(base_url(), '/') . '/n/' . $escToken : '';
            // v2.20.3：未支付预约的推送直达支付页（微信内点开=JSAPI 支付，合规；小程序内不支付）
            if ($clickUrl === '' && trim((string)($data['pay_url'] ?? '')) !== '') {
                $clickUrl = (string)$data['pay_url'];
            }

            // 1. 微信通道（插件 Hook：wxhub 中台 / wechat-login 直连 响应并返回 true；click_url 供模板消息跳转采集查阅回执）
            $wechatOk = false;
            if ($prefs['wechat']) {
                $ctx = Hook::fire('member.notify.wechat', [
                    'member' => $m, 'event' => $event, 'title' => $title,
                    'data' => $data, 'sent' => false, 'skip' => '', 'click_url' => $clickUrl,
                ]);
                if ((bool)($ctx['sent'] ?? false)) {
                    self::log((int)$m['id'], $event, 'wechat', 'ok', null, $title);
                    $wechatOk = true;
                } elseif (($ctx['skip'] ?? '') !== '') {
                    self::log((int)$m['id'], $event, 'wechat', 'skipped', str_take((string)$ctx['skip'], 110, ''), $title);
                }
            } else {
                self::log((int)$m['id'], $event, 'wechat', 'skipped', '会员偏好已关闭微信通知', $title);
            }

            // 2. 邮件通道（v2.17.0：MAIL_EVENTS 矩阵 + 偏好 + 有邮箱；CTA 走中转短链采集查阅回执）
            $mailOk = false;
            if (self::MAIL_EVENTS[$event] ?? false) {
                if ($prefs['mail']) {
                    $email = (string)($m['email'] ?? '');
                    if ($email === '') {
                        self::log((int)$m['id'], $event, 'mail', 'skipped', '会员未绑定邮箱', $title);
                    } else {
                        if ($clickUrl !== '') { $data['cta_url'] = $clickUrl; }
                        $ok = self::sendMail($email, $m, $title, $data, $event);
                        self::log((int)$m['id'], $event, 'mail', $ok ? 'ok' : 'fail', $ok ? null : 'SMTP 发送失败', $title);
                        $mailOk = $ok;
                    }
                } else {
                    self::log((int)$m['id'], $event, 'mail', 'skipped', '会员偏好已关闭邮件通知', $title);
                }
            }

            // 3. 短信通道：instant 直发；fallback 已登记台账等 sweep；其余不发
            if ($smsMode === 'instant') {
                if (($prefs['sms'] ?? false) && ($m['phone'] ?? '') !== '' && class_exists(\plugins\smsnotify\Plugin::class) && (bool)setting('sms.enabled', '0')) {
                    $site = (string)setting('site.name', '');
                    $label = self::EVENTS[$event] ?? '通知';
                    $ok = \plugins\smsnotify\Plugin::sendMemberSms((string)$m['phone'],
                        ['store' => str_take($site, 12, ''), 'event' => str_take($label . '：' . $title, 20, ''), 'time' => date('m-d H:i')]);
                    self::log((int)$m['id'], $event, 'sms', $ok ? 'ok' : 'fail', $ok ? null : '阿里云发送失败（看 sms-notify 日志）', $title);
                } else {
                    self::log((int)$m['id'], $event, 'sms', 'skipped', '短信通道未启用或偏好关闭', $title);
                }
            } elseif ($smsMode === 'fallback') {
                self::log((int)$m['id'], $event, 'sms', 'skipped', '短信兜底待触发（30 分钟无查阅后补发）', $title);
            } else {
                self::log((int)$m['id'], $event, 'sms', 'skipped', '事件不发短信', $title);
            }

            // 0.6 回填兜底台账：微信/邮件触达结果
            if ($escId > 0) {
                try {
                    Database::run('UPDATE notify_escalations SET wechat_ok=?, mail_ok=? WHERE id=?',
                        [$wechatOk ? 1 : 0, $mailOk ? 1 : 0, $escId]);
                } catch (\Throwable $t) {
                    Logger::error('member-notify', 'escalation update: ' . $t->getMessage());
                }
            }
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'push failed: ' . $t->getMessage(), ['event' => $event, 'member' => $memberId]);
        }
    }

    /** 会员站内信（member_notifications）：url 为站内跳转路径；返回插入 id（0=失败） */
    private static function inApp(int $memberId, string $event, string $title, array $data): int
    {
        try {
            $kind = str_starts_with($event, 'booking') ? 'booking'
                : (str_starts_with($event, 'order') || str_starts_with($event, 'ledger') ? 'order'
                : (str_starts_with($event, 'assess') ? 'assess' : 'system'));
            $ref = (array)($data['ref'] ?? []);
            return (int)Database::insert('member_notifications', [
                'member_id' => $memberId, 'kind' => $kind, 'title' => str_take($title, 119, ''),
                'body' => str_take((string)($data['body'] ?? json_encode($data['lines'] ?? [], JSON_UNESCAPED_UNICODE)), 499, ''),
                'url' => (string)($data['inapp_url'] ?? '/member'),
                'ref_type' => (string)($data['ref_type'] ?? ($ref['type'] ?? '')) ?: null,
                'ref_id' => (string)($data['ref_id'] ?? ($ref['id'] ?? '')) ?: null,
                'is_read' => 0, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'inApp failed: ' . $t->getMessage());
            return 0;
        }
    }

    // ==================== 短信兜底（v2.17.0） ====================

    /** 兜底台账建表（CREATE TABLE IF NOT EXISTS 幂等，老库升级安全） */
    public static function ensureEscalationTable(): void
    {
        try {
            $n = (int)Database::value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='notify_escalations'", []);
            if ($n === 0) {
                Database::run("CREATE TABLE IF NOT EXISTS notify_escalations (
                    id int unsigned NOT NULL AUTO_INCREMENT,
                    member_id int unsigned NOT NULL,
                    event varchar(30) NOT NULL,
                    ref_type varchar(20) NULL,
                    ref_id varchar(20) NULL,
                    inapp_id int unsigned NULL,
                    click_token char(16) NOT NULL,
                    wechat_ok tinyint(1) NOT NULL DEFAULT 0,
                    mail_ok tinyint(1) NOT NULL DEFAULT 0,
                    read_at datetime NULL,
                    sms_at datetime NULL,
                    admin_notified_at datetime NULL,
                    closed_at datetime NULL,
                    close_reason varchar(30) NULL,
                    closed_by int unsigned NULL,
                    closed_by_name varchar(80) NULL,
                    close_note varchar(255) NULL,
                    created_at datetime NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uk_token (click_token),
                    KEY k_member (member_id, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            // v2.20.1 幂等迁移：存量表补 admin_notified_at（兜底改管理员人工补发制的台账标记）
            $hasAn = (int)Database::value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='notify_escalations' AND COLUMN_NAME='admin_notified_at'");
            if (!$hasAn) Database::run("ALTER TABLE notify_escalations ADD COLUMN admin_notified_at datetime NULL AFTER sms_at");
            $columns = [
                'closed_at' => 'datetime NULL AFTER admin_notified_at',
                'close_reason' => 'varchar(30) NULL AFTER closed_at',
                'closed_by' => 'int unsigned NULL AFTER close_reason',
                'closed_by_name' => 'varchar(80) NULL AFTER closed_by',
                'close_note' => 'varchar(255) NULL AFTER closed_by_name',
            ];
            foreach ($columns as $name => $definition) {
                $has = (int)Database::value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='notify_escalations' AND COLUMN_NAME=?", [$name]);
                if (!$has) Database::run("ALTER TABLE notify_escalations ADD COLUMN $name $definition");
            }
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'ensure escalation table: ' . $t->getMessage());
        }
    }

    /** 登记兜底台账：返回 ['id'=>…, 'token'=>…] */
    private static function registerEscalation(int $memberId, string $event, array $data, int $inappId): array
    {
        $token = bin2hex(random_bytes(4)); // v2.20.2：8 位（短信 link_param 变量 ≤8 字符要求；存量 16 位仍可点击）
        try {
            $id = (int)Database::insert('notify_escalations', [
                'member_id' => $memberId, 'event' => $event,
                'ref_type' => (string)($data['ref_type'] ?? '') ?: null,
                'ref_id' => (string)($data['ref_id'] ?? '') ?: null,
                'inapp_id' => $inappId > 0 ? $inappId : null,
                'click_token' => $token,
                'wechat_ok' => 0, 'mail_ok' => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            return ['id' => $id, 'token' => $token];
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'escalation insert: ' . $t->getMessage());
            return ['id' => 0, 'token' => null];
        }
    }

    /** 查阅回执：站内信已读（markRead 时按 inapp_id 关联调用） */
    public static function markEscalationReadByInapp(int $memberId, int $inappId): void
    {
        try {
            if ($inappId > 0) {
                Database::run('UPDATE notify_escalations SET read_at=COALESCE(read_at,NOW()) WHERE member_id=? AND inapp_id=? AND read_at IS NULL', [$memberId, $inappId]);
            }
        } catch (\Throwable $t) { /* 台账缺失静默 */ }
    }

    /** 查阅回执：短链点击（/n/{token} 调用）；返回跳转目标 */
    public static function markEscalationClick(string $token): ?string
    {
        try {
            $row = Database::fetch('SELECT * FROM notify_escalations WHERE click_token=?', [$token]);
            if (!$row) return null;
            Database::run('UPDATE notify_escalations SET read_at=COALESCE(read_at,NOW()) WHERE id=?', [(int)$row['id']]);
            $target = Database::value('SELECT url FROM member_notifications WHERE id=?', [(int)($row['inapp_id'] ?? 0)]);
            return (string)($target ?: '/member');
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'escalation click: ' . $t->getMessage());
            return null;
        }
    }

    /** 关联预约已取消、完成或到咨询开始时间后，兜底提醒不再需要人工补发。 */
    public static function escalationExpiredForBooking(array $booking): ?string
    {
        $status = (string)($booking['status'] ?? '');
        if (in_array($status, ['cancelled', 'completed'], true)) return 'booking_' . $status;
        if ($status !== 'confirmed') return null;
        $date = trim((string)($booking['prefer_date'] ?? ''));
        $slot = trim((string)($booking['prefer_slot'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}/', $slot)) return null;
        $start = strtotime($date . ' ' . substr($slot, 0, 5));
        return $start !== false && $start <= time() ? 'booking_started' : null;
    }

    /** 自动关闭与已失效预约关联的未查阅兜底，返回关闭条数。 */
    public static function closeStaleEscalations(int $limit = 200): int
    {
        self::ensureEscalationTable();
        $limit = max(1, min(1000, $limit));
        $closed = 0;
        try {
            $rows = Database::fetchAll(
                "SELECT e.*, b.status AS status, b.prefer_date, b.prefer_slot
                 FROM notify_escalations e JOIN bookings b ON b.code=e.ref_id
                 WHERE e.ref_type='booking' AND e.closed_at IS NULL
                   AND (b.status IN ('cancelled','completed')
                     OR (b.status='confirmed' AND STR_TO_DATE(CONCAT(b.prefer_date,' ',LEFT(b.prefer_slot,5)), '%Y-%m-%d %H:%i')<=NOW()))
                 ORDER BY e.id DESC LIMIT ?", [$limit]);
            foreach ($rows as $row) {
                $reason = self::escalationExpiredForBooking($row);
                if ($reason === null) continue;
                $changed = Database::run(
                    'UPDATE notify_escalations SET closed_at=?, close_reason=?, closed_by=?, closed_by_name=?, close_note=? WHERE id=? AND closed_at IS NULL',
                    [date('Y-m-d H:i:s'), $reason, 0, '系统', '关联预约已取消、完成或咨询已开始，自动停止短信兜底', (int)$row['id']]
                );
                if ($changed > 0) {
                    $closed++;
                    self::log((int)$row['member_id'], (string)$row['event'], 'escalate', 'closed', $reason, '兜底提醒自动关闭');
                }
            }
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'close stale escalations: ' . $t->getMessage());
        }
        return $closed;
    }

    /** 人工关闭或登记电话沟通过；返回 [ok, message, escalation]。 */
    public static function closeEscalationManually(int $escalationId, string $reason, int $actorId, string $actorName, string $note = ''): array
    {
        self::ensureEscalationTable();
        if (!in_array($reason, ['manual', 'phone_handled'], true)) return [false, '不支持的办结方式', null];
        if ($escalationId <= 0 || $actorId <= 0) return [false, '办结人信息无效', null];
        $e = Database::fetch('SELECT * FROM notify_escalations WHERE id=?', [$escalationId]);
        if (!$e) return [false, '台账记录不存在', null];
        if (!empty($e['closed_at'])) return [false, '该兜底提醒已关闭', $e];
        $changed = Database::run(
            'UPDATE notify_escalations SET closed_at=?, close_reason=?, closed_by=?, closed_by_name=?, close_note=? WHERE id=? AND closed_at IS NULL',
            [date('Y-m-d H:i:s'), $reason, $actorId, str_take($actorName, 80, ''), str_take(trim($note), 255, ''), $escalationId]
        );
        if ($changed < 1) return [false, '该兜底提醒状态已变化，请刷新后重试', $e];
        $e = Database::fetch('SELECT * FROM notify_escalations WHERE id=?', [$escalationId]) ?: $e;
        self::log((int)$e['member_id'], (string)$e['event'], 'escalate', 'closed', $reason, $reason === 'phone_handled' ? '管理员登记电话沟通过' : '管理员手动关闭');
        return [true, $reason === 'phone_handled' ? '已登记电话沟通过' : '已手动关闭', $e];
    }

    /**
     * Cron 每分钟 sweep：推送满 30 分钟仍未查阅 → 补发短信兜底（一次性，sms_at 防重）。
     * 口径（用户拍板 2026-11-19）：「微信和邮件推送都未被查阅（至少半小时）后的补充推送」；
     * read_at 任一信号（站内信已读 / 微信模板链接点击 / 邮件链接点击）即视为已查阅。
     */
    /**
     * v2.20.1 兜底规则（用户拍板修订）：30 分钟未查阅**不再自动发会员短信**，
     * 改为站内信+邮件提醒管理员，由管理员在后台通知中心手动点击「补发短信」。
     * admin_notified_at 幂等（每位会员每轮只提醒一次管理员）；会员查阅（read_at）后自动关闭。
     */
    public static function sweepEscalations(): int
    {
        self::ensureEscalationTable();
        self::closeStaleEscalations();
        $notified = 0;
        try {
            $rows = Database::fetchAll(
                "SELECT e.id, e.member_id, e.event, e.ref_type, e.ref_id, e.click_token, m.name AS m_name, m.phone AS m_phone
                 FROM notify_escalations e
                 JOIN members m ON m.id=e.member_id AND m.status='active'
                 WHERE e.admin_notified_at IS NULL AND e.sms_at IS NULL AND e.read_at IS NULL AND e.closed_at IS NULL
                   AND e.created_at <= NOW() - INTERVAL 30 MINUTE LIMIT 30");
            foreach ($rows as $e) {
                $label = self::EVENTS[(string)$e['event']] ?? '通知';
                \app\Services\NotifyService::push('member_escalation', '会员通知 30 分钟未查阅（可补发短信）',
                    '会员 ' . \app\Services\MemberService::maskPhone((string)$e['m_phone']) . '（' . (string)$e['m_name'] . '）的「' . $label . '」通知 30 分钟未查阅。'
                    . '请到 通知中心→未查阅兜底 手动补发短信（短信含查阅链接，点击即回执）。',
                    ['type' => 'escalation', 'id' => (string)$e['id']]);
                Database::run('UPDATE notify_escalations SET admin_notified_at=NOW() WHERE id=?', [(int)$e['id']]);
                self::log((int)$e['member_id'], (string)$e['event'], 'escalate', 'notified', null, $label . '（30 分钟未查阅，已提醒管理员人工补发）');
                $notified++;
            }
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'sweep: ' . $t->getMessage());
        }
        return $notified;
    }

    /**
     * 管理员手动补发兜底短信（后台通知中心「未查阅兜底」区块按钮）。
     * 短信内容带 /n/{click_token} 查阅短链：会员点击即回执（read_at 置位，短信不再补发）。
     * 返回 [ok, msg]。 sms.enabled 未配置时返回失败指引。
     */
    public static function resendEscalationSms(int $escalationId): array
    {
        self::ensureEscalationTable();
        $e = Database::fetch(
            'SELECT e.*, m.phone AS m_phone FROM notify_escalations e JOIN members m ON m.id=e.member_id AND m.status=\'active\' WHERE e.id=?',
            [$escalationId]);
        if (!$e) return [false, '台账记录不存在'];
        if (!empty($e['closed_at'])) return [false, '该兜底提醒已关闭，无需补发'];
        if ((string)($e['read_at'] ?? '') !== '') return [false, '该会员已查阅此通知，无需补发'];
        if ((string)($e['sms_at'] ?? '') !== '') return [false, '该条短信已补发过（避免重复打扰）'];
        if (($e['ref_type'] ?? '') === 'booking') {
            $booking = Database::fetch('SELECT * FROM bookings WHERE code=?', [(string)$e['ref_id']]);
            $expired = $booking ? self::escalationExpiredForBooking($booking) : 'booking_missing';
            if ($expired !== null) {
                Database::run(
                    'UPDATE notify_escalations SET closed_at=?, close_reason=?, closed_by=?, closed_by_name=?, close_note=? WHERE id=? AND closed_at IS NULL',
                    [date('Y-m-d H:i:s'), $expired, 0, '系统', '关联预约已失效或不存在，停止补发', $escalationId]
                );
                return [false, '关联预约已失效，兜底提醒已自动关闭'];
            }
        }
        if (!class_exists(\plugins\smsnotify\Plugin::class) || !(bool)setting('sms.enabled', '0')
            || trim((string)setting('sms.template_code', '')) === '') {
            return [false, '短信通道未配置（系统设置→短信），无法补发'];
        }
        $phone = (string)$e['m_phone'];
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) return [false, '会员手机号无效'];
        $label = self::EVENTS[(string)$e['event']] ?? '通知';
        $site = (string)setting('site.name', '');
        $link = rtrim(base_url(), '/') . '/n/' . (string)$e['click_token'];
        // v2.20.2 链接模板模式（sms.template_url_enabled=1 配 SMS_512529084）：变量 notice/time2/code，域名固定在模板内
        $param = (bool)setting('sms.template_url_enabled', '0')
            ? ['notice' => str_take($label, 20, ''), 'time2' => date('m-d H:i'), 'code' => (string)$e['click_token']]
            : ['store' => str_take($site, 12, ''), 'event' => str_take($label, 20, ''), 'time' => date('m-d H:i')];
        $ok = \plugins\smsnotify\Plugin::sendMemberSms($phone, $param,
            (bool)setting('sms.template_url_enabled', '0') ? '' : $link);
        if (!$ok) {
            self::log((int)$e['member_id'], (string)$e['event'], 'sms', 'fail',
                '管理员手动补发失败', $label . '（管理员手动补发，含查阅短链）');
            return [false, '补发失败：短信通道返回异常，记录仍保留在待处理列表'];
        }
        $changed = Database::run('UPDATE notify_escalations SET sms_at=NOW() WHERE id=? AND closed_at IS NULL AND sms_at IS NULL', [$escalationId]);
        self::log((int)$e['member_id'], (string)$e['event'], 'sms', 'ok',
            $changed > 0 ? null : '发送后台账状态已变化', $label . '（管理员手动补发，含查阅短链）');
        return $changed > 0 ? [true, '补发短信成功（含查阅链接，点击即回执）'] : [false, '短信已发送，但台账状态已变化，请刷新核对'];
    }

    /** 品牌邮件（对标 VIP 站邮件口径：清晰正文+键值明细+行动链接）；CTA 优先走中转短链（查阅回执） */
    private static function sendMail(string $to, array $m, string $title, array $data, string $event): bool
    {
        $site = (string)setting('site.name', '心理咨询中心');
        $lines = (array)($data['lines'] ?? []);
        $url = (string)($data['cta_url'] ?? ($data['url'] ?? base_url() . '/member'));
        $rows = '';
        foreach ($lines as $k => $v) {
            $rows .= '<tr><td style="color:#64748b;padding:6px 14px 6px 0;white-space:nowrap">' . e((string)$k) . '</td>'
                . '<td style="padding:6px 0">' . e((string)$v) . '</td></tr>';
        }
        $html = '<div style="max-width:560px;margin:0 auto;font-family:-apple-system,PingFang SC,Microsoft YaHei,sans-serif;color:#173010">'
            . '<div style="border-bottom:2px solid #0d9488;padding:12px 0;margin-bottom:14px">'
            . '<span style="font-size:17px;font-weight:700">' . e($site) . '</span>'
            . '<span style="float:right;color:#64748b;font-size:13px">' . e(date('Y-m-d H:i')) . '</span></div>'
            . '<h2 style="font-size:17px;margin:0 0 10px">' . e($title) . '</h2>'
            . ($rows !== '' ? '<table style="width:100%;border-collapse:collapse;font-size:14px">' . $rows . '</table>' : '')
            . ((string)($data['note'] ?? '') !== '' ? '<p style="font-size:13px;color:#475569">' . e((string)$data['note']) . '</p>' : '')
            . '<p style="margin:16px 0"><a href="' . e($url) . '" style="display:inline-block;background:#0d9488;color:#fff;padding:9px 20px;border-radius:8px;text-decoration:none;font-size:14px">进入会员中心查看</a></p>'
            . '<p style="font-size:12px;color:#94a3b8;margin-top:18px">本邮件由系统自动发送，请勿直接回复。紧急情况请拨打 12356（心理援助热线）。</p>'
            . '</div>';
        try {
            $r = Mailer::send($to, '【' . $site . '】' . $title, $html);
            return (bool)($r['ok'] ?? false);
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'mail failed: ' . $t->getMessage());
            return false;
        }
    }

    private static function log(int $memberId, string $event, string $channel, string $status, ?string $reason, string $title): void
    {
        try {
            Database::insert('member_notify_log', [
                'member_id' => $memberId, 'event' => $event, 'channel' => $channel,
                'status' => $status, 'skip_reason' => $reason !== null ? str_take($reason, 110, '') : null,
                'title' => str_take($title, 90, ''), 'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $t) {
            Logger::error('member-notify', 'log failed: ' . $t->getMessage());
        }
    }

    /** 会员通知台账（后台排查） */
    public static function recent(int $limit = 50): array
    {
        try {
            return Database::fetchAll(
                'SELECT l.*, m.phone FROM member_notify_log l LEFT JOIN members m ON m.id=l.member_id
                 ORDER BY l.id DESC LIMIT ' . max(1, min(200, $limit)));
        } catch (\Throwable $t) {
            return [];
        }
    }

    /** 会员自己的通知记录（会员中心） */
    public static function myLog(int $memberId, int $limit = 20): array
    {
        try {
            return Database::fetchAll(
                'SELECT event, channel, status, skip_reason, title, created_at FROM member_notify_log
                 WHERE member_id=? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)), [$memberId]);
        } catch (\Throwable $t) {
            return [];
        }
    }
}
