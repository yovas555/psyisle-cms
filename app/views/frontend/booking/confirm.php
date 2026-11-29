<?php /** 预约确认与支付 */ ?>
<?php $online = in_array((string)($preMethod ?? ''), ['视频', '电话'], true); ?>
<section class="section booking-page booking-confirm-page">
  <div class="container">
    <header class="booking-hero booking-confirm-hero">
      <div>
        <span class="booking-eyebrow">预约确认</span>
        <h1 class="page-title">核对你的咨询安排</h1>
        <p class="page-sub">提交时服务端会再次核验时段与价格。未支付仅临时保留 15 分钟，付款成功后预约正式成立。</p>
      </div>
      <div class="booking-steps" aria-label="预约步骤">
        <span class="is-done"><b>✓</b>选择时段</span>
        <i></i>
        <span class="is-current"><b>2</b>确认预约</span>
        <i></i>
        <span><b>3</b>开始咨询</span>
      </div>
    </header>

    <?php $flashes = app\Core\Session::takeFlashes(); foreach ($flashes as $f): ?>
    <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
    <?php endforeach; ?>

    <?= $formTopExtras ?? '' ?>

    <div class="booking-layout">
      <form class="form card booking-form" method="post" action="<?= url('/booking') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="booking_mode" value="slot">
        <input type="hidden" name="source" value="slot">
        <input type="hidden" name="counselor_id" value="<?= (int)$c['id'] ?>">
        <input type="hidden" name="prefer_date" value="<?= e($date) ?>">
        <input type="hidden" name="slot_start" value="<?= e($slotStart) ?>">
        <input type="hidden" name="prefer_slot" value="<?= e($slotLabel) ?>">
        <input type="hidden" name="offer_key" value="<?= e($offerKey) ?>">
        <input type="hidden" name="service_id" value="<?= (int)$preService ?>">
        <input type="hidden" name="method" value="<?= e($preMethod) ?>">
        <input type="hidden" name="slot_store_id" value="<?= (int)$preStore ?>">

        <section class="booking-appointment-card">
          <div class="booking-counselor">
            <?php if (!empty($c['avatar'])): ?>
            <img src="<?= e(thumb((string)$c['avatar'])) ?>" alt="<?= e($c['name']) ?>">
            <?php else: ?><span class="booking-avatar-fallback"><?= e(mb_substr((string)$c['name'], 0, 1)) ?></span><?php endif; ?>
            <div><span>你的咨询师</span><h2><?= e($c['name']) ?></h2><p><?= e((string)($c['title'] ?? '')) ?></p></div>
          </div>
          <div class="booking-appointment-time">
            <span>已选时段</span>
            <b><?= e((string)$date) ?>（<?= e($week) ?>）</b>
            <strong><?= e($slotLabel) ?></strong>
            <a href="<?= e(url('/booking?service=' . (int)$preService . '&method=' . urlencode((string)$preMethod))) ?>">更换时段</a>
          </div>
        </section>

        <section class="booking-form-section">
          <div class="booking-section-heading"><span>01</span><div><h2>咨询安排</h2><p>项目、方式和地点由服务端统一核验，提交时不会按前端显示价收费。</p></div></div>
          <div class="booking-detail-grid">
            <div><span>服务项目</span><b><?= e($serviceName) ?></b></div>
            <div><span>咨询方式</span><b><?= e($preMethod) ?></b></div>
            <div><span>地点</span><b><?= $online ? '线上咨询室' : e($storeName ?: '由机构安排') ?></b></div>
            <div><span>费用</span><b>¥<?= number_format($feeCents / 100, 2) ?></b></div>
          </div>
          <?php if (!empty($promoApplied)): ?>
          <div class="booking-price-note">已应用工作日限时优惠；每位咨客每自然周限用一次，退款后资格不恢复。</div>
          <?php endif; ?>
          <?= $formExtras ?? '' ?>
        </section>

        <section class="booking-form-section">
          <div class="booking-section-heading"><span>02</span><div><h2>你的联系方式</h2><p>用于预约确认、付款提醒和咨询前通知。</p></div></div>
          <div class="form-grid">
            <label class="field">
              <span class="label">姓名 <em>*</em></span>
              <input type="text" name="name" required maxlength="40" value="<?= e((string)($member['name'] ?? '')) ?>" autocomplete="name">
            </label>
            <label class="field">
              <span class="label">手机号 <em>*</em></span>
              <?php $mPhone = (string)($member['phone'] ?? ''); ?>
              <input type="tel" name="phone" required pattern="1[3-9]\d{9}" maxlength="11" value="<?= e($mPhone) ?>" <?= $mPhone !== '' ? 'readonly' : '' ?> autocomplete="tel">
            </label>
            <label class="field">
              <span class="label">年龄段</span>
              <select name="age_range" id="ageRange">
                <option value="">不愿透露</option>
                <option>18岁以下</option><option>18-25岁</option><option>26-35岁</option>
                <option>36-45岁</option><option>46-60岁</option><option>60岁以上</option>
              </select>
            </label>
            <label class="field">
              <span class="label">电子邮箱（选填）</span>
              <input type="email" name="email" maxlength="120" value="<?= e((string)($member['email'] ?? '')) ?>" autocomplete="email">
            </label>
            <label class="field field-full">
              <span class="label">想咨询的方向（选填，严格保密）</span>
              <textarea name="issue" rows="3" maxlength="1000" placeholder="简单描述即可，也可以留空。"></textarea>
            </label>
            <div class="field field-full checkbox-line" id="guardianRow" hidden>
              <label><input type="checkbox" name="guardian_consent" value="1" id="guardianConsent"> 未满 18 岁由监护人代为预约，并已取得监护人知情同意</label>
            </div>
          </div>
        </section>

        <section class="booking-form-section booking-submit-section">
          <div class="booking-fee-box<?= $online ? '' : ' is-offline' ?>">
            <div><span>在线支付金额</span><b>¥<?= number_format($feeCents / 100, 2) ?></b></div>
            <p>付款成功后预约正式生效；未支付时段临时保留 15 分钟。</p>
          </div>

          <div class="booking-rules">
            <b>改期与取消</b>
            <span>距开始 <?= (int)$cancelHours ?> 小时以上可自助改期或全额退款；不足 <?= (int)$cancelHours ?> 小时请联系机构处理。</span>
          </div>

          <label class="field field-full checkbox-line">
            <label><input type="checkbox" name="consent" value="1" required> 我已阅读并同意<a href="<?= url('/p/consent') ?>" target="_blank" rel="noopener">《咨询知情同意书》</a>、<a href="<?= url('/p/agreement') ?>" target="_blank" rel="noopener">《咨询服务协议》</a>与<a href="<?= url('/p/privacy') ?>" target="_blank" rel="noopener">《隐私政策》</a></label>
          </label>
          <button class="btn btn-primary btn-lg btn-block" type="submit">确认并支付 ¥<?= number_format($feeCents / 100, 2) ?></button>
        </section>
      </form>

      <aside class="booking-aside">
        <div class="booking-aside-card booking-summary-card">
          <span class="booking-aside-kicker">预约摘要</span>
          <h2>付款后生效</h2>
          <dl>
            <div><dt>咨询师</dt><dd><?= e($c['name']) ?></dd></div>
            <div><dt>项目</dt><dd><?= e($serviceName) ?></dd></div>
            <div><dt>时间</dt><dd><?= e($slotLabel) ?></dd></div>
            <div><dt>方式</dt><dd><?= e($preMethod) ?></dd></div>
            <div><dt>地点</dt><dd><?= $online ? '线上咨询室' : e($storeName ?: '由机构安排') ?></dd></div>
            <div><dt>金额</dt><dd>¥<?= number_format($feeCents / 100, 2) ?></dd></div>
          </dl>
        </div>
        <div class="booking-aside-card booking-privacy-card">
          <b>安全与保密</b>
          <p>支付成功后，管理员和咨询师会收到预约通知。咨询开始前可在会员中心进入咨询室。</p>
          <a href="<?= url('/booking/prepare') ?>" target="_blank" rel="noopener">查看完整规则 →</a>
        </div>
      </aside>
    </div>

    <?php if (!$member): ?>
    <p class="muted center booking-member-link"><a href="<?= url('/member/login') ?>">登录会员</a> 后完成在线支付。</p>
    <?php endif; ?>
  </div>
</section>
<style>
.booking-detail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.booking-detail-grid>div{padding:14px 16px;border:1px solid var(--border);border-radius:12px;background:#fff}
.booking-detail-grid span,.booking-detail-grid b{display:block}
.booking-detail-grid span{margin-bottom:5px;color:var(--text-muted);font-size:12px}
.booking-detail-grid b{font-size:15px}
.booking-price-note,.booking-rules{margin-top:14px;padding:13px 16px;border-radius:11px;background:var(--primary-soft);color:var(--text-soft);font-size:13px;line-height:1.7}
.booking-rules{display:grid;gap:4px}
.booking-rules b{color:var(--primary-deep)}
@media(max-width:680px){.booking-detail-grid{grid-template-columns:1fr}}
</style>
<script>
(function () {
  var ager = document.getElementById('ageRange'), g = document.getElementById('guardianRow');
  ager.addEventListener('change', function () { g.hidden = ager.value !== '18岁以下'; });
})();
</script>
