<?php
namespace addon\six_client_care\service;

use think\facade\Db;
use app\admin\model\AuthRuleModel;

/** A rule remains active only while its author has native management rights. */
final class Authorization
{
    public static function capture(): array
    {
        $authorization = ['admin_id' => (int) get_admin_id()];
        self::context(['authorization' => $authorization]);
        return $authorization;
    }

    public static function context(array $rule): void
    {
        $authorization = $rule['authorization'] ?? null;
        if (is_string($authorization)) {
            $authorization = json_decode($authorization, true);
        }
        $adminId=(int)($authorization['admin_id']??0);
        if($adminId<1 || !Db::name('admin')->where('id',$adminId)->where('status',1)->find()) {
            throw new \InvalidArgumentException('规则须由有效管理员复核保存');
        }
        if($adminId!==1 && !in_array('addon\\six_client_care\\controller\\AdminController::create',
            (new AuthRuleModel())->getAdminAuthRule($adminId),true)) {
            throw new \InvalidArgumentException('规则管理员已无用户关怀管理权限');
        }
    }
}
