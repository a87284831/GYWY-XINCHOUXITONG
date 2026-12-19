<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * 案场人员工资表（全公司）与总部人员工资表：均为「明细表 + 汇总表」数据包，
 * 汇总表版式同管理人员汇总（12 列，五险一金分项；带公式版逐项目 SUMIF + 合计行引用明细合计行）。
 */
class PayrollTypeBundleExportTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-09';
    private const SPLIT_HEADERS = ['项目', '人数', '应发工资合计', '养老保险', '医疗保险', '失业保险', '住房公积金', '大病', '本月个税', '已发/福利奖金', '实发工资合计', '调个税差额'];
    private string $token;
    private int $seq = 500;

    protected function setUp(): void
    {
        parent::setUp();
        $id = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9401, 'username' => 'hq_admin_bundle', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('e', 64);
        Cache::put('payroll_api_token:' . $this->token, $id, now()->addHours(8));
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'project' => '甲项目', 'department' => '客服部', 'position' => '专员', 'name' => '张三',
            'status' => '正式', 'hire_date' => '2026-01-01',
            'fixed' => 5000, 'base' => 4000, 'req_att' => 22, 'act_att' => 22, 'coef' => 1,
            'base_pay' => 4000, 'perf_pay' => 1000, 'sick_pay' => 0, 'night' => 0, 'meal' => 0,
            'title_sub' => 0, 'reward' => 0, 'backpay' => 0, 'welfare' => 0,
            'punish' => 0, 'late_d' => 0, 'miss_d' => 0, 'other_d' => 0, 'uniform_d' => 0,
            'gross' => 5000, 'pen' => 500, 'med' => 200, 'une' => 100, 'house' => 400, 'big' => 50,
            'soc_total' => 1250, 'spec_total' => 0, 'actual_tax' => 0, 'tax_diff' => 0,
            'net' => 3750, 'remark' => '', 'perf_detail' => null,
        ], $overrides);
    }

    private function seedRow(array $overrides = [], bool $mgr = false, bool $case = false, bool $hq = false): void
    {
        $row = $this->row($overrides);
        DB::table('payroll_results')->insert([
            'year_month' => self::YM, 'project_name' => $row['project'], 'staff_legacy_id' => $this->seq++,
            'row_data' => json_encode($row, JSON_UNESCAPED_UNICODE), 'archived' => true,
            'is_manager_row' => $mgr, 'is_case_row' => $case, 'is_hq_row' => $hq,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedAll(): void
    {
        $this->seedRow(['project' => '甲项目', 'name' => '赵管理', 'gross' => 8000, 'net' => 6750], true);
        $this->seedRow(['project' => '甲项目', 'name' => '钱案场A', 'gross' => 5000, 'net' => 3750], false, true);
        $this->seedRow(['project' => '乙项目', 'name' => '钱案场B', 'gross' => 6000, 'net' => 4500, 'pen' => 600], false, true);
        $this->seedRow(['project' => '物业公司总部', 'name' => '孙总部', 'gross' => 9000, 'net' => 7500], false, false, true);
    }

    private function loadBook(string $url, string $mode): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $resp = $this->getJson($url . '?ym=' . self::YM . '&mode=' . $mode, ['X-Token' => $this->token]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $book = IOFactory::load($tmp);
        @unlink($tmp);
        return $book;
    }

    private function assertSummarySheet($book, string $sheetName, string $detailSheetName): void
    {
        $sum = $book->getSheetByName($sheetName);
        $this->assertNotNull($sum, "应存在汇总 Sheet：{$sheetName}");
        $headers = [];
        foreach (range('A', 'L') as $c) $headers[] = $sum->getCell("{$c}2")->getValue();
        $this->assertSame(self::SPLIT_HEADERS, $headers, "{$sheetName} 表头应与管理人员汇总一致");

        $rows = $sum->toArray(null, true, false, false);
        $totalRow = null;
        foreach ($rows as $i => $r) {
            if (trim((string) ($r[0] ?? '')) === '合计') $totalRow = $i + 1;
        }
        $this->assertNotNull($totalRow, "{$sheetName} 应有合计行");
        $this->assertStringStartsWith("=COUNTA('{$detailSheetName}'!", (string) $sum->getCell("B{$totalRow}")->getValue());
        $this->assertStringStartsWith("='{$detailSheetName}'!", (string) $sum->getCell("C{$totalRow}")->getValue());
        $this->assertStringStartsWith("='{$detailSheetName}'!", (string) $sum->getCell("D{$totalRow}")->getValue());
        $this->assertStringStartsWith("='{$detailSheetName}'!", (string) $sum->getCell("K{$totalRow}")->getValue());
    }

    public function test_case_staff_bundle_formula_has_detail_and_summary_sheets(): void
    {
        $this->seedAll();
        $book = $this->loadBook('/api/export/case-staff', 'formula');
        $names = $book->getSheetNames();
        $this->assertSame(['案场人员工资表', '案场人员汇总', '说明'], $names);

        $detail = $book->getSheetByName('案场人员工资表');
        $this->assertStringContainsString('2026-09案场人员工资表', (string) $detail->getCell('A1')->getValue());
        $this->assertContains($detail->getCell('B3')->getValue(), ['甲项目', '乙项目']);

        $this->assertSummarySheet($book, '案场人员汇总', '案场人员工资表');
        $sum = $book->getSheetByName('案场人员汇总');
        $this->assertStringContainsString("SUMIF('案场人员工资表'!", (string) $sum->getCell('C3')->getValue());
        $this->assertStringContainsString("SUMIF('案场人员工资表'!", (string) $sum->getCell('D3')->getValue());
    }

    public function test_hq_staff_bundle_formula_has_detail_and_summary_sheets(): void
    {
        $this->seedAll();
        $book = $this->loadBook('/api/export/hq-staff', 'formula');
        $names = $book->getSheetNames();
        $this->assertSame(['总部人员工资表', '总部人员汇总', '说明'], $names);

        $this->assertSummarySheet($book, '总部人员汇总', '总部人员工资表');
        $sum = $book->getSheetByName('总部人员汇总');
        $this->assertSame('物业公司总部', $sum->getCell('A3')->getValue());
        $this->assertStringContainsString("SUMIF('总部人员工资表'!", (string) $sum->getCell('C3')->getValue());
    }

    public function test_case_and_hq_bundle_plain_mode_has_two_sheets_without_notes(): void
    {
        $this->seedAll();
        $caseBook = $this->loadBook('/api/export/case-staff', 'plain');
        $this->assertSame(['案场人员工资表', '案场人员汇总'], $caseBook->getSheetNames());
        $caseSum = $caseBook->getSheetByName('案场人员汇总');
        $this->assertEquals(5000, (float) $caseSum->getCell('C3')->getValue());
        $this->assertEquals(6000, (float) $caseSum->getCell('C4')->getValue());
        $this->assertEquals(11000, (float) $caseSum->getCell('C5')->getValue());
        $this->assertEquals(2, (float) $caseSum->getCell('B5')->getValue());

        $hqBook = $this->loadBook('/api/export/hq-staff', 'plain');
        $this->assertSame(['总部人员工资表', '总部人员汇总'], $hqBook->getSheetNames());
        $sum = $hqBook->getSheetByName('总部人员汇总');
        $this->assertEquals(9000, (float) $sum->getCell('C3')->getValue());
    }

    public function test_managers_bundle_still_has_detail_summary_and_notes(): void
    {
        $this->seedAll();
        $book = $this->loadBook('/api/export/managers-bundle', 'formula');
        $this->assertSame(['管理人员工资表', '管理人员汇总', '说明'], $book->getSheetNames());
        $this->assertSummarySheet($book, '管理人员汇总', '管理人员工资表');
    }
}
