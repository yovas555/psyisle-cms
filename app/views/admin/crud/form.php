<?php
/** 通用 CRUD 表单
 * @var array $fields  name => [label, type, attrs]
 * @var ?array $row
 */
$isEdit = $row !== null;
$action = $isEdit ? '/admin/' . $baseSeg . '/update/' . $row['id'] : '/admin/' . $baseSeg;
$cats = null;
if (isset($fields['category_id']) && $fields['category_id'][1] === 'category_select') {
    $cats = app\Core\Database::fetchAll("SELECT id, name, type FROM categories WHERE status=1 AND type IN ('article','news') ORDER BY type, sort");
}
$slotRows = [];
$slotServices = [];
$storeNames = [];
if ($baseSeg === 'counselors') {
    $slotCounselorId = $isEdit ? (int)$row['id'] : 0;
    $slotColumns = array_column(app\Core\Database::fetchAll('SHOW COLUMNS FROM counselor_slots'), 'Field');
    $slotServiceIdSelect = in_array('service_id', $slotColumns, true) ? 'service_id' : '0 AS service_id';
    if ($isEdit) {
        $slotRows = app\Core\Database::fetchAll(
            "SELECT id, weekday, start_time, end_time, slot_minutes, service_mode, store_id, {$slotServiceIdSelect}, price_cents
             FROM counselor_slots WHERE counselor_id=? ORDER BY weekday, start_time, id",
            [$slotCounselorId]
        );
    }
    $associationColumns = array_column(app\Core\Database::fetchAll('SHOW COLUMNS FROM counselor_services'), 'Field');
    $associationPriceSelect = in_array('price_cents', $associationColumns, true) ? 'COALESCE(cs.price_cents, 0)' : '0';
    $onlinePriceSelect = in_array('online_price_cents', $associationColumns, true) ? 'COALESCE(cs.online_price_cents, 0)' : '0';
    $offlinePriceSelect = in_array('offline_price_cents', $associationColumns, true) ? 'COALESCE(cs.offline_price_cents, 0)' : '0';
    $slotServices = app\Core\Database::fetchAll(
        "SELECT s.id, s.name, {$associationPriceSelect} AS price_cents, {$onlinePriceSelect} AS online_price_cents, {$offlinePriceSelect} AS offline_price_cents, s.price_from, s.price_to
         FROM services s LEFT JOIN counselor_services cs ON cs.service_id=s.id AND cs.counselor_id=?
         WHERE s.status=1 ORDER BY s.sort, s.id",
        [$slotCounselorId]
    );
    try {
        foreach (app\Core\Database::fetchAll('SELECT id, name FROM stores WHERE status=1 ORDER BY sort, id') as $slotStore) {
            $storeNames[(int)$slotStore['id']] = (string)$slotStore['name'];
        }
    } catch (\Throwable $slotStoreError) {
        $storeNames = [];
    }
    $pricingServices = $slotServices;
    $pricingStores = $storeNames;
    $pricingStoreIds = [];
    $pricingDefaultStore = (int)($row['store_id'] ?? 0);
    $pricingStorePrices = [];
    $pricingServicePrices = [];
    $pricingRules = [];
    $pricingCalendar = [];
    if ($isEdit) {
        $pricingStoreIds = array_map('intval', array_column(\app\Core\Database::fetchAll('SELECT store_id FROM counselor_stores WHERE counselor_id=?', [(int)$row['id']]), 'store_id'));
        if ($pricingDefaultStore > 0 && !in_array($pricingDefaultStore, $pricingStoreIds, true)) $pricingStoreIds[] = $pricingDefaultStore;
        foreach ($pricingServices as $service) {
            $sid = (int)$service['id'];
            $pricingServicePrices[$sid] = [
                'default' => (int)$service['price_cents'],
                'online' => (int)$service['online_price_cents'],
                'offline' => (int)$service['offline_price_cents'],
            ];
        }
        foreach (\app\Core\Database::fetchAll('SELECT store_id,service_id,price_cents FROM counselor_store_services WHERE counselor_id=?', [(int)$row['id']]) as $price) {
            $pricingStorePrices[(int)$price['store_id']][(int)$price['service_id']] = (int)$price['price_cents'];
        }
        $pricingRules = \app\Core\Database::fetchAll('SELECT * FROM booking_price_rules WHERE counselor_id=? ORDER BY purpose, priority DESC, id DESC', [(int)$row['id']]);
        foreach (\app\Core\Database::fetchAll('SELECT date,day_class,name FROM booking_calendar_days ORDER BY date DESC LIMIT 100') as $day) {
            $pricingCalendar[(string)$day['date']] = $day;
        }
    }
}
?>
<form class="form card" method="post" action="<?= e($action) ?>" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <div class="form-grid">
  <?php foreach ($fields as $name => [$label, $type, $attrs]): ?>
    <?php $val = $row[$name] ?? ($attrs['default'] ?? ''); $full = in_array($type, ['textarea','richtext'], true); ?>
    <?php if ($type === 'richtext'): ?>
    <div class="field field-full">
      <span class="label"><?= e($label) ?></span>
      <textarea class="richtext" name="<?= e($name) ?>" rows="10" id="ed-<?= e($name) ?>"><?= e((string)$val) ?></textarea>
      <div class="rt-toolbar">
        <button type="button" data-cmd="bold" title="加粗"><b>B</b></button>
        <button type="button" data-cmd="italic" title="斜体"><i>I</i></button>
        <button type="button" data-cmd="formatBlock" data-val="h2" title="二级标题">H2</button>
        <button type="button" data-cmd="formatBlock" data-val="h3" title="三级标题">H3</button>
        <button type="button" data-cmd="formatBlock" data-val="p" title="正文段落">P</button>
        <button type="button" data-cmd="insertUnorderedList" title="无序列表">• 列表</button>
        <button type="button" data-cmd="insertOrderedList" title="有序列表">1. 列表</button>
        <button type="button" data-cmd="formatBlock" data-val="blockquote" title="引用块">引用</button>
        <button type="button" data-cmd="insertImage" title="从媒体库插图">🖼 插图</button>
        <button type="button" data-cmd="createLink" title="插入链接">🔗 链接</button>
        <button type="button" data-cmd="removeFormat" title="清除所选格式">✕ 格式</button>
        <span class="rt-hint">所见即所得 · 粘贴自动转纯文本 · 入库白名单净化</span>
      </div>
    </div>
    <?php elseif ($type === 'textarea'): ?>
    <label class="field field-full">
      <span class="label"><?= e($label) ?></span>
      <textarea name="<?= e($name) ?>" rows="<?= (int)($attrs['rows'] ?? 3) ?>"><?= e((string)$val) ?></textarea>
      <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
    </label>
    <?php elseif ($type === 'service_multi'): ?>
    <?php
      $selectedServiceIds = [];
      if ($isEdit) {
          $selectedServiceIds = array_map('intval', array_column(\app\Core\Database::fetchAll('SELECT service_id FROM counselor_services WHERE counselor_id=?', [(int)$row['id']]), 'service_id'));
      }
      $serviceOptions = \app\Core\Database::fetchAll('SELECT id, name, price_from, price_to, status FROM services ORDER BY sort, id');
      $servicePriceMap = [];
      foreach (($slotServices ?? []) as $slotService) $servicePriceMap[(int)$slotService['id']] = (int)($slotService['price_cents'] ?? 0);
    ?>
    <fieldset class="field field-full mode-picker">
      <legend class="label"><?= e($label) ?></legend>
      <div class="chip-row">
        <?php foreach ($serviceOptions as $service): ?>
        <label class="mode-option"><input type="checkbox" name="<?= e($name) ?>[]" value="<?= (int)$service['id'] ?>" <?= in_array((int)$service['id'], $selectedServiceIds, true) ? 'checked' : '' ?>><?= e($service['name']) ?><?= $service['status'] ? '' : '（已停用）' ?></label>
        <?php endforeach; ?>
      </div>
      <span class="hint">勾选后可在下方设置默认价、线上价、线下价和动态价；未勾选的项目不会出现在预约选项中。</span>
      <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
    </fieldset>
    <?php elseif ($type === 'mode_multi'): ?>
    <?php $selectedModes = \app\Services\CounselorProfile::modes($val); ?>
    <fieldset class="field field-full mode-picker">
      <legend class="label"><?= e($label) ?></legend>
      <div class="chip-row">
        <?php foreach (\app\Services\CounselorProfile::MODES as $mode): ?>
        <label class="mode-option"><input type="checkbox" name="<?= e($name) ?>[]" value="<?= e($mode) ?>" <?= in_array($mode, $selectedModes, true) ? 'checked' : '' ?>><?= e($mode) ?></label>
        <?php endforeach; ?>
      </div>
      <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
    </fieldset>
    <?php elseif ($type === 'image'): ?>
    <?php $crop = (string)($attrs['crop'] ?? ''); ?>
    <label class="field<?= $crop ? ' field-full' : '' ?>">
      <span class="label"><?= e($label) ?></span>
      <div class="img-pick" data-name="<?= e($name) ?>"<?= $crop ? ' data-crop="' . e($crop) . '" data-upload="' . e((string)($attrs['upload'] ?? '/admin/media/upload')) . '"' : '' ?>>
        <input type="text" name="<?= e($name) ?>" value="<?= e((string)$val) ?>" placeholder="上传或粘贴 /uploads/… 路径">
        <?php if ($crop): ?>
          <button type="button" class="btn btn-sm btn-ghost js-crop">上传并裁剪</button>
          <button type="button" class="btn btn-sm btn-ghost js-recrop" <?= $val ? '' : 'hidden' ?>>重新裁剪</button>
        <?php else: ?>
          <button type="button" class="btn btn-sm btn-ghost js-upload">上传</button>
        <?php endif; ?>
        <img class="img-preview" src="<?= e((string)$val) ?>" alt="当前图片" <?= $val ? '' : 'hidden' ?>>
        <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
      </div>
    </label>
    <?php elseif ($type === 'publish_select'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>">
        <option value="draft" <?= $val === 'draft' ? 'selected' : '' ?>>草稿</option>
        <option value="published" <?= $val === 'published' ? 'selected' : '' ?>>发布</option>
      </select>
    </label>
    <?php elseif ($type === 'store_select'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>">
        <option value="">未指定</option>
        <?php foreach (($storeNames ?? []) as $storeOptionId => $storeOptionName): ?>
        <option value="<?= (int)$storeOptionId ?>" <?= (int)$val === (int)$storeOptionId ? 'selected' : '' ?>><?= e($storeOptionName) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
    </label>
    <?php elseif ($type === 'user_select'): ?>
    <?php /* v2.20.2 咨询师工作台绑定：users 账号下拉（绑定后该账号登录直进咨询师工作台） */ ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>">
        <option value="">未绑定</option>
        <?php foreach (\app\Core\Database::fetchAll('SELECT id, username, display_name FROM users WHERE status=1 ORDER BY username') as $u): ?>
        <option value="<?= (int)$u['id'] ?>" <?= (int)$val === (int)$u['id'] ? 'selected' : '' ?>><?= e(($u['display_name'] ?: $u['username']) . '（' . $u['username'] . '）') ?></option>
        <?php endforeach; ?>
      </select>
      <span class="hint">绑定后该后台账号登录即进入咨询师工作台；同一账号仅可绑定一位咨询师</span>
    </label>
    <?php elseif ($type === 'category_select'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>">
        <option value="">未分类</option>
        <?php foreach (($cats ?: []) as $c): ?>
        <option value="<?= (int)$c['id'] ?>" <?= (int)$val === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php elseif ($type === 'type_select'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>">
        <option value="article" <?= $val === 'article' ? 'selected' : '' ?>>文章栏目</option>
        <option value="news" <?= $val === 'news' ? 'selected' : '' ?>>新闻栏目</option>
        <option value="faq" <?= $val === 'faq' ? 'selected' : '' ?>>FAQ 分类</option>
      </select>
    </label>
    <?php elseif ($type === 'loc_select'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>">
        <option value="header" <?= $val === 'header' ? 'selected' : '' ?>>顶部导航</option>
        <option value="footer" <?= $val === 'footer' ? 'selected' : '' ?>>页脚导航</option>
        <option value="mobile" <?= $val === 'mobile' ? 'selected' : '' ?>>移动端</option>
      </select>
    </label>
    <?php elseif ($type === 'gender_select'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>">
        <option value="">不公开</option>
        <option value="1" <?= (int)$val === 1 ? 'selected' : '' ?>>男</option>
        <option value="2" <?= (int)$val === 2 ? 'selected' : '' ?>>女</option>
      </select>
    </label>
    <?php elseif ($type === 'role_select'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <select name="<?= e($name) ?>" required>
        <?php foreach (app\Core\Database::fetchAll('SELECT id, name FROM roles ORDER BY id') as $role): ?>
        <option value="<?= (int)$role['id'] ?>" <?= (int)$val === (int)$role['id'] ? 'selected' : '' ?>><?= e($role['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php elseif ($type === 'switch'): ?>
    <label class="field switch-field">
      <span class="label"><?= e($label) ?></span>
      <label class="switch"><input type="checkbox" name="<?= e($name) ?>" value="1" <?= ((int)$val) ? 'checked' : '' ?>><i></i></label>
    </label>
    <?php elseif ($type === 'password'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <input type="password" name="<?= e($name) ?>" value="" autocomplete="new-password">
      <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
    </label>
    <?php elseif ($type === 'datetime'): ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <input type="datetime-local" name="<?= e($name) ?>" value="<?= e($val ? date('Y-m-d\TH:i', strtotime((string)$val)) : '') ?>">
      <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
    </label>
    <?php else: ?>
    <label class="field">
      <span class="label"><?= e($label) ?></span>
      <input type="<?= $type === 'decimal' ? 'number' : 'text' ?>" <?= $type === 'decimal' ? 'step="0.01"' : '' ?>
             name="<?= e($name) ?>" value="<?= e((string)$val) ?>"
             <?= !empty($attrs['required']) ? 'required' : '' ?> <?= !empty($attrs['maxlen']) ? 'maxlength="' . (int)$attrs['maxlen'] . '"' : '' ?>>
      <?php if (!empty($attrs['hint'])): ?><span class="hint"><?= e($attrs['hint']) ?></span><?php endif; ?>
    </label>
    <?php endif; ?>
  <?php endforeach; ?>

  <?php if ($baseSeg === 'counselors'): ?>
  <input type="hidden" name="_counselor_form" value="1">
  <?php require __DIR__ . '/../partials/counselor-slot-editor.php'; ?>
  <?php require __DIR__ . '/../partials/counselor-pricing-editor.php'; ?>
  <?php endif; ?>
  <?php /* v2.8.0 插件扩展点：stores-pro 注入门店选择等额外字段 */
    $formExtras = \app\Core\Hook::fire('admin.form.extras', ['baseSeg' => $baseSeg, 'row' => $row, 'html' => ''])['html'] ?? '';
    echo $formExtras; ?>
  </div>

  <div class="form-actions">
    <button class="btn btn-primary" type="submit">保存</button>
    <button class="btn btn-ghost" type="submit" name="_stay" value="1">保存并继续编辑</button>
    <a class="btn btn-ghost" href="/admin/<?= e($baseSeg) ?>">返回列表</a>
    <?php if ($baseSeg === 'articles'): ?><span class="hint">发布时间填未来时间并选「发布」= 定时发布（系统每分钟自动发布）</span><?php endif; ?>
  </div>

  <?php if (!empty($revisions)): ?>
  <div class="panel" style="margin-top:18px">
    <h2>历史修订（保留最近 10 版）</h2>
    <table class="table">
      <tr><th>保存时间</th><th>操作</th></tr>
      <?php foreach ($revisions as $r): ?>
      <tr>
        <td class="muted"><?= e($r['created_at']) ?></td>
        <td>
          <form method="post" action="/admin/articles/<?= (int)$row['id'] ?>/restore-rev/<?= (int)$r['id'] ?>" data-confirm="恢复到该版本？当前内容会先存为新修订。"><?= csrf_field() ?>
            <button class="btn btn-sm btn-ghost" type="submit">恢复此版本</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>
</form>
