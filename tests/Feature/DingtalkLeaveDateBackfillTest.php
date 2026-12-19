<?php

namespace Tests\Feature;

use App\Services\DingtalkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 钉钉离职日期回填：dimissionInfos 不返回 lastWorkDay 时，
 * 用通讯录 empLeaveRecords 的 leaveTime 回填档案 resign_date（含历史缺失人员）。
 */
class DingtalkLeaveDateBackfillTest extends TestCase
{
    use RefreshDatabase;

    private $dt;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('dingtalk_depts_tree');
        $this->dt = $this->getMockBuilder(DingtalkService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfig', 'getAllDepartments', 'getAllUsers',
                           'getDismissedUsers', 'getDismissedUserInfos', 'getLeaveRecords', 'getRosterData', 'getDeptPath'])
            ->getMock();
        $this->app->instance(DingtalkService::class, $this->dt);
        $this->dt->method('getConfig')->willReturn(['app_key' => 'k', 'app_secret' => 's']);
        $this->dt->method('getAllDepartments')->willReturn([
            1 => ['name' => '万城服务', 'parent_id' => 0, 'level' => 1],
            2 => ['name' => '菏泽万城花开', 'parent_id' => 1, 'level' => 2],
        ]);
        $this->dt->method('getDeptPath')->willReturn(['万城服务', '菏泽万城花开']);
        $this->dt->method('getAllUsers')->willReturn([]);
        $this->dt->method('getDismissedUserInfos')->willReturn([]);
        $this->dt->method('getRosterData')->willReturn([]);
    }

    public function test_existing_resigned_staff_without_date_is_backfilled_from_leave_records(): void
    {
        DB::table('payroll_staff')->insert([
            'legacy_id' => 182, 'dingtalk_userid' => 'u-gao', 'name' => '候正花',
            'project_name' => '菏泽万城花开', 'status' => '离职', 'resign_date' => null,
            'fixed_monthly' => 0, 'base_salary' => 0, 'deleted' => false,
            'is_manager' => false, 'is_case_field' => false, 'person_type' => 'staff',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->dt->method('getDismissedUsers')->willReturn(['u-gao' => true]);
        $this->dt->method('getLeaveRecords')->willReturn([
            'u-gao' => ['name' => '候正花', 'leave_time' => '2026-11-22', 'mobile' => '19905307192'],
        ]);

        $report = app(\App\Http\Controllers\Api\DingtalkCallbackController::class)->runFullSync();

        $row = DB::table('payroll_staff')->where('dingtalk_userid', 'u-gao')->first();
        $this->assertSame('离职', $row->status);
        $this->assertSame('2026-11-22', substr((string) $row->resign_date, 0, 10));
        $this->assertSame(1, $report['leave_repair'] ?? 0);
    }

    public function test_offboarding_existing_staff_uses_leave_record_when_dimission_date_missing(): void
    {
        DB::table('payroll_staff')->insert([
            'legacy_id' => 183, 'dingtalk_userid' => 'u-wang', 'name' => '王成刚',
            'project_name' => '菏泽万城花开', 'status' => '正式', 'resign_date' => null,
            'fixed_monthly' => 0, 'base_salary' => 0, 'deleted' => false,
            'is_manager' => false, 'is_case_field' => false, 'person_type' => 'staff',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->dt->method('getDismissedUsers')->willReturn(['u-wang' => true]);
        $this->dt->method('getLeaveRecords')->willReturn([
            'u-wang' => ['name' => '王成刚', 'leave_time' => '2026-11-30', 'mobile' => ''],
        ]);

        $report = app(\App\Http\Controllers\Api\DingtalkCallbackController::class)->runFullSync();

        $row = DB::table('payroll_staff')->where('dingtalk_userid', 'u-wang')->first();
        $this->assertSame('离职', $row->status);
        $this->assertSame('2026-11-30', substr((string) $row->resign_date, 0, 10));
        $this->assertSame(1, $report['offboard']);
    }
}
