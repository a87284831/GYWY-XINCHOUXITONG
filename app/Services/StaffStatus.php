<?php

namespace App\Services;

/**
 * 人员状态派生：与前端表单"人员状态(自动判定)"同一套规则，作为单一可信来源。
 *   有离职日期且 离职日 <= 基准日            -> 离职
 *   未到转正日期（转正日 > 基准日）           -> 试用
 *   已到转正日期 / 无转正日                    -> 正式
 * 日期按 ISO(Y-m-d) 字符串比较即可。
 */
class StaffStatus
{
    public static function derive(?string $resignDate, ?string $regularDate, string $refDate): string
    {
        $resign = self::norm($resignDate);
        if ($resign !== null && $resign <= $refDate) return '离职';
        $regular = self::norm($regularDate);
        if ($regular !== null && $refDate < $regular) return '试用';
        return '正式';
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
     *      该日 < 预计转正日 为试用，不看档案状态——避免 status 被离职/未同步吞掉试用标记
     *   3. 两者都没有：按档案状态兜底，status='试用' 为试用，其余（含离职）为正式，
     *      无试用期证据不臆断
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
        return trim($status) === '试用';
    }

    private static function norm(?string $d): ?string
    {
        $d = trim((string)($d ?? ''));
        if ($d === '' || $d === '0000-00-00') return null;
        return substr($d, 0, 10);
    }
}
