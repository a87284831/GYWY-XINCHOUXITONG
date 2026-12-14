<?php

namespace Tests\Unit;

use App\Services\StaffStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 试用期判定严格两档优先（2026-12-14 更新口径）：
 *   有实际转正日 → 按实际转正日；无实际但有预计转正日 → 按预计转正日；
 *   两者都无 → 一直试用（不再用档案状态兜底，也不取钉钉「员工状态」）。
 * 历史背景：离职状态会吞掉在职时的试用标记，故预计转正日不能只在离职时生效。
 */
class StaffStatusProbationTest extends TestCase
{
    #[DataProvider('probationCases')]
    public function test_is_probation_on_date(
        bool $expected,
        ?string $regularDate,
        ?string $plannedDate,
        string $status,
        string $date
    ): void {
        $this->assertSame(
            $expected,
            StaffStatus::isProbationOnDate($regularDate, $plannedDate, $status, $date)
        );
    }

    public static function probationCases(): array
    {
        return [
            '1. 有实际转正日，转正日前=试用' => [true, '2026-10-15', null, '正式', '2026-10-14'],
            '2. 有实际转正日，转正日当天=正式' => [false, '2026-10-15', null, '正式', '2026-10-15'],
            '3. 实际转正日优先于计划日' => [false, '2026-08-01', '2026-10-29', '离职', '2026-08-01'],
            '4. 无转正日+在职试用=试用' => [true, null, null, '试用', '2026-10-01'],
            '5. 无转正日+在职正式=试用（2026-12-14：无日期一直试用）' => [true, null, null, '正式', '2026-10-01'],
            '6. 离职+计划转正日在未来=试用（测试人员场景）' => [true, null, '2026-10-29', '离职', '2026-10-02'],
            '7. 离职+计划转正日当天=正式' => [false, null, '2026-10-29', '离职', '2026-10-29'],
            '8. 离职+计划转正日已过=正式（到期自动转正）' => [false, null, '2026-07-15', '离职', '2026-08-01'],
            '9. 离职+无任何转正日=试用（2026-12-14 口径）' => [true, null, null, '离职', '2026-10-01'],
            '10. 0000-00-00 空日期按 null 处理' => [true, '0000-00-00', null, '试用', '2026-10-01'],
            '11. 无实际转正日+预计日在未来+状态正式=试用（预计日不再只对离职生效）' => [true, null, '2026-12-20', '正式', '2026-12-19'],
            '12. 无实际转正日+预计日当天=正式' => [false, null, '2026-12-20', '正式', '2026-12-20'],
            '13. 无实际转正日+预计日已过+状态试用=正式（预计日优先于状态）' => [false, null, '2026-12-20', '试用', '2027-01-01'],
            '14. 实际转正日优先于预计转正日' => [true, '2026-12-20', '2026-12-16', '正式', '2026-12-19'],
        ];
    }
}
