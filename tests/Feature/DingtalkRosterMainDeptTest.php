<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DingtalkCallbackController;
use App\Services\DingtalkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 多部门人员项目归属：优先使用钉钉花名册「主部门id」，
 * 花名册缺失/主部门无效时回退通讯录 dept_id_list 首个部门。
 * 场景：吴昱龙、葛万利同时属于「物业公司总部」子部门与「罗庄祥云大院」，
 * 通讯录 dept_id_list 第一个是总部子部门，但花名册主部门是罗庄祥云大院。
 */
class DingtalkRosterMainDeptTest extends TestCase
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

        $this->dt->method('getAllDepartments')->willReturn($this->depts());
        $this->dt->method('getDeptPath')->willReturnCallback(function ($deptId, $depts) {
            $names = [];
            $cur = (int) $deptId;
            $guard = 0;
            while (isset($depts[$cur]) && $guard < 20) {
                array_unshift($names, $depts[$cur]['name']);
                $cur = (int) $depts[$cur]['parent_id'];
                $guard++;
            }
            return $names;
        });
        $this->dt->method('getDismissedUsers')->willReturn([]);
        $this->dt->method('getDismissedUserInfos')->willReturn([]);
        $this->dt->method('getLeaveRecords')->willReturn([]);
    }

    private function depts(): array
    {
        return [
            1 => ['name' => '万城服务', 'parent_id' => 0, 'level' => 1],
            2 => ['name' => '物业公司总部', 'parent_id' => 1, 'level' => 2],
            3 => ['name' => '物业公司总部品质管理部', 'parent_id' => 2, 'level' => 3],
            4 => ['name' => '罗庄祥云大院', 'parent_id' => 1, 'level' => 2],
        ];
    }

    private function seedStaff(string $uid, string $name, array $overrides = []): void
    {
        DB::table('payroll_staff')->insert(array_merge([
            'legacy_id' => 8100 + random_int(1, 800), 'dingtalk_userid' => $uid, 'name' => $name,
            'project_name' => '物业公司总部', 'status' => '正式', 'position' => '工程主管',
            'regular_date' => '2024-11-18', 'hire_date' => '2024-11-18',
            'fixed_monthly' => 6500, 'base_salary' => 5200,
            'deleted' => false, 'is_manager' => false, 'is_case_field' => false,
            'person_type' => 'manager', 'dept_path' => '万城服务/物业公司总部/物业公司总部品质管理部',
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

    public function test_callback_prefers_roster_main_department_over_first_dept(): void
    {
        $this->seedStaff('u_wu', '吴昱龙');
        $this->dt->method('getUserDetail')->willReturn([
            'name' => '吴昱龙', 'title' => '工程主管', 'dept_id_list' => [3, 4],
            'hired_date' => 0, 'mobile' => '',
        ]);
        $this->dt->method('getRosterData')->willReturn([
            'u_wu' => [
                '主部门id' => '4', '主部门' => '罗庄祥云大院',
                '实际转正日期' => '2024-11-18', '入职时间' => '2024-11-18',
            ],
        ]);

        $this->runCallback('u_wu');

        $row = DB::table('payroll_staff')->where('dingtalk_userid', 'u_wu')->first(['project_name', 'dept_path']);
        $this->assertSame('罗庄祥云大院', $row->project_name);
        $this->assertSame('万城服务/罗庄祥云大院', $row->dept_path);
    }

    public function test_callback_falls_back_to_first_dept_when_roster_main_invalid(): void
    {
        $this->seedStaff('u_fb', '回退测试');
        $this->dt->method('getUserDetail')->willReturn([
            'name' => '回退测试', 'title' => '工程主管', 'dept_id_list' => [3, 4],
            'hired_date' => 0, 'mobile' => '',
        ]);
        $this->dt->method('getRosterData')->willReturn([
            'u_fb' => ['主部门id' => '999', '实际转正日期' => '2024-11-18'],
        ]);

        $this->runCallback('u_fb');

        $row = DB::table('payroll_staff')->where('dingtalk_userid', 'u_fb')->first(['project_name', 'dept_path']);
        $this->assertSame('物业公司总部', $row->project_name);
        $this->assertSame('万城服务/物业公司总部/物业公司总部品质管理部', $row->dept_path);
    }

    public function test_full_sync_uses_roster_main_department_and_reuses_prefetched_roster(): void
    {
        $rosterCalls = 0;
        $this->dt->method('getAllUsers')->willReturn([
            'u_wu' => ['name' => '吴昱龙', 'title' => '工程主管', '_dept_ids' => [3, 4], 'hired_date' => 0, 'mobile' => ''],
            'u_ge' => ['name' => '葛万利', 'title' => '秩序经理', '_dept_ids' => [3, 4], 'hired_date' => 0, 'mobile' => ''],
        ]);
        $this->dt->method('getRosterData')->willReturnCallback(function ($uids) use (&$rosterCalls) {
            $rosterCalls++;
            $out = [];
            foreach ($uids as $uid) {
                if ($uid === 'u_wu') {
                    $out['u_wu'] = [
                        '主部门id' => '4', '主部门' => '罗庄祥云大院', '项目' => '罗庄祥云大院',
                        '实际转正日期' => '2024-11-18', '入职时间' => '2024-11-18', '性别' => '男',
                    ];
                } elseif ($uid === 'u_ge') {
                    // 花名册缺少主部门 → 回退通讯录 dept_id_list 第一个（总部品质管理部）
                    $out['u_ge'] = ['实际转正日期' => '2024-11-18', '入职时间' => '2024-11-18'];
                }
            }
            return $out;
        });

        $report = app(DingtalkCallbackController::class)->runFullSync();

        $this->assertSame(2, $report['new']);
        $this->assertSame(2, $report['roster']);
        $this->assertSame(1, $rosterCalls, '花名册只应预拉取一次，后续字段同步复用缓存');

        $wu = DB::table('payroll_staff')->where('dingtalk_userid', 'u_wu')->first(['project_name', 'dept_path', 'data']);
        $this->assertSame('罗庄祥云大院', $wu->project_name);
        $this->assertSame('万城服务/罗庄祥云大院', $wu->dept_path);
        $this->assertSame('男', (json_decode((string) $wu->data, true)['gender'] ?? null));

        $ge = DB::table('payroll_staff')->where('dingtalk_userid', 'u_ge')->first(['project_name', 'dept_path']);
        $this->assertSame('物业公司总部', $ge->project_name);
        $this->assertSame('万城服务/物业公司总部/物业公司总部品质管理部', $ge->dept_path);
    }
}
