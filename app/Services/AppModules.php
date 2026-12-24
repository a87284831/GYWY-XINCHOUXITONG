<?php

namespace App\Services;

/**
 * 应用模块权限树：供前端“系统设置→权限”页渲染、以及菜单权限点展示。
 * 权限点 key 与前端 canPerm / ALL_MENUS 的 perm 一致。
 * 只保留系统里实际实现的功能模块（与前端 APPS 菜单一一对应）：
 * 人力资源 / 工程维保 / 采购管理 / 停车场管理 / 财务管理 / 报表中心 / 系统设置。
 * 未实现的模块（合同管理、行政管理、房产管理、安保管理、保洁绿化、公告通知）已移除。
 */
class AppModules
{
    public static function tree(): array
    {
        return [
            ['key' => 'hr', 'name' => '人力资源', 'icon' => '👥', 'color' => '#2563eb', 'perms' => [
                ['payroll', '薪资核算与汇总'],
                ['attendance', '考勤管理'],
                ['staff', '人员档案与调薪'],
                ['projects', '组织架构'],
                ['budget', '预算管理'],
                ['adjust', '调薪与记录'],
                ['export', '数据导出'],
                ['perf_export', '绩效导出'],
                ['perf', '绩效考核（发起/审批/填报）'],
                ['perf_admin', '考核记录管理'],
            ]],

            ['key' => 'maintain', 'name' => '工程维保', 'icon' => '🔧', 'color' => '#f59e0b', 'perms' => [
                ['maint_fire', '消防维保台账与报表'],
                ['maint_elev', '电梯维保台账与报表'],
                ['maint_devices', '设备台账'],
                ['maint_partners', '签约方维护'],
            ]],
            ['key' => 'parking', 'name' => '停车场管理', 'icon' => '🚗', 'color' => '#f97316', 'perms' => [
                ['parking_view', '停车登记查看'],
                ['parking_manage', '门与字段配置（仅管理员）'],
            ]],
            ['key' => 'purchase', 'name' => '采购管理', 'icon' => '📦', 'color' => '#6366f1', 'perms' => [
                ['purchase_view', '采购台账查看'],
                ['purchase_manage', '采购管理'],
            ]],
            ['key' => 'finance', 'name' => '财务管理', 'icon' => '💰', 'color' => '#0d9488', 'perms' => [
                ['finance_view', '财务数据查看'],
                ['finance_admin', '财务数据管理'],
                ['invoice_view', '开票申请查看'],
                ['invoice_review', '开票审核'],
                ['invoice_issue', '开票与红冲'],
                ['invoice_stats', '开票统计'],
                ['invoice_config', '账套与审核人配置'],
            ]],
            ['key' => 'report', 'name' => '报表中心', 'icon' => '📊', 'color' => '#0ea5e9', 'perms' => [
                ['hr_report', '人力资源报表'],
                ['salary_report', '薪酬报表'],
                ['attendance_report', '考勤报表'],
            ]],
            ['key' => 'setting', 'name' => '系统设置', 'icon' => '⚙️', 'color' => '#64748b', 'perms' => [
                ['settings_manage', '系统设置（仅管理员）'],
            ]],
        ];
    }

    /** 当前有效的权限点 key 集合（用于剔除角色里已废弃的旧权限） */
    public static function permissionKeys(): array
    {
        $out = [];
        foreach (self::tree() as $m) {
            foreach ($m['perms'] as $p) {
                $out[] = $p[0];
            }
        }
        return $out;
    }

    /** 过滤角色权限：只保留当前有效权限点，已废弃模块的旧权限自动剔除 */
    public static function filterPerms(array $perms): array
    {
        $valid = array_flip(self::permissionKeys());
        $out = [];
        foreach ($perms as $p) {
            $p = (string) $p;
            if (isset($valid[$p]) && !in_array($p, $out, true)) $out[] = $p;
        }
        return $out;
    }
}
