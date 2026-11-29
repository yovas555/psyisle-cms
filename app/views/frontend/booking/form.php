<?php /** 服务优先预约入口 */ ?>
<?php
$buildUrl = static function (array $params) use ($counselorId): string {
    if ($counselorId > 0) $params = array_merge(['counselor' => $counselorId], $params);
    $params = array_filter($params, static function ($value): bool {
        return $value !== '' && $value !== null && $value !== 0;
    });
    return url('/booking' . ($params ? '?' . http_build_query($params) : ''));
};
$confirmUrl = static function (array $params): string {
    return url('/booking/confirm?' . http_build_query($params));
};
$methods = \app\Services\CounselorProfile::MODES;
$storeOptions = isset($storeOptions) && is_array($storeOptions) ? $storeOptions : [];
$storeId = isset($storeId) ? (int)$storeId : 0;
$storeChosen = !empty($storeChosen);
$needStore = !empty($needStore);
$storeStep = !empty($services) && !empty($storeStep);
$legacyNeedMethod = empty($services) && !empty($legacyNeedMethod);
$slotStepNo = $storeStep ? 4 : 3;
$metaLine = static function (array $parts): string {
    $parts = array_values(array_filter($parts, static function ($value): bool { return (string)$value !== ''; }));
    return implode(' · ', $parts);
};
$timeFirst = isset($timeFirst) && is_array($timeFirst) ? $timeFirst : null;
$tf = $timeFirst;
$tfUrl = static function (array $pick) use ($counselorId, $timeFirst): string {
    $params = [
        'counselor' => $counselorId,
        'date' => (string)($timeFirst['date'] ?? ''),
        'start' => (string)($timeFirst['start'] ?? ''),
        'service' => (int)($pick['service'] ?? 0),
        'method' => (string)($pick['method'] ?? ''),
    ];
    if (array_key_exists('store', $pick)) $params['store'] = (int)$pick['store'];
    return url('/booking?' . http_build_query(array_filter($params, static function ($value): bool {
        return $value !== '' && $value !== 0 && $value !== null;
    })));
};
?>
<section class="section booking-page booking-wizard-page">
  <div class="container">
    <header class="booking-hero">
      <div>
        <span class="booking-eyebrow">预约咨询</span>
        <h1 class="page-title"><?= $timeFirst !== null ? '已选时间，再选项目与方式' : '先选项目，再选时间和方式' ?></h1>
        <p class="page-sub"><?php if ($timeFirst !== null): ?>按你点的时间往下确认：先定咨询项目与方式，再到确认页支付。<span>支付成功后预约正式生效。</span><?php else: ?>选择咨询项目后，系统只展示真正提供该项目、支持该方式且当前可约的咨询师。支付成功后预约正式生效。<?php endif; ?></p>
      </div>
      <div class="booking-steps" aria-label="预约步骤">
        <?php if ($timeFirst !== null): $tf = $timeFirst; $tfNo = 1; ?>
        <span class="is-done"><b><?= $tfNo++ ?></b>已选时间</span>
        <?php if (count($tf['services']) > 1 || (int)($tf['services'][0]['id'] ?? 0) > 0): ?>
        <i></i><span class="<?= $tf['needService'] ? 'is-current' : 'is-done' ?>"><b><?= $tfNo++ ?></b>选择项目</span>
        <?php endif; ?>
        <i></i><span class="<?= $tf['needMethod'] ? 'is-current' : ($tf['methods'] ? 'is-done' : '') ?>"><b><?= $tfNo++ ?></b>选择方式</span>
        <?php if ($tf['storeStep']): ?>
        <i></i><span class="<?= $tf['needStore'] ? 'is-current' : 'is-done' ?>"><b><?= $tfNo++ ?></b>选择门店</span>
        <?php endif; ?>
        <i></i><span class="<?= $tf['ready'] ? 'is-current' : '' ?>"><b><?= $tfNo ?></b>确认支付</span>
        <?php elseif ($services): ?>
        <span class="<?= $serviceId ? 'is-done' : 'is-current' ?>"><b>1</b>选择项目</span>
        <i></i>
        <span class="<?= ($serviceId && $method) ? ($storeStep ? 'is-done' : 'is-current') : '' ?>"><b>2</b>选择方式</span>
        <?php if ($storeStep): ?>
        <i></i>
        <span class="<?= $needStore ? '' : 'is-current' ?>"><b>3</b>选择门店</span>
        <?php endif; ?>
        <i></i>
        <span class="<?= ($serviceId && $method && $availability) ? 'is-current' : '' ?>"><b><?= $slotStepNo ?></b>选择时段</span>
        <?php else: ?>
        <span class="<?= $method ? '' : 'is-current' ?>"><b>1</b>选择方式</span>
        <i></i>
        <span class="<?= $legacyAvailability ? 'is-current' : '' ?>"><b>2</b>选择时段</span>
        <?php endif; ?>
      </div>
    </header>

    <?php $flashes = app\Core\Session::takeFlashes(); foreach ($flashes as $f): ?>
    <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
    <?php endforeach; ?>

    <?php if ($timeFirst !== null): $tfStep = 2; ?>
    <div class="booking-context-bar">
      <div><b>已选时间：<?= e(date('n月j日', strtotime((string)$tf['date']))) ?> <?= e($tf['label']) ?></b><span><?php
        $tfMethodNames = [];
        foreach ($tf['services'] as $option) foreach ($option['methods'] as $m) $tfMethodNames[(string)$m['method']] = true;
        $tfNames = array_keys($tfMethodNames);
        if (count($tf['services']) > 1): ?><?= e((string)($selectedCounselor['name'] ?? '')) ?> 的这个时间有 <?= count($tf['services']) ?> 个项目可约。<?php elseif ($tfNames): ?><?= e((string)($selectedCounselor['name'] ?? '')) ?> 的这个时间可约：<?= e(implode('、', $tfNames)) ?>。<?php else: ?><?= e((string)($selectedCounselor['name'] ?? '')) ?> 的这个时间暂无可约报价。<?php endif; ?></span></div>
      <a href="<?= e($tf['changeUrl']) ?>">更换时间</a>
    </div>

    <?php if ((int)$tf['offers'] === 0): ?>
    <section class="booking-wizard-section">
      <div class="booking-empty-state">
        <b>这个时间已经约满</b>
        <span>可<a href="<?= e($tf['changeUrl']) ?>">换个别的时间</a>，或<a href="<?= e(url('/booking/apply')) ?>">提交预约申请</a>由机构帮你协调。</span>
      </div>
    </section>
    <?php else: ?>
      <?php if (count($tf['services']) > 1 || (int)($tf['services'][0]['id'] ?? 0) > 0): ?>
      <section class="booking-wizard-section">
        <div class="booking-section-heading"><span><?= str_pad((string)$tfStep++, 2, '0', STR_PAD_LEFT) ?></span><div><h2>咨询项目</h2><p>只列出这个时间真正可约的项目。</p></div></div>
        <div class="booking-service-grid">
          <?php foreach ($tf['services'] as $option): $oid = (int)$option['id']; ?>
          <a class="booking-service-option<?= $oid === $serviceId ? ' is-selected' : '' ?>"
             href="<?= e($tfUrl(['service' => $oid, 'method' => $oid === $serviceId ? $method : '', 'store' => 0])) ?>">
            <b><?= e($option['name']) ?></b>
            <span><?= e($option['price_text']) ?> · <?= count($option['methods']) ?> 种方式</span>
          </a>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($tf['services'] !== []): ?>
      <section class="booking-wizard-section">
        <div class="booking-section-heading"><span><?= str_pad((string)$tfStep++, 2, '0', STR_PAD_LEFT) ?></span><div><h2>咨询方式</h2><p><?= $tf['needService'] ? '请先选择咨询项目，再选方式。' : '线上咨询不关联门店；到院咨询会显示具体门店。' ?></p></div></div>
        <?php if ($tf['needService']): ?>
          <div class="booking-empty-state"><b>请先选择咨询项目</b><span>不同项目可约的方式与价格不一样。</span></div>
        <?php else: ?>
        <div class="booking-service-grid">
          <?php foreach ($tf['methods'] as $option): $modeName = (string)$option['method']; ?>
          <a class="booking-service-option<?= $modeName === $method ? ' is-selected' : '' ?>"
             href="<?= e($tfUrl(['service' => $serviceId, 'method' => $modeName, 'store' => 0])) ?>">
            <b><?= e($modeName) ?></b>
            <span><?= e((string)$option['price_text']) ?><?= $modeName === '面对面' ? ' · ' . count($option['stores']) . ' 个门店' : '' ?></span>
          </a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if ($tf['storeStep']): ?>
      <section class="booking-wizard-section booking-store-section">
        <div class="booking-section-heading"><span><?= str_pad((string)$tfStep++, 2, '0', STR_PAD_LEFT) ?></span><div><h2>到院门店</h2><p>同一时间有多个门店可约，价格可能不同，请先选门店。</p></div></div>
        <?php if ($tf['needMethod']): ?>
          <div class="booking-empty-state"><b>请先选择咨询方式</b><span>选择「面对面」后才需要选门店。</span></div>
        <?php else: ?>
        <div class="booking-store-grid">
          <?php foreach ($tf['stores'] as $option): $oid = (int)$option['id']; ?>
          <a class="booking-store-option<?= $oid === $storeId ? ' is-selected' : '' ?>"
             href="<?= e($tfUrl(['service' => $serviceId, 'method' => $method, 'store' => $oid])) ?>">
            <b><?= e((string)($option['name'] !== '' ? $option['name'] : '由机构安排门店')) ?></b>
            <span><?= e((string)$option['price_text']) ?></span>
          </a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <section class="booking-wizard-section booking-tf-confirm-section">
        <div class="booking-section-heading"><span><?= str_pad((string)$tfStep, 2, '0', STR_PAD_LEFT) ?></span><div><h2>确认并支付</h2><p>支付成功后预约正式生效，系统会同时把确认信息发给你和咨询师。</p></div></div>
        <?php if ($tf['ready']): ?>
        <div class="booking-tf-summary">
          <?php
            $tfServiceName = ''; $tfMethodPrice = ''; $tfStorePrice = '';
            foreach ($tf['services'] as $option) if ((int)$option['id'] === $serviceId) $tfServiceName = (string)$option['name'];
            if ($serviceId === 0) $tfServiceName = '';
            foreach ($tf['methods'] as $option) if ((string)$option['method'] === $method) $tfMethodPrice = (string)$option['price_text'];
            foreach ($tf['stores'] as $option) if ((int)$option['id'] === $storeId) $tfStorePrice = (string)$option['price_text'];
            $tfPrice = $tfStorePrice !== '' ? $tfStorePrice : $tfMethodPrice;
            $tfStoreName = '';
            foreach ($tf['stores'] as $option) if ((int)$option['id'] === $storeId) $tfStoreName = (string)$option['name'];
          ?>
          <div><b><?= e((string)($selectedCounselor['name'] ?? '')) ?></b><span><?= e(date('n月j日 D', strtotime((string)$tf['date']))) ?> <?= e($tf['label']) ?></span></div>
          <div><b><?= e($metaLine([$tfServiceName, $method, $method === '面对面' && $tfStoreName !== '' ? $tfStoreName : ''])) ?></b><span>应付 <?= e($tfPrice) ?></span></div>
          <a class="btn btn-primary btn-lg" href="<?= e($tf['confirmUrl']) ?>">确认并支付</a>
        </div>
        <?php else: ?>
        <div class="booking-empty-state"><b>还差一步就能支付</b><span><?= $tf['needService'] ? '请先选择咨询项目。' : ($tf['needMethod'] ? '请先选择咨询方式。' : '请先选择到院门店。') ?></span></div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
    <?php else: ?>
    <?php if (!empty($selectedCounselor)): ?>
    <div class="booking-context-bar">
      <div><b>指定咨询师：<?= e($selectedCounselor['name']) ?></b><span>仅显示 <?= e($selectedCounselor['name']) ?> 实际提供的项目和可约时段。</span></div>
      <a href="<?= e(url('/booking')) ?>">查看全部咨询师</a>
    </div>
    <?php endif; ?>

    <div class="booking-wizard-grid">
      <section class="booking-wizard-section">
        <div class="booking-section-heading"><span>01</span><div><h2>咨询项目</h2><p><?= $services ? '不确定项目时，可先选择最常见的“个体咨询”。' : '完成咨询师与服务项目的关联后，这里会按项目筛选可约咨询师。' ?></p></div></div>
      <?php if ($services): ?>
        <div class="booking-service-grid">
          <?php foreach ($services as $service): $sid=(int)$service['id']; ?>
          <a class="booking-service-option<?= $sid === $serviceId ? ' is-selected' : '' ?>" href="<?= e($buildUrl(['service'=>$sid,'method'=>$sid===$serviceId?$method:''])) ?>">
            <b><?= e($service['name']) ?></b>
            <span><?= e(\app\Services\BookingPricing::formatRange((float)($service['price_from'] ?? 0) ?: null, (float)($service['price_to'] ?? 0) ?: null)) ?></span>
          </a>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="booking-empty-state">
          <b>机构尚未完成“咨询师—服务项目”关联</b>
          <span>当前先按咨询师通用时段开放预约；关联完成后，这里会自动切换为服务优先。</span>
        </div>
      <?php endif; ?>
      </section>

      <section class="booking-wizard-section">
        <div class="booking-section-heading"><span>02</span><div><h2>咨询方式</h2><p>线上咨询不关联门店；到院咨询会显示具体门店。</p></div></div>
        <div class="chip-row booking-method-row">
          <?php foreach ($methods as $mode): $methodLinkable = !$services || $serviceId; ?>
          <a class="booking-method-option<?= $mode === $method ? ' is-selected' : '' ?><?= $methodLinkable ? '' : ' is-disabled' ?>"
             <?= $methodLinkable ? 'href=' . e($buildUrl(['service'=>$serviceId,'method'=>$mode])) : 'aria-disabled="true"' ?>>
            <?= e($mode) ?>
          </a>
          <?php endforeach; ?>
        </div>
      </section>
    </div>

    <?php if ($storeStep): ?>
    <section class="booking-wizard-section booking-store-section">
      <div class="booking-section-heading"><span>03</span><div><h2>到院门店</h2><p>先选门店，再看该门店的可约时段；不同门店的价格与咨询师可能不同。</p></div></div>
      <div class="booking-store-grid">
        <?php foreach ($storeOptions as $option): $oid = (int)$option['id']; $active = $storeChosen && $oid === $storeId; ?>
        <a class="booking-store-option<?= $active ? ' is-selected' : '' ?>"
           href="<?= e(url('/booking' . '?' . http_build_query(array_filter([
               'counselor' => $counselorId ?: null, 'service' => $serviceId, 'method' => $method, 'store' => $oid,
           ], static function ($value): bool { return $value !== null && $value !== ''; })))) ?>">
          <b><?= e($option['name']) ?></b>
          <span><?= (int)$option['counselors'] ?> 位咨询师 · <?= (int)$option['slots'] ?> 个时段 · <?= e($option['price_text']) ?></span>
          <em>最早 <?= e($option['ymd']) ?> <?= e($option['first']) ?></em>
        </a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="booking-wizard-section booking-availability-section">
      <div class="booking-section-heading"><span><?= str_pad((string)$slotStepNo, 2, '0', STR_PAD_LEFT) ?></span><div><h2>可约咨询师与时段</h2><p><?= $storeStep ? '已按所选项目、方式与门店筛选，芯片上只显示时间与价格。' : '时段价格已按咨询师、项目、渠道和优惠规则计算。' ?></p></div></div>

      <?php if (!$services && $legacyNeedMethod): ?>
        <div class="booking-empty-state">
          <b>请先在上方选择咨询方式</b>
          <span>选定方式后，这里只列该方式实际可约的时段，不混排其他方式的空位。</span>
        </div>
      <?php elseif (!$services && !$legacyAvailability): ?>
        <div class="booking-empty-state">
          <b>未来两周暂无可约时段</b>
          <span>可<a href="<?= e(url('/booking/apply')) ?>">提交预约申请</a>，由机构帮你协调时间。</span>
        </div>
      <?php elseif (!$services): ?>
        <div class="booking-counselor-list">
          <?php foreach ($legacyAvailability as $group): $c=$group['counselor']; ?>
          <article class="booking-counselor-group">
            <header class="booking-counselor-group-head">
              <?php if (!empty($c['avatar'])): ?>
              <img src="<?= e(thumb((string)$c['avatar'])) ?>" alt="<?= e($c['name']) ?>">
              <?php else: ?><span class="booking-avatar-fallback"><?= e(mb_substr($c['name'],0,1)) ?></span><?php endif; ?>
              <div><h3><a href="<?= e(url('/counselors/' . rawurlencode($c['slug']))) ?>"><?= e($c['name']) ?></a></h3><p><?= e($metaLine([(string)($c['title'] ?? ''), '最早 ' . (string)$group['first_slot']['label']])) ?></p></div>
            </header>
            <div class="booking-day-list">
              <?php foreach (array_slice($group['days'],0,7) as $day): ?>
              <div class="booking-day-row">
                <div class="booking-day-label"><b><?= e($day['md']) ?></b><span><?= e($day['week']) ?></span></div>
                <div class="chip-row">
                  <?php foreach (array_slice($day['slots'],0,8) as $slot):
                    $slotMethod = (string)($slot['method'] ?? $method);
                    $legacyStoreId = (int)($slot['store_id'] ?? 0);
                  ?>
                  <a class="booking-slot-option" href="<?= e($confirmUrl(['counselor'=>$c['id'],'date'=>$day['ymd'],'start'=>$slot['start'],'service'=>0,'method'=>$slotMethod,'store'=>$legacyStoreId])) ?>">
                    <b><?= e($slot['label']) ?></b>
                    <span><?= e($slotMethod !== '' ? $slotMethod . ' · ' : '') ?><?= e(\app\Services\BookingPricing::formatCents($slot['price_cents'] ?? null)) ?></span>
                    <?php if ($slotMethod === '面对面' && $legacyStoreId > 0 && !empty($storeNames[$legacyStoreId])): ?>
                    <em><?= e($storeNames[$legacyStoreId]) ?></em>
                    <?php endif; ?>
                  </a>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      <?php elseif (!$serviceId || !$method): ?>
        <div class="booking-empty-state">请先选择咨询项目和咨询方式。</div>
      <?php elseif ($needStore): ?>
        <div class="booking-empty-state">请先在上方选择到院门店，再查看该门店的可约时段。</div>
      <?php elseif (!$availability): ?>
        <div class="booking-empty-state">
          <b>当前条件下没有可约时段</b>
          <span>可更换咨询师方式，或<a href="<?= e(url('/booking/apply')) ?>">提交预约申请</a>，由机构帮你协调时间。</span>
        </div>
      <?php else: ?>
        <div class="booking-counselor-list">
          <?php foreach ($availability as $group): $c=$group['counselor']; ?>
          <article class="booking-counselor-group">
            <header class="booking-counselor-group-head">
              <?php if (!empty($c['avatar'])): ?>
              <img src="<?= e(thumb((string)$c['avatar'])) ?>" alt="<?= e($c['name']) ?>">
              <?php else: ?><span class="booking-avatar-fallback"><?= e(mb_substr($c['name'],0,1)) ?></span><?php endif; ?>
              <div>
                <h3><a href="<?= e(url('/counselors/' . rawurlencode($c['slug']))) ?>"><?= e($c['name']) ?></a></h3>
                <p><?= e($metaLine([(string)($c['title'] ?? ''), '最早 ' . (string)$group['first_slot']['label'],
                    \app\Services\BookingPricing::formatCents((int)($group['first_slot']['price_cents'] ?? 0))])) ?></p>
              </div>
            </header>

            <div class="booking-day-list">
              <?php foreach (array_slice($group['days'],0,7) as $day): ?>
              <div class="booking-day-row">
                <div class="booking-day-label"><b><?= e($day['md']) ?></b><span><?= e($day['week']) ?></span></div>
                <div class="chip-row">
                  <?php foreach (array_slice($day['slots'],0,8) as $slot):
                    $slotServiceId=(int)$slot['service_id'];
                    $storeId=(int)($slot['store_id'] ?? 0);
                    $url=$confirmUrl(['counselor'=>$c['id'],'date'=>$day['ymd'],'start'=>$slot['start'],'service'=>$slotServiceId,'method'=>$method,'store'=>$storeId]);
                  ?>
                  <a class="booking-slot-option" href="<?= e($url) ?>">
                    <b><?= e($slot['label']) ?></b>
                    <span><?= e(\app\Services\BookingPricing::formatCents((int)($slot['price_cents'] ?? 0))) ?></span>
                  </a>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <div class="booking-guide">
      <p>支付成功后预约正式生效；未支付时段仅临时保留 15 分钟。开始前 24 小时以上可在会员中心改期或退款。</p>
      <a href="<?= e(url('/booking/prepare')) ?>" target="_blank" rel="noopener">查看取消改期规则 →</a>
    </div>
  </div>
