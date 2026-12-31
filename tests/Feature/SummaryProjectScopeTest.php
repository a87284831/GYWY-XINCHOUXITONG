<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 汇总口径隔离（2026-12-31 隔离审计，缺口 1）：
 * - 项目账号的 /api/summary 与 /api/summary/export 一律不含管理人员与总部人员：
 *   人数、应发、实发、年度累计、预算执行率只算本项目基层（案场单独列示）；
 * - 返回 excludes_managers=true，前端据此在表头标注「不含管理人员」；
 * - 管理员/总部账号口径不变（基层+管理+总部）。
 */
class SummaryProjectScopeTest extends TestCase
{
    use RefreshDatabase;

    private string $projToken;
    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('payroll_roles')->insert([
            ['role_key' => 'admin', 'name' => '管理员', 'scope' => 'all',
                'permissions' => json_encode(['*']), 'created_at' => now(), 'updated_at' => now()],
            ['role_key' => 'custom_proj', 'name' => '薪酬项目账号', 'scope' => 'project',
                'permissions' => json_encode(['payroll', 'export']), 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('payroll_projects')->insert([
            ['name' => '甲项目', 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
            ['name' => '乙项目', 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
            ['name' => '物业公司总部', 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 1, 'username' => 'hq_admin', 'name' => '总部管理员', 'role' => 'admin',
            'password_hash' => 'x', 'data' => '{}', 'enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payroll_accounts')->insert([
            'legacy_id' => 2, 'username' => 'proj_a', 'name' => '甲项目账号', 'role' => 'custom_proj',
            'project_name' => '甲项目', 'password_hash' => 'x', 'data' => '{}', 'enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('s', 64);
        $this->projToken = str_repeat('t', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(2));
        $projId = (int) DB::table('payroll_accounts')->where('username', 'proj_a')->value('id');
        Cache::put('payroll_api_token:' . $this->projToken, $projId, now()->addHours(2));

        // 本月核算数据：甲项目 2 名基层 + 1 名管理 + 1 名案场；乙项目 1 名基层；总部 1 行
        $this->seedRow('甲项目', 201, ['name' => '基层甲', 'gross' => 1000, 'net' => 900]);
        $this->seedRow('甲项目', 202, ['name' => '基层乙', 'gross' => 1200, 'net' => 1100]);
        $this->seedRow('甲项目', 203, ['name' => '管理丙', 'gross' => 5000, 'net' => 4600], 'manager');
        $this->seedRow('甲项目', 204, ['name' => '案场丁', 'gross' => 300, 'net' => 280], 'case');
        $this->seedRow('乙项目', 301, ['name' => '乙项目员工', 'gross' => 700, 'net' => 650]);
        $this->seedRow('物业公司总部', 401, ['name' => '总部戊', 'gross' => 9000, 'net' => 8000], 'hq');
    }

    private function seedRow(string $project, int $staffId, array $row, string $kind = 'base'): void
    {
        DB::table('payroll_results')->insert([
            'year_month' => '2026-06', 'project_name' => $project, 'staff_legacy_id' => $staffId,
            'row_data' => json_encode($row + ['project' => $project], JSON_UNESCAPED_UNICODE),
            'archived' => true,
            'is_manager_row' => $kind === 'manager', 'is_case_row' => $kind === 'case', 'is_hq_row' => $kind === 'hq',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_project_account_summary_excludes_managers_and_hq(): void
    {
        $json = $this->get('/api/summary?ym=2026-06', ['X-Token' => $this->projToken])->assertOk()->json();

        $this->assertTrue($json['excludes_managers'], '项目账号应标记不含管理人员');
        $this->assertCount(1, $json['items'], '只应出现本项目一行');
        $item = $json['items'][0];
        $this->assertSame('甲项目', $item['project']);
        $this->assertSame(2, (int) $item['headcount'], '人数只算基层（不含管理人员）');
        $this->assertSame(2200.0, (float) $item['gross'], '应发只算基层（不含管理 5000）');
        $this->assertSame(2000.0, (float) $item['net']);
        $this->assertSame(2200.0, (float) $item['ytd_gross'], '年度累计同样不含管理人员');
        // 案场仍单独列示
        $this->assertSame(300.0, (float) $item['case_gross']);
        $this->assertSame(1, (int) $item['case_headcount']);
        // 总计不含管理人员/总部/其他项目
        $this->assertSame(2200.0, (float) $json['total']['gross']);
        $this->assertSame(2, (int) $json['total']['headcount']);
    }

    public function test_admin_summary_keeps_manager_and_hq(): void
    {
        $json = $this->get('/api/summary?ym=2026-06', ['X-Token' => $this->adminToken])->assertOk()->json();

        $this->assertFalse($json['excludes_managers'], '管理员不标记不含管理人员');
        $items = collect($json['items'])->keyBy('project');
        $this->assertSame(3, (int) $items['甲项目']['headcount'], '管理员口径含管理人员');
        $this->assertSame(7200.0, (float) $items['甲项目']['gross'], '1000+1200+5000');
        $this->assertSame(9000.0, (float) $items['物业公司总部']['gross'], '总部行照常统计');
        $this->assertSame(700.0, (float) $items['乙项目']['gross']);
    }

    public function test_summary_export_header_marks_excluding_managers_for_project_account(): void
    {
        $proj = $this->get('/api/summary/export?ym=2026-06', ['X-Token' => $this->projToken]);
        $proj->assertOk();
        $projText = $this->xlsxText($proj->streamedContent());
        $this->assertStringContainsString('不含管理人员', $projText, '项目账号汇总导出表头应标注不含管理人员');
        $this->assertStringNotContainsString('管理丙', $projText, '导出不得出现管理人员姓名');

        $admin = $this->get('/api/summary/export?ym=2026-06', ['X-Token' => $this->adminToken]);
        $admin->assertOk();
        $adminText = $this->xlsxText($admin->streamedContent());
        $this->assertStringNotContainsString('不含管理人员', $adminText, '管理员汇总导出维持原口径');
    }

    private function xlsxText(string $binary): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'sum') . '.xlsx';
        file_put_contents($tmp, $binary);
        $text = '';
        $zip = new \ZipArchive();
        if ($zip->open($tmp) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, 'xl/') && str_ends_with($name, '.xml')) {
                    $text .= strip_tags((string) $zip->getFromIndex($i)) . "\n";
                }
            }
            $zip->close();
        }
        @unlink($tmp);
        return $text;
    }
}
