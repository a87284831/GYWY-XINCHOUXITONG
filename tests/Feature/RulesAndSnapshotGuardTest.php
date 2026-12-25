<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 规则保存校验 + 快照回退保护：
 *  - 税率档乱序 / 公式写错：保存时即 400，不进核算
 *  - 已归档月份禁止快照回退；回退恢复规则指纹 rules_hash
 */
class RulesAndSnapshotGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9001, 'username' => 'hq_admin', 'name' => '总部管理员', 'role' => 'admin',
            'project_name' => null, 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('r', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(8));
    }

    private function saveRules(array $rules): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/calc_rules/save', ['rules' => $rules], ['X-Token' => $this->adminToken]);
    }

    public function test_save_rules_rejects_unsorted_tax_brackets(): void
    {
        $resp = $this->saveRules(['tax' => ['brackets' => [[144000, 0.1, 2520], [36000, 0.03, 0]]]]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('递增', (string) $resp->json('error'));
    }

    public function test_save_rules_rejects_broken_formula(): void
    {
        $resp = $this->saveRules(['formula' => ['gross' => 'base_pay+*2']]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('试算失败', (string) $resp->json('error'));
    }

    public function test_save_rules_accepts_valid_rules(): void
    {
        $this->saveRules([
            'tax' => ['brackets' => [[36000, 0.03, 0], [144000, 0.1, 2520]]],
            'formula' => ['gross' => 'base_pay+perf_pay', 'net' => 'gross-soc_total-actual_tax'],
        ])->assertOk();
    }

    private function seedSnapshot(bool $archived): int
    {
        DB::table('payroll_results')->insert([
            'year_month' => '2026-10', 'staff_legacy_id' => 1, 'project_name' => '测试项目',
            'row_data' => json_encode(['staff_id' => 1, 'name' => '张三', 'gross' => 6000, 'net' => 5400]),
            'rules_hash' => 'hash-current', 'archived' => $archived,
            'is_manager_row' => false, 'is_case_row' => false, 'is_hq_row' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $snapData = [[
            'staff_legacy_id' => 1, 'project_name' => '测试项目',
            'row_data' => json_encode(['staff_id' => 1, 'name' => '张三', 'gross' => 5000, 'net' => 4500]),
            'archived' => false, 'is_manager_row' => false, 'is_case_row' => false, 'is_hq_row' => false,
            'rules_hash' => 'hash-v1',
        ]];
        return (int) DB::table('payroll_snapshots')->insertGetId([
            'ym' => '2026-10', 'person_type' => 'staff', 'version' => 1,
            'snapshot_data' => json_encode($snapData), 'gross_total' => 5000, 'net_total' => 4500,
            'headcount' => 1, 'operator' => 'admin', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_revert_snapshot_blocked_when_month_archived(): void
    {
        $snapId = $this->seedSnapshot(true);
        $resp = $this->postJson('/api/payroll/revert-snapshot', ['snapshot_id' => $snapId], ['X-Token' => $this->adminToken]);
        $resp->assertStatus(400);
        $this->assertStringContainsString('已归档锁定', (string) $resp->json('error'));
        // 当前数据原样保留，未被删除
        $row = DB::table('payroll_results')->where('year_month', '2026-10')->first();
        $this->assertSame('hash-current', $row->rules_hash);
    }

    public function test_revert_snapshot_restores_rules_hash(): void
    {
        $snapId = $this->seedSnapshot(false);
        $this->postJson('/api/payroll/revert-snapshot', ['snapshot_id' => $snapId], ['X-Token' => $this->adminToken])->assertOk();
        $row = DB::table('payroll_results')->where('year_month', '2026-10')->first();
        $this->assertSame('hash-v1', $row->rules_hash, '回退必须恢复规则指纹，否则追溯断链');
        $this->assertEquals(5000, json_decode($row->row_data, true)['gross']);
    }
}
