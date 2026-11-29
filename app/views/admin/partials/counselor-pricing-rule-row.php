<?php
$rule = is_array($rule ?? null) ? $rule : [];
$index = (string)($index ?? '__INDEX__');
$pricingServices = is_array($pricingServices ?? null) ? $pricingServices : [];
$pricingStores = is_array($pricingStores ?? null) ? $pricingStores : [];
$pricingMoney = $pricingMoney ?? static function ($cents): string { return (int)$cents > 0 ? number_format((int)$cents / 100, 2, '.', '') : ''; };
$ruleName = 'price_rules[' . $index . ']';
?>
<tr data-pricing-rule="<?= e($index) ?>">
  <td><input type="text" name="<?= e($ruleName) ?>[name]" value="<?= e((string)($rule['name'] ?? '')) ?>" maxlength="80" placeholder="如：周末价"></td>
  <td><select name="<?= e($ruleName) ?>[purpose]"><option value="normal" <?= (string)($rule['purpose'] ?? 'normal') === 'normal' ? 'selected' : '' ?>>普通动态价</option><option value="promo" <?= (string)($rule['purpose'] ?? '') === 'promo' ? 'selected' : '' ?>>工作日引流价</option></select></td>
  <td><select name="<?= e($ruleName) ?>[service_id]"><option value="0">全部项目</option><?php foreach ($pricingServices as $service): ?><option value="<?= (int)$service['id'] ?>" <?= (int)($rule['service_id'] ?? 0) === (int)$service['id'] ? 'selected' : '' ?>><?= e((string)$service['name']) ?></option><?php endforeach; ?></select></td>
  <td><select name="<?= e($ruleName) ?>[store_id]"><option value="0">不限门店</option><?php foreach ($pricingStores as $storeId => $storeName): ?><option value="<?= (int)$storeId ?>" <?= (int)($rule['store_id'] ?? 0) === (int)$storeId ? 'selected' : '' ?>><?= e((string)$storeName) ?></option><?php endforeach; ?></select></td>
  <td><select name="<?= e($ruleName) ?>[method]"><?php foreach (['all'=>'全部渠道','online'=>'视频 / 电话','offline'=>'面对面'] as $key => $label): ?><option value="<?= e($key) ?>" <?= (string)($rule['method'] ?? 'all') === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
  <td><select name="<?= e($ruleName) ?>[day_class]"><?php foreach (['any'=>'不限','workday'=>'工作日','weekend'=>'周末','holiday'=>'节假日'] as $key => $label): ?><option value="<?= e($key) ?>" <?= (string)($rule['day_class'] ?? 'any') === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
  <td><select name="<?= e($ruleName) ?>[weekday]"><option value="0">不限</option><?php foreach ([1=>'周一',2=>'周二',3=>'周三',4=>'周四',5=>'周五',6=>'周六',7=>'周日'] as $key => $label): ?><option value="<?= $key ?>" <?= (int)($rule['weekday'] ?? 0) === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
  <td><input type="date" name="<?= e($ruleName) ?>[start_date]" value="<?= e((string)($rule['start_date'] ?? '')) ?>"></td>
  <td><input type="date" name="<?= e($ruleName) ?>[end_date]" value="<?= e((string)($rule['end_date'] ?? '')) ?>"></td>
  <td><input type="time" name="<?= e($ruleName) ?>[start_time]" value="<?= e(substr((string)($rule['start_time'] ?? ''), 0, 5)) ?>"></td>
  <td><input type="time" name="<?= e($ruleName) ?>[end_time]" value="<?= e(substr((string)($rule['end_time'] ?? ''), 0, 5)) ?>"></td>
  <td><select name="<?= e($ruleName) ?>[rule_type]"><option value="fixed" <?= (string)($rule['rule_type'] ?? 'fixed') === 'fixed' ? 'selected' : '' ?>>固定价</option><option value="percent_off" <?= (string)($rule['rule_type'] ?? '') === 'percent_off' ? 'selected' : '' ?>>折扣</option></select></td>
  <td>
    <input type="number" name="<?= e($ruleName) ?>[value]" value="<?= e($pricingMoney($rule['value_cents'] ?? 0)) ?>" min="0.01" max="1000000" step="0.01" aria-label="固定价格（元）" <?= (string)($rule['rule_type'] ?? 'fixed') !== 'fixed' ? 'disabled' : '' ?>>
    <input type="number" name="<?= e($ruleName) ?>[percent_off]" value="<?= (int)($rule['percent_off'] ?? 0) ?>" min="1" max="99" step="1" aria-label="折扣百分比" <?= (string)($rule['rule_type'] ?? 'fixed') !== 'percent_off' ? 'disabled' : '' ?>>
  </td>
  <td><input type="number" name="<?= e($ruleName) ?>[priority]" value="<?= (int)($rule['priority'] ?? 0) ?>" step="1" aria-label="优先级"></td>
  <td><input type="checkbox" name="<?= e($ruleName) ?>[status]" value="1" aria-label="启用规则" <?= empty($rule['status']) ? '' : 'checked' ?>></td>
  <td><button class="btn btn-sm btn-ghost" type="button" data-pricing-rule-remove>删除</button></td>
</tr>
