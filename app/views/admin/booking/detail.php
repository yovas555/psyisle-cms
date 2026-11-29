<?php
/** 预约详情 */
$priceSnapshot = json_decode((string)($b['price_snapshot'] ?? ''), true);
$payLabels = ['unpaid' => '未支付', 'paid' => '已支付', 'refunding' => '退款中', 'refunded' => '已退款'];
$refundLabels = ['processing' => '处理中', 'success' => '已到账', 'abnormal' => '异常待核查', 'failed' => '失败'];
$allowedStatuses = (string)($b['source'] ?? '') === 'slot' && (string)($b['pay_status'] ?? '') !== 'paid'
    ? ['pending' => '待确认', 'cancelled' => '已取消']
    : ['pending' => '待确认', 'confirmed' => '已确认', 'rescheduled' => '已改期', 'completed' => '已完成', 'cancelled' => '已取消'];
?>
<div class="detail-grid">
  <div class="panel">
    <h2>预约信息</h2>
    <table class="table">
      <tr><th>查询码</th><td><b><?= e($b['code']) ?></b></td></tr>
      <tr><th>姓名</th><td><?= e($b['name']) ?>（<?= e(['1' => '男', '2' => '女'][$b['gender'] ?? ''] ?? '未填') ?> · <?= e($b['age_range'] ?: '未填年龄段') ?>）</td></tr>
      <tr><th>手机</th><td><a href="tel:<?= e($b['phone']) ?>"><?= e($b['phone']) ?></a></td></tr>
      <tr><th>邮箱</th><td><?= e($b['email'] ?: '—') ?></td></tr>
      <tr><th>微信</th><td><?= e($b['wechat'] ?: '—') ?></td></tr>
      <tr><th>服务</th><td><?= e($b['svc'] ?: '未选择') ?></td></tr>
      <tr><th>指定咨询师</th><td><?= e($b['cname'] ?: '由机构推荐') ?></td></tr>
      <tr><th>方式</th><td><?= e($b['method'] ?: '未填') ?></td></tr>
      <tr><th>咨询门店</th><td><?= (int)($b['slot_store_id'] ?? 0) > 0 ? e($b['store_name'] ?: '门店#' . $b['slot_store_id']) : '线上咨询' ?></td></tr>
      <tr><th>期望时间</th><td><?= e(($b['prefer_date'] ?: '不限') . ' ' . ($b['prefer_slot'] ?: '')) ?></td></tr>
      <tr><th>紧急</th><td><?= $b['urgency'] ? '<b class="badge warn">紧急</b>' : '常规' ?></td></tr>
      <tr><th>来源 IP</th><td class="muted"><?= e($b['ip'] ?: '—') ?> · <?= e($b['created_at']) ?></td></tr>
      <?php $detailExtras = \app\Core\Hook::fire('booking.detail.info', ['booking' => $b, 'html' => ''])['html'] ?? '';
      if ($detailExtras !== ''): ?>
      <tr><th>扩展信息</th><td><?= $detailExtras ?></td></tr>
      <?php endif; ?>
    </table>
    <h2>主诉概述</h2>
    <blockquote class="msg-content"><?= nl2br(e((string)$b['issue'])) ?: '<span class="muted">（未填写）</span>' ?></blockquote>
    <p class="muted">处理时请遵守保密原则：信息仅用于安排咨询，不得外传。</p>
  </div>

  <div class="panel">
    <h2>支付与价格</h2>
    <table class="table">
      <tr><th>支付状态</th><td><b><?= e($payLabels[$b['pay_status']] ?? $b['pay_status']) ?></b></td></tr>
      <tr><th>预约金额</th><td><?= e(\app\Services\BookingPricing::formatCents((int)$b['amount_cents'])) ?></td></tr>
      <tr><th>计价来源</th><td><?= e((string)($priceSnapshot['base_source'] ?? '历史价格')) ?><?= !empty($priceSnapshot['promo_applied']) ? ' · 工作日引流价' : '' ?></td></tr>
      <tr><th>价格快照</th><td class="muted"><?= e((string)($priceSnapshot['captured_at'] ?? '未捕获')) ?> · 周起始 <?= e((string)($priceSnapshot['week_start'] ?? '—')) ?></td></tr>
      <tr><th>支付占位截止</th><td><?= e((string)($b['hold_expires_at'] ?? '—')) ?></td></tr>
    </table>
    <p class="hint">固定时段预约仅在线支付成功后生效。未支付占位 15 分钟；已支付预约须先完成全额退款到账，才能取消并释放时段。</p>
    <?php if (\app\Services\BookingLifecycle::isUnpaidExpired($b)): ?>
    <form method="post" action="/admin/bookings/close-expired/<?= (int)$b['id'] ?>" data-confirm="关闭这条已到期且未支付的预约？系统会先核查支付订单。" style="margin-bottom:16px">
      <?= csrf_field() ?>
      <label class="field field-full">
        <span class="label">到期关单备注</span>
        <input name="admin_note" maxlength="500" value="管理员关闭到期未支付预约">
      </label>
      <button class="btn btn-danger" type="submit">关闭到期未支付预约</button>
    </form>
    <?php endif; ?>
    <h2>状态处理</h2>
    <form method="post" action="/admin/bookings/status/<?= (int)$b['id'] ?>">
      <?= csrf_field() ?>
      <label class="field">
        <span class="label">状态</span>
        <select name="status">
          <?php foreach ($allowedStatuses as $k => $v): ?>
          <?php if ($b['status'] === $k || \app\Services\BookingLifecycle::canTransition((string)$b['status'], $k)): ?>
          <option value="<?= $k ?>" <?= $b['status'] === $k ? 'selected' : '' ?>><?= $v ?></option>
          <?php endif; ?>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field field-full">
        <span class="label">机构备注（用户可在进度查询页看到）</span>
        <textarea name="admin_note" rows="3" maxlength="500" placeholder="如：已安排咨询师于周六 10:00 首次会谈"><?= e((string)$b['admin_note']) ?></textarea>
      </label>
      <button class="btn btn-primary" type="submit">保存状态</button>
    </form>
    <?php if (in_array($b['status'], ['completed', 'cancelled'], true)): ?>
    <form method="post" action="/admin/bookings/delete/<?= (int)$b['id'] ?>" data-confirm="确认删除该预约？状态台账将一并删除。" style="margin-top:16px">
      <?= csrf_field() ?>
      <button class="btn btn-danger" type="submit">删除预约</button>
    </form>
    <?php endif; ?>
  </div>

  <?php if ($canReschedule): ?>
  <div class="panel field-full">
    <h2>预约改期</h2>
    <p class="hint">改期会重新校验咨询师、项目、门店与价格，并忽略本预约原时段。新价格高于原支付金额时，须先取消退款并重新预约；不高于原支付金额可直接改期，差额不会自动退款。</p>
    <form method="post" action="/admin/bookings/<?= (int)$b['id'] ?>/reschedule" id="bookingRescheduleForm" data-booking-id="<?= (int)$b['id'] ?>">
      <?= csrf_field() ?>
      <div class="form-grid">
        <label class="field">
          <span class="label">改期咨询师</span>
          <select name="counselor_id" id="rescheduleCounselor" required>
            <?php foreach ($counselors as $counselor): ?>
            <option value="<?= (int)$counselor['id'] ?>" <?= (int)$counselor['id'] === (int)$b['counselor_id'] ? 'selected' : '' ?>><?= e($counselor['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="field">
          <span class="label">服务日期</span>
          <input type="date" name="date" id="rescheduleDate" value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" min="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d', strtotime('+60 days'))) ?>" required>
        </label>
        <label class="field field-full">
          <span class="label">可约项目与时段</span>
          <select name="offer_key" id="rescheduleOffer" required disabled>
            <option value="">请先选择咨询师和日期</option>
          </select>
        </label>
        <label class="field field-full">
          <span class="label">改期备注</span>
          <textarea name="admin_note" rows="2" maxlength="500" placeholder="填写改期原因或对会员的说明"></textarea>
        </label>
      </div>
      <p id="rescheduleStatus" class="hint" role="status">选择日期后加载可约时段。</p>
      <button class="btn btn-primary" type="submit" id="rescheduleSubmit" disabled>确认改期</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="panel field-full">
    <h2>状态台账</h2>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>时间</th><th>变更</th><th>类型</th><th>操作者</th><th>备注</th></tr></thead>
      <tbody>
      <?php if (!$statusEvents): ?><tr><td colspan="5" class="empty">暂无状态变更记录</td></tr><?php endif; ?>
      <?php foreach ($statusEvents as $event): ?>
        <tr><td><?= e(dt((string)$event['created_at'])) ?></td><td><?= e((string)$event['from_status']) ?> → <?= e((string)$event['to_status']) ?></td><td><?= e((string)$event['event_type']) ?></td><td><?= e((string)$event['actor_name']) ?></td><td><?= e((string)($event['note'] ?: '—')) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php $snapshot = json_decode((string)($b['rule_snapshot'] ?? ''), true); ?>
    <p class="hint">下单规则快照：<?= $snapshot ? '捕获于 ' . e((string)$snapshot['captured_at']) . '；取消提前量 ' . (int)$snapshot['rules']['cancel_hours'] . ' 小时；渠道 ' . e((string)$snapshot['channel']) : '历史预约未回填快照，当前按站点规则执行' ?></p>
  </div>

  <div class="panel field-full">
    <h2>支付订单</h2>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>订单号</th><th>金额</th><th>渠道</th><th>状态</th><th>创建时间</th><th>支付时间</th></tr></thead>
      <tbody>
      <?php if (!$paymentOrders): ?><tr><td colspan="6" class="empty">暂无支付订单</td></tr><?php endif; ?>
      <?php foreach ($paymentOrders as $order): ?>
        <tr><td><?= e($order['out_trade_no']) ?></td><td><?= e(\app\Services\BookingPricing::formatCents((int)$order['amount_cents'])) ?></td><td><?= e($order['channel']) ?></td><td><?= e($order['status']) ?></td><td><?= e($order['created_at']) ?></td><td><?= e($order['paid_at'] ?: '—') ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>

  <div class="panel field-full">
    <h2>退款</h2>
    <?php foreach ($paymentOrders as $order): ?>
      <?php if (!in_array((string)$order['status'], ['paid', 'refunding'], true)) continue; ?>
      <?php
      $refunded = (int)\app\Core\Database::value('SELECT COALESCE(SUM(amount_cents),0) FROM wechat_refund_orders WHERE pay_order_id=? AND status="success"', [(int)$order['id']]);
      $processing = (int)\app\Core\Database::value('SELECT COALESCE(SUM(amount_cents),0) FROM wechat_refund_orders WHERE pay_order_id=? AND status="processing"', [(int)$order['id']]);
      $available = max(0, (int)$order['amount_cents'] - $refunded - $processing);
      ?>
      <?php if ($available > 0): ?>
      <form method="post" action="/admin/bookings/<?= (int)$b['id'] ?>/refund" style="margin-bottom:16px" data-confirm="确认提交退款？提交后以微信退款到账结果为准。">
        <?= csrf_field() ?>
        <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
        <div class="form-grid">
          <label class="field"><span class="label">退款金额（分）</span><input type="number" name="refund_cents" min="1" max="<?= $available ?>" value="<?= $available ?>" required></label>
          <label class="field"><span class="label">可退余额</span><input type="text" value="<?= e(\app\Services\BookingPricing::formatCents($available)) ?>" disabled></label>
          <label class="field field-full"><span class="label">退款原因</span><input type="text" name="reason" maxlength="160" placeholder="如：咨询师请假，协商后部分退款"></label>
        </div>
        <button class="btn btn-danger" type="submit">提交微信退款</button>
      </form>
      <?php endif; ?>
    <?php endforeach; ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>退款单号</th><th>支付单号</th><th>金额</th><th>状态</th><th>原因</th><th>申请时间</th><th>到账时间</th></tr></thead>
      <tbody>
      <?php if (!$refundOrders): ?><tr><td colspan="7" class="empty">暂无退款记录</td></tr><?php endif; ?>
      <?php foreach ($refundOrders as $refund): ?>
        <tr><td><?= e($refund['out_refund_no']) ?></td><td><?= e($refund['out_trade_no'] ?: '—') ?></td><td><?= e(\app\Services\BookingPricing::formatCents((int)$refund['amount_cents'])) ?></td><td><?= e($refundLabels[$refund['status']] ?? $refund['status']) ?></td><td><?= e($refund['reason'] ?: '—') ?></td><td><?= e($refund['created_at']) ?></td><td><?= e($refund['success_at'] ?: '—') ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <p class="hint">全额退款到账后预约自动取消并释放时段；部分退款到账后预约继续保留。任何退款都不会退回本周引流价资格。</p>
  </div>

  <div class="toolbar" style="margin-top:14px">
    <form method="post" action="/admin/bookings/send-sms/<?= (int)$b['id'] ?>" style="display:inline">
      <?= csrf_field() ?>
      <button class="btn btn-ghost" type="submit">手动发送短信提醒</button>
    </form>
    <span class="hint">兜底推送：自动微信/短信失败时手动触发（会员+咨询师手机号）</span>
  </div>
</div>
