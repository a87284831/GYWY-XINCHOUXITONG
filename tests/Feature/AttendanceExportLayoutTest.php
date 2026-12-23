<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * 考勤表导出（GET /api/attendance/export）：
 * 1. 永久离职人员不出现（status=离职 且 resign_date 为 NULL 或早于当月 1 日）
 * 2. 当月离职人员出现（resign_date >= 当月 1 日）——要算他离职当月工资
 * 3. 列序：序号|项目|部门|岗位|姓名|员工状态|入职日期（单项目省项目列）
 * 4. 排序：项目→部门→岗位→姓名
 * 5. 部门合并单元格
 */
class AttendanceExportLayoutTest extends TestCase
{
    use RefreshDatabase;

    private string $token;
    private const YM = '2026-09';
    private const PROJ = '测试项目';

    protected function setUp(): void
    {
        parent::setUp();
        $id = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9001, 'username' => 'hq_admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('t', 64);
        Cache::put('payroll_api_token:' . $this->token, $id, now()->addHours(8));
        DB::table('payroll_projects')->insert([
            'name' => self::PROJ, 'status' => '启用', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedStaff(int $legacyId, string $name, string $status, ?string $resignDate, ?string $hireDate = '2026-01-01', string $deptPath = '测试项目/客服部'): void
    {
        DB::table('payroll_staff')->insert([
            'legacy_id' => $legacyId, 'name' => $name, 'project_name' => self::PROJ,
            'position' => '专员', 'status' => $status, 'resign_date' => $resignDate,
            'hire_date' => $hireDate, 'dept_path' => $deptPath,
            'fixed_monthly' => 5000, 'base_salary' => 4000,
            'deleted' => false, 'person_type' => 'staff',
            'data' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedAttendance(array $staffNames): void
    {
        $days = array_fill(0, 30, '√');
        $rows = [];
        foreach ($staffNames as $name) {
            $rows[$name] = ['days' => $days, 'req_attend' => 22, 'act_attend' => 22];
        }
        DB::table('payroll_attendance')->updateOrInsert(
            ['record_key' => self::YM . '|' . self::PROJ],
            ['year_month' => self::YM, 'project_name' => self::PROJ, 'rows' => json_encode($rows, JSON_UNESCAPED_UNICODE), 'locked' => true,
             'data' => json_encode(['ym' => self::YM, 'project' => self::PROJ, 'rows' => $rows, 'order' => array_keys($rows)], JSON_UNESCAPED_UNICODE),
             'created_at' => now(), 'updated_at' => now()]
        );
    }

    public function test_permanent_resigned_excluded_current_month_resigned_included(): void
    {
        // 永久离职（resign_date=NULL）——不该出现
        $this->seedStaff(1, '永久离职者', '离职', null);
        // 上月离职（resign_date=2026-08-20）——不该出现
        $this->seedStaff(2, '上月离职者', '离职', '2026-08-20');
        // 当月离职（resign_date=2026-09-15）——要出现
        $this->seedStaff(3, '当月离职者', '离职', '2026-09-15');
        // 在职正式——要出现
        $this->seedStaff(4, '在职正式', '正式', null);
        // 在职试用——要出现
        $this->seedStaff(5, '在职试用', '试用', null);

        // 永久离职者也种考勤——验证真正的离职过滤（不是靠"没考勤就跳过"的巧合）
        $this->seedAttendance(['永久离职者', '上月离职者', '当月离职者', '在职正式', '在职试用']);

        $resp = $this->getJson('/api/attendance/export?ym=' . self::YM . '&project=' . self::PROJ, ['X-Token' => $this->token]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $sheet = IOFactory::load($tmp)->getSheet(0);
        $grid = $sheet->toArray(null, true, false, false);

        // 收集所有姓名（B 列起，找姓名列）
        $names = [];
        foreach ($grid as $row) {
            foreach ($row as $cell) {
                $names[(string)$cell] = true;
            }
        }
        $this->assertArrayNotHasKey('永久离职者', $names, '永久离职者（resign_date=NULL）不应出现在考勤表');
        $this->assertArrayNotHasKey('上月离职者', $names, '上月离职者不应出现在当月考勤表');
        $this->assertArrayHasKey('当月离职者', $names, '当月离职者应出现在考勤表（要算离职当月工资）');
        $this->assertArrayHasKey('在职正式', $names);
        $this->assertArrayHasKey('在职试用', $names);

        @unlink($tmp);
    }

    public function test_column_order_includes_project_dept_hire_date_after_status(): void
    {
        $this->seedStaff(10, '张三', '正式', null, '2026-03-15');
        $this->seedAttendance(['张三']);

        $resp = $this->getJson('/api/attendance/export?ym=' . self::YM . '&project=' . self::PROJ, ['X-Token' => $this->token]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $sheet = IOFactory::load($tmp)->getSheet(0);
        $grid = $sheet->toArray(null, true, false, false);
        $headers = $grid[3]; // 与下载模板一致：第1行标题、第2行图例、第3行分区标题、第4行表头、第5行星期、第6行起数据

        // 单项目省"项目"列：序号|部门|岗位|姓名|员工状态|入职日期|日期列...
        $this->assertSame('序号', $headers[0]);
        $this->assertSame('部门', $headers[1]);
        $this->assertSame('岗位', $headers[2]);
        $this->assertSame('姓名', $headers[3]);
        $this->assertSame('员工状态', $headers[4]);
        $this->assertSame('入职日期', $headers[5]);
        // 入职日期后面应该是日期列（1号，PhpSpreadsheet 可能存为 int）
        $this->assertEquals(1, $headers[6]);
        // 分区标题行与星期行与模板一致
        $this->assertSame('基本信息', (string) $grid[2][0]);
        $this->assertSame('每日出勤记录（符号录入）', (string) ($grid[2][6] ?? ''));
        $this->assertSame('星期', (string) ($grid[4][0] ?? ''));

        // 验证数据行：张三的入职日期（第6行起）
        $dataRow = $grid[5];
        $this->assertSame('张三', $dataRow[3]);
        $this->assertSame('正式', $dataRow[4]);
        $this->assertSame('2026-03-15', $dataRow[5]);

        @unlink($tmp);
    }

    public function test_staff_ordered_by_upload_row_order(): void
    {
        // 人员档案顺序：张三(客服部)、李四(客服部)、王五(工程部)
        $this->seedStaff(20, '张三', '正式', null, '2026-01-01', '测试项目/客服部');
        $this->seedStaff(21, '李四', '正式', null, '2026-01-01', '测试项目/客服部');
        $this->seedStaff(22, '王五', '正式', null, '2026-01-01', '测试项目/工程部');
        // 上传表格行序：王五 → 张三 → 李四（与部门/姓名排序都不同）
        $this->seedAttendance(['王五', '张三', '李四']);

        $resp = $this->getJson('/api/attendance/export?ym=' . self::YM . '&project=' . self::PROJ, ['X-Token' => $this->token]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $sheet = IOFactory::load($tmp)->getSheet(0);
        $grid = $sheet->toArray(null, true, false, false);

        // 收集数据行的姓名（D 列，index 3；第6行起，跳过表头与合计行）
        $names = [];
        for ($i = 5; $i < count($grid); $i++) {
            $n = trim((string)($grid[$i][3] ?? ''));
            if ($n !== '' && $n !== '姓名' && $n !== '合计') $names[] = $n;
        }
        $this->assertSame(['王五', '张三', '李四'], $names, '导出必须严格跟随上传表格行序，不得按部门/岗位/姓名重排');

        @unlink($tmp);
    }

    /** 导出样式与下载模板一致：第3行分区标题、第4行表头、第5行星期、末行合计，0 留空 */
    public function test_export_matches_template_layout_with_totals_and_blank_zero(): void
    {
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'symbols.json',
            'payload' => json_encode(['items' => [
                ['symbol' => '√', 'name' => '出勤', 'value' => 1.0, 'category' => '正常', 'in_required' => true, 'in_actual' => true],
                ['symbol' => '缺', 'name' => '缺卡', 'value' => 1.0, 'category' => '缺卡', 'in_required' => true, 'in_actual' => true],
            ]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'calc_rules.json',
            'payload' => json_encode(['rules' => ['custom_fields' => [
                ['name' => '高温补贴', 'type' => 'subsidy', 'enabled' => true, 'default' => 0],
            ]]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->seedStaff(40, '张三', '正式', null);
        $this->seedStaff(41, '李四', '正式', null);
        $daysA = array_fill(0, 30, '√'); $daysA[0] = '缺缺';
        $daysB = array_fill(0, 30, '√');
        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|' . self::PROJ,
            'year_month' => self::YM, 'project_name' => self::PROJ,
            'rows' => json_encode([
                '张三' => ['days' => $daysA, 'req_attend' => 30, 'act_attend' => 30, 'coef' => 1,
                    'reward' => 100, 'cf_高温补贴' => 0, 'stat_miss' => 2],
                '李四' => ['days' => $daysB, 'req_attend' => 30, 'act_attend' => 30, 'coef' => 1,
                    'reward' => 0, 'cf_高温补贴' => 50, 'stat_miss' => 0],
            ], JSON_UNESCAPED_UNICODE),
            'locked' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $resp = $this->getJson('/api/attendance/export?ym=' . self::YM . '&project=' . self::PROJ, ['X-Token' => $this->token]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $grid = IOFactory::load($tmp)->getSheet(0)->toArray(null, true, false, false);
        @unlink($tmp);

        $headers = $grid[3];
        $this->assertSame('基本信息', (string) $grid[2][0]);
        $this->assertSame('出勤统计（系统自动核算，无需填写）', (string) ($grid[2][array_search('应出勤(手填)', $headers, true)] ?? ''));
        $this->assertSame('星期', (string) ($grid[4][0] ?? ''));
        $idx = fn($h) => array_search($h, $headers, true);
        $this->assertNotFalse($idx('应出勤(手填)'));
        $this->assertNotFalse($idx('是否满勤'));
        $this->assertNotFalse($idx('高温补贴'));
        // 数据行第6行起：张三 reward=100，李四 reward=0 留空
        $rowA = $grid[5]; $rowB = $grid[6]; $total = $grid[7];
        $this->assertSame('张三', $rowA[$idx('姓名')]);
        $this->assertEqualsWithDelta(100, $rowA[$idx('月度奖励')], 0.01);
        $this->assertEqualsWithDelta(2, $rowA[$idx('缺卡(次)')], 0.01);
        $this->assertSame('是', $rowA[$idx('是否满勤')]);
        $this->assertTrue($rowA[$idx('高温补贴')] === null || $rowA[$idx('高温补贴')] === '', '0 应留空');
        $this->assertSame('李四', $rowB[$idx('姓名')]);
        $this->assertTrue($rowB[$idx('月度奖励')] === null || $rowB[$idx('月度奖励')] === '', '0 应留空');
        $this->assertEqualsWithDelta(50, $rowB[$idx('高温补贴')], 0.01);
        // 末行合计
        $this->assertSame('合计', $total[$idx('姓名')]);
        $this->assertEqualsWithDelta(60, $total[$idx('应出勤(手填)')], 0.01);
        $this->assertEqualsWithDelta(60, $total[$idx('实际出勤(天)')], 0.01);
        $this->assertEqualsWithDelta(2, $total[$idx('缺卡(次)')], 0.01);
        $this->assertEqualsWithDelta(100, $total[$idx('月度奖励')], 0.01);
        $this->assertEqualsWithDelta(50, $total[$idx('高温补贴')], 0.01);
        $this->assertTrue($total[$idx('月度扣罚')] === null || $total[$idx('月度扣罚')] === '', '合计为 0 应留空');
    }

    /** 0 口径：导出与页面一致——存值 0 就导出为空，不能回退成格子数 */
    public function test_stored_zero_actual_attendance_exports_zero(): void
    {
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'symbols.json',
            'payload' => json_encode(['items' => [
                ['symbol' => '√', 'name' => '出勤', 'value' => 1.0, 'category' => '正常', 'in_required' => true, 'in_actual' => true],
            ]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->seedStaff(30, '零出勤', '正式', null);
        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|' . self::PROJ,
            'year_month' => self::YM, 'project_name' => self::PROJ,
            'rows' => json_encode([
                '零出勤' => ['days' => array_fill(0, 30, '√'), 'req_attend' => 0, 'act_attend' => 0],
            ], JSON_UNESCAPED_UNICODE),
            'locked' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $resp = $this->getJson('/api/attendance/export?ym=' . self::YM . '&project=' . self::PROJ, ['X-Token' => $this->token]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $sheet = IOFactory::load($tmp)->getSheet(0);
        $grid = $sheet->toArray(null, true, false, false);
        @unlink($tmp);

        $headers = $grid[3];
        $reqIdx = array_search('应出勤(手填)', $headers, true);
        $actIdx = array_search('实际出勤(天)', $headers, true);
        $this->assertNotFalse($reqIdx);
        $this->assertNotFalse($actIdx);
        $dataRow = null;
        foreach ($grid as $row) {
            if (($row[3] ?? '') === '零出勤') { $dataRow = $row; break; }
        }
        $this->assertNotNull($dataRow, '应能定位到零出勤这一行');
        // 用户口径：导出表格里统计/金额为 0 一律留空，且不能回退成格子数
        $this->assertTrue($dataRow[$reqIdx] === null || $dataRow[$reqIdx] === '', '应出勤存值 0 应导出为空');
        $this->assertTrue($dataRow[$actIdx] === null || $dataRow[$actIdx] === '', '实际出勤存值 0 应导出为空，不能回退成 30');
        // 合计行存在且 0 同样显示为空
        $totalRow = end($grid);
        $this->assertSame('合计', (string) ($totalRow[3] ?? ''));
    }
}
