<?php /** 非固定时段预约申请 */ ?>
<section class="section booking-page">
  <div class="container">
    <header class="booking-hero">
      <div>
        <span class="booking-eyebrow">预约申请</span>
        <h1 class="page-title">没有合适时段？告诉我们你的时间</h1>
        <p class="page-sub">机构会在工作时间与咨询师核对后联系你确认。固定时段请直接选择可约时间并在线支付。</p>
      </div>
      <a class="btn btn-ghost" href="<?= url('/booking') ?>">返回选择可约时段 →</a>
    </header>

    <?php $flashes = app\Core\Session::takeFlashes(); foreach ($flashes as $f): ?>
    <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
    <?php endforeach; ?>

    <?= $formTopExtras ?? '' ?>

    <div class="booking-layout">
      <form class="form card booking-form" method="post" action="<?= url('/booking/apply') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="source" value="<?= e(in_array(($source ?? ''), ['assessment','chat','counselor'], true) ? $source : 'web') ?>">

        <section class="booking-form-section">
          <div class="booking-section-heading"><span>01</span><div><h2>怎么联系你</h2><p>仅用于确认预约与提醒。</p></div></div>
          <div class="form-grid">
            <label class="field">
              <span class="label">姓名 <em>*</em></span>
              <input type="text" name="name" required maxlength="40" placeholder="怎么称呼你" autocomplete="name">
            </label>
            <label class="field">
              <span class="label">手机号 <em>*</em></span>
              <input type="tel" name="phone" required pattern="1[3-9]\d{9}" maxlength="11" placeholder="用于确认预约" autocomplete="tel">
            </label>
          </div>
        </section>

        <section class="booking-form-section">
          <div class="booking-section-heading"><span>02</span><div><h2>希望的安排</h2><p>这里填写期望即可，不代表时段已经锁定。</p></div></div>
          <div class="form-grid">
            <label class="field">
              <span class="label">咨询方式</span>
              <select name="method" id="methodSel">
                <?php foreach (\app\Services\CounselorProfile::MODES as $mode): ?>
                <option value="<?= e($mode) ?>" <?= ($preMethod ?? '') === $mode ? 'selected' : '' ?>><?= e($mode) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="field">
              <span class="label">服务项目</span>
              <select name="service_id" id="serviceSel">
                <option value="">暂不确定</option>
                <?php foreach ($services as $s): ?>
                <option value="<?= (int)$s['id'] ?>" <?= $preService === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="field">
              <span class="label">指定咨询师</span>
              <select name="counselor_id" id="counselorSel">
                <option value="">由机构推荐</option>
                <?php foreach ($counselors as $c): ?>
                <?php $cModes = \app\Services\CounselorProfile::modes($c['service_modes'] ?? ''); ?>
                <option value="<?= (int)$c['id'] ?>" data-modes="<?= e(implode(',', $cModes)) ?>" data-services="<?= e(implode(',', $counselorServices[(int)$c['id']] ?? [])) ?>" <?= $preCounselor === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['title'] ? '（' . e($c['title']) . '）' : '' ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="field">
              <span class="label">期望日期</span>
              <input type="date" name="prefer_date" min="<?= date('Y-m-d') ?>">
            </label>
            <label class="field field-full">
              <span class="label">期望时段</span>
              <input type="text" name="prefer_slot" maxlength="60" placeholder="例如：工作日晚间、周六下午">
            </label>
            <?= $formExtras ?? '' ?>
          </div>
        </section>

        <section class="booking-form-section">
          <div class="booking-section-heading"><span>03</span><div><h2>让我们更了解你</h2><p>选填内容严格保密。</p></div></div>
          <div class="form-grid">
            <label class="field">
              <span class="label">年龄段</span>
              <select name="age_range" id="ageRange">
                <option value="">不愿透露</option>
                <option>18岁以下</option><option>18-25岁</option><option>26-35岁</option>
                <option>36-45岁</option><option>46-60岁</option><option>60岁以上</option>
              </select>
            </label>
            <label class="field field-full">
              <span class="label">想咨询的方向（选填）</span>
              <textarea name="issue" rows="4" maxlength="1000" placeholder="例如：最近情绪低落、亲子沟通困难，或只是想找人聊聊。"></textarea>
            </label>
            <label class="field field-full checkbox-line">
              <label><input type="checkbox" name="urgency" value="1"> 情况紧急，希望尽快安排</label>
            </label>
            <div class="field field-full checkbox-line" id="guardianRow" hidden>
              <label><input type="checkbox" name="guardian_consent" value="1" id="guardianConsent"> 未满 18 岁由监护人代为预约，并已取得监护人知情同意</label>
            </div>
          </div>
        </section>

        <section class="booking-form-section booking-submit-section">
          <label class="field field-full checkbox-line">
            <label><input type="checkbox" name="consent" value="1" required> 我已阅读并同意<a href="<?= url('/p/consent') ?>" target="_blank" rel="noopener">《咨询知情同意书》</a>、<a href="<?= url('/p/agreement') ?>" target="_blank" rel="noopener">《咨询服务协议》</a>与<a href="<?= url('/p/privacy') ?>" target="_blank" rel="noopener">《隐私政策》</a></label>
          </label>
          <label class="field">
            <span class="label">验证码 <em>*</em></span>
            <div class="captcha-row">
              <input type="text" name="captcha" required maxlength="4" autocomplete="off" placeholder="请输入右侧字符">
              <img src="<?= url('/captcha') ?>" alt="验证码" id="captchaImg" title="点击刷新" onclick="this.src='<?= url('/captcha') ?>?t='+Date.now()">
            </div>
          </label>
          <button class="btn btn-primary btn-lg btn-block" type="submit">提交预约申请</button>
        </section>
      </form>

      <aside class="booking-aside">
        <div class="booking-aside-card booking-summary-card">
          <span class="booking-aside-kicker">预约之后</span>
          <h2>机构确认时间</h2>
          <ol class="booking-next-list">
            <li><b>核对信息</b><span>咨询师或机构确认时间与咨询方式。</span></li>
            <li><b>完成支付</b><span>需要在线支付时，付款成功后预约正式生效。</span></li>
            <li><b>按时咨询</b><span>可在会员中心查看预约、改期与取消规则。</span></li>
          </ol>
        </div>
        <div class="booking-aside-card booking-privacy-card">
          <b>你的信息会被保护</b>
          <p>咨询内容仅用于匹配与提供服务。未经你的授权，不会向无关第三方披露。</p>
          <a href="<?= url('/booking/prepare') ?>" target="_blank" rel="noopener">查看咨询前准备与取消改期规则 →</a>
        </div>
      </aside>
    </div>
  </div>
</section>
<script>
(function () {
  var ager = document.getElementById('ageRange'), g = document.getElementById('guardianRow');
  ager.addEventListener('change', function () { g.hidden = ager.value !== '18岁以下'; });
})();
</script>
