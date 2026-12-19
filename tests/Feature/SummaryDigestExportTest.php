<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * 汇总导出（GET /api/export/summary-digest）：
 * 以工资全量数据包为蓝本，去掉「管理人员」「案场人员」「总部人员」三张逐人明细表，
 * 保留其汇总表；其余 Sheet、带公式模式与全表校验保持不变。
 */
class SummaryDigestExportTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-09';
    private string $token;
    private int $seq = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $id = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9301, 'username' => 'hq_admin_digest', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('d', 64);
        Cache::put('payroll_api_token:' . $this->token, $id, now()->addHours(8));
        foreach (['甲项目', '乙项目'] as $p) {
            DB::table('payroll_projects')->insert([
                'name' => $p, 'status' => '启用', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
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

    private function seedFullSet(): void
    {
        $this->seedRow(['project' => '甲项目', 'name' => '张三'], false, false, false);
        $this->seedRow(['project' => '甲项目', 'name' => '李四'], false, false, false);
        $this->seedRow(['project' => '乙项目', 'name' => '王五'], false, false, false);
        $this->seedRow(['project' => '甲项目', 'name' => '赵管理', 'gross' => 8000, 'net' => 6750], true, false, false);
        $this->seedRow(['project' => '甲项目', 'name' => '钱案场'], false, true, false);
        $this->seedRow(['project' => '物业公司总部', 'name' => '孙总部'], false, false, true);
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

    public function test_formula_mode_drops_mgr_case_hq_detail_sheets_but_keeps_summary_sheets(): void
    {
        $this->seedFullSet();
        $book = $this->loadBook('/api/export/summary-digest', 'formula');
        $names = $book->getSheetNames();

        // 保留：主汇总 + 三类汇总 + 各项目明细 + 说明
        $this->assertSame('汇总', $names[0]);
        $this->assertContains('管理人员汇总', $names);
        $this->assertContains('案场人员汇总', $names);
        $this->assertContains('总部人员汇总', $names);
        $this->assertContains('甲项目 2026-09工资表', $names);
        $this->assertContains('乙项目 2026-09工资表', $names);
        $this->assertSame('说明', end($names));

        // 去掉：管理人员/案场人员/总部人员明细
        $this->assertNotContains('2026-09管理人员工资表', $names, '汇总导出不应包含管理人员明细表');
        $this->assertNotContains('2026-09案场人员工资表', $names, '汇总导出不应包含案场人员明细表');
        $this->assertNotContains('2026-09总部人员工资表', $names, '汇总导出不应包含总部人员明细表');

        // 汇总页：管理人员列/合计行改为引用「管理人员汇总」「总部人员汇总」页
        $summary = $book->getSheetByName('汇总');
        $grid = $summary->toArray(null, true, false, false);
        $rowOf = [];
        foreach ($grid as $i => $r) {
            $a = trim((string) ($r[0] ?? ''));
            if (in_array($a, ['甲项目', '合计', '管理人员合计', '案场人员合计', '物业总部合计', '总计'], true)) {
                $rowOf[$a] = $i + 1;
            }
        }
        $rJia = $rowOf['甲项目'];
        $this->assertStringContainsString("SUMIF('管理人员汇总'!", (string) $summary->getCell("D{$rJia}")->getValue());
        $this->assertStringContainsString("SUMIF('管理人员汇总'!", (string) $summary->getCell("E{$rJia}")->getValue());

        $rMgrTotal = $rowOf['管理人员合计'];
        $this->assertStringStartsWith("='管理人员汇总'!B", (string) $summary->getCell("F{$rMgrTotal}")->getValue());
        $this->assertStringStartsWith("='管理人员汇总'!C", (string) $summary->getCell("G{$rMgrTotal}")->getValue());

        $rCaseTotal = $rowOf['案场人员合计'];
        $this->assertStringStartsWith("='案场人员汇总'!B", (string) $summary->getCell("F{$rCaseTotal}")->getValue());
        $this->assertStringStartsWith("='案场人员汇总'!C", (string) $summary->getCell("G{$rCaseTotal}")->getValue());

        $rHqTotal = $rowOf['物业总部合计'];
        $this->assertStringStartsWith("='总部人员汇总'!B", (string) $summary->getCell("F{$rHqTotal}")->getValue());
        $this->assertStringStartsWith("='总部人员汇总'!C", (string) $summary->getCell("G{$rHqTotal}")->getValue());

        // 管理人员汇总 / 总部人员汇总：五险一金拆分为五个分项列，项目行保留系统值，合计行为 SUM 公式
        $splitHeaders = ['项目', '人数', '应发工资合计', '养老保险', '医疗保险', '失业保险', '住房公积金', '大病', '本月个税', '已发/福利奖金', '实发工资合计', '调个税差额'];
        $mgrSum = $book->getSheetByName('管理人员汇总');
        $mgrHead = [];
        foreach (range('A', 'L') as $c) $mgrHead[] = $mgrSum->getCell("{$c}2")->getValue();
        $this->assertSame($splitHeaders, $mgrHead, '管理人员汇总应分项列示五险一金，不再有「五险一金合计」');
        $this->assertEquals(8000, (float) $mgrSum->getCell('C3')->getValue(), '项目行应保留系统值');
        $this->assertEquals(500, (float) $mgrSum->getCell('D3')->getValue(), '养老保险');
        $this->assertEquals(200, (float) $mgrSum->getCell('E3')->getValue(), '医疗保险');
        $this->assertEquals(100, (float) $mgrSum->getCell('F3')->getValue(), '失业保险');
        $this->assertEquals(400, (float) $mgrSum->getCell('G3')->getValue(), '住房公积金');
        $this->assertEquals(50, (float) $mgrSum->getCell('H3')->getValue(), '大病');
        $mgrTotalRow = null;
        foreach ($mgrSum->toArray(null, true, false, false) as $i => $r) {
            if (trim((string) ($r[0] ?? '')) === '合计') $mgrTotalRow = $i + 1;
        }
        $this->assertNotNull($mgrTotalRow);
        $this->assertStringStartsWith('=SUM(', (string) $mgrSum->getCell("B{$mgrTotalRow}")->getValue());
        $this->assertStringStartsWith('=ROUND(SUM(', (string) $mgrSum->getCell("C{$mgrTotalRow}")->getValue());
        foreach (['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L'] as $c) {
            $this->assertStringStartsWith('=ROUND(SUM(', (string) $mgrSum->getCell("{$c}{$mgrTotalRow}")->getValue(), "管理人员汇总合计行 {$c} 应为 SUM 公式");
        }

        $caseSum = $book->getSheetByName('案场人员汇总');
        $caseHead = [];
        foreach (range('A', 'L') as $c) $caseHead[] = $caseSum->getCell("{$c}2")->getValue();
        $this->assertSame($splitHeaders, $caseHead, '案场人员汇总应与管理人员汇总同版式（五险一金分项列示）');
        $this->assertEquals(5000, (float) $caseSum->getCell('C3')->getValue(), '案场项目行应保留系统值');
        $this->assertEquals(500, (float) $caseSum->getCell('D3')->getValue(), '养老保险');
        $this->assertEquals(400, (float) $caseSum->getCell('G3')->getValue(), '住房公积金');
        $caseTotalRow = null;
        foreach ($caseSum->toArray(null, true, false, false) as $i => $r) {
            if (trim((string) ($r[0] ?? '')) === '合计') $caseTotalRow = $i + 1;
        }
        $this->assertNotNull($caseTotalRow);
        $this->assertStringStartsWith('=SUM(', (string) $caseSum->getCell("B{$caseTotalRow}")->getValue());
        $this->assertStringStartsWith('=ROUND(SUM(', (string) $caseSum->getCell("C{$caseTotalRow}")->getValue());
        foreach (['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L'] as $c) {
            $this->assertStringStartsWith('=ROUND(SUM(', (string) $caseSum->getCell("{$c}{$caseTotalRow}")->getValue(), "案场人员汇总合计行 {$c} 应为 SUM 公式");
        }

        $hqSum = $book->getSheetByName('总部人员汇总');
        $hqHead = [];
        foreach (range('A', 'L') as $c) $hqHead[] = $hqSum->getCell("{$c}2")->getValue();
        $this->assertSame($splitHeaders, $hqHead, '总部人员汇总应分项列示五险一金，不再有「五险一金合计」');
        $this->assertEquals(500, (float) $hqSum->getCell('D3')->getValue(), '总部医保/养老等分项');
        $this->assertEquals(400, (float) $hqSum->getCell('G3')->getValue(), '总部住房公积金');
        $hqTotalRow = null;
        foreach ($hqSum->toArray(null, true, false, false) as $i => $r) {
            if (trim((string) ($r[0] ?? '')) === '合计') $hqTotalRow = $i + 1;
        }
        $this->assertStringStartsWith('=ROUND(SUM(', (string) $hqSum->getCell("C{$hqTotalRow}")->getValue());
        $this->assertStringStartsWith('=ROUND(SUM(', (string) $hqSum->getCell("H{$hqTotalRow}")->getValue());

        // 说明页全表校验：合计引用包含明细页 + 管理人员/案场人员/总部人员汇总合计，差异为 0
        $notes = $book->getSheetByName('说明');
        $noteGrid = $notes->toArray(null, true, false, false);
        $sumRow = $grandRow = $diffRow = null;
        foreach ($noteGrid as $i => $r) {
            $a = trim((string) ($r[0] ?? ''));
            if ($a === '明细页应发合计之和') $sumRow = $i + 1;
            if ($a === '汇总页总计应发') $grandRow = $i + 1;
            if ($a === '差异') $diffRow = $i + 1;
        }
        $this->assertNotNull($sumRow);
        $sumFormula = (string) $notes->getCell("B{$sumRow}")->getValue();
        $this->assertStringContainsString('SUM(', $sumFormula);
        $this->assertStringContainsString("'管理人员汇总'!", $sumFormula, '校验合计应包含管理人员汇总');
        $this->assertStringContainsString("'案场人员汇总'!", $sumFormula, '校验合计应包含案场人员汇总');
        $this->assertStringContainsString("'总部人员汇总'!", $sumFormula, '校验合计应包含总部人员汇总');
        $rGrand = $rowOf['总计'];
        $this->assertSame("='汇总'!G{$rGrand}", $notes->getCell('B' . $grandRow)->getValue());
        $this->assertEqualsWithDelta(0.0, (float) $notes->getCell("B{$diffRow}")->getOldCalculatedValue(), 0.001);
        $this->assertSame('一致', $notes->getCell('B' . ($diffRow + 1))->getOldCalculatedValue());
    }

    public function test_plain_mode_has_no_notes_sheet_and_no_mgr_case_hq_detail(): void
    {
        $this->seedFullSet();
        $book = $this->loadBook('/api/export/summary-digest', 'plain');
        $names = $book->getSheetNames();
        $this->assertNotContains('说明', $names);
        $this->assertNotContains('2026-09管理人员工资表', $names);
        $this->assertNotContains('2026-09案场人员工资表', $names);
        $this->assertNotContains('2026-09总部人员工资表', $names);
        $this->assertContains('管理人员汇总', $names);
        $this->assertContains('案场人员汇总', $names);
        $this->assertContains('总部人员汇总', $names);
        $this->assertContains('甲项目 2026-09工资表', $names);
    }

    public function test_full_package_export_still_contains_mgr_case_hq_detail_sheets(): void
    {
        $this->seedFullSet();
        $book = $this->loadBook('/api/export/summary', 'formula');
        $names = $book->getSheetNames();
        $this->assertContains('2026-09管理人员工资表', $names, '全量数据包仍应保留管理人员明细');
        $this->assertContains('2026-09案场人员工资表', $names, '全量数据包仍应保留案场人员明细');
        $this->assertContains('2026-09总部人员工资表', $names, '全量数据包仍应保留总部人员明细');
    }
}
