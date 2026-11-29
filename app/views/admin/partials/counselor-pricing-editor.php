<?php
/** 咨询师项目、门店与动态价格配置 */
$pricingServices = is_array($pricingServices ?? null) ? $pricingServices : [];
$pricingStores = is_array($pricingStores ?? null) ? $pricingStores : [];
$pricingDefaultStore = (int)($pricingDefaultStore ?? 0);
$pricingStoreIds = array_keys($pricingStores);
$pricingServicePrices = is_array($pricingServicePrices ?? null) ? $pricingServicePrices : [];
$pricingStorePrices = is_array($pricingStorePrices ?? null) ? $pricingStorePrices : [];
$pricingRules = is_array($pricingRules ?? null) ? $pricingRules : [];
$pricingCalendar = is_array($pricingCalendar ?? null) ? $pricingCalendar : [];
$pricingCanManageRelations = !empty($pricingCanManageRelations);
$pricingEditorSeq = ($pricingEditorSeq ?? 0) + 1;
$pricingEditorId = 'counselor-pricing-' . $pricingEditorSeq;
$pricingMoney = static function ($cents): string {
    return (int)$cents > 0 ? number_format((int)$cents / 100, 2, '.', '') : '';
};
?>
<style>
.counselor-pricing-editor { min-width: 0; margin-top: 18px; padding-top: 18px; border-top: 1px solid var(--border); }
.counselor-pricing-editor h3 { margin: 18px 0 8px; }
.counselor-pricing-editor .table-wrap { overflow-x: auto; }
.counselor-pricing-editor .table { min-width: 820px; }
.counselor-pricing-editor .table input, .counselor-pricing-editor .table select { width: 100%; min-width: 82px; padding: 7px 8px; border: 1px solid var(--border); border-radius: 7px; background: #fff; }
.counselor-pricing-editor .pricing-rule-row td { vertical-align: middle; }
.counselor-pricing-editor .pricing-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px; }
.counselor-pricing-editor .pricing-store-prices { margin-top: 12px; padding: 12px; border: 1px solid var(--border); border-radius: 9px; }
</style>
<div class="field field-full counselor-pricing-editor" id="<?= e($pricingEditorId) ?>">
  <span class="label">项目与价格配置</span>
  <span class="hint">固定价优先于门店项目价；未设固定价时依次采用门店项目价、旧分时命中价、渠道价、项目默认价、全站服务价。动态价只在未设排班固定价时叠加。</span>

  <?php if ($pricingCanManageRelations): ?>
  <h3>多门店执业</h3>
  <div class="chip-row">
    <?php foreach ($pricingStores as $storeId => $storeName): ?>
    <label class="mode-option"><input type="checkbox" name="store_ids[]" value="<?= (int)$storeId ?>" <?= in_array((int)$storeId, $pricingStoreIds, true) ? 'checked' : '' ?>><?= e((string)$storeName) ?></label>
    <?php endforeach; ?>
  </div>
  <label class="field" style="max-width:320px;margin-top:8px"><span class="label">默认执业门店</span>
    <select name="store_id" data-pricing-default-store>
      <option value="0">不指定</option>
      <?php foreach ($pricingStores as $storeId => $storeName): ?>
      <option value="<?= (int)$storeId ?>" <?= $pricingDefaultStore === (int)$storeId ? 'selected' : '' ?>><?= e((string)$storeName) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php else: ?>
    <?php foreach ($pricingStoreIds as $storeId): ?><input type="hidden" name="store_ids[]" value="<?= (int)$storeId ?>"><?php endforeach; ?>
    <input type="hidden" name="store_id" value="<?= $pricingDefaultStore ?>">
    <p class="hint">可在已获授权的门店设置价格；执业门店由机构管理员调整。</p>
  <?php endif; ?>

  <h3>项目价格（元/次）</h3>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>项目</th><th>默认价</th><th>视频 / 电话价</th><th>面对面价</th></tr></thead>
      <tbody>
      <?php foreach ($pricingServices as $service): $sid = (int)$service['id']; $prices = $pricingServicePrices[$sid] ?? []; ?>
        <tr>
          <td><?= e((string)$service['name']) ?><br><span class="muted">全站参考 <?= e(\app\Services\BookingPricing::formatRange($service['price_from'] ?? null, $service['price_to'] ?? null)) ?></span></td>
          <?php foreach (['default' => '默认价', 'online' => '视频电话价', 'offline' => '面对面价'] as $key => $label): ?>
          <td><input type="number" name="service_price_details[<?= $sid ?>][<?= e($key) ?>]" value="<?= e($pricingMoney($prices[$key] ?? 0)) ?>" min="0" max="1000000" step="0.01" aria-label="<?= e((string)$service['name'] . $label) ?>" placeholder="留空沿用"></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      <?php if (!$pricingServices): ?><tr><td colspan="4" class="empty">请先关联服务项目</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

  <h3>门店项目价（元/次）</h3>
  <?php if ($pricingStoreIds && $pricingServices): ?>
    <?php foreach ($pricingStoreIds as $storeId): ?>
    <div class="pricing-store-prices">
      <b><?= e((string)($pricingStores[$storeId] ?? '')) ?></b>
      <div class="chip-row" style="margin-top:8px">
      <?php foreach ($pricingServices as $service): $sid = (int)$service['id']; ?>
        <label class="field" style="min-width:190px"><span class="label"><?= e((string)$service['name']) ?></span><input type="number" name="store_service_prices[<?= (int)$storeId ?>][<?= $sid ?>]" value="<?= e($pricingMoney($pricingStorePrices[(int)$storeId][$sid] ?? 0)) ?>" min="0" max="1000000" step="0.01" placeholder="留空按渠道价"></label>
      <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  <?php else: ?><p class="muted">关联门店和服务项目后可分别定价。</p><?php endif; ?>

  <h3>动态价格规则</h3>
  <p class="hint">同一用途只应用一条最具体规则；固定价直接替换基数，折扣价在基数上向下取整到分。优先级仅在具体程度相同时生效。</p>
  <div class="table-wrap">
    <table class="table pricing-rules-table">
      <thead><tr><th>名称</th><th>用途</th><th>项目</th><th>门店</th><th>渠道</th><th>日期类别</th><th>星期</th><th>开始日期</th><th>结束日期</th><th>开始时段</th><th>结束时段</th><th>类型</th><th>价格 / 折扣</th><th>优先级</th><th>启用</th><th>操作</th></tr></thead>
      <tbody data-pricing-rule-rows>
      <?php foreach ($pricingRules as $index => $rule): ?>
        <?php require __DIR__ . '/counselor-pricing-rule-row.php'; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="pricing-actions">
    <button class="btn btn-sm btn-ghost" type="button" data-pricing-rule-add>添加动态规则</button>
  </div>
  <p class="hint">工作日引流价：仅有效会员可用，每个会员每个自然周仅一次，跨咨询师、门店、项目和渠道共享；退款不返还已使用的优惠资格。</p>

  <?php if ($pricingCanManageRelations): ?>
  <h3>全站预约日历</h3>
  <p class="hint">用于覆盖星期默认分类。这里只新增或更新所列日期，不会清除其他节假日。</p>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>日期</th><th>分类</th><th>名称</th><th>操作</th></tr></thead>
      <tbody data-pricing-calendar-rows>
      <?php foreach ($pricingCalendar as $date => $day): ?>
        <tr data-pricing-calendar-row>
          <td><input type="date" name="calendar_days[__DATE__][date]" value="<?= e((string)$date) ?>" aria-label="日历日期"></td>
          <td><select name="calendar_days[__DATE__][day_class]" aria-label="日期分类"><?php foreach (['workday'=>'工作日','weekend'=>'周末','holiday'=>'节假日'] as $key => $label): ?><option value="<?= e($key) ?>" <?= (string)$day['day_class'] === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
          <td><input type="text" name="calendar_days[__DATE__][name]" value="<?= e((string)($day['name'] ?? '')) ?>" maxlength="80" aria-label="日期名称"></td>
          <td><button class="btn btn-sm btn-ghost" type="button" data-pricing-calendar-remove>删除</button></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="pricing-actions"><button class="btn btn-sm btn-ghost" type="button" data-pricing-calendar-add>添加日历日期</button></div>
  <?php endif; ?>
