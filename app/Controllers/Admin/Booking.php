<?php
declare(strict_types=1);

namespace app\Controllers\Admin;

use app\Core\Csrf;
use app\Core\Database;
use app\Core\Request;
use app\Core\Session;
use app\Services\BookingLifecycle;
use app\Services\NotifyService;

class Booking extends Base
{
    protected string $table = 'bookings';
    protected string $permNode = 'bookings';
    protected string $title = '预约管理';
    protected string $orderBy = 'id DESC';
    protected string $baseSeg = 'bookings';
    protected array $searchFields = ['name', 'phone', 'code'];
    protected array $columns = [
        'name' => ['姓名', 'text'],
        'phone' => ['手机', 'masked_phone'],
        'svc' => ['服务', 'text'],
        'prefer_date' => ['期望时间', 'text'],
        'urgency' => ['紧急', 'yesno'],
        'status' => ['状态', 'booking_status'],
        'created_at' => ['提交时间', 'datetime'],
    ];

    /** v2.14.0：机构侧状态变更 → 会员+咨询师通知（站内/微信/短信矩阵） */
    private string $oldStatus = '';

    protected function beforeSave(array &$data, ?int $id, string $mode): void
    {
        if ($mode === 'update' && $id) {
            $this->oldStatus = (string)(Database::value('SELECT status FROM bookings WHERE id=?', [$id]) ?? '');
        }
        parent::beforeSave($data, $id, $mode);
    }

    protected function afterSave(array $data, int $id, string $mode): void
    {
        parent::afterSave($data, $id, $mode);
        $row = Database::fetch('SELECT * FROM bookings WHERE id=?', [$id]);
        if (!$row) return;
        $newStatus = (string)($row['status'] ?? '');
        if ($newStatus === $this->oldStatus || $newStatus === '') return;
        self::notifyStatusChange($row, $newStatus);
    }

    /** v2.17.0：状态变更通知统一出口——会员+咨询师双侧三通道（afterSave 与 setStatus 共用；completed 也推送） */
    private static function notifyStatusChange(array $row, string $newStatus, bool $notifyMember = true): void
    {
        if (!in_array($newStatus, ['confirmed', 'completed', 'cancelled', 'rescheduled'], true)) return;
        $statusMap = ['confirmed' => '预约已确认', 'completed' => '咨询已完成', 'cancelled' => '预约已取消', 'rescheduled' => '预约已改期'];
        $label = $statusMap[$newStatus] ?? $newStatus;
        $when = (string)($row['prefer_date'] ?? '') . ' ' . (string)($row['prefer_slot'] ?? '');
        $code = (string)($row['code'] ?? '');
        $mid = (int)($row['member_id'] ?? 0);
        if ($mid <= 0 && (string)($row['source'] ?? '') !== 'slot') {
            $mid = \app\Services\MemberNotifyService::memberIdByPhone((string)($row['phone'] ?? ''));
        }
        if ($notifyMember && $mid > 0) {
            \app\Services\MemberNotifyService::push($mid, 'booking_' . $newStatus, [
                'title' => $label . '：' . $code,
                'body' => $when . ' · ' . (string)($row['method'] ?? ''),
                'lines' => ['查询码' => $code, '时间' => $when ?: '待确认', '方式' => (string)($row['method'] ?? ''), '状态' => $label],
                'inapp_url' => '/member/bookings', 'ref_type' => 'booking', 'ref_id' => $code,
                'note' => trim((string)($row['admin_note'] ?? '')) !== '' ? '机构留言：' . str_take((string)$row['admin_note'], 80, '') : '',
                'booking' => ['id' => (int)$row['id'], 'code' => $code, 'phone' => (string)$row['phone']],
            ]);
        }
        if ((int)($row['counselor_id'] ?? 0) > 0) {
            \app\Services\CounselorNotifyService::push((int)$row['counselor_id'], 'booking_' . $newStatus, [
                'title' => $label . '：' . $code,
                'body' => $when . ' · 会员 ' . (string)($row['name'] ?? ''),
                'url' => '/admin/counselor-home/bookings', 'booking_id' => (int)$row['id'],
                'booking' => ['id' => (int)$row['id'], 'code' => $code, 'phone' => (string)($row['phone'] ?? '')],
            ]);
        }
    }

