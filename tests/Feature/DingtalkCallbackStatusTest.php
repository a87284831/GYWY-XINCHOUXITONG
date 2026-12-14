<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DingtalkCallbackController;
use App\Services\DingtalkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 回调状态误覆盖修复（2026-12-14 事故）：
 * 通讯录 user/get 不返回「实际转正日期/员工状态」（属智能人事花名册字段），
 * 旧实现按 actual_confirm_date 为空一律写「试用」，导致 HR 每改一次部门/手机号，
 * 已转正人员被打回试用。现要求：以花名册为准，取不到则保留档案原状态。
 */
class DingtalkCallbackStatusTest extends TestCase
{
    use RefreshDatabase;

    private $dt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dt = $this->getMockBuilder(DingtalkService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllDepartments', 'getUserDetail', 'getRosterData', 'getDeptPath'])
            ->getMock();
        $this->app->instance(DingtalkService::class, $this->dt);
        Cache::forget('dingtalk_depts_tree');
        $this->dt->method('getAllDepartments')->willReturn([
            1 => ['name' => '万城服务', 'parent_id' => 0, 'level' => 1],
            2 => ['name' => '测试项目A', 'parent_id' => 1, 'level' => 2],
        ]);
        $this->dt->method('getDeptPath')->willReturn(['万城服务', '测试项目A']);
        // 关键：通讯录详情里没有 actual_confirm_date
        $this->dt->method('getUserDetail')->willReturn([
            'name' => '员工甲', 'title' => '保洁', 'dept_id_list' => [2],
            'hired_date' => 0, 'mobile' => '',
        ]);
    }

    private function seedStaff(string $uid, string $name, array $overrides = []): void
    {
        DB::table('payroll_staff')->insert(array_merge([
            'legacy_id' => 8000 + random_int(1, 999), 'dingtalk_userid' => $uid, 'name' => $name,
            'project_name' => '测试项目A', 'status' => '正式', 'position' => '旧岗位',
            'regular_date' => '2024-03-27',
            'fixed_monthly' => 4500, 'base_salary' => 2000,
            'deleted' => false, 'is_manager' => false, 'is_case_field' => false,
            'person_type' => 'staff',
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides));
    }

    private function runCallback(string $uid): void
    {
        $ctrl = app(DingtalkCallbackController::class);
        $m = new \ReflectionMethod($ctrl, 'syncOneUserByCallback');
        $m->setAccessible(true);
        $m->invoke($ctrl, $uid);
    }

    private function statusOf(string $uid): string
    {
        return (string) DB::table('payroll_staff')->where('dingtalk_userid', $uid)->value('status');
    }

    public function test_roster_actual_confirm_date_keeps_formal(): void
    {
        $this->seedStaff('u1', '员工甲', ['status' => '正式', 'regular_date' => '2024-03-27']);
        $this->dt->method('getRosterData')->willReturn(['u1' => ['实际转正日期' => '2024-03-27']]);

        $this->runCallback('u1');

        $this->assertSame('正式', $this->statusOf('u1'));
    }

    public function test_roster_missing_fields_keeps_existing_status_not_forced_probation(): void
    {
        $this->seedStaff('u2', '员工乙', ['status' => '正式']);
        $this->dt->method('getRosterData')->willReturn([]);

        $this->runCallback('u2');

        $this->assertSame('正式', $this->statusOf('u2'), '花名册取不到时必须保留原状态，不得默认写试用');
    }

    public function test_dingtalk_employee_status_field_is_ignored(): void
    {
        // 2026-12-14 口径：状态一律由系统按日期判定，钉钉「员工状态」不再参与
        $this->seedStaff('u3', '员工丙', ['status' => '正式', 'regular_date' => '2024-03-27']);
        $this->dt->method('getRosterData')->willReturn(['u3' => ['员工状态' => '试用']]);

        $this->runCallback('u3');

        $this->assertSame('正式', $this->statusOf('u3'));
    }

    public function test_no_any_regular_date_falls_back_to_probation(): void
    {
        // 两个转正日期都没有 → 一直试用
        $this->seedStaff('u6', '员工己', ['status' => '正式', 'regular_date' => null]);
        $this->dt->method('getRosterData')->willReturn([]);

        $this->runCallback('u6');

        $this->assertSame('试用', $this->statusOf('u6'));
    }

    public function test_roster_exception_keeps_existing_status(): void
    {
        $this->seedStaff('u4', '员工丁', ['status' => '正式']);
        $this->dt->method('getRosterData')->willThrowException(new \RuntimeException('roster down'));

        $this->runCallback('u4');

        $this->assertSame('正式', $this->statusOf('u4'));
    }

    public function test_department_change_updates_dept_path(): void
    {
        $this->seedStaff('u5', '员工戊', ['status' => '正式', 'dept_path' => '万城服务/旧部门']);
        $this->dt->method('getRosterData')->willReturn(['u5' => ['实际转正日期' => '2024-03-27']]);

        $this->runCallback('u5');

        $row = DB::table('payroll_staff')->where('dingtalk_userid', 'u5')->first(['dept_path', 'status']);
        $this->assertSame('万城服务/测试项目A', $row->dept_path);
        $this->assertSame('正式', $row->status);
    }
}
