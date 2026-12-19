<?php

namespace App\Services;

/**
 * 人员状态派生：与前端表单"人员状态(自动判定)"同一套规则，作为单一可信来源。
 *   ［2026-12-14 口径］状态一律由系统按日期判定，不取钉钉「员工状态」字段：
 *   有离职日期且 离职日 <= 基准日            -> 离职
 *   有实际转正日期：未到 -> 试用，已到 -> 正式
 *   无实际、有预计转正日期：未到 -> 试用，已到 -> 正式
 *   两者都没有                              -> 试用（一直试用）
 * 日期按 ISO(Y-m-d) 字符串比较即可。
 */
class StaffStatus
{
    public static function derive(
        ?string $resignDate,
        ?string $regularDate,
        string $refDate,
        ?string $plannedRegularDate = null
    ): string {
        $resign = self::norm($resignDate);
        if ($resign !== null && $resign <= $refDate) return '离职';
        $regular = self::norm($regularDate);
        if ($regular !== null) return $refDate < $regular ? '试用' : '正式';
        $planned = self::norm($plannedRegularDate);
        if ($planned !== null) return $refDate < $planned ? '试用' : '正式';
        return '试用';
    }

    /** 该核算月的月末，作为结果表状态判定的基准日 */
    public static function monthEnd(string $ym): string
    {
        return date('Y-m-t', strtotime($ym . '-01'));
    }

    /**
     * 逐日判定计薪分段是否处于试用期（与 salarySegments 同一口径），严格两档优先：
     *   1. 有实际转正日期：该日 < 转正日 为试用（精确到日，月中转正切段）
     *   2. 无实际转正日期、有预计转正日期（花名册「计划转正日期」，离职后仍保留）：
     *      该日 < 预计转正日 为试用
     *   3. 两者都没有：一直试用（2026-12-14 口径，不再用 status 兜底）
     * 注：$status 参数仅为兼容既有调用方保留，已不参与判定。
     */
    public static function isProbationOnDate(
        ?string $regularDate,
        ?string $plannedRegularDate,
        string $status,
        string $date
    ): bool {
        $regular = self::norm($regularDate);
        if ($regular !== null) return $date < $regular;
        $planned = self::norm($plannedRegularDate);
        if ($planned !== null) return $date < $planned;
        return true;
    }

    /**
     * 清洗实际转正日期：早于入职日期视为历史残留脏数据（如再入职人员保留上一段任职的转正日）。
     * - 有计划转正日期：返回 null，让调用方回退到计划转正日期；
     * - 无计划转正日期：按入职日期兜底，避免被永久判为试用。
     */
    public static function effectiveRegularDate(?string $regularDate, ?string $hireDate, ?string $plannedRegularDate = null): ?string
    {
        $regular = self::norm($regularDate);
        if ($regular === null) return null;
        $hire = self::norm($hireDate);
        if ($hire === null || $regular >= $hire) return $regular;
        return self::norm($plannedRegularDate) !== null ? null : $hire;
    }

    private static function norm(?string $d): ?string
    {
        $d = trim((string)($d ?? ''));
        if ($d === '' || $d === '0000-00-00') return null;
        return substr($d, 0, 10);
    }
}
