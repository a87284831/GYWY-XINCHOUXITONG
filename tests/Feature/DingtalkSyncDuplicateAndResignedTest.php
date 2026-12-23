<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DingtalkCallbackController;
use App\Services\DingtalkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 钉钉同步两个修复场景：
 * 1. 同一 dingtalk_userid 存在软删重复档案时，同步只命中未删除档案并恢复在职（董悦案例）；
 * 2. 离职人员花名册薪资残留 #N/A 等坏值时静默跳过，不再每次同步告警（石文涛案例）。
 */
class DingtalkSyncDuplicateAndResignedTest extends TestCase
{
    use RefreshDatabase;

    private $dt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dt = $this->getMockBuilder(DingtalkService::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getAllDepartments', 'getUserDetail', 'getRosterData', 'getDeptPath',
                'getAllUsers', 'getDismissedUsers', 'getDismissedUserInfos', 'getLeaveRecords',
            ])
            ->getMock();
        $this->app->instance(DingtalkService::class, $this->dt);
        Cache::forget('dingtalk_depts_tree');

        $depts = [
            1 => ['name' => '万城服务', 'parent_id' => 0, 'level' => 1],
            2 => ['name' => '物业公司总部', 'parent_id' => 1, 'level' => 2],
        ];
        $this->dt->method('getAllDepartments')->willReturn($depts);
        $this->dt->method('getDeptPath')->willReturnCallback(function ($deptId, $all) {
            $names = [];
            $cur = (int) $deptId;
            while (isset($all[$cur])) {
                array_unshift($names, $all[$cur]['name']);
                $cur = (int) $all[$cur]['parent_id'];
            }
            return $names;
        });
        $this->dt->method('getDismissedUsers')->willReturn([]);
        $this->dt->method('getDismissedUserInfos')->willReturn([]);
        $this->dt->method('getLeaveRecords')->willReturn([]);
    }

    public function test_full_sync_ignores_soft_deleted_duplicate_and_reactivates_visible_row(): void
    {
        $base = [
            'legacy_id' => 1400, 'dingtalk_userid' => 'u_dy', 'name' => '董悦',
            'project_name' => '物业公司总部', 'person_type' => 'hq', 'position' => '',
            'is_manager' => false, 'is_case_field' => false,
            'hire_date' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
        ];
        // 先插入软删重复行（id 更小，原逻辑会先命中它）
        DB::table('payroll_staff')->insert(array_merge($base, [
            'legacy_id' => 1405, 'deleted' => true, 'status' => '试用', 'resign_date' => null,
            'fixed_monthly' => 10000, 'base_salary' => 8000, 'data' => '{}',
        ]));
        // 页面可见的离职行
        $visibleId = DB::table('payroll_staff')->insertGetId(array_merge($base, [
            'legacy_id' => 1423, 'deleted' => false, 'status' => '离职', 'resign_date' => '2026-10-02',
            'fixed_monthly' => 50000, 'base_salary' => 50000,
            'data' => json_encode(['planned_regular_date' => '2026-01-01']),
        ]));

        $this->dt->method('getAllUsers')->willReturn([
            'u_dy' => [
                'name' => '董悦', 'title' => '', '_dept_ids' => [2],
                'hired_date' => 1767196800000, 'mobile' => '',
            ],
        ]);
        $this->dt->method('getRosterData')->willReturn([
            'u_dy' => [
                '姓名' => '董悦', '主部门id' => '2', '主部门' => '物业公司总部',
                '岗位职级' => '总部人员', '月度薪资标准' => '50000', '月度基本工资' => '50000',
                '计划转正日期' => '2026-01-01', '入职时间' => '2026-01-01', '性别' => '女',
            ],
        ]);

        $report = app(DingtalkCallbackController::class)->runFullSync();

        $this->assertSame(0, $report['new']);
        $this->assertSame(1, $report['updated']);
        $visible = DB::table('payroll_staff')->where('id', $visibleId)->first(['status', 'resign_date', 'project_name']);
        $this->assertSame('正式', $visible->status, '可见的离职档案应按钉钉在职恢复，并按计划转正日派生为正式');
        $this->assertNull($visible->resign_date, '恢复在职后旧离职日期应清空');
        $this->assertSame('物业公司总部', $visible->project_name);

        $deletedRow = DB::table('payroll_staff')->where('deleted', true)->where('dingtalk_userid', 'u_dy')->first(['fixed_monthly', 'status']);
        $this->assertNotNull($deletedRow);
        $this->assertEquals(10000, (float) $deletedRow->fixed_monthly, '软删重复行不应被同步更新');
        $this->assertSame('试用', $deletedRow->status, '软删重复行状态不应被同步改写');
    }

    public function test_resigned_staff_bad_roster_salary_is_skipped_without_warning(): void
    {
        DB::table('payroll_staff')->insert([
            'legacy_id' => 505, 'dingtalk_userid' => 'u_swt', 'name' => '石文涛',
            'project_name' => '淄博万城花开', 'person_type' => 'staff', 'position' => '白班秩序员',
            'status' => '离职', 'resign_date' => '2026-12-09', 'hire_date' => '2026-01-11',
            'regular_date' => '2026-02-10', 'fixed_monthly' => 0, 'base_salary' => 0,
            'is_manager' => false, 'is_case_field' => false, 'deleted' => false,
            'data' => json_encode(['planned_regular_date' => '2026-02-11']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->dt->method('getAllUsers')->willReturn([]);
        $this->dt->method('getRosterData')->willReturn([
            'u_swt' => [
                '姓名' => '石文涛', '月度薪资标准' => '#N/A', '月度基本工资' => '#N/A',
                '实际转正日期' => '2026-02-10', '计划转正日期' => '2026-02-11',
                '入职时间' => '2026-01-11', '岗位职级' => '基层人员',
            ],
        ]);

        $report = app(DingtalkCallbackController::class)->runFullSync();

        $this->assertSame(0, $report['roster_field_errors'] ?? 0);
        $this->assertEmpty($report['roster_field_error_items'] ?? []);
        $row = DB::table('payroll_staff')->where('dingtalk_userid', 'u_swt')->first(['fixed_monthly', 'base_salary', 'status']);
        $this->assertEquals(0, (float) $row->fixed_monthly);
        $this->assertEquals(0, (float) $row->base_salary);
        $this->assertSame('离职', $row->status, '离职人员状态不应被花名册坏值改动');
    }
}