    /** v2.14.0：手动发送短信提醒（绕过自动引擎，避免推送失败时无兜底） */
    public function sendSmsNow(Request $req, array $p): void
    {
        Csrf::guard();
        $bid = (int)$p['id'];
        $b = Database::fetch('SELECT * FROM bookings WHERE id=?', [$bid]);
        if (!$b) { Session::flash('error', '预约不存在'); \app\Core\ResponseRedirect('/admin/bookings'); }
        $phones = [];
        if (preg_match('/^1[3-9]\d{9}$/', (string)$b['phone'])) $phones[] = (string)$b['phone'];
        $csl = Database::fetch('SELECT phone FROM counselors WHERE id=?', [(int)($b['counselor_id'] ?? 0)]);
        if ($csl && preg_match('/^1[3-9]\d{9}$/', (string)$csl['phone'])) $phones[] = (string)$csl['phone'];
        $sent = 0;
        if (class_exists(\plugins\smsnotify\Plugin::class) && (bool)setting('sms.enabled', '0')) {
            $site = (string)setting('site.name', '');
            foreach ($phones as $ph) {
                $ok = \plugins\smsnotify\Plugin::sendMemberSms($ph, ['store' => str_take($site, 12, ''),
                    'event' => str_take(($b['status'] === 'confirmed' ? '咨询已确认' : '预约提醒'), 20, ''), 'time' => date('m-d H:i')]);
                if ($ok) $sent++;
            }
        }
        $this->audit('Booking.sendSms', 'bookings', $bid, ['sent' => $sent]);
        Session::flash($sent > 0 ? 'success' : 'error', "短信已发送 {$sent}/" . count($phones) . " 条");
        \app\Core\ResponseRedirect('/admin/bookings');
    }

    public function index(Request $req, array $p): void
    {
        $page = max(1, (int)$req->get('page', 1));
        $kw = trim((string)$req->get('q', ''));
        $st = (string)$req->get('status', '');
        $where = '1=1';
        $params = [];
        if ($st !== '') { $where .= ' AND b.status=?'; $params[] = $st; }
        if ($kw !== '') {
            $where .= ' AND (b.name LIKE ? OR b.phone LIKE ? OR b.code=?)';
            $params = array_merge($params, ['%' . $kw . '%', '%' . $kw . '%', strtoupper($kw)]);
        }
        $size = 15;
        $offset = ($page - 1) * $size;
        $total = Database::value(
            "SELECT COUNT(*) FROM bookings b LEFT JOIN services s ON s.id=b.service_id WHERE $where",
            $params
        );
        $rows = Database::fetchAll(
            "SELECT b.*, s.name svc, c.name cname FROM bookings b
             LEFT JOIN services s ON s.id=b.service_id
             LEFT JOIN counselors c ON c.id=b.counselor_id
             WHERE $where ORDER BY b.id DESC LIMIT $size OFFSET $offset",
            $params
        );
        $this->view('booking/list', [
            'rows' => $rows, 'total' => (int)$total, 'page' => $page,
            'pages' => max(1, (int)ceil((int)$total / $size)), 'kw' => $kw, 'st' => $st,
            'title' => $this->title,
        ]);
    }

