<?php
declare(strict_types=1);

namespace app\Controllers;

use app\Core\Request;

/**
 * 签署短链入口 /s/{code}
 * 阿里云短信模板只能过审「固定域名 + 短路径」这一形态（www.xxx.cn/s/${code}），
 * 插件真实路径 /plugin/consent-pro/s/{code} 写不进已过审模板；核心只做一次转发，
 * 短码有效性、过期与撤销仍由插件判定，这里不查库也不做业务。
 */
class Slink
{
    public function redirect(Request $req, array $p): void
    {
        $code = strtoupper(trim((string)($p['code'] ?? '')));
        if (preg_match('/^S[0-9A-Z]{7}$/', $code) !== 1) {
            http_response_code(404);
            echo '404';
            return;
        }
        \app\Core\ResponseRedirect('/plugin/consent-pro/s/' . $code);
    }
}