</section>
<style>
.booking-context-bar{display:flex;justify-content:space-between;gap:18px;align-items:center;margin-bottom:18px;padding:14px 18px;border:1px solid var(--border);border-radius:13px;background:var(--surface)}
.booking-context-bar div{display:flex;gap:10px;align-items:baseline;flex-wrap:wrap}
.booking-context-bar span{color:var(--text-soft);font-size:13px}
.booking-context-bar a{color:var(--primary-deep);font-weight:650;text-decoration:none}
.booking-wizard-grid{display:grid;grid-template-columns:1fr 320px;gap:24px;margin-bottom:24px}
.booking-wizard-section{padding:24px 26px;border:1px solid var(--border);border-radius:16px;background:var(--surface)}
.booking-availability-section{margin-bottom:18px}
.booking-service-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px}
.booking-service-option,.booking-method-option,.booking-slot-option{display:flex;text-decoration:none;color:inherit;border:1px solid var(--border);border-radius:12px;background:#fff}
.booking-service-option{flex-direction:column;gap:6px;padding:16px}
.booking-service-option b,.booking-slot-option b{font-size:15px}
.booking-service-option span,.booking-slot-option span,.booking-slot-option em{color:var(--text-soft);font-size:12px;font-style:normal}
.booking-service-option.is-selected,.booking-method-option.is-selected,.booking-slot-option:hover{border-color:var(--primary);background:var(--primary-soft);box-shadow:0 0 0 2px rgba(42,157,143,.08)}
.booking-store-section{margin-bottom:18px}.booking-store-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
.booking-tf-summary{display:grid;grid-template-columns:1fr 1.2fr auto;gap:14px;align-items:center}
.booking-tf-summary b{display:block;font-size:15px}
.booking-tf-summary span{display:block;color:var(--text-soft);font-size:12.5px}
.booking-tf-confirm-section{margin-top:18px}
@media (max-width:640px){.booking-tf-summary{grid-template-columns:1fr;gap:10px}.booking-tf-summary .btn{width:100%;text-align:center}}
.booking-store-option{display:flex;flex-direction:column;gap:5px;padding:15px 17px;border:1px solid var(--border);border-radius:12px;background:#fff;text-decoration:none;color:inherit}
.booking-store-option b{font-size:15px}
.booking-store-option span{color:var(--text-soft);font-size:12.5px}
.booking-store-option em{color:var(--text-muted);font-size:12px;font-style:normal}
.booking-store-option:hover{border-color:var(--primary)}
.booking-store-option.is-selected{border-color:var(--primary);background:var(--primary-soft);box-shadow:0 0 0 2px rgba(42,157,143,.08)}
.booking-method-row{gap:10px}
.booking-method-option{padding:13px 18px;font-weight:650}
.booking-method-option.is-disabled{opacity:.45;pointer-events:none}
.booking-empty-state{display:grid;gap:8px;place-items:center;padding:46px 20px;border:1px dashed var(--border-strong);border-radius:14px;color:var(--text-soft);text-align:center}
.booking-empty-state b{color:var(--text)}
.booking-counselor-list{display:grid;gap:16px}
.booking-counselor-group{padding:20px;border:1px solid var(--border);border-radius:14px}
.booking-counselor-group-head{display:flex;gap:14px;align-items:center;margin-bottom:16px}
.booking-counselor-group-head img,.booking-avatar-fallback{width:54px;height:54px;border-radius:16px;object-fit:cover}
.booking-avatar-fallback{display:grid;place-items:center;background:var(--primary);color:#fff;font-weight:700}
.booking-counselor-group-head h3{margin:0;font-size:18px}
.booking-counselor-group-head h3 a{color:inherit;text-decoration:none}
.booking-counselor-group-head p{margin:4px 0 0;color:var(--text-soft);font-size:13px}
.booking-day-list{display:grid;gap:12px}
.booking-day-row{display:grid;grid-template-columns:70px minmax(0,1fr);gap:14px;align-items:start}
.booking-day-label{display:flex;flex-direction:column;padding-top:7px}
.booking-day-label span{color:var(--text-muted);font-size:12px}
.booking-slot-option{flex-direction:column;gap:2px;padding:9px 12px}
@media(max-width:900px){.booking-wizard-grid{grid-template-columns:1fr}.booking-wizard-section{padding:20px 18px}.booking-day-row{grid-template-columns:60px minmax(0,1fr)}.booking-context-bar{align-items:flex-start;flex-direction:column}}
</style>