    public function edit(Request $req, array $p): void
    {
        $b = Database::fetch(
            'SELECT b.*, s.name svc, c.name cname, st.name store_name FROM bookings b
             LEFT JOIN services s ON s.id=b.service_id
             LEFT JOIN counselors c ON c.id=b.counselor_id
             LEFT JOIN stores st ON st.id=b.slot_store_id
             WHERE b.id=?', [(int)$p['id']]
        );
        if (!$b) { Session::flash('error', '预约不存在'); \app\Core\ResponseRedirect('/admin/bookings'); }
        $this->view('booking/detail', [
            'b' => $b, 'title' => '预约详情 #' . $b['id'],
            'statusEvents' => Database::fetchAll('SELECT * FROM booking_status_events WHERE booking_id=? ORDER BY id DESC LIMIT 100', [(int)$b['id']]),
            'counselors' => Database::fetchAll('SELECT id, name FROM counselors WHERE status=1 ORDER BY sort, id'),
            'paymentOrders' => Database::fetchAll('SELECT * FROM wechat_pay_orders WHERE booking_id=? ORDER BY id DESC', [(int)$b['id']]),
            'refundOrders' => Database::fetchAll('SELECT r.*, p.out_trade_no FROM wechat_refund_orders r LEFT JOIN wechat_pay_orders p ON p.id=r.pay_order_id WHERE r.booking_id=? ORDER BY r.id DESC', [(int)$b['id']]),
            'canReschedule' => (string)$b['source'] === 'slot' && (string)$b['pay_status'] === 'paid'
                && in_array((string)$b['status'], ['confirmed', 'rescheduled'], true)
                && (int)Database::value('SELECT COUNT(*) FROM wechat_refund_orders WHERE booking_id=? AND status="processing"', [(int)$b['id']]) === 0,
        ]);
    }

    public function setStatus(Request $req, array $p): void
    {
        Csrf::guard();
        $id = (int)$p['id'];
        $status = (string)$req->post('status', '');
        $note = trim((string)$req->post('admin_note', ''));
        if (!in_array($status, ['pending','confirmed','rescheduled','completed','cancelled'], true)) {
            Session::flash('error', '状态不合法'); \app\Core\ResponseRedirect('/admin/bookings/' . $id . '/edit');
        }
        $transitionResult = null;
        if ($status === 'cancelled') {
            $current = Database::fetch('SELECT source, member_id, pay_status FROM bookings WHERE id=?', [$id]);
            if ($current && (string)$current['source'] === 'slot' && (string)$current['pay_status'] === 'unpaid') {
                $activeOrders = Database::fetchAll('SELECT status FROM wechat_pay_orders WHERE booking_id=? AND status<>"closed"', [$id]);
                if ($activeOrders) {
                    foreach ($activeOrders as $order) {
                        if ((string)$order['status'] !== 'created') {
                            Session::flash('error', '支付订单状态异常，请先核查支付结果');
                            \app\Core\ResponseRedirect('/admin/bookings/' . $id . '/edit');
                        }
                    }
                    if (!class_exists(\plugins\wechatpay\Plugin::class)) {
                        Session::flash('error', '支付组件未安装，暂不能取消待支付预约');
                        \app\Core\ResponseRedirect('/admin/bookings/' . $id . '/edit');
                    }
                    $transitionResult = \plugins\wechatpay\Plugin::closeBookingPayment(
                        (int)$current['member_id'],
                        $id,
                        $note !== '' ? $note : '管理员取消待支付预约'
                    );
                } else {
                    $transitionResult = BookingLifecycle::closeUnpaid($id, $note !== '' ? $note : '管理员取消待支付预约');
                }
            }
        }
        if ($transitionResult === null) {
            $actor = Session::get('admin_user');
            $transitionResult = BookingLifecycle::transition(
                $id, $status, (int)($actor['id'] ?? 0), (string)(($actor['display_name'] ?? '') ?: ($actor['username'] ?? '管理员')), $note
            );
        }
        [$ok, $message, $b, $changed] = $transitionResult;
        if (!$ok) {
            Session::flash('error', $message);
            \app\Core\ResponseRedirect('/admin/bookings/' . $id . '/edit');
        }
        $this->audit('booking.status', 'bookings', $id, ['status' => $status, 'note' => $note, 'changed' => $changed]);
        if ($changed) {
            \app\Core\Hook::fire('booking.status_changed', ['booking_id' => $id, 'status' => $status, 'phone' => $b['phone'] ?? '', 'name' => $b['name'] ?? '']);
            self::notifyStatusChange($b, $status);
        }
        Session::flash('success', $message);
        \app\Core\ResponseRedirect('/admin/bookings');
    }

