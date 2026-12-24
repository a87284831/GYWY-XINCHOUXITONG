<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * 考勤 Excel 导出的唯一实现。
 *
 * 考勤管理页「导出考勤」与数据导出模块「考勤导出 / 考勤全量数据包」共用本类，
 * 避免两处各写一套导致列序、统计口径、行序出现漂移。
 * 样式与「下载考勤模板」（TemplateController::attendance）保持一致：
 * 标题行 / 符号图例 / 分区标题 / 表头 / 星期行 / 列宽 / 边框 / 冻结窗格 / 部门合并 / 合计行。
 */
class AttendanceExportService
{
    private function jsonRows($value): array
    {
        if ($value === null || $value === '') return [];
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 取数并按上传表格行序组装人员行。
     *
     * @param string[] $projects 真实项目名（顺序即导出时项目拼接顺序）
     * @param string   $category ''=全部 | manager | case | staff
     * @param array    $opts     use_month_category: 按月 categoryMap 分类（与工资核算同源）
     *                           skip_unlocked: 只导出已锁定项目，其余进 skipped_unlocked
     * @return array{projects: array<string,array{people: array,locked: bool}>,
     *               skipped_unlocked: string[], skipped_no_data: string[], skipped_no_type_rows: string[]}
     */
    public function prepare(string $ym, array $projects, string $category = '', array $opts = []): array
    {
        $useMonthCategory = (bool) ($opts['use_month_category'] ?? false);
        $skipUnlocked = (bool) ($opts['skip_unlocked'] ?? false);
        $projects = array_values(array_filter(array_map('strval', $projects), fn ($p) => $p !== ''));

        // 离职过滤：当月离职保留（要算离职当月工资），永久/上月离职排除——与核算、考勤页一致
        $staffQuery = DB::table('payroll_staff')->whereIn('project_name', $projects)->where('deleted', false)
            ->where(function ($q) use ($ym) {
                $q->where(function ($qq) { $qq->where('status', '!=', '离职')->whereNull('resign_date'); })
                  ->orWhere('resign_date', '>=', $ym . '-01');
            });
        if ($category !== '' && !$useMonthCategory) {
            $staffQuery->where('person_type', $category);
        }
        $staff = $staffQuery->get();
        if ($useMonthCategory && $category !== '') {
            $catMap = PayrollCalculator::categoryMap($ym);
            $staff = $staff->filter(function ($p) use ($catMap, $category) {
                if (($catMap[(int) $p->legacy_id] ?? 'staff') !== $category) return false;
                // 总部人员不进「管理人员/基层人员」分类：总部人员走自己的项目入口，避免重复数据源
                return !(in_array($category, ['manager', 'staff'], true) && $p->project_name === PayrollCalculator::HQ_PROJECT);
            });
        }
        foreach ($staff as $person) {
            $person->_dept = PayrollCalculator::deptName($person->dept_path ?? null, $person->project_name);
        }
        $staffByName = [];
        foreach ($staff->all() as $person) {
            $staffByName[$person->project_name][$person->name][] = $person;
        }

        $out = [];
        $skippedUnlocked = [];
        $skippedNoData = [];
        $skippedNoTypeRows = [];
        foreach ($projects as $p) {
            $record = DB::table('payroll_attendance')->where('record_key', $ym . '|' . $p)->first();
            $att = $record ? $this->jsonRows($record->rows) : [];
            if (!$att) { $skippedNoData[] = $p; continue; }
            if ($skipUnlocked && !(bool) $record->locked) { $skippedUnlocked[] = $p; continue; }
            // 行序严格跟随上传表格行序，不按部门/岗位/姓名重排
            $people = [];
            foreach (PayrollCalculator::attendanceOrder($record, $att) as $name) {
                foreach ($staffByName[$p][$name] ?? [] as $person) {
                    $person->_att = $att[$name];
                    $people[] = $person;
                }
            }
            if (!$people) { $skippedNoTypeRows[] = $p; continue; }
            $out[$p] = ['people' => $people, 'locked' => (bool) $record->locked];
        }

        return [
            'projects' => $out,
            'skipped_unlocked' => $skippedUnlocked,
            'skipped_no_data' => $skippedNoData,
            'skipped_no_type_rows' => $skippedNoTypeRows,
        ];
    }

    /**
     * 把一组人员写成一张考勤表：样式/列结构与下载模板一致，
     * 统计列与金额列存值 0 显示为空，数据末行追加合计行。
     *
     * @param array  $people      prepare() 返回的人员行（含 _att / _dept）
     * @param string $label       标题里的范围名（项目名或「全部项目」/「管理人员」等）
     * @param bool   $withProject 是否输出「项目」列（全部项目合并表必须输出，单项目表不输出）
     */
    public function writeSheet(Worksheet $sheet, array $people, string $ym, string $label, bool $withProject, string $typeLabel): void
    {
        $daysInMonth = (int) date('t', strtotime($ym . '-01'));
        $baseCols = $withProject
            ? ['序号', '项目', '部门', '岗位', '姓名', '员工状态', '入职日期']
            : ['序号', '部门', '岗位', '姓名', '员工状态', '入职日期'];
        $dateCols = [];
        for ($d = 1; $d <= $daysInMonth; $d++) $dateCols[] = (string) $d;
        // 与下载模板列结构一致
        $statCols = ['应出勤(手填)', '实际出勤(天)', '月度绩效系数', '是否满勤', '事假(天)', '病假(天)', '产假(天)',
            '带薪假(天)', '缺卡(次)', '旷工(天)', '迟到(次)', '早退(次)'];
        $moneyCols = ['月度奖励', '已发福利/奖励', '补发工资',
            '餐补', '夜班/话费补贴', '职称/证书补贴',
            '月度扣罚', '其他扣款', '工装扣款',
            '养老保险', '医疗保险', '失业保险', '住房公积金', '大病'];
        // 自定义项（仅启用的自定义字段，与模板一致）
        $cfCols = [];
        $snap = DB::table('legacy_json_snapshots')->where('file_name', 'calc_rules.json')->first();
        $payload = $snap ? (json_decode((string) $snap->payload, true) ?: []) : [];
        foreach (($payload['rules']['custom_fields'] ?? []) as $f) {
            $nm = trim((string) ($f['name'] ?? ''));
            if (!empty($f['enabled']) && $nm !== '') $cfCols[] = $nm;
        }
        $tailCols = ['备注'];
        $headers = array_merge($baseCols, $dateCols, $statCols, $moneyCols, $cfCols, $tailCols);
        $lastCol = count($headers);
        $lastLetter = Coordinate::stringFromColumnIndex($lastCol);
        $baseEndLetter = Coordinate::stringFromColumnIndex(count($baseCols));
        $dateStart = count($baseCols) + 1;
        $dateEnd = $dateStart + count($dateCols) - 1;
        $statStart = $dateEnd + 1;
        $statEnd = $statStart + count($statCols) - 1;
        $moneyStart = $statEnd + 1;
        $moneyEnd = $moneyStart + count($moneyCols) - 1;
        $cfStart = $moneyEnd + 1;
        $cfEnd = $cfStart + count($cfCols) - 1;
        $tailStart = $lastCol;
        $tailEnd = $lastCol;

        // 分区配色（与下载模板完全一致）
        $COL_BASE = 'DDEBF7';
        $COL_DATE = 'E2EFDA';
        $COL_STAT = 'F2F2F2';
        $COL_MONEY = 'FFF2CC';
        $COL_TAIL = 'EDEDED';
        $COL_REWARD = 'E2EFDA';
        $COL_SUBSIDY = 'DDEBF7';
        $COL_INSUR = 'EDEDF0';
        $COL_PUNISH = 'FCE4E4';
        $fill = fn($range, $rgb) => $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
        $L = fn($idx) => Coordinate::stringFromColumnIndex($idx);

        // 归档月口径：统计列优先读上传/归档时落库的存值；旧月份无存值需在表头注明按当前符号库计算
        $missingSnapshot = false;
        foreach ($people as $person) {
            $att = $person->_att;
            foreach (array_keys(PayrollCalculator::STAT_FIELDS) as $k) {
                if (!array_key_exists($k, $att) || $att[$k] === null) { $missingSnapshot = true; break 2; }
            }
        }

        // ===== 第1行：大标题 =====
        $sheet->mergeCells("A1:{$lastLetter}1");
        $sheet->setCellValue('A1', "【{$label}】" . substr($ym, 0, 4) . '年' . (int) substr($ym, 5, 2) . "月考勤表（{$typeLabel}）"
            . ($missingSnapshot ? '（统计按当前符号库计算）' : ''));
        $sheet->getStyle('A1')->getFont()->setName('微软雅黑')->setBold(true)->setSize(14);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $sheet->getRowDimension(1)->setRowHeight(26);

        // ===== 第2行：符号图例（与模板一致，含按次符号重复填写说明）=====
        $legendParts = [];
        $symItems = PayrollCalculator::symbols();
        foreach ($symItems as $sym => $meta) {
            $name = trim((string) ($meta['name'] ?? $meta['label'] ?? ''));
            if ($sym !== '' && $name !== '') $legendParts[] = "\"{$sym}\"{$name}";
        }
        if (empty($legendParts)) {
            foreach (\App\Http\Controllers\Api\ConfigController::defaultSymbols() as $it) {
                $sym = (string) ($it['symbol'] ?? '');
                $name = (string) ($it['name'] ?? '');
                if ($sym !== '' && $name !== '') $legendParts[] = "\"{$sym}\"{$name}";
            }
        }
        $legendText = implode('  ', $legendParts);
        $repeatNote = PayrollCalculator::repeatSymbolNote($symItems);
        if ($repeatNote !== '') $legendText .= '　｜　' . $repeatNote;
        $legendRow = 2;
        $sheet->mergeCells("A{$legendRow}:{$lastLetter}{$legendRow}");
        $sheet->setCellValue("A{$legendRow}", $legendText);
        $sheet->getStyle("A{$legendRow}")->getFont()->setName('微软雅黑')->setSize(10)->getColor()->setRGB('334155');
        $sheet->getStyle("A{$legendRow}")->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $fill("A{$legendRow}:{$lastLetter}{$legendRow}", 'F8FAFC');
        $sheet->getRowDimension($legendRow)->setRowHeight($repeatNote !== '' ? 30 : 22);

        // ===== 第3行：分区标题（与模板一致）=====
        $d1 = $L($dateStart); $d2 = $L($dateEnd);
        $s1 = $L($statStart); $s2 = $L($statEnd);
        $mw = fn($off) => $L($moneyStart + $off);
        $m1 = $mw(0);
        $rw2 = $mw(2);
        $sb1 = $mw(3); $sb2 = $mw(5);
        $pu1 = $mw(6); $pu2 = $mw(8);
        $in1 = $mw(9); $in2 = $mw(13);
        $cu1 = count($cfCols) > 0 ? $mw(count($moneyCols)) : null;
        $cu2 = count($cfCols) > 0 ? $mw(count($moneyCols) + count($cfCols) - 1) : null;
        $t1 = $L($tailStart); $t2 = $L($tailEnd);
        $sheet->mergeCells("A3:{$baseEndLetter}3");
        $sheet->setCellValue('A3', '基本信息');
        $sheet->mergeCells("{$d1}3:{$d2}3");
        $sheet->setCellValue("{$d1}3", '每日出勤记录（符号录入）');
        $sheet->mergeCells("{$s1}3:{$s2}3");
        $sheet->setCellValue("{$s1}3", '出勤统计（系统自动核算，无需填写）');
        $sheet->mergeCells("{$m1}3:{$rw2}3");
        $sheet->setCellValue("{$m1}3", '奖励项');
        $sheet->mergeCells("{$sb1}3:{$sb2}3");
        $sheet->setCellValue("{$sb1}3", '补贴项');
        $sheet->mergeCells("{$pu1}3:{$pu2}3");
        $sheet->setCellValue("{$pu1}3", '扣罚项');
        $sheet->mergeCells("{$in1}3:{$in2}3");
        $sheet->setCellValue("{$in1}3", '五险一金');
        if ($cu1 && $cu2) {
            $sheet->mergeCells("{$cu1}3:{$cu2}3");
            $sheet->setCellValue("{$cu1}3", '自定义项');
        }
        $sheet->mergeCells("{$t1}3:{$t2}3");
        $sheet->setCellValue("{$t1}3", '备注');
        $sheet->getStyle("A3:{$lastLetter}3")->getFont()->setName('微软雅黑')->setBold(true)->setSize(10);
        $sheet->getStyle("A3:{$lastLetter}3")->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $sheet->getStyle("A3:{$lastLetter}3")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $fill("A3:{$baseEndLetter}3", $COL_BASE);
        $fill("{$d1}3:{$d2}3", $COL_DATE);
        $fill("{$s1}3:{$s2}3", $COL_STAT);
        $fill("{$m1}3:{$rw2}3", $COL_REWARD);
        $fill("{$sb1}3:{$sb2}3", $COL_SUBSIDY);
        $fill("{$pu1}3:{$pu2}3", $COL_PUNISH);
        $fill("{$in1}3:{$in2}3", $COL_INSUR);
        if ($cu1 && $cu2) $fill("{$cu1}3:{$cu2}3", $COL_MONEY);
        $fill("{$t1}3:{$t2}3", $COL_TAIL);
        $sheet->getRowDimension(3)->setRowHeight(20);

        // ===== 第4行：表头 =====
        $sheet->fromArray($headers, null, 'A4');
        $sheet->getStyle("A4:{$lastLetter}4")->getFont()->setName('微软雅黑')->setBold(true)->setSize(10);
        $sheet->getStyle("A4:{$lastLetter}4")->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $fill("A4:{$baseEndLetter}4", $COL_BASE);
        $fill("{$d1}4:{$d2}4", $COL_DATE);
        $fill("{$s1}4:{$s2}4", $COL_STAT);
        $fill("{$m1}4:{$rw2}4", $COL_REWARD);
        $fill("{$sb1}4:{$sb2}4", $COL_SUBSIDY);
        $fill("{$pu1}4:{$pu2}4", $COL_PUNISH);
        $fill("{$in1}4:{$in2}4", $COL_INSUR);
        if ($cu1 && $cu2) $fill("{$cu1}4:{$cu2}4", $COL_MONEY);
        $fill("{$t1}4:{$t2}4", $COL_TAIL);
        $sheet->getStyle("A4:{$lastLetter}4")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getRowDimension(4)->setRowHeight(30);

        // ===== 第5行：星期（与模板一致）=====
        $sheet->mergeCells("A5:{$baseEndLetter}5");
        $sheet->setCellValue('A5', '星期');
        $sheet->getStyle("A5:{$baseEndLetter}5")->getFont()->setName('微软雅黑')->setSize(9);
        $fill("A5:{$baseEndLetter}5", $COL_BASE);
        $weekNames = ['日', '一', '二', '三', '四', '五', '六'];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $letter = $L($dateStart + $day - 1);
            $sheet->setCellValue("{$letter}5", $weekNames[(int) date('w', strtotime(sprintf('%s-%02d', $ym, $day)))]);
            $fill("{$letter}5", $COL_DATE);
        }
        $sheet->getStyle("A5:{$lastLetter}5")->getAlignment()->setHorizontal('center')->setVertical('center');
        $sheet->getStyle("A5:{$lastLetter}5")->getFont()->getColor()->setRGB('808080');
        $sheet->getStyle("A5:{$lastLetter}5")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getRowDimension(5)->setRowHeight(16);
        // 非日期段表头与星期行纵向合并
        $vm = function ($from, $to) use ($sheet, $L) {
            for ($i = $from; $i <= $to; $i++) {
                $letter = $L($i);
                $sheet->mergeCells("{$letter}4:{$letter}5");
            }
        };
        $vm($statStart, $statEnd);
        $vm($moneyStart, $moneyEnd);
        if (count($cfCols) > 0) $vm($cfStart, $cfEnd);
        $vm($tailStart, $tailEnd);
        $fill("{$s1}5:{$s2}5", $COL_STAT);
        $fill("{$m1}5:{$rw2}5", $COL_REWARD);
        $fill("{$sb1}5:{$sb2}5", $COL_SUBSIDY);
        $fill("{$pu1}5:{$pu2}5", $COL_PUNISH);
        $fill("{$in1}5:{$in2}5", $COL_INSUR);
        if ($cu1 && $cu2) $fill("{$cu1}5:{$cu2}5", $COL_MONEY);
        $fill("{$t1}5:{$t2}5", $COL_TAIL);

        // ===== 第6行起：数据 =====
        $symbols = PayrollCalculator::symbols();
        $moneyKeys = ['reward', 'welfare', 'backpay', 'meal_sub', 'night_sub', 'title_sub',
            'punish', 'other_deduct', 'uniform_deduct', 'pen', 'med', 'une', 'house', 'big'];
        // 0 显示为空（用户口径：统计/金额列所有 0 一律留空）
        $numOrBlank = function ($v) {
            if ($v === null || $v === '') return '';
            return abs((float) $v) < 0.00001 ? '' : round((float) $v, 2);
        };
        $sum = array_fill(0, $lastCol + 1, 0.0);
        $row = 6;
        $deptColLetter = $L($withProject ? 3 : 2);
        foreach ($people as $i => $person) {
            $att = $person->_att;
            $stats = PayrollCalculator::storedStats($att, $symbols);
            $hireDate = $person->hire_date ? substr((string) $person->hire_date, 0, 10) : '';
            $baseValues = $withProject
                ? [$i + 1, $person->project_name, $person->_dept, $person->position ?: '', $person->name, $person->status ?: '正式', $hireDate]
                : [$i + 1, $person->_dept, $person->position ?: '', $person->name, $person->status ?: '正式', $hireDate];
            $sheet->fromArray($baseValues, null, "A{$row}");
            foreach (($att['days'] ?? []) as $dayIdx => $sym) {
                if ($dayIdx >= $daysInMonth) break;
                $sym = trim((string) $sym);
                if ($sym !== '') $sheet->setCellValue($L($dateStart + $dayIdx) . $row, $sym);
            }
            $c = fn($off) => $L($statStart + $off);
            $req = PayrollCalculator::storedOrFallback($att, 'req_attend', $stats['required']);
            $act = PayrollCalculator::storedOrFallback($att, 'act_attend', $stats['attend']);
            $sheet->setCellValue($c(0) . $row, $numOrBlank($req));
            $sheet->setCellValue($c(1) . $row, $numOrBlank($act));
            $sum[$statStart] += (float) $req;
            $sum[$statStart + 1] += (float) $act;
            $coef = $att['coef'] ?? null;
            $sheet->setCellValue($c(2) . $row, $numOrBlank($coef));
            $sheet->setCellValue($c(3) . $row, ($req === null || $req === '') ? '' : ((float) $act >= (float) $req ? '是' : '否'));
            $statKeys = [4 => 'personal', 5 => 'sick', 6 => 'maternity', 7 => 'paid', 8 => 'miss', 9 => 'absent', 10 => 'late', 11 => 'early'];
            foreach ($statKeys as $off => $sk) {
                $val = $stats[$sk] ?? 0;
                $sheet->setCellValue($c($off) . $row, $numOrBlank($val));
                $sum[$statStart + $off] += (float) $val;
            }
            $m = fn($off) => $L($moneyStart + $off);
            foreach ($moneyKeys as $off => $mk) {
                $val = $att[$mk] ?? 0;
                $sheet->setCellValue($m($off) . $row, $numOrBlank($val));
                $sum[$moneyStart + $off] += (float) $val;
            }
            foreach ($cfCols as $off => $cfName) {
                $val = $att['cf_' . $cfName] ?? 0;
                $sheet->setCellValue($L($cfStart + $off) . $row, $numOrBlank($val));
                $sum[$cfStart + $off] += (float) $val;
            }
            $sheet->setCellValue($L($tailStart) . $row, (string) ($att['remark'] ?? ''));
            $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getAlignment()->setVertical('center');
            $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getFont()->setName('微软雅黑')->setSize(10);
            $row++;
        }

        // ===== 合计行（数据末行）：统计/金额/自定义项求和，0 仍显示为空 =====
        $totalRow = $row;
        $nameColLetter = $L($withProject ? 5 : 4);
        $sheet->setCellValue("{$nameColLetter}{$totalRow}", '合计');
        // 统计列除 月度绩效系数(2)/是否满勤(3) 外求和；金额与自定义项求和；备注列不求和
        for ($ci = $statStart; $ci <= $lastCol - 1; $ci++) {
            if ($ci === $statStart + 2 || $ci === $statStart + 3) continue;
            $sheet->setCellValue($L($ci) . $totalRow, $numOrBlank($sum[$ci] ?? 0));
        }
        $sheet->getStyle("A{$totalRow}:{$lastLetter}{$totalRow}")->getFont()->setName('微软雅黑')->setBold(true)->setSize(10);
        $sheet->getStyle("A{$totalRow}:{$lastLetter}{$totalRow}")->getAlignment()->setVertical('center');
        $sheet->getStyle("A{$totalRow}:{$lastLetter}{$totalRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $fill("A{$totalRow}:{$lastLetter}{$totalRow}", 'F2F2F2');

        // 部门合并单元格（仅数据行，不含合计行；与模板一致）
        $deptStart = 6;
        $deptEnd = $totalRow - 1;
        if ($deptEnd >= $deptStart) {
            $mergeStart = $deptStart;
            $prevDept = $sheet->getCell($deptColLetter . $deptStart)->getValue();
            for ($r = $deptStart + 1; $r <= $deptEnd + 1; $r++) {
                $curDept = $r <= $deptEnd ? $sheet->getCell($deptColLetter . $r)->getValue() : null;
                if ($curDept !== $prevDept) {
                    if ($r - 1 > $mergeStart) {
                        $sheet->mergeCells($deptColLetter . $mergeStart . ':' . $deptColLetter . ($r - 1));
                    }
                    $sheet->getStyle($deptColLetter . $mergeStart . ':' . $deptColLetter . ($r - 1))
                        ->getAlignment()->setHorizontal('center')->setVertical('center');
                    $mergeStart = $r;
                    $prevDept = $curDept;
                }
            }
        }

        // ===== 列宽（与下载模板一致）=====
        foreach ($baseCols as $bi => $h) {
            $w = match ($h) {
                '序号' => 5, '项目' => 14, '部门' => 12, '岗位' => 14, '姓名' => 10,
                '员工状态' => 8, '入职日期' => 12, default => 11,
            };
            $sheet->getColumnDimension($L($bi + 1))->setWidth($w);
        }
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $sheet->getColumnDimension($L($dateStart + $day - 1))->setWidth(3.4);
        }
        $statWidths = [6, 6, 7, 6, 5, 5, 5, 6, 5, 5, 5, 5];
        foreach ($statWidths as $i => $w) {
            $sheet->getColumnDimension($L($statStart + $i))->setWidth($w);
        }
        $moneyWidths = [9, 10, 9, 6, 10, 10, 9, 8, 8, 10, 10, 10, 11, 8];
        foreach ($moneyWidths as $i => $w) {
            $sheet->getColumnDimension($L($moneyStart + $i))->setWidth($w);
        }
        foreach ($cfCols as $i => $_) {
            $sheet->getColumnDimension($L($cfStart + $i))->setWidth(10);
        }
        $sheet->getColumnDimension($L($tailStart))->setWidth(18);
        $sheet->freezePane('E6');
    }

    /**
     * Excel Sheet 名：去除非法字符、限长 31，重名自动追加序号。
     */
    public function sheetTitle(string $name, array $existing): string
    {
        $title = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '_', $name) ?? '';
        $title = trim($title) ?: 'Sheet';
        $title = mb_substr($title, 0, 31);
        $base = $title;
        $i = 2;
        while (in_array($title, $existing, true)) {
            $suffix = '(' . $i++ . ')';
            $title = mb_substr($base, 0, 31 - mb_strlen($suffix)) . $suffix;
        }
        return $title;
    }
}
