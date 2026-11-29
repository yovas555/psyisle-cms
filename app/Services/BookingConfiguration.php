<?php
declare(strict_types=1);

namespace app\Services;

use app\Core\Database;

final class BookingConfiguration
{
    public static function save(
        int $counselorId,
        array $serviceIds,
        array $servicePrices,
        array $storeIds,
        int $defaultStoreId,
        array $storePrices,
        array $rules,
        array $calendarDays
    ): array {
        if ($counselorId <= 0) return [false, '咨询师不存在'];
        try {
            return Database::transaction(static function () use (
                $counselorId, $serviceIds, $servicePrices, $storeIds,
                $defaultStoreId, $storePrices, $rules, $calendarDays
            ): array {
                $counselor = Database::fetch('SELECT id FROM counselors WHERE id=?', [$counselorId]);
                if (!$counselor) return [false, '咨询师不存在'];
                $validServices = array_map('intval', array_column(Database::fetchAll('SELECT id FROM services WHERE status=1'), 'id'));
                $serviceIds = array_values(array_intersect(array_unique(array_map('intval', $serviceIds)), $validServices));
                $validStores = array_map('intval', array_column(Database::fetchAll('SELECT id FROM stores WHERE status=1'), 'id'));
                $storeIds = array_values(array_intersect(array_unique(array_map('intval', $storeIds)), $validStores));
                $defaultStoreId = in_array($defaultStoreId, $storeIds, true) ? $defaultStoreId : 0;
                if ($serviceIds && !array_intersect(array_map('intval', array_keys($servicePrices)), $serviceIds)) {
                    return [false, '项目价格格式不正确'];
                }
                foreach ($servicePrices as $serviceId => $prices) {
                    if (!in_array((int)$serviceId, $serviceIds, true) || !is_array($prices)) return [false, '项目价格格式不正确'];
                    foreach (['default', 'online', 'offline'] as $channel) {
                        self::money($prices[$channel] ?? '');
                    }
                }
                foreach ($storePrices as $storeId => $prices) {
                    if (!in_array((int)$storeId, $storeIds, true) || !is_array($prices)) return [false, '门店项目价格格式不正确'];
                    foreach ($prices as $serviceId => $price) {
                        if (!in_array((int)$serviceId, $serviceIds, true)) return [false, '门店项目价格格式不正确'];
                        self::money($price);
                    }
                }
                $usedSlots = Database::fetchAll('SELECT DISTINCT service_id, store_id FROM counselor_slots WHERE counselor_id=?', [$counselorId]);
                foreach ($usedSlots as $slot) {
                    if ((int)$slot['service_id'] > 0 && !in_array((int)$slot['service_id'], $serviceIds, true)) {
                        return [false, '仍有排班使用要移除的项目，请先修改排班'];
                    }
                    if ((int)$slot['store_id'] > 0 && !in_array((int)$slot['store_id'], $storeIds, true)) {
                        return [false, '仍有排班使用要移除的门店，请先修改排班'];
                    }
                }
                $cleanRules = [];
                if (count($rules) > 100) return [false, '动态价格规则不能超过 100 条'];
                foreach (array_values($rules) as $index => $rule) {
                    if (!is_array($rule)) return [false, '第 ' . ($index + 1) . ' 条动态价格格式不正确'];
                    if (trim((string)($rule['name'] ?? '')) === '' && empty($rule['id'])
                        && (float)($rule['value'] ?? 0) <= 0 && (int)($rule['percent_off'] ?? 0) <= 0) continue;
                    $serviceId = (int)($rule['service_id'] ?? 0);
                    $storeId = (int)($rule['store_id'] ?? 0);
                    $method = (string)($rule['method'] ?? 'all');
                    $dayClass = (string)($rule['day_class'] ?? 'any');
                    $weekday = (int)($rule['weekday'] ?? 0);
                    $type = (string)($rule['rule_type'] ?? 'fixed');
                    $purpose = (string)($rule['purpose'] ?? 'normal');
                    if ($serviceId > 0 && !in_array($serviceId, $serviceIds, true)) return [false, '第 ' . ($index + 1) . ' 条规则的项目未关联该咨询师'];
                    if ($storeId > 0 && !in_array($storeId, $storeIds, true)) return [false, '第 ' . ($index + 1) . ' 条规则的门店未关联该咨询师'];
                    if (!in_array($method, ['all', 'online', 'offline'], true)
                        || !in_array($dayClass, ['any', 'workday', 'weekend', 'holiday'], true)
                        || !in_array($type, ['fixed', 'percent_off'], true)
                        || !in_array($purpose, ['normal', 'promo'], true)
                        || $weekday < 0 || $weekday > 7) return [false, '第 ' . ($index + 1) . ' 条规则选项不正确'];
                    if ($method === 'online' && $storeId !== 0) return [false, '第 ' . ($index + 1) . ' 条线上规则不能指定门店'];
                    if ($purpose === 'promo' && $dayClass !== 'workday') return [false, '第 ' . ($index + 1) . ' 条引流价仅可设置工作日'];
                    $startDate = self::date((string)($rule['start_date'] ?? ''));
                    $endDate = self::date((string)($rule['end_date'] ?? ''));
                    $startTime = self::time((string)($rule['start_time'] ?? ''));
                    $endTime = self::time((string)($rule['end_time'] ?? ''));
                    if ($startDate === false || $endDate === false || ($startDate !== null && $endDate !== null && $startDate > $endDate)) return [false, '第 ' . ($index + 1) . ' 条规则日期范围不正确'];
                    if ($startTime === false || $endTime === false || ($startTime !== null && $endTime !== null && $startTime >= $endTime)) return [false, '第 ' . ($index + 1) . ' 条规则时段范围不正确'];
                    if ($type === 'fixed') {
                        $cents = self::money((string)($rule['value'] ?? ''));
                        if ($cents === null || $cents <= 0) return [false, '第 ' . ($index + 1) . ' 条固定价格必须大于零'];
                        $percent = 0;
                    } else {
                        $cents = 0;
                        $percent = (int)($rule['percent_off'] ?? 0);
                        if ($percent < 1 || $percent > 99) return [false, '第 ' . ($index + 1) . ' 条折扣须为 1–99%'];
                    }
                    $cleanRules[] = [
                        'counselor_id' => $counselorId,
                        'name' => mb_substr(trim((string)($rule['name'] ?? '')), 0, 80),
                        'service_id' => $serviceId, 'store_id' => $storeId, 'method' => $method,
                        'day_class' => $dayClass, 'weekday' => $weekday,
                        'start_date' => $startDate, 'end_date' => $endDate,
                        'start_time' => $startTime, 'end_time' => $endTime,
                        'rule_type' => $type, 'value_cents' => $cents, 'percent_off' => $percent,
                        'purpose' => $purpose, 'priority' => (int)($rule['priority'] ?? 0),
                        'status' => empty($rule['status']) ? 0 : 1,
                    ];
                }
                $cleanCalendar = [];
                foreach ($calendarDays as $date => $row) {
                    if (!is_array($row)) return [false, '节假日日期格式不正确'];
                    $date = self::date((string)$date);
                    $class = (string)($row['day_class'] ?? 'holiday');
                    if ($date === false || !in_array($class, ['workday', 'weekend', 'holiday'], true)) return [false, '节假日日期或分类不正确'];
                    if ($date === null && trim((string)($row['name'] ?? '')) === '') continue;
                    $cleanCalendar[$date] = ['day_class' => $class, 'name' => mb_substr(trim((string)($row['name'] ?? '')), 0, 80)];
                }

                Database::run('UPDATE counselors SET store_id=?, updated_at=NOW() WHERE id=?', [$defaultStoreId, $counselorId]);
                Database::run('DELETE FROM counselor_stores WHERE counselor_id=?', [$counselorId]);
                foreach ($storeIds as $storeId) {
                    Database::insert('counselor_stores', [
                        'counselor_id' => $counselorId, 'store_id' => $storeId,
                        'is_default' => $storeId === $defaultStoreId ? 1 : 0,
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                }
                Database::run('DELETE FROM counselor_services WHERE counselor_id=?', [$counselorId]);
                foreach ($serviceIds as $serviceId) {
                    $prices = $servicePrices[$serviceId] ?? [];
                    Database::insert('counselor_services', [
                        'counselor_id' => $counselorId, 'service_id' => $serviceId,
                        'price_cents' => self::money($prices['default'] ?? ''),
                        'online_price_cents' => self::money($prices['online'] ?? ''),
                        'offline_price_cents' => self::money($prices['offline'] ?? ''),
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                }
                Database::run('DELETE FROM counselor_store_services WHERE counselor_id=?', [$counselorId]);
                foreach ($storePrices as $storeId => $prices) {
                    foreach ($prices as $serviceId => $price) {
                        $cents = self::money($price);
                        if ($cents === null || $cents <= 0) continue;
                        Database::insert('counselor_store_services', [
                            'counselor_id' => $counselorId, 'store_id' => (int)$storeId,
                            'service_id' => (int)$serviceId, 'price_cents' => $cents,
                            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
                        ]);
                    }
                }
                Database::run('DELETE FROM booking_price_rules WHERE counselor_id=?', [$counselorId]);
                foreach ($cleanRules as $rule) {
                    $rule['created_at'] = date('Y-m-d H:i:s');
                    $rule['updated_at'] = date('Y-m-d H:i:s');
                    Database::insert('booking_price_rules', $rule);
                }
                foreach ($cleanCalendar as $date => $day) {
                    Database::run(
                        'INSERT INTO booking_calendar_days (date,day_class,name,updated_at) VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE day_class=VALUES(day_class),name=VALUES(name),updated_at=NOW()',
                        [$date, $day['day_class'], $day['name']]
                    );
                }
                return [true, '项目、门店与价格规则已保存'];
            });
        } catch (\Throwable $e) {
            return [false, '价格配置保存失败：' . $e->getMessage()];
        }
    }

    private static function money(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') return null;
        if (!is_numeric($value) || (float)$value < 0 || (float)$value > 1000000) throw new \InvalidArgumentException('价格须为 0–1,000,000 之间的数字');
        $cents = (int)round((float)$value * 100);
        return $cents > 0 ? $cents : null;
    }

    private static function date(string $value)
    {
        if ($value === '') return null;
        $parts = explode('-', $value);
        if (count($parts) !== 3 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) return false;
        return $value;
    }

    private static function time(string $value)
    {
        if ($value === '') return null;
        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $value) ? $value : false;
    }
}
