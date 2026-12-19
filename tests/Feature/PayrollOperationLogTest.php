<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 薪酬/考勤/配置等平台操作写入 op_logs，并能在系统设置操作日志接口中查到。
 */
class PayrollOperationLogTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9101, 'username' => 'admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('p', 64);
        Cache::put('payroll_api_token:' . $this->token, $adminId, now()->addHours(8));
    }

    public function test_period_coef_save_writes_operation_log(): void
    {
        $resp = $this->postJson('/api/payroll/period-coef/save', [
            'period_type' => 'quarterly', 'period_key' => '2026-Q4',
            'items' => [['staff_legacy_id' => 1, 'coef' => 1.2]],
        ], ['X-Token' => $this->token]);

        $resp->assertOk()->assertJson(['ok' => true, 'saved' => 1]);
        $log = DB::table('op_logs')->where('action', '系数保存')->first();
        $this->assertNotNull($log);
        $this->assertSame('admin', $log->username);
        $this->assertStringContainsString('2026-Q4', $log->detail);

        $api = $this->getJson('/api/op_logs', ['X-Token' => $this->token])->assertOk()->json('logs');
        $this->assertSame('系数保存', $api[0]['action']);
    }

    public function test_settings_save_writes_system_log(): void
    {
        $this->postJson('/api/settings/save', ['settings' => ['company' => ['name' => '测试']]], ['X-Token' => $this->token])
            ->assertOk()->assertJson(['ok' => true]);

        $log = DB::table('op_logs')->where('action', '系统设置')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('settings.json', $log->detail);
    }

    public function test_attendance_lock_writes_operation_log(): void
    {
        DB::table('payroll_attendance')->insert([
            'record_key' => '2026-11|测试项目', 'year_month' => '2026-11', 'project_name' => '测试项目',
            'rows' => json_encode(['张三' => ['days' => array_fill(0, 31, '')]], JSON_UNESCAPED_UNICODE),
            'data' => json_encode(['order' => ['张三']], JSON_UNESCAPED_UNICODE),
            'locked' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson('/api/attendance/lock', ['ym' => '2026-11', 'project' => '测试项目', 'locked' => true], ['X-Token' => $this->token])
            ->assertOk()->assertJson(['ok' => true, 'locked' => true]);

        $log = DB::table('op_logs')->where('action', '考勤锁定')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('2026-11', $log->detail);
        $this->assertStringContainsString('测试项目', $log->detail);
    }
}
