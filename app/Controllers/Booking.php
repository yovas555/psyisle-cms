<?php
declare(strict_types=1);

namespace app\Controllers;

use app\Core\Captcha;
use app\Core\Csrf;
use app\Core\Database;
use app\Core\Logger;
use app\Core\RateLimiter;
use app\Core\Request;
use app\Core\Session;
use app\Core\Validator;
use app\Core\View;
use app\Services\BookingPricing;
use app\Services\BookingSlots;
use app\Services\CounselorProfile;
use app\Services\NotifyService;
use app\Services\SeoService;
use app\Services\StatsService;

class Booking
{
    public function create(Request $req, array $p): void
    {
        StatsService::track();
        $services = BookingPricing::offeredServices();
        $counselorId = (int)$req->get('counselor', 0);
        $selectedCounselor = $counselorId > 0 ? Database::fetch('SELECT id, name, slug, title FROM counselors WHERE id=? AND status=1', [$counselorId]) : null;
        if (!$selectedCounselor) $counselorId = 0;
        // 咨询师页是「先点可约时间」进来的：时间已定，后面依次问项目、方式、门店
        $presetDate = (string)$req->get('date', '');
        $presetStart = (string)$req->get('start', '');
        if ($counselorId > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $presetDate) && preg_match('/^\d{2}:\d{2}$/', $presetStart)) {
            $this->createByTime($req, $counselorId, (array)$selectedCounselor, $presetDate, $presetStart);
            return;
        }
        if ($counselorId > 0) {
            $services = array_values(array_filter(BookingPricing::forCounselor($counselorId), static function (array $s): bool {
                return (int)($s['id'] ?? 0) > 0;
            }));
        }
        $serviceId = (int)$req->get('service', 0);
        if ($serviceId > 0 && !in_array($serviceId, array_map(static fn(array $s): int => (int)$s['id'], $services), true)) {
            $serviceId = 0;
        }
        $method = (string)$req->get('method', '');
        if (!in_array($method, CounselorProfile::MODES, true)) $method = '';
        // 门店单列一步：面对面先选门店再出时段，避免时段芯片里混着多家门店
        $storeRaw = $req->get('store', null);
        $storeChosen = $storeRaw !== null && $storeRaw !== '';
        $storeId = $storeChosen ? max(0, (int)$storeRaw) : 0;
        $storeOptions = $serviceId > 0 && $method === '面对面'
            ? BookingSlots::serviceStores($serviceId, $method, 14) : [];
        $storeStep = $method === '面对面' && ($storeOptions !== [] || $storeId > 0);
        if ($storeChosen && $storeOptions !== [] && !in_array($storeId, array_map(static fn(array $s): int => (int)$s['id'], $storeOptions), true)) {
            // 陌生门店参数不报错也不放宽：退回"请先选门店"，避免混排多家门店的时段
            $storeChosen = false;
            $storeId = 0;
        }
        $needStore = $storeStep && !$storeChosen;
        $availability = ($serviceId > 0 && $method !== '' && !$needStore)
            ? BookingSlots::serviceDays($serviceId, $method, 14, $storeChosen ? $storeId : -1) : [];
        if ($counselorId > 0) {
            $availability = array_values(array_filter(
                $availability,
                static function (array $group) use ($counselorId): bool {
                    return (int)($group['counselor']['id'] ?? 0) === $counselorId;
                }
            ));
        }
        $selectedService = null;
        foreach ($services as $service) if ((int)$service['id'] === $serviceId) $selectedService = $service;
        $storeNames = [];
        foreach (Database::fetchAll('SELECT id, name FROM stores WHERE status=1') as $store) {
            $storeNames[(int)$store['id']] = (string)$store['name'];
        }
        $legacyAvailability = [];
        $legacyNeedMethod = false;
        if (!$services) {
            // 旧版兜底同样一步只问一件事：没选方式前不把全部方式的时段混在一起
            $legacyNeedMethod = $method === '';
            $modesCol = self::hasModesColumn() ? ', service_modes' : '';
            $legacyCounselors = $legacyNeedMethod ? [] : Database::fetchAll('SELECT id, name, slug, title, avatar' . $modesCol . ' FROM counselors WHERE status=1 ORDER BY sort, id');
            foreach ($legacyCounselors as $legacyCounselor) {
                if ($counselorId > 0 && (int)$legacyCounselor['id'] !== $counselorId) continue;
                $days = [];
                foreach (BookingSlots::days((int)$legacyCounselor['id'], 14, 0, true, $method) as $day) {
                    $slots = array_values(array_filter($day['slots'], static function (array $slot): bool {
                        return !empty($slot['available']) && (int)($slot['service_id'] ?? 0) === 0;
                    }));
                    if ($slots) $days[] = array_replace($day, ['slots' => $slots]);
                }
                if ($days) {
                    $first = $days[0]['slots'][0];
                    $legacyAvailability[] = ['counselor' => $legacyCounselor, 'first_slot' => $first, 'days' => $days];
                }
            }
        }
        $meta = SeoService::meta('预约咨询', '按咨询项目、服务方式和可约时段完成预约，支付成功后正式生效', '心理咨询预约,在线预约,心理咨询', url('/booking'));
        View::render('booking/form', [
            'meta' => $meta,
            'services' => $services,
            'selectedService' => $selectedService,
            'selectedCounselor' => $selectedCounselor,
            'counselorId' => $counselorId,
            'serviceId' => $serviceId,
            'method' => $method,
            'availability' => $availability,
            'storeOptions' => $storeOptions,
            'storeId' => $storeId,
            'storeChosen' => $storeChosen,
            'storeStep' => $storeStep,
            'needStore' => $needStore,
            'legacyAvailability' => $legacyAvailability,
            'legacyNeedMethod' => $legacyNeedMethod,
            'storeNames' => $storeNames,
            'crumbs' => ['首页' => url('/'), '预约咨询' => ''],
        ]);
    }

    /** 咨询师页选定时间后的分步预约：时间 → 项目 → 方式 → 门店 → 确认 */
    private function createByTime(Request $req, int $counselorId, array $counselor, string $date, string $start): void
    {
        $tree = BookingSlots::timeOptions($counselorId, $date, $start);
        $services = $tree['services'];

        $serviceId = (int)$req->get('service', 0);
        $serviceIds = array_map(static fn(array $s): int => (int)$s['id'], $services);
        if (!in_array($serviceId, $serviceIds, true)) $serviceId = 0;
        if (count($services) === 1) $serviceId = (int)$services[0]['id'];
        $needService = count($services) > 1 && !in_array($serviceId, $serviceIds, true);

        $methods = [];
        foreach ($services as $service) {
            if ((int)$service['id'] === $serviceId && !$needService) $methods = $service['methods'];
        }
        $method = (string)$req->get('method', '');
        $methodNames = array_map(static fn(array $m): string => (string)$m['method'], $methods);
        if (!in_array($method, $methodNames, true)) $method = '';
        if (count($methods) === 1) $method = (string)$methods[0]['method'];
        $needMethod = $methods !== [] && count($methods) > 1 && $method === '';

        $stores = [];
        foreach ($methods as $option) {
            if ((string)$option['method'] === $method) $stores = $option['stores'];
        }
        $storeRaw = $req->get('store', null);
        $storeChosen = $storeRaw !== null && $storeRaw !== '';
        $storeId = $storeChosen ? max(0, (int)$storeRaw) : 0;
        $storeIds = array_map(static fn(array $s): int => (int)$s['id'], $stores);
        if ($storeChosen && !in_array($storeId, $storeIds, true)) $storeChosen = false;
        if (count($stores) === 1) { $storeId = (int)$stores[0]['id']; $storeChosen = true; }
        $storeStep = $method === '面对面' && count($stores) > 1;
        $needStore = $storeStep && !$storeChosen;

        $ready = $services !== [] && !$needService && $method !== '' && !$needMethod;
        $confirmUrl = $ready
            ? url('/booking/confirm?' . http_build_query([
                'counselor' => $counselorId, 'date' => $date, 'start' => $start,
                'service' => $serviceId, 'method' => $method, 'store' => $storeChosen ? $storeId : 0,
            ]))
            : '';
        $changeUrl = url('/counselors/' . rawurlencode((string)($counselor['slug'] ?? ''))) . '#availability';
        $meta = SeoService::meta('预约 ' . (string)($counselor['name'] ?? ''), '先选时间，再选项目、方式与门店', '心理咨询预约', url('/booking'));
        View::render('booking/form', [
            'meta' => $meta,
            'services' => [],
            'selectedService' => null,
            'selectedCounselor' => $counselor,
            'counselorId' => $counselorId,
            'serviceId' => $serviceId,
            'method' => $method,
            'availability' => [],
            'storeOptions' => [],
            'storeId' => $storeId,
            'storeChosen' => $storeChosen,
            'storeStep' => false,
            'needStore' => false,
            'legacyAvailability' => [],
            'legacyNeedMethod' => false,
            'storeNames' => [],
            'timeFirst' => [
                'date' => $date, 'start' => $start, 'label' => (string)($tree['label'] ?? $start),
                'services' => $services, 'methods' => $methods, 'stores' => $stores,
                'needService' => $needService, 'needMethod' => $needMethod, 'needStore' => $needStore,
                'storeStep' => $storeStep, 'ready' => $ready, 'confirmUrl' => $confirmUrl,
                'changeUrl' => $changeUrl, 'offers' => (int)$tree['offers'],
            ],
            'crumbs' => [
                '首页' => url('/'),
                (string)($counselor['name'] ?? '咨询师') => url('/counselors/' . rawurlencode((string)($counselor['slug'] ?? ''))),
                '预约' => '',
            ],
        ]);
    }

    /** 非固定时段申请：保留给无法直接选时机的来访者 */
    public function apply(Request $req, array $p): void
    {
        StatsService::track();
        $mCur = \app\Services\MemberService::current();
        if (!$mCur && (bool)setting('booking.require_member', '1')) {
            \app\Core\Session::set('member_return', '/booking/apply');
            \app\Core\Session::flash('error', '预约请先登录会员账号（预约与提醒、支付均在会员中心管理）');
            \app\Core\ResponseRedirect('/member/login');
        }
        $services = BookingPricing::offeredServices();
        $modesCol = self::hasModesColumn() ? ', service_modes' : '';
        $counselors = Database::fetchAll('SELECT id, name, title' . $modesCol . ' FROM counselors WHERE status=1 ORDER BY sort');
        $preService = (int)$req->get('service', 0);
        $preCounselor = (int)$req->get('counselor', 0);
        $counselorServices = [];
        foreach ($services as $service) {
            foreach (explode(',', (string)($service['counselor_ids'] ?? '')) as $relatedId) {
                if ((int)$relatedId > 0) $counselorServices[(int)$relatedId][] = (int)$service['id'];
            }
        }
        $preMethod = (string)$req->get('method', '');
        if (!in_array($preMethod, CounselorProfile::MODES, true)) $preMethod = '';
        if ($preCounselor > 0 && $preService > 0 && !BookingPricing::offered($preCounselor, $preService)) $preService = 0;
        if ($preCounselor > 0 && !in_array($preCounselor, array_map('intval', array_column($counselors, 'id')), true)) $preCounselor = 0;
        $extras = \app\Core\Hook::fire('booking.form.extras', [
            'req' => $req, 'top_html' => '', 'html' => '',
        ]);
        $meta = SeoService::meta('预约申请', '无法确定固定时段时，可提交预约申请由机构确认', '心理咨询预约,心理预约', url('/booking/apply'));
        View::render('booking/apply', [
            'meta' => $meta,
            'services' => $services,
            'counselors' => $counselors,
            'counselorServices' => $counselorServices,
            'preService' => $preService,
            'preCounselor' => $preCounselor,
            'preMethod' => $preMethod,
            'source' => (string)$req->get('source', 'web'),
            'formTopExtras' => (string)($extras['top_html'] ?? ''),
            'formExtras' => (string)($extras['html'] ?? ''),
            'crumbs' => ['首页' => url('/'), '预约咨询' => url('/booking'), '预约申请' => ''],
        ]);
    }

    /** v2.17.0：槽位预约确认+支付页（从咨询师日历点击时段进入） */
    public function confirm(Request $req, array $p): void
    {
        StatsService::track();
        $cid = (int)$req->get('counselor', 0);
        $date = (string)$req->get('date', '');
        $start = (string)$req->get('start', '');
        if ($cid <= 0 || $date === '' || $start === '') {
            Session::flash('error', '请先选择咨询时段');
            \app\Core\ResponseRedirect('/booking');
        }
        $modesCol = self::hasModesColumn() ? ', service_modes' : '';
        $c = Database::fetch('SELECT id, name, title, slug, avatar, introduction, fee_from, fee_to' . $modesCol . ' FROM counselors WHERE id=? AND status=1', [$cid]);
        if (!$c) {
            Session::flash('error', '咨询师不存在或已停用');
            \app\Core\ResponseRedirect('/booking');
        }
        $calendarUrl = url('/counselors/' . rawurlencode((string)$c['slug']) . '#availability');
        $allowedModes = \app\Services\CounselorProfile::modes($c['service_modes'] ?? '');
        $requestedMethod = (string)$req->get('method', '');
        $preMethod = $requestedMethod !== '' && \app\Services\CounselorProfile::allows($c, $requestedMethod)
            ? $requestedMethod
            : ((!$allowedModes || in_array('面对面', $allowedModes, true)) ? '面对面' : $allowedModes[0]);
        // 同一时间可展开为多个项目、门店与渠道；确认页必须保留完整报价身份。
        $slotServices = [];
        foreach (BookingSlots::slotsFor($cid, $date, true)['slots'] as $slot) {
            if ($slot['start'] !== $start || empty($slot['available'])) continue;
            $slotServiceId = (int)($slot['service_id'] ?? 0);
            if ($slotServiceId < 0) continue;
            $key = self::offerKey($slotServiceId, (int)($slot['store_id'] ?? 0), (string)($slot['method'] ?? ''), (string)($slot['label'] ?? ''));
            $slotServices[$key] = $slot;
        }
        if (!$slotServices) {
            Session::flash('error', '该时段刚刚被约满，请重新选择');
            \app\Core\ResponseRedirect($calendarUrl);
        }

        $requestedServiceRaw = $req->get('service', null);
        $hasRequestedService = $requestedServiceRaw !== null && $requestedServiceRaw !== '';
        $requestedService = (int)$requestedServiceRaw;
        // 线上咨询不与门店关联（D4）：过时链接里的门店参数一律忽略，避免把可约时段误判为不可约
        $requestedStore = in_array($requestedMethod, ['视频', '电话'], true) ? 0 : (int)$req->get('store', 0);
        $preService = 0;
        $preStore = 0;
        $preMethod = '';
        $selectedSlot = null;
        foreach ($slotServices as $key => $slot) {
            if ($hasRequestedService && (int)$slot['service_id'] !== $requestedService) continue;
            if ($requestedStore > 0 && (int)$slot['store_id'] !== $requestedStore) continue;
            if ($requestedMethod !== '' && (string)$slot['method'] !== $requestedMethod) continue;
            $selectedSlot = $slot;
            [$preService, $preStore, $preMethod] = self::offerParts($key);
            break;
        }
        if (!$selectedSlot) {
            Session::flash('error', '该时段不支持所选咨询项目、门店或方式，请重新选择');
            \app\Core\ResponseRedirect($calendarUrl);
        }
        $mCur = \app\Services\MemberService::current();
        if (!$mCur) {
            \app\Core\Session::set('member_return', '/booking/confirm?counselor=' . $cid . '&date=' . urlencode($date) . '&start=' . urlencode($start) . '&service=' . $preService . '&store=' . $preStore . '&method=' . urlencode($preMethod));
            Session::flash('error', '固定时段预约需登录并完成在线支付，支付成功后预约正式生效');
            \app\Core\ResponseRedirect('/member/login');
        }
        [$serviceOk, $slotLabel, $selectedSlot] = BookingSlots::checkAvailable($cid, $date, $start, $preMethod, $preService, $preStore, (int)$mCur['id']);
        if (!$serviceOk || !$selectedSlot) {
            Session::flash('error', $slotLabel);
            \app\Core\ResponseRedirect($calendarUrl);
        }
        $quote = $selectedSlot['quote'] ?? BookingSlots::quoteSlot($cid, $date, $selectedSlot, $preService, (int)$mCur['id']);
        if (!$quote['ok']) {
            Session::flash('error', (string)$quote['error']);
            \app\Core\ResponseRedirect($calendarUrl);
        }
        $slotStoreId = (int)($selectedSlot['store_id'] ?? 0);
        $offerKey = self::offerKey($preService, $slotStoreId, $preMethod, $slotLabel);
        $store = $slotStoreId > 0 ? Database::fetch('SELECT name FROM stores WHERE id=?', [$slotStoreId]) : null;
        $serviceRow = BookingPricing::serviceForCounselor($cid, $preService);
        $serviceName = (string)($serviceRow['name'] ?? ($selectedSlot['service_name'] ?? '通用咨询'));
        $feeCents = (int)$quote['amount_cents'];
        $extras = \app\Core\Hook::fire('booking.form.extras', [
            'req' => $req, 'top_html' => '', 'html' => '', 'slot_store_id' => $slotStoreId,
        ]);
        $meta = SeoService::meta('预约确认', '确认咨询时段并在线支付', '预约确认,心理咨询', url('/booking'));
        View::render('booking/confirm', [
            'meta' => $meta,
            'c' => $c, 'date' => $date, 'slotLabel' => $slotLabel,
            'slotStart' => $start, 'offerKey' => $offerKey,
            'feeCents' => $feeCents, 'serviceName' => $serviceName,
            'preService' => $preService, 'preStore' => $preStore, 'storeName' => (string)($store['name'] ?? ''),
            'preMethod' => $preMethod, 'promoApplied' => !empty($quote['promo_applied']),
            'cancelHours' => max(0, (int)setting('booking.cancel_hours', '24')),
            'member' => $mCur,
            'week' => '周' . mb_substr('一二三四五六日', (int)date('N', strtotime($date)) - 1, 1),
            'formTopExtras' => (string)($extras['top_html'] ?? ''),
            'formExtras' => (string)($extras['html'] ?? ''),
            'crumbs' => ['首页' => url('/'), '咨询师' => url('/counselors'), $c['name'] => url('/counselors/' . $c['slug']), '预约确认' => ''],
        ]);
    }

    private static function offerKey(int $serviceId, int $storeId, string $method, string $label): string
    {
        return $serviceId . '|' . $storeId . '|' . $method . '|' . $label;
    }

    private static function offerParts(string $key): array
    {
        $parts = explode('|', $key);
        if (count($parts) !== 4 || !preg_match('/^\d+$/', $parts[0]) || !preg_match('/^\d+$/', $parts[1]) || !in_array($parts[2], CounselorProfile::MODES, true)) {
            return [0, 0, ''];
        }
        return [(int)$parts[0], (int)$parts[1], $parts[2]];
    }

    public function store(Request $req, array $p): void
    {
        Csrf::guard();
        StatsService::track();
        $data = $req->posts();
        $isSlotMode = (string)($data['booking_mode'] ?? '') === 'slot';
        $mCur2 = \app\Services\MemberService::current();
        if (!$mCur2 && ($isSlotMode || (bool)setting('booking.require_member', '1'))) {
            Session::set('member_return', '/booking');
            Session::flash('error', '固定时段预约需登录并完成在线支付，支付成功后预约正式生效');
            \app\Core\ResponseRedirect('/member/login');
        }
        // 限流：同 IP 1 小时 5 次
        if (!RateLimiter::hit('booking', $req->ip(), 5, 3600)) {
            Session::flash('error', '操作过于频繁，请稍后再试');
            \app\Core\ResponseRedirect('/booking');
        }
        $requestedOfferLabel = '';
        if ($isSlotMode) {
            $offerParts = self::offerParts((string)($data['offer_key'] ?? ''));
            $offerKeyParts = explode('|', (string)($data['offer_key'] ?? ''));
            if ($offerParts[0] < 0 || $offerParts[2] === '' || count($offerKeyParts) !== 4 || !preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', $offerKeyParts[3])) {
                Session::flash('error', '预约项目参数不正确，请重新选择');
                \app\Core\ResponseRedirect('/booking');
            }
            $requestedOfferLabel = $offerKeyParts[3];
            $data['service_id'] = $offerParts[0];
            $data['method'] = $offerParts[2];
            $data['slot_store_id'] = $offerParts[1];
        }
        $serviceValue = $data['service_id'] ?? null;
        if (!array_key_exists('service_id', $data)) {
            $serviceId = 0;
        } elseif (!is_scalar($serviceValue)) {
            $serviceId = -1;
        } else {
            $serviceText = trim((string)$serviceValue);
            $serviceId = $serviceText === ''
                ? 0
                : (preg_match('/^\d+$/', $serviceText) === 1 ? (int)$serviceText : -1);
        }
        $mCur2 = \app\Services\MemberService::current();
        if ($mCur2) { $data['phone'] = (string)$mCur2['phone']; $data['name'] = (string)($mCur2['name'] ?: $data['name']); }
        $applyMode = $req->uri() === '/booking/apply';
        $needCaptcha = !$isSlotMode || !$mCur2;
        $rules = [
            'name' => 'required|maxlen:40|safe_text',
            'phone' => 'required|phone',
            'method' => 'in:面对面,视频,电话',
            'prefer_date' => 'date',
            'issue' => 'maxlen:1000|safe_text',
            'email' => 'email|maxlen:120',
        ];
        if ($needCaptcha) $rules['captcha'] = 'required';
        $v = new Validator($data, $rules, ['name' => '姓名', 'phone' => '手机号', 'captcha' => '验证码']);
        if ($v->fails() || ($needCaptcha && !Captcha::check((string)($data['captcha'] ?? '')))) {
            Session::flash('error', $v->firstError() ?: '验证码不正确');
            if ($isSlotMode) {
                \app\Core\ResponseRedirect('/booking/confirm?counselor=' . (int)($data['counselor_id'] ?? 0)
                    . '&date=' . urlencode((string)($data['prefer_date'] ?? '')) . '&start=' . urlencode((string)($data['slot_start'] ?? ''))
                    . ($serviceId >= 0 ? '&service=' . $serviceId : '')
                    . '&method=' . urlencode((string)($data['method'] ?? '')));
            }
            \app\Core\ResponseRedirect($applyMode ? '/booking/apply' : '/booking');
        }
        if (empty($data['consent'])) {
            Session::flash('error', '请先阅读并勾选《咨询知情同意书》与《隐私政策》');
            \app\Core\ResponseRedirect($applyMode ? '/booking/apply' : '/booking');
        }
        if (($data['age_range'] ?? '') === '18岁以下' && empty($data['guardian_consent'])) {
            Session::flash('error', '未成年人预约需勾选监护人知情同意');
            \app\Core\ResponseRedirect($applyMode ? '/booking/apply' : '/booking');
        }
        $counselorId = (int)($data['counselor_id'] ?? 0);
        $modesCol = self::hasModesColumn() ? ', service_modes' : '';
        $counselor = $counselorId > 0
            ? Database::fetch('SELECT id, name' . $modesCol . ' FROM counselors WHERE id=? AND status=1', [$counselorId])
            : null;
        if ($counselorId > 0 && !$counselor) {
            Session::flash('error', '咨询师不存在或已停用，请重新选择');
            \app\Core\ResponseRedirect('/booking');
        }
        $method = (string)($data['method'] ?? '');
        if ($counselor && !CounselorProfile::allows($counselor, $method)) {
            Session::flash('error', '该咨询师不提供' . $method . '咨询，请选择其支持的服务方式');
            $return = '/booking?counselor=' . $counselorId . '&source=counselor';
            if ($serviceId >= 0) $return .= '&service=' . $serviceId;
            \app\Core\ResponseRedirect($return);
        }
        if ($isSlotMode && !array_key_exists('service_id', $data)) {
            Session::flash('error', '请选择具体咨询项目后提交预约');
            \app\Core\ResponseRedirect('/booking?counselor=' . $counselorId . '&source=counselor');
        }
        if ($serviceId < 0) {
            Session::flash('error', '服务项目参数不正确，请重新选择');
            if ($isSlotMode) {
                \app\Core\ResponseRedirect('/booking/confirm?counselor=' . $counselorId
                    . '&date=' . urlencode((string)($data['prefer_date'] ?? '')) . '&start=' . urlencode((string)($data['slot_start'] ?? ''))
                    . '&method=' . urlencode($method));
            }
            \app\Core\ResponseRedirect('/booking?counselor=' . $counselorId . '&source=counselor');
        }
        if ($serviceId > 0) {
            if ($counselor && !BookingPricing::offered($counselorId, $serviceId)) {
                Session::flash('error', '该咨询师不提供所选服务，请重新选择');
                \app\Core\ResponseRedirect('/booking?counselor=' . $counselorId . '&source=counselor');
            }
            if (!$counselor) {
                $offeredIds = array_map('intval', array_column(BookingPricing::offeredServices(), 'id'));
                if (!in_array($serviceId, $offeredIds, true)) {
                    Session::flash('error', '该服务当前没有可预约的咨询师，请重新选择');
                    \app\Core\ResponseRedirect('/booking');
                }
            }
        }
        // v2.17.0：槽位预约（确认页提交）——精确时段校验 + 标准化 prefer_slot「HH:MM-HH:MM」
        if (!$isSlotMode && $counselor && preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', trim((string)($data['prefer_slot'] ?? '')))) {
            Session::flash('error', '固定时段请从咨询师日历选择；预约申请请用文字描述其他期望时间');
            \app\Core\ResponseRedirect('/booking?counselor=' . $counselorId . '&source=counselor');
        }
        if ($isSlotMode && !$counselor) {
            Session::flash('error', '咨询师不存在或已停用，请重新选择时段');
            \app\Core\ResponseRedirect('/counselors');
        }
        if ($isSlotMode) {
            $cidS = (int)($data['counselor_id'] ?? 0);
            $dateS = (string)($data['prefer_date'] ?? '');
            $startS = (string)($data['slot_start'] ?? '');
            if ($cidS <= 0 || $dateS === '' || $startS === '') {
                Session::flash('error', '预约信息不完整，请从咨询师日历重新选择时段');
                \app\Core\ResponseRedirect('/booking');
            }
            if ($serviceId < 0 || ($serviceId === 0 && BookingPricing::forCounselor($cidS))) {
                Session::flash('error', '请选择具体咨询项目后提交预约');
                \app\Core\ResponseRedirect('/booking?counselor=' . $cidS . '&source=counselor');
            }
            [$okS, $msgOrLabelS, $checkedSlot] = BookingSlots::checkAvailable($cidS, $dateS, $startS, $method, $serviceId, (int)$data['slot_store_id'], (int)$mCur2['id']);
            if (!$okS || !$checkedSlot || (string)$msgOrLabelS !== $requestedOfferLabel) {
                Session::flash('error', $msgOrLabelS ?: '预约安排已变化，请重新选择');
                \app\Core\ResponseRedirect('/booking?counselor=' . $cidS . '&source=counselor');
            }
            $data['prefer_slot'] = (string)$msgOrLabelS;
            $data['service_id'] = $serviceId;
            $data['slot_store_id'] = (int)($checkedSlot['store_id'] ?? 0);
        }

        $code = gen_code(8);
        // v2.5.0 排班钩子：插件可校验（如同一咨询师同日时段冲突）；返回 error 字符串即拦截
        $hookErr = \app\Core\Hook::fire('booking.validate', ['data' => $data, 'error' => null])['error'] ?? null;
        if ($hookErr) {
            Session::flash('error', (string)$hookErr);
            \app\Core\ResponseRedirect('/booking');
        }
        // v2.8.0 插件扩展点：stores-pro / eap-pro 校验并补充字段（store_id/enterprise_id 等）
        $extra = \app\Core\Hook::fire('booking.before_insert', ['data' => $data, 'fields' => [], 'note' => '', 'error' => null]);
        if (!empty($extra['error'])) {
            Session::flash('error', (string)$extra['error']);
            \app\Core\ResponseRedirect('/booking');
        }
        // 非固定申请仍走人工确认；固定时段必须在锁内重新报价并写入待支付快照。
        $amountCents = null;
        $payStatus = 'free';
        $autoConfirmed = false;
        $insertBooking = static function (string $label = '', array $slot = []) use (&$data, &$extra, $code, &$amountCents, &$payStatus, $req, $mCur2, $isSlotMode): int {
            $bookingFields = [
                'code' => $code,
                'service_id' => (int)($data['service_id'] ?? 0) ?: null,
                'counselor_id' => (int)($data['counselor_id'] ?? 0) ?: null,
                'member_id' => $mCur2 ? (int)$mCur2['id'] : null,
                'name' => (string)$data['name'],
                'gender' => in_array(($data['gender'] ?? ''), ['1','2'], true) ? (int)$data['gender'] : null,
                'age_range' => mb_substr((string)($data['age_range'] ?? ''), 0, 19),
                'phone' => (string)$data['phone'],
                'email' => mb_substr((string)($data['email'] ?? ''), 0, 119),
                'wechat' => mb_substr((string)($data['wechat'] ?? ''), 0, 59),
                'method' => mb_substr((string)($data['method'] ?? ''), 0, 19),
                'prefer_date' => $data['prefer_date'] ?: null,
                'prefer_slot' => mb_substr((string)($data['prefer_slot'] ?? ''), 0, 59),
                'issue' => mb_substr((string)($data['issue'] ?? ''), 0, 999),
                'urgency' => !empty($data['urgency']) ? 1 : 0,
                'status' => 'pending',
                'amount_cents' => $amountCents,
                'pay_status' => $payStatus,
                'source' => $isSlotMode ? 'slot' : (in_array(($data['source'] ?? ''), ['assessment', 'chat', 'counselor'], true) ? (string)$data['source'] : 'web'),
                'ip' => $req->ip(),
                'created_at' => date('Y-m-d H:i:s'),
            ];
            if ($slot) {
                $quote = $slot['quote'];
                if (!$quote['ok']) return 0;
                $data['prefer_slot'] = $label;
                $data['slot_store_id'] = (int)($slot['store_id'] ?? 0);
                $amountCents = (int)$quote['amount_cents'];
                $payStatus = 'unpaid';
                $bookingFields['amount_cents'] = $amountCents;
                $bookingFields['pay_status'] = 'unpaid';
                $bookingFields['slot_store_id'] = (int)$slot['store_id'];
                $bookingFields['hold_expires_at'] = (string)$slot['hold_expires_at'];
                $bookingFields['price_snapshot'] = json_encode($quote, JSON_UNESCAPED_UNICODE);
                $bookingFields['member_id'] = (int)$mCur2['id'];
                $extra = \app\Core\Hook::fire('booking.before_insert', ['data' => $data, 'fields' => [], 'note' => '', 'error' => null]);
                if (!empty($extra['error'])) return 0;
            } elseif (mb_stripos((string)($data['method'] ?? ''), '视频') !== false && (int)($data['counselor_id'] ?? 0) > 0) {
                $amountCents = BookingPricing::priceCents((int)$data['counselor_id'], (string)($data['prefer_date'] ?? ''), (string)($data['prefer_slot'] ?? ''), (int)($data['service_id'] ?? 0));
                $payStatus = $amountCents !== null && $amountCents > 0 ? 'unpaid' : 'free';
                $bookingFields['amount_cents'] = $amountCents;
                $bookingFields['pay_status'] = $payStatus;
            }
            return Database::insert('bookings', array_merge(is_array($extra['fields'] ?? null) ? $extra['fields'] : [], $bookingFields));
        };
        if ($isSlotMode) {
            [$okS, $msgOrLabelS, $id] = BookingSlots::reserve(
                (int)$data['counselor_id'], (string)$data['prefer_date'], (string)$data['slot_start'],
                $insertBooking,
                $serviceId,
                $method,
                (int)$mCur2['id'],
                (int)$data['slot_store_id']
            );
            if (!$okS) {
                Session::flash('error', $msgOrLabelS);
                \app\Core\ResponseRedirect('/booking?counselor=' . (int)$data['counselor_id'] . '&source=counselor');
            }
        } else {
            $id = $insertBooking();
        }
        \app\Services\BookingLifecycle::ensureSnapshot((int)$id);

        // 通知管理员（紧急时高优先）
        $svc = $id && $serviceId ? Database::fetch('SELECT name FROM services WHERE id=?', [$serviceId]) : null;
        $csl = $id && $data['counselor_id'] ? Database::fetch('SELECT name FROM counselors WHERE id=?', [(int)$data['counselor_id']]) : null;
        $body = sprintf(
            "姓名：%s\n手机：%s\n服务：%s\n咨询师：%s\n期望日期：%s %s\n方式：%s\n主诉：%s\n查询码：%s",
            $data['name'], mask_phone($data['phone']),
            $svc['name'] ?? '未选择', $csl['name'] ?? '未指定',
            $data['prefer_date'] ?: '不限', $data['prefer_slot'] ?: '',
            $data['method'] ?? '不限', str_take((string)($data['issue'] ?? ''), 200, '…'), $code
        );
        if (($extra['note'] ?? '') !== '') { $body .= "\n" . (string)$extra['note']; }
        $bookingState = $isSlotMode ? '待支付' : '待机构确认';
        NotifyService::push(
            'booking',
            '收到新预约（' . ($isSlotMode ? '待支付' : ($data['urgency'] ? '标注紧急' : '常规')) . '）',
            $body . ($isSlotMode ? "\n金额：¥" . number_format(((int)$amountCents) / 100, 2) . "\n临时保留至：" . (string)Database::value('SELECT hold_expires_at FROM bookings WHERE id=?', [$id]) : ''),
            ['type' => 'booking', 'id' => $id],
            true
        );
        Logger::info('booking', 'new booking', ['id' => $id, 'slot_mode' => $isSlotMode, 'pay_status' => $payStatus]);
        // v2.9.0：预约提交回执 → 通知会员（登录会员或手机号匹配的会员；v2.17.0 合并去重，只推一次）

        // 若留了邮箱，队列发送预约确认邮件（SMTP 配置后自动生效；时段预约=成功邮件）
        $email = trim((string)($data['email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $siteName = (string)setting('site.name', CMS_SHORT);
            $mailTitle = $isSlotMode ? '预约待支付' : '预约已收到';
            $mailHead = $isSlotMode
                ? '时段已临时保留，请在 15 分钟内完成 ¥' . number_format(((int)$amountCents) / 100, 2) . ' 在线支付；付款成功后预约正式生效。'
                : '我们已收到你的预约，会在工作时间尽快与你确认具体时间。';
            $confirmHtml = '<div style="font-family:-apple-system,\'PingFang SC\',sans-serif;max-width:560px;margin:0 auto">'
                . '<h2 style="color:#2a9d8f">' . $mailTitle . '</h2>'
                . '<p>' . e((string)$data['name']) . '，您好！' . e($mailHead) . '</p>'
                . '<p style="background:#f0fdf4;padding:12px 16px;border-radius:8px">本预约已关联你的会员账号，可登录 <a href="' . url('/member/bookings') . '">会员中心 → 我的预约</a> 查看进度与改期。</p>'
                . ($isSlotMode ? '<p><a href="' . url('/plugin/wechat-pay/pay-booking/' . (int)$id) . '">立即完成在线支付</a></p>' : '')
                . '<p style="color:#64748b;font-size:13px">如需改期或取消，请回复本邮件或拨打 ' . e(setting('contact.phone', '我们的电话')) . '。<br>—— ' . e($siteName) . '</p></div>';
            try {
                Database::insert('email_queue', [
                    'to_email' => $email, 'subject' => '【' . $siteName . '】' . $mailTitle,
                    'body_html' => $confirmHtml, 'priority' => 3, 'status' => 'queued',
                    'scheduled_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $t) {
                Logger::error('booking-mail', $t->getMessage());
            }
        }
        $notifyEvent = 'booking_new';
        $notifyMid = $mCur2 ? (int)$mCur2['id'] : \app\Services\MemberNotifyService::memberIdByPhone((string)$data['phone']);
        $notifyData = [
            'title' => '预约已提交（' . $bookingState . '）：' . $code,
            'body' => ($data['prefer_date'] ?: '待定') . ' ' . ($data['prefer_slot'] ?? '') . ' · ' . ($data['method'] ?? ''),
            'lines' => ['查询码' => $code, '日期' => $data['prefer_date'] ?: '不限', '时段' => $data['prefer_slot'] ?? '', '方式' => $data['method'] ?? '',
                '状态' => $bookingState, '金额' => $amountCents !== null ? '¥' . number_format($amountCents / 100, 2) : '待确认'],
            'inapp_url' => '/member/bookings', 'ref_type' => 'booking', 'ref_id' => $code,
            'pay_url' => $payStatus === 'unpaid' ? url('/plugin/wechat-pay/pay-booking/' . (int)$id) : '',
            'cta_url' => $payStatus === 'unpaid' ? url('/plugin/wechat-pay/pay-booking/' . (int)$id) : '',
            'note' => $isSlotMode ? '时段仅临时保留 15 分钟，请完成在线支付；付款成功后预约正式生效。' : '',
            'booking' => ['id' => $id, 'code' => $code, 'phone' => (string)$data['phone'], 'name' => (string)$data['name'],
                'prefer_date' => $data['prefer_date'], 'prefer_slot' => $data['prefer_slot'], 'counselor_id' => (int)($data['counselor_id'] ?? 0)],
        ];
        if ($mCur2) {
            \app\Services\MemberNotifyService::push((int)$mCur2['id'], $notifyEvent, $notifyData);
        } elseif ((int)$notifyMid > 0) {
            \app\Services\MemberNotifyService::push((int)$notifyMid, $notifyEvent, $notifyData);
        }
        if ((int)($data['counselor_id'] ?? 0) > 0 && $payStatus !== 'unpaid') {
            \app\Services\CounselorNotifyService::push((int)$data['counselor_id'], $notifyEvent, [
                'title' => '新预约待确认：' . (string)$data['name'] . '（' . mask_phone((string)$data['phone']) . '）',
                'body' => ($data['prefer_date'] ?: '待定') . ' ' . ($data['prefer_slot'] ?? '') . ' · ' . ($data['method'] ?? ''),
                'url' => '/admin/counselor-home/bookings', 'booking_id' => $id,
                'booking' => ['id' => $id, 'code' => $code, 'phone' => (string)$data['phone']],
            ]);
        }
        Session::set('booking_created', [
            'code' => $code, 'name' => (string)$data['name'],
            'amount_cents' => $amountCents, 'pay_status' => $payStatus,
            'method' => (string)($data['method'] ?? ''),
            'id' => $id,
            'slot_mode' => $isSlotMode,
            'confirmed' => false,
        ]);
        // v2.17.0：槽位预约且需在线支付 → 登录会员直接进收银台；未登录到成功页引导登录后支付
        if ($isSlotMode && $amountCents !== null && $mCur2) {
            \app\Core\ResponseRedirect('/plugin/wechat-pay/pay-booking/' . $id);
        }
        \app\Core\ResponseRedirect('/booking/success');
    }

    public function success(Request $req, array $p): void
    {
        $b = Session::get('booking_created');
        if (!$b) { \app\Core\ResponseRedirect('/booking'); }
        Session::forget('booking_created');
        $meta = SeoService::meta('预约已提交', '', '', url('/booking/success'));
        // v2.13.0：视频咨询在线支付入口（需会员登录；未登录提示先登录）
        $m = \app\Services\MemberService::current();
        View::render('booking/success', ['meta' => $meta, 'b' => $b,
            'payBooking' => $b['pay_status'] ?? null, 'payAmount' => $b['amount_cents'] ?? null,
            'isMember' => (bool)$m,
            'crumbs' => ['首页' => url('/'), '预约咨询' => url('/booking'), '提交成功' => '']]);
    }

    public function prepare(Request $req, array $p): void
    {
        $meta = SeoService::meta('咨询前准备', '了解首次咨询的准备事项、取消改期规则与危机支持。', '', url('/booking/prepare'));
        View::render('booking/prepare', [
            'meta' => $meta,
            'crumbs' => ['首页' => url('/'), '预约咨询' => url('/booking'), '咨询前准备' => ''],
        ]);
    }

    /** AJAX：某咨询师某日期的可约时段（v2.17.0 走统一槽位服务：切片/例外/请假/占用/提前截止） */
    public function slots(Request $req, array $p): void
    {
        $cid = (int)$req->get('counselor_id', 0);
        $date = (string)$req->get('date', '');
        $method = (string)$req->get('method', '');
        if ($cid <= 0 || $date === '' || strtotime($date) === false || !in_array($method, \app\Services\CounselorProfile::MODES, true)) {
            json_out(['ok' => false, 'slots' => [], 'msg' => '咨询方式不正确']);
        }
        if (strtotime($date) < strtotime(date('Y-m-d'))) {
            json_out(['ok' => true, 'slots' => [], 'msg' => '日期已过期']);
        }
        $day = \app\Services\BookingSlots::slotsFor($cid, $date, true, $method);
        $legacy = [];
        foreach ($day['slots'] as $s) { if ($s['available']) $legacy[] = $s['label']; }
        json_out([
            'ok' => true,
            'slots' => $legacy,
            'slots_full' => array_map(fn($s) => [
                'label' => $s['label'], 'start' => $s['start'], 'end' => $s['end'], 'available' => $s['available'],
                'service_mode' => $s['service_mode'] ?? 'all', 'store_id' => (int)($s['store_id'] ?? 0),
                'service_id' => (int)($s['service_id'] ?? 0),
                'service_name' => (string)($s['service_name'] ?? '通用咨询'),
                'price_cents' => $s['price_cents'] ?? null,
                'price_text' => (string)($s['price_text'] ?? BookingPricing::formatCents($s['price_cents'] ?? null)),
            ], $day['slots']),
            'leave' => $day['leave'], 'closed_note' => $day['closed_note'],
            'confirm_url' => url('/booking/confirm'),
        ]);
    }

    private static function hasModesColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            $has = in_array('service_modes', array_column(Database::fetchAll('SHOW COLUMNS FROM counselors'), 'Field'), true);
        }
        return $has;
    }

    /** 凭码查询进度 */
    public function check(Request $req, array $p): void
    {
        // v2.24.0：预约查询码查询已废除，进度统一走「会员中心 → 我的预约」
        \app\Core\ResponseRedirect('/member/login');
    }
}