<template data-pricing-rule-template>
  <?php $rule = ['id' => 0, 'name' => '', 'purpose' => 'normal', 'service_id' => 0, 'store_id' => 0, 'method' => 'all', 'day_class' => 'any', 'weekday' => 0, 'start_date' => '', 'end_date' => '', 'start_time' => '', 'end_time' => '', 'rule_type' => 'fixed', 'value_cents' => 0, 'percent_off' => 0, 'priority' => 0, 'status' => 1]; $index = '__INDEX__'; require __DIR__ . '/counselor-pricing-rule-row.php'; ?>
</template>
<?php if ($pricingCanManageRelations): ?>
<template data-pricing-calendar-template>
  <tr data-pricing-calendar-row>
    <td><input type="date" name="calendar_days[__DATE__][date]" aria-label="日历日期"></td>
    <td><select name="calendar_days[__DATE__][day_class]" aria-label="日期分类"><option value="workday">工作日</option><option value="weekend">周末</option><option value="holiday" selected>节假日</option></select></td>
    <td><input type="text" name="calendar_days[__DATE__][name]" maxlength="80" aria-label="日期名称"></td>
    <td><button class="btn btn-sm btn-ghost" type="button" data-pricing-calendar-remove>删除</button></td>
  </tr>
</template>
<?php endif; ?>
</div>
<script>
(function () {
  var root = document.getElementById(<?= json_encode($pricingEditorId) ?>);
  if (!root) return;
  function renumber(selector, attr, prefix) {
    Array.prototype.forEach.call(root.querySelectorAll(selector), function (row, index) {
      var key = prefix + index;
      row.setAttribute(attr, key);
      row.querySelectorAll('[name]').forEach(function (field) { field.name = field.name.replace(new RegExp('^(price_rules|calendar_days)\\[[^\\]]+\\]'), '$1[' + key + ']'); });
    });
  }
  function addFrom(templateSelector, bodySelector, attr, prefix) {
    var template = root.querySelector(templateSelector);
    var body = root.querySelector(bodySelector);
    var fragment = template.content.cloneNode(true);
    renumber(bodySelector + ' tr', attr, prefix);
    var key = prefix + body.children.length;
    fragment.querySelectorAll('[name]').forEach(function (field) {
      field.name = field.name.replace(new RegExp('^(price_rules|calendar_days)\\[[^\\]]+\\]'), '$1[' + key + ']');
    });
    var row = fragment.querySelector('tr');
    if (row) row.setAttribute(attr, key);
    body.appendChild(fragment);
  }
  root.querySelector('[data-pricing-rule-add]').addEventListener('click', function () { addFrom('[data-pricing-rule-template]', '[data-pricing-rule-rows]', 'data-pricing-rule', 'rule_'); });
  var calendarAdd = root.querySelector('[data-pricing-calendar-add]');
  if (calendarAdd) calendarAdd.addEventListener('click', function () { addFrom('[data-pricing-calendar-template]', '[data-pricing-calendar-rows]', 'data-pricing-calendar', 'day_'); });
  root.addEventListener('click', function (event) {
    var button = event.target.closest('[data-pricing-rule-remove], [data-pricing-calendar-remove]');
    if (!button) return;
    var row = button.closest('tr');
    if (row) row.remove();
  });
  renumber('[data-pricing-rule-rows] tr', 'data-pricing-rule', 'rule_');
  renumber('[data-pricing-calendar-rows] tr', 'data-pricing-calendar', 'day_');
  root.addEventListener('change', function (event) {
    if (!event.target.matches('[name$="[rule_type]"]')) return;
    var row = event.target.closest('tr');
    var value = row.querySelector('[name$="[value]"]');
    var percent = row.querySelector('[name$="[percent_off]"]');
    if (value) value.disabled = event.target.value !== 'fixed';
    if (percent) percent.disabled = event.target.value !== 'percent_off';
  });
  root.querySelectorAll('[name$="[rule_type]"]').forEach(function (field) { field.dispatchEvent(new Event('change')); });
}());
</script>
