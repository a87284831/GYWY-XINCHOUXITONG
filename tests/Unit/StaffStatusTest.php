<?php

namespace Tests\Unit;

use App\Services\StaffStatus;
use PHPUnit\Framework\TestCase;

/**
 * 人员状态派生口径（2026-12-14）：
 *   有实际转正日 → 按实际；无实际有预计转正日 → 按预计；两者都没有 → 一直试用。
 * 状态不再读取钉钉「员工状态」字段。
 */
class StaffStatusTest extends TestCase
{
    public function test_actual_regular_date_wins(): void
    {
        $today = '2026-12-14';
        $this->assertSame('试用', StaffStatus::derive(null, '2027-01-01', $today));
        $this->assertSame('正式', StaffStatus::derive(null, '2026-12-14', $today));
        // 有实际转正日时，预计转正日不参与
        $this->assertSame('正式', StaffStatus::derive(null, '2026-01-01', $today, '2027-01-01'));
        $this->assertSame('试用', StaffStatus::derive(null, '2027-01-01', $today, '2026-01-01'));
    }

    public function test_planned_regular_date_used_when_actual_missing(): void
    {
        $today = '2026-12-14';
        $this->assertSame('试用', StaffStatus::derive(null, null, $today, '2027-01-01'));
        $this->assertSame('正式', StaffStatus::derive(null, null, $today, '2026-12-14'));
        $this->assertSame('正式', StaffStatus::derive(null, '', $today, '2025-03-24'));
    }

    public function test_no_regular_date_at_all_is_probation(): void
    {
        $this->assertSame('试用', StaffStatus::derive(null, null, '2026-12-14'));
        $this->assertSame('试用', StaffStatus::derive(null, '', '2026-12-14', ''));
    }

    public function test_resign_date_has_priority(): void
    {
        $today = '2026-12-14';
        $this->assertSame('离职', StaffStatus::derive('2026-12-01', '2026-01-01', $today));
        // 离职日期在未来 → 不算离职，按转正规则
        $this->assertSame('正式', StaffStatus::derive('2026-12-31', '2026-01-01', $today));
        $this->assertSame('试用', StaffStatus::derive('2026-12-31', null, $today));
    }

    public function test_is_probation_on_date(): void
    {
        // 有实际转正日：逐日判定
        $this->assertTrue(StaffStatus::isProbationOnDate('2026-06-15', null, '正式', '2026-06-14'));
        $this->assertFalse(StaffStatus::isProbationOnDate('2026-06-15', null, '试用', '2026-06-15'));
        // 只有预计转正日：按预计判定
        $this->assertTrue(StaffStatus::isProbationOnDate(null, '2026-06-15', '正式', '2026-06-01'));
        $this->assertFalse(StaffStatus::isProbationOnDate(null, '2026-06-15', '试用', '2026-07-01'));
        // 两者都没有：一直试用（不再看 status）
        $this->assertTrue(StaffStatus::isProbationOnDate(null, null, '正式', '2026-06-01'));
    }
}