    public function closeExpiredUnpaid(Request $req, array $p): void
    {
        Csrf::guard();
        $id = (int)$p['id'];
        $note = trim((string)$req->post('admin_note', '')) ?: '管理员关闭到期未支付预约';
        $current = Database::fetch('SELECT * FROM bookings WHERE id=?', [$id]);
        if (!$current || !BookingLifecycle::isUnpaidExpired($current)) {
            Session::flash('error', '仅已到期的未支付预约可关闭');
            \app\Core\ResponseRedirect('/admin/bookings');
        }
        $activeOrders = Database::fetchAll('SELECT status FROM wechat_pay_orders WHERE booking_id=? AND status<>"closed"', [$id]);
        $result = [false, '', null, false];
        foreach ($activeOrders as $order) {
            if ((string)$order['status'] !== 'created') {
                $result = [false, '支付订单状态异常，请先核查支付结果', $current, false];
                break;
            }
        }
        if ($result[0] || (!$result[1] && $activeOrders)) {
            if (!class_exists(\plugins\wechatpay\Plugin::class)) {
                $result = [false, '支付组件未安装，暂不能关闭待支付预约', $current, false];
            } else {
                $result = \plugins\wechatpay\Plugin::closeBookingPayment((int)$current['member_id'], $id, $note);
            }
        } elseif (!$result[1]) {
            $admin = Session::get('admin_user') ?: [];
            $result = BookingLifecycle::closeExpiredUnpaid($id, $note, (int)($admin['id'] ?? 0), (string)($admin['display_name'] ?? $admin['username'] ?? '管理员'));
        }
        [$ok, $message, $booking] = $result;
        if ($ok) {
            $admin = Session::get('admin_user') ?: [];
            $this->audit('booking.expired_unpaid_closed', 'bookings', $id, ['note' => $note, 'actor_id' => (int)($admin['id'] ?? 0)]);
            \app\Core\Hook::fire('booking.status_changed', ['booking_id' => $id, 'status' => 'cancelled', 'phone' => $booking['phone'] ?? '', 'name' => $booking['name'] ?? '']);
            self::notifyStatusChange($booking, 'cancelled');
        }
        Session::flash($ok ? 'success' : 'error', $message);
        \app\Core\ResponseRedirect('/admin/bookings');
    }

    public function rescheduleOptions(Request $req, array $p): void
    {
        $booking = Database::fetch('SELECT counselor_id, member_id FROM bookings WHERE id=?', [(int)$p['id']]);
        if (!$booking) { $this->json(['ok' => false, 'message' => '预约不存在'], 404); }
        $counselorId = (int)$req->get('counselor_id', (int)$booking['counselor_id']);
        $date = trim((string)$req->get('date', ''));
        if ($counselorId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $this->json(['ok' => false, 'message' => '请选择咨询师和日期']);
        }
        $days = \app\Services\BookingSlots::days($counselorId, 1, max(0, (int)round((strtotime($date) - strtotime(date('Y-m-d'))) / 86400)), true, '', (int)$p['id']);
        $day = null;
        foreach ($days as $candidate) if ($candidate['ymd'] === $date) { $day = $candidate; break; }
        $offers = [];
        foreach (($day['slots'] ?? []) as $slot) {
            if (empty($slot['available']) || (int)($slot['service_id'] ?? 0) <= 0) continue;
            $serviceId = (int)$slot['service_id'];
            $quote = \app\Services\BookingSlots::quoteSlot(
                $counselorId,
                $date,
                $slot,
                $serviceId,
                (int)$booking['member_id'],
                (int)$p['id']
            );
            if (!$quote['ok']) continue;
            $offers[] = [
                'key' => implode('|', [$serviceId, (int)$slot['store_id'], (string)$slot['method'], (string)$slot['label']]),
                'label' => (string)$slot['label'] . ' · ' . (string)$slot['service_name'] . ' · ' . (string)$slot['method']
                    . ((int)$slot['store_id'] > 0 ? ' · 门店#' . (int)$slot['store_id'] : '')
                    . ' · ' . \app\Services\BookingPricing::formatCents((int)$quote['amount_cents'])
                    . (!empty($quote['promo_applied']) ? '（工作日引流价）' : ''),
            ];
        }
        $this->json(['ok' => true, 'offers' => $offers, 'closed_note' => $day['closed_note'] ?? null]);
    }

