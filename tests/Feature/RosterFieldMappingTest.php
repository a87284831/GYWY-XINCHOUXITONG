<?php

namespace Tests\Feature;

use App\Services\DingtalkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 花名册字段映射专项（2026-10-01「测试人员」排查衍生修复）：
 * - 岗位职级精确映射（trim 后匹配），未知值不得静默降级为 staff（缺陷B）
 * - 月度薪资标准/月度基本工资 正确写入 fixed_monthly/base_salary
 * - 在职人员在花名册接口无返回时，同步报告必须暴露 roster_missing（观测盲区）
 *
 * 根因备注：本次「测试人员」异常本身是钉钉侧未做智能人事入职登记（花名册无此员工档案），
 * 非代码 bug；本测试锁住映射行为与可观测性，防止同类问题静默。
 */
class RosterFieldMappingTest extends TestCase
{
    use RefreshDatabase;

    private $dt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dt = $this->getMockBuilder(DingtalkService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfig', 'getAllDepartments', 'getAllUsers',
                           'getDismissedUsers', 'getDismissedUserInfos', 'getLeaveRecords', 'getRosterData', 'getDeptPath'])
            ->getMock();
        $this->app->instance(DingtalkService::class, $this->dt);
        Cache::forget('dingtalk_depts_tree');
    }

    private function seedActiveStaff(string $uid = 'u1', array $overrides = []): int
    {
        $maxId = (int) DB::table('payroll_staff')->max('legacy_id') + 1;
        $row = array_merge([
            'legacy_id' => $maxId, 'dingtalk_userid' => $uid, 'name' => '对照员工',
            'project_name' => '测试项目A', 'status' => '试用',
            'fixed_monthly' => 0, 'base_salary' => 0,
            'deleted' => false, 'is_manager' => false, 'is_case_field' => false,
            'person_type' => 'staff',
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides);
        DB::table('payroll_staff')->insert($row);
        return (int) DB::table('payroll_staff')->where('dingtalk_userid', $uid)->value('id');
    }

    private function mockSyncBase(array $rosterReturn): void
    {
        $this->dt->method('getAllDepartments')->willReturn([
            1 => ['name' => '万城服务', 'parent_id' => 0, 'level' => 1],
            2 => ['name' => '测试项目A', 'parent_id' => 1, 'level' => 2],
        ]);
        $this->dt->method('getDeptPath')->willReturn(['万城服务', '测试项目A']);
        $this->dt->method('getAllUsers')->willReturn([
            'u1' => ['name' => '对照员工', 'title' => '保安', '_dept_ids' => [2], 'hired_date' => 0, 'mobile' => ''],
        ]);
        $this->dt->method('getDismissedUsers')->willReturn([]);
        $this->dt->method('getDismissedUserInfos')->willReturn([]);
        $this->dt->method('getLeaveRecords')->willReturn([]);
        $this->dt->method('getRosterData')->willReturn($rosterReturn);
    }

    private function runSync(): array
    {
        return app(\App\Http\Controllers\Api\DingtalkCallbackController::class)->runFullSync();
    }

    private function row(int $id): ?\stdClass
    {
        return DB::table('payroll_staff')->where('id', $id)->first(['person_type', 'fixed_monthly', 'base_salary']);
    }

    public function test_position_level_hq_and_salary_values_mapped(): void
    {
        $id = $this->seedActiveStaff();
        $this->mockSyncBase([
            'u1' => ['岗位职级' => '总部人员', '月度薪资标准' => '6000', '月度基本工资' => '3000'],
        ]);

        $this->runSync();

        $r = $this->row($id);
        $this->assertSame('hq', $r->person_type);
        $this->assertSame('6000', (string) $r->fixed_monthly);
        $this->assertSame('3000', (string) $r->base_salary);
    }

    public function test_position_level_with_whitespace_is_trimmed(): void
    {
        $id = $this->seedActiveStaff();
        $this->mockSyncBase(['u1' => ['岗位职级' => '总部人员 ']]);

        $this->runSync();

        $this->assertSame('hq', $this->row($id)->person_type);
    }

    public function test_unknown_position_level_not_silently_downgraded(): void
    {
        $id = $this->seedActiveStaff('u1', ['person_type' => 'hq']);
        $this->mockSyncBase(['u1' => ['岗位职级' => '神秘职级', '月度薪资标准' => '6000']]);

        $this->runSync();

        // 未知值不得覆盖为 staff（静默降级）；薪资字段照常写入
        $r = $this->row($id);
        $this->assertSame('hq', $r->person_type);
        $this->assertSame('6000', (string) $r->fixed_monthly);
    }

    public function test_base_level_option_maps_explicitly(): void
    {
        $id = $this->seedActiveStaff('u1', ['person_type' => 'hq']);
        $this->mockSyncBase(['u1' => ['岗位职级' => '基层人员']]);

        $this->runSync();

        $this->assertSame('staff', $this->row($id)->person_type);
    }

    public function test_missing_roster_reported_in_stats(): void
    {
        $this->seedActiveStaff();
        // 花名册接口对该在职人员无返回（如未做智能人事入职登记）
        $this->mockSyncBase([]);

        $report = $this->runSync();

        $this->assertSame(1, $report['roster_missing']);
        $this->assertSame(1, $report['roster_total']);
    }

    public function test_present_roster_has_no_missing(): void
    {
        $this->seedActiveStaff();
        $this->mockSyncBase(['u1' => ['性别' => '男']]);

        $report = $this->runSync();

        $this->assertSame(0, $report['roster_missing']);
    }

    public function test_planned_regular_date_synced_to_data(): void
    {
        // 「计划转正日期」离职后仍保留，是无实际转正日离职人员试用期判定的兜底信号
        $id = $this->seedActiveStaff('u1', ['status' => '离职']);
        $this->mockSyncBase(['u1' => ['计划转正日期' => '2026-10-29']]);

        $this->runSync();

        $data = json_decode((string) DB::table('payroll_staff')->where('id', $id)->value('data'), true);
        $this->assertSame('2026-10-29', $data['planned_regular_date'] ?? null);
    }

    public function test_resigned_staff_removed_from_directory_still_gets_roster_refresh(): void
    {
        // 真实场景：DB 已标记离职、已移出钉钉在职目录、非本轮新离职（测试人员 2026-10-03）。
        // 钉钉花名册对离职早期人员仍返回完整字段（含计划转正日期），同步批次必须覆盖这类人，
        // 否则兜底信号永远落不了库。
        $id = $this->seedActiveStaff('u1', ['status' => '离职', 'name' => '离职员工']);
        $this->dt->method('getAllDepartments')->willReturn([
            1 => ['name' => '万城服务', 'parent_id' => 0, 'level' => 1],
            2 => ['name' => '测试项目A', 'parent_id' => 1, 'level' => 2],
        ]);
        $this->dt->method('getDeptPath')->willReturn(['万城服务', '测试项目A']);
        $this->dt->method('getAllUsers')->willReturn([]); // 已移出在职目录
        $this->dt->method('getDismissedUsers')->willReturn(['u1' => ['userid' => 'u1']]);
        $this->dt->method('getDismissedUserInfos')->willReturn([]);
        $this->dt->method('getLeaveRecords')->willReturn([]);
        $this->dt->method('getRosterData')->willReturn([
            'u1' => ['计划转正日期' => '2026-10-29', '入职时间' => '2026-09-29'],
        ]);

        $this->runSync();

        // 计划转正日落库；离职状态不被花名册回写覆盖
        $row = DB::table('payroll_staff')->where('id', $id)->first(['status', 'hire_date', 'data']);
        $data = json_decode((string) $row->data, true) ?: [];
        $this->assertSame('2026-10-29', $data['planned_regular_date'] ?? null);
        $this->assertSame('2026-09-29', (string) $row->hire_date);
        $this->assertSame('离职', $row->status);
    }

    public function test_stale_actual_regular_date_before_hire_is_cleared_fallback_to_planned(): void
    {
        // 柴爱宇型：再入职后档案残留上一段任职的实际转正日 2023-10-09（早于入职 2026-10-28），
        // 钉钉花名册实际转正日期为空、有计划转正日 2026-11-28 → 清掉残留实际转正日，走计划转正日
        $id = $this->seedActiveStaff('u1', [
            'hire_date' => '2026-10-28', 'regular_date' => '2023-10-09', 'status' => '正式',
        ]);
        $this->mockSyncBase(['u1' => [
            '入职时间' => '2026-10-28', '计划转正日期' => '2026-11-28',
        ]]);

        $this->runSync();

        $row = DB::table('payroll_staff')->where('id', $id)->first(['regular_date', 'data']);
        $this->assertNull($row->regular_date);
        $data = json_decode((string) $row->data, true) ?: [];
        $this->assertSame('2026-11-28', $data['planned_regular_date'] ?? null);
    }

    public function test_roster_invalid_actual_regular_date_ignored_and_cleared(): void
    {
        // 钉钉花名册实际转正日早于入职日（刘宗云/刘振凤 9-29 vs 入职 9-30）：忽略脏值，有计划的走计划日
        $id = $this->seedActiveStaff('u1', [
            'hire_date' => '2026-09-30', 'regular_date' => '2026-09-29', 'status' => '正式',
        ]);
        $this->mockSyncBase(['u1' => [
            '入职时间' => '2026-09-30', '实际转正日期' => '2026-09-29', '计划转正日期' => '2026-09-30',
        ]]);

        $this->runSync();

        $row = DB::table('payroll_staff')->where('id', $id)->first(['regular_date', 'data']);
        $this->assertNull($row->regular_date);
        $data = json_decode((string) $row->data, true) ?: [];
        $this->assertSame('2026-09-30', $data['planned_regular_date'] ?? null);
    }

    public function test_invalid_actual_regular_date_without_planned_falls_back_to_hire_date(): void
    {
        // 聂凤传型：无计划转正日、实际转正日早于入职一天 → 按入职日兜底，避免被永久判试用
        $id = $this->seedActiveStaff('u1', [
            'hire_date' => '2024-11-09', 'regular_date' => '2024-11-08', 'status' => '正式',
        ]);
        $this->mockSyncBase(['u1' => [
            '入职时间' => '2024-11-09', '实际转正日期' => '2024-11-08',
        ]]);

        $this->runSync();

        $row = DB::table('payroll_staff')->where('id', $id)->first(['regular_date']);
        $this->assertSame('2024-11-09', substr((string) $row->regular_date, 0, 10));
    }
}
