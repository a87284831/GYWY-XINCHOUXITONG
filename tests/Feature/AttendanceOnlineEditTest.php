<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 考勤管理在线编辑（POST /api/attendance/save）：
 *  - 每日格子 + 人工列可改，后端按符号重算 stat_* / 实际出勤 / 设置口径扣款
 *  - 已锁定 / 已有薪资核算结果 / 已归档 一律禁止修改（只读）
 *  - 统计列不接受手填、非法符号/数值拦截
 */
class AttendanceOnlineEditTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;
    private string $projToken;
    private const YM = '2026-09';
    private const PROJ = '甲项目';

    protected function setUp(): void
    {
        parent::setUp();
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9401, 'username' => 'hq_admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $projId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9402, 'username' => 'jia_hr', 'name' => '甲项目人力',
            'role' => 'project', 'project_name' => self::PROJ, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('e', 64);
        $this->projToken = str_repeat('p', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(8));
        Cache::put('payroll_api_token:' . $this->projToken, $projId, now()->addHours(8));

        DB::table('payroll_projects')->insert([
            ['name' => self::PROJ, 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
            ['name' => '乙项目', 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'symbols.json',
            'payload' => json_encode(['items' => [
                ['symbol' => '√', 'name' => '出勤', 'value' => 1, 'category' => '正常', 'in_required' => true, 'in_actual' => true],
                ['symbol' => '休', 'name' => '休息日', 'value' => 0, 'category' => '公休', 'in_required' => false, 'in_actual' => false],
                ['symbol' => '□', 'name' => '缺卡', 'value' => 1, 'category' => '缺卡', 'in_required' => true, 'in_actual' => true],
                ['symbol' => '迟', 'name' => '迟到', 'value' => 1, 'category' => '迟到', 'in_required' => true, 'in_actual' => true],
            ]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'calc_rules.json',
            'payload' => json_encode(['rules' => [
                'deduction_rules' => [
                    'miss_punch' => ['enabled' => true, 'first_3' => 30, 'after_3' => 50],
                    'late_early' => ['enabled' => true, 'per_time' => 30],
                ],
                'custom_fields' => [
                    ['name' => '高温补贴', 'type' => 'subsidy', 'enabled' => true, 'default' => 0],
                ],
            ]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payroll_staff')->insert([
            'legacy_id' => 1, 'name' => '张三', 'project_name' => self::PROJ, 'position' => '专员',
            'status' => '正式', 'person_type' => 'staff', 'deleted' => false, 'hire_date' => '2025-01-01',
            'fixed_monthly' => 6000, 'base_salary' => 5000, 'data' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $days = array_fill(0, 30, '√');
        for ($i = 22; $i < 30; $i++) $days[$i] = '休';
        $rows = ['张三' => [
            'days' => $days, 'req_attend' => 22, 'act_attend' => 22, 'coef' => 1,
            'staff_id' => 1, 'position' => '专员', 'status' => '正式',
            'reward' => 0, 'remark' => '',
        ]];
        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|' . self::PROJ, 'year_month' => self::YM, 'project_name' => self::PROJ,
            'rows' => json_encode($rows, JSON_UNESCAPED_UNICODE), 'locked' => false,
            'data' => json_encode(['ym' => self::YM, 'project' => self::PROJ, 'rows' => $rows, 'order' => ['张三']], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function baseRow(array $over = []): array
    {
        $days = array_fill(0, 30, '√');
        for ($i = 22; $i < 30; $i++) $days[$i] = '休';
        return array_merge([
            'name' => '张三', 'project' => self::PROJ, 'staff_id' => 1,
            'days' => $days, 'req_attend' => 22, 'coef' => 1,
            'reward' => 0, 'welfare' => '', 'backpay' => '', 'meal_sub' => '', 'night_sub' => '', 'title_sub' => '',
            'punish' => '', 'other_deduct' => '', 'uniform_deduct' => '', 'pen' => '', 'med' => '', 'une' => '',
            'house' => '', 'big' => '', 'remark' => '', 'cf_高温补贴' => '',
        ], $over);
    }

    private function save(array $rows, string $token = null, string $project = self::PROJ)
    {
        return $this->postJson('/api/attendance/save', [
            'ym' => self::YM, 'project' => $project, 'rows' => $rows,
        ], ['X-Token' => $token ?? $this->adminToken]);
    }

    private function attRow(): array
    {
        $rec = DB::table('payroll_attendance')->where('record_key', self::YM . '|' . self::PROJ)->first();
        return json_decode((string) $rec->rows, true)['张三'];
    }

    public function test_view_exposes_editor_context_and_edit_permission(): void
    {
        $resp = $this->getJson('/api/attendance?ym=' . self::YM . '&project=' . urlencode(self::PROJ), ['X-Token' => $this->adminToken]);
        $resp->assertOk();
        $this->assertTrue($resp->json('can_edit'));
        $this->assertSame('', $resp->json('edit_block_reason'));
        $this->assertNotEmpty($resp->json('symbols'));
        $this->assertSame(30, $resp->json('deduction_rules.late_per'));
        $this->assertSame(['高温补贴'], $resp->json('custom_fields'));
        $this->assertSame('2025-01-01', $resp->json('hire_dates.张三'));
        $this->assertSame(self::PROJ, $resp->json('row_projects.张三'));
        $this->assertSame('张三', $resp->json('row_names.张三'));
        $this->assertSame('', $resp->json('row_edit_blocks.张三'));
    }

    public function test_save_recomputes_stats_and_deductions_and_ignores_handfilled_stats(): void
    {
        $days = array_fill(0, 30, '√');
        for ($i = 22; $i < 30; $i++) $days[$i] = '休';
        $days[0] = '□□'; // 缺卡 2 次（当天仍算 1 天出勤）
        $days[1] = '迟';  // 迟到 1 次
        $row = $this->baseRow([
            'days' => $days, 'coef' => 1.2, 'reward' => 100, 'punish' => 50, 'cf_高温补贴' => 80, 'remark' => '已核对',
            // 手填统计列应被忽略
            'stat_miss' => 99, 'stat_late' => 99, 'act_attend' => 1,
        ]);
        $this->save([$row])->assertOk()->assertJson(['ok' => true, 'updated' => 1]);

        $att = $this->attRow();
        $this->assertSame('□□', $att['days'][0]);
        $this->assertEqualsWithDelta(2, $att['stat_miss'], 0.001);
        $this->assertEqualsWithDelta(1, $att['stat_late'], 0.001);
        $this->assertEqualsWithDelta(22, $att['act_attend'], 0.001);
        $this->assertEqualsWithDelta(60, $att['miss_deduct'], 0.01);
        $this->assertEqualsWithDelta(30, $att['late_deduct'], 0.01);
        $this->assertEqualsWithDelta(1.2, $att['coef'], 0.001);
        $this->assertEqualsWithDelta(100, $att['reward'], 0.01);
        $this->assertEqualsWithDelta(50, $att['punish'], 0.01);
        $this->assertEqualsWithDelta(80, $att['cf_高温补贴'], 0.01);
        $this->assertSame('已核对', $att['remark']);

        // 预览接口同步返回最新统计与设置口径扣款
        $view = $this->getJson('/api/attendance?ym=' . self::YM . '&project=' . urlencode(self::PROJ), ['X-Token' => $this->adminToken]);
        $view->assertOk();
        $this->assertSame(2, $view->json('stats.张三.miss'));
        $this->assertSame(1, $view->json('stats.张三.late'));
        $this->assertEqualsWithDelta(60, $view->json('stats.张三.miss_deduct'), 0.01);
        $this->assertEqualsWithDelta(30, $view->json('stats.张三.late_deduct'), 0.01);
    }

    public function test_locked_block_is_readonly_and_rejects_save(): void
    {
        DB::table('payroll_attendance')->where('record_key', self::YM . '|' . self::PROJ)->update(['locked' => true]);
        $view = $this->getJson('/api/attendance?ym=' . self::YM . '&project=' . urlencode(self::PROJ), ['X-Token' => $this->adminToken]);
        $view->assertOk();
        $this->assertFalse($view->json('can_edit'));
        $this->assertStringContainsString('锁定', (string) $view->json('edit_block_reason'));

        $resp = $this->save([$this->baseRow(['reward' => 10])]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('锁定', (string) $resp->json('error'));
        $this->assertEqualsWithDelta(0, $this->attRow()['reward'], 0.01);
    }

    public function test_existing_payroll_results_blocks_edit(): void
    {
        DB::table('payroll_results')->insert([
            'year_month' => self::YM, 'staff_legacy_id' => 1, 'project_name' => self::PROJ,
            'is_manager_row' => false, 'is_case_row' => false, 'is_hq_row' => false, 'archived' => false,
            'row_data' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $view = $this->getJson('/api/attendance?ym=' . self::YM . '&project=' . urlencode(self::PROJ), ['X-Token' => $this->adminToken]);
        $view->assertOk();
        $this->assertFalse($view->json('can_edit'));
        $this->assertStringContainsString('核算结果', (string) $view->json('edit_block_reason'));

        $resp = $this->save([$this->baseRow(['reward' => 10])]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('核算结果', (string) $resp->json('error'));
        $this->assertEqualsWithDelta(0, $this->attRow()['reward'], 0.01);
    }

    public function test_invalid_symbol_and_values_rejected(): void
    {
        $days = array_fill(0, 30, '√'); $days[0] = '√√';
        $resp = $this->save([$this->baseRow(['days' => $days])]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('符号无效', (string) $resp->json('error'));

        $resp = $this->save([$this->baseRow(['req_attend' => 0])]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('应出勤', (string) $resp->json('error'));

        $resp = $this->save([$this->baseRow(['reward' => -5])]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('非负数字', (string) $resp->json('error'));
    }

    /** 两人同时编辑同一项目：后提交者基于旧版本必须被拒绝，且不能覆盖先提交者（2026-12-25） */
    public function test_concurrent_save_with_stale_version_is_rejected(): void
    {
        $v0 = (int) DB::table('payroll_attendance')->where('record_key', self::YM . '|' . self::PROJ)->value('version');
        $this->assertSame(0, $v0, '存量块的版本号从 0 开始');

        $first = $this->postJson('/api/attendance/save', [
            'ym' => self::YM, 'project' => self::PROJ,
            'rows' => [$this->baseRow(['coef' => 1.0])], 'version' => $v0,
        ], ['X-Token' => $this->adminToken]);
        $first->assertOk();
        $this->assertSame(1, (int) DB::table('payroll_attendance')
            ->where('record_key', self::YM . '|' . self::PROJ)->value('version'), '保存成功后版本号自增');

        // 第二个人仍拿着打开页面时的旧版本 0 提交 → 409，且第一个人的修改不被覆盖
        $second = $this->postJson('/api/attendance/save', [
            'ym' => self::YM, 'project' => self::PROJ,
            'rows' => [$this->baseRow(['coef' => 0.5])], 'version' => $v0,
        ], ['X-Token' => $this->adminToken]);
        $second->assertStatus(409);
        $this->assertStringContainsString('已被他人修改', (string) $second->json('error'));
        $this->assertEquals(1.0, (float) $this->attRow()['coef'], '不得覆盖他人已保存的修改');
    }

    public function test_project_account_can_edit_own_project_and_unknown_row_rejected(): void
    {
        $this->save([$this->baseRow(['remark' => '项目改的'])], $this->projToken)->assertOk();
        $this->assertSame('项目改的', $this->attRow()['remark']);

        $resp = $this->save([$this->baseRow(['name' => '不存在'])]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('不存在', (string) $resp->json('error'));
    }
}