    public function reschedule(Request $req, array $p): void
    {
        Csrf::guard();
        $key = trim((string)$req->post('offer_key', ''));
        $parts = explode('|', $key);
        if (count($parts) !== 4 || !preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', $parts[3])) {
            Session::flash('error', '请选择有效的改期时段'); \app\Core\ResponseRedirect('/admin/bookings/' . (int)$p['id'] . '/edit');
        }
        $actor = Session::get('admin_user');
        $previousBooking = Database::fetch('SELECT * FROM bookings WHERE id=?', [(int)$p['id']]);
        [$ok, $message, $booking, $changed] = \app\Services\BookingSlots::reschedule(
            (int)$p['id'], (int)$req->post('counselor_id', 0), trim((string)$req->post('date', '')),
            substr($parts[3], 0, 5), (string)$parts[2], (int)$parts[0], (int)$parts[1],
            (int)($actor['id'] ?? 0), (string)(($actor['display_name'] ?? '') ?: ($actor['username'] ?? '管理员')),
            trim((string)$req->post('admin_note', ''))
        );
        if (!$ok) { Session::flash('error', $message); \app\Core\ResponseRedirect('/admin/bookings/' . (int)$p['id'] . '/edit'); }
        if ($changed) {
            $this->audit('booking.reschedule', 'bookings', (int)$p['id'], ['date' => $booking['prefer_date'], 'slot' => $booking['prefer_slot'], 'amount_cents' => $booking['amount_cents']]);
            \app\Core\Hook::fire('booking.status_changed', ['booking_id' => (int)$p['id'], 'status' => 'rescheduled', 'phone' => $booking['phone'] ?? '', 'name' => $booking['name'] ?? '']);
            self::notifyStatusChange($booking, 'rescheduled');
            if ($previousBooking && (int)$previousBooking['counselor_id'] !== (int)$booking['counselor_id']) {
                self::notifyStatusChange($previousBooking, 'cancelled', false);
            }
        }
        Session::flash('success', $message);
        \app\Core\ResponseRedirect('/admin/bookings/' . (int)$p['id'] . '/edit');
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public function refund(Request $req, array $p): void
    {
        Csrf::guard();
        $bookingId = (int)$p['id'];
        $orderId = (int)$req->post('order_id', 0);
        $amount = trim((string)$req->post('refund_cents', ''));
        $reason = trim((string)$req->post('reason', ''));
        if ($orderId <= 0 || !preg_match('/^\d+$/', $amount) || (int)$amount <= 0) {
            Session::flash('error', '请选择支付订单并填写正确的退款金额');
            \app\Core\ResponseRedirect('/admin/bookings/' . $bookingId . '/edit');
        }
        $order = Database::fetch('SELECT id FROM wechat_pay_orders WHERE id=? AND booking_id=?', [$orderId, $bookingId]);
        if (!$order) {
            Session::flash('error', '支付订单不属于该预约');
            \app\Core\ResponseRedirect('/admin/bookings/' . $bookingId . '/edit');
        }
        if (!class_exists(\plugins\wechatpay\Plugin::class)) {
            Session::flash('error', '支付组件未安装，暂不能退款');
            \app\Core\ResponseRedirect('/admin/bookings/' . $bookingId . '/edit');
        }
        $actor = Session::get('admin_user');
        [$ok, $message] = \plugins\wechatpay\Plugin::refundBooking(
            $orderId,
            (int)$amount,
            (int)($actor['id'] ?? 0),
            $reason !== '' ? $reason : '管理员操作退款'
        );
        $this->audit('booking.refund', 'bookings', $bookingId, [
            'order_id' => $orderId, 'refund_cents' => (int)$amount, 'ok' => $ok,
        ]);
        Session::flash($ok ? 'success' : 'error', $message);
        \app\Core\ResponseRedirect('/admin/bookings/' . $bookingId . '/edit');
    }

    public function export(Request $req, array $p): void
    {
        $rows = Database::fetchAll(
            'SELECT b.*, s.name svc, c.name cname FROM bookings b
             LEFT JOIN services s ON s.id=b.service_id
             LEFT JOIN counselors c ON c.id=b.counselor_id ORDER BY b.id DESC LIMIT 5000'
        );
        $this->csvOut('bookings-' . date('Ymd-Hi') . '.csv', [
            ['ID', '查询码', '姓名', '手机', '邮箱', '微信', '服务', '咨询师', '方式', '期望日期', '期望时段', '年龄段', '紧急', '主诉', '状态', '备注', '提交时间'],
            array_map(fn($b) => [$b['id'], $b['code'], $b['name'], $b['phone'], $b['email'], $b['wechat'], $b['svc'], $b['cname'], $b['method'], $b['prefer_date'], $b['prefer_slot'], $b['age_range'], $b['urgency'] ? '是' : '否', $b['issue'], $b['status'], $b['admin_note'], $b['created_at']], $rows),
        ]);
        $this->audit('booking.export');
    }

    private function csvOut(string $name, array $table): void
    {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        echo "\xEF\xBB\xBF"; // BOM 防 Excel 乱码
        foreach ($table as $line) {
            $f = fopen('php://output', 'w');
            // v2.22.0：单元格可能是数组（如插件附加列），直接 (string) 会刷 Array to string conversion
            fputcsv($f, array_map(static function ($v) {
                if (is_array($v)) return json_encode($v, JSON_UNESCAPED_UNICODE);
                if (is_bool($v)) return $v ? '1' : '0';
                return (string)$v;
            }, $line));
            fclose($f);
        }
        exit;
    }

    public function delete(Request $req, array $p): void
    {
        Csrf::guard();
        $id = (int)$p['id'];
        $booking = Database::fetch('SELECT status FROM bookings WHERE id=?', [$id]);
        if (!$booking || !in_array((string)$booking['status'], ['completed', 'cancelled'], true)) {
            Session::flash('error', '仅已完成或已取消的预约可删除');
            \app\Core\ResponseRedirect('/admin/bookings/' . $id . '/edit');
        }
        try {
            Database::transaction(function () use ($id): void {
            $booking = Database::fetch('SELECT status FROM bookings WHERE id=? FOR UPDATE', [$id]);
            if (!$booking || !in_array((string)$booking['status'], ['completed', 'cancelled'], true)) {
                throw new \RuntimeException('预约状态已变化，不能删除');
            }
            $references = [
                '咨询后反馈' => 'SELECT id FROM booking_feedbacks WHERE booking_id=? LIMIT 1',
                '个案会次' => 'SELECT id FROM case_sessions WHERE booking_id=? LIMIT 1',
                '个案随访' => 'SELECT id FROM case_followups WHERE booking_id=? LIMIT 1',
                '套餐流水' => 'SELECT id FROM package_ledger WHERE booking_id=? LIMIT 1',
                '支付订单' => 'SELECT id FROM wechat_pay_orders WHERE booking_id=? LIMIT 1',
                '退款记录' => 'SELECT id FROM wechat_refund_orders WHERE booking_id=? LIMIT 1',
                '每周优惠账本' => 'SELECT id FROM member_weekly_promos WHERE booking_id=? LIMIT 1',
                '支付通知台账' => 'SELECT id FROM booking_paid_notifications WHERE booking_id=? LIMIT 1',
            ];
            foreach ($references as $label => $sql) {
                if (Database::value($sql, [$id]) !== null) {
                    throw new \RuntimeException('该预约已关联' . $label . '，不能删除；请先由业务负责人核对留痕');
                }
            }
            Database::run('DELETE FROM booking_status_events WHERE booking_id=?', [$id]);
            Database::delete('bookings', 'id=?', [$id]);
            });
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            \app\Core\ResponseRedirect('/admin/bookings/' . $id . '/edit');
        }
        $this->audit('booking.delete', 'bookings', $id);
        Session::flash('success', '已删除');
        \app\Core\ResponseRedirect('/admin/bookings');
    }
}
