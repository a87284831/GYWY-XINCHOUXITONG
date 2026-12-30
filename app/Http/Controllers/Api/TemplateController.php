<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use App\Services\StaffProfile;
use Illuminate\Support\Facades\DB;

class TemplateController extends ApiController
{
    public function staff(Request $request)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $book = new Spreadsheet();
        // ===== Sheet1：导入表（表头 + 一行示例，数据从第 3 行开始）=====
        $sheet = $book->getActiveSheet(); $sheet->setTitle('人员批量导入');
        $headers = ['姓名*', '性别', '所属项目*', '所属部门(可空,留空按岗位自动匹配)', '岗位', '固定工资*', '基本工资*',
            '本人联系方式', '入职日期', '转正日期', '身份证号', '出生日期(可空,按身份证推算)', '民族', '婚姻状况',
            '毕业院校', '所学专业', '学历', '毕业时间', '资格证书', '政治面貌',
            '家庭住址', '紧急联系人', '紧急联系人电话', '银行卡号', '招聘渠道', '籍贯', '直属上级(姓名)',
            '离职日期',
            '养老保险(仅参考)', '医疗保险(仅参考)', '失业保险(仅参考)', '住房公积金(仅参考)', '大病(仅参考)',
            '专项-租房租金', '专项-住房贷款利息', '专项-子女教育', '专项-赡养老人', '专项-继续教育', '专项-婴幼儿照护'];
        $example = ['张三(示例,导入前删除本行)', '男', '物业公司总部', '客服部', '客服管家', 4200, 3000, '13800000000',
            '2024-03-01', '2024-06-01', '371300199001011234', '', '汉族', '未婚',
            '临沂大学', '物业管理', '大专', '2019-06-30', '物业管理员证', '群众',
            '山东省临沂市兰山区xxx路xx号', '李四', '13900000000', '6222000000000000000', '网络招聘', '山东临沂', '',
            '',
            192, 48, 12, 288, 0,
            0, 0, 2000, 0, 0, 0];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($example, null, 'A2');
        // 表头样式：深蓝底白字加粗居中
        $hcol = count($headers);
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($hcol);
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true)->setSize(10)->setColor(new Color('FFFFFFFF'));
        $sheet->getStyle("A1:{$lastCol}1")->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2F5496');
        $sheet->getStyle("A1:{$lastCol}1")->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        // 示例行：浅灰底
        $sheet->getStyle("A2:{$lastCol}2")->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
        $sheet->getStyle("A2:{$lastCol}2")->getFont()->setItalic(true)->getColor()->setRGB('808080');
        $sheet->getStyle("A2:{$lastCol}2")->getAlignment()->setVertical('center');
        // 全表边框
        $sheet->getStyle("A1:{$lastCol}2")->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        $sheet->getStyle("A1:{$lastCol}2")->getBorders()->getAllBorders()->getColor()->setRGB('D9D9D9');
        $sheet->freezePane('A2');
        // 列宽（按内容合理分配）
        $widths = ['姓名*' => 14, '性别' => 6, '所属项目*' => 12, '所属部门(可空,留空按岗位自动匹配)' => 18, '岗位' => 12,
            '固定工资*' => 10, '基本工资*' => 10, '本人联系方式' => 14, '入职日期' => 12, '转正日期' => 12,
            '身份证号' => 22, '出生日期(可空,按身份证推算)' => 12, '民族' => 8, '婚姻状况' => 8,
            '毕业院校' => 16, '所学专业' => 14, '学历' => 8, '毕业时间' => 12, '资格证书' => 14, '政治面貌' => 10,
            '家庭住址' => 26, '紧急联系人' => 10, '紧急联系人电话' => 14, '银行卡号' => 22, '招聘渠道' => 12,
            '籍贯' => 12, '直属上级(姓名)' => 12, '离职日期' => 12,
            '养老保险(仅参考)' => 10, '医疗保险(仅参考)' => 10, '失业保险(仅参考)' => 10, '住房公积金(仅参考)' => 10, '大病(仅参考)' => 8,
            '专项-租房租金' => 12, '专项-住房贷款利息' => 12, '专项-子女教育' => 12, '专项-赡养老人' => 12,
            '专项-继续教育' => 12, '专项-婴幼儿照护' => 12];
        foreach ($headers as $i => $h) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->getColumnDimension($letter)->setWidth($widths[$h] ?? 12);
        }
        $sheet->getRowDimension(1)->setRowHeight(30);
        // 身份证号、银行卡号列设为文本格式（防止科学计数法/丢失精度）
        $idCardCol = array_search('身份证号', $headers, true) + 1;
        $bankCol = array_search('银行卡号', $headers, true) + 1;
        foreach ([$idCardCol, $bankCol] as $ci) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci);
            $sheet->getStyle("{$letter}2:{$letter}1000")->getNumberFormat()->setFormatCode('@');
            $sheet->getStyle("{$letter}1")->getNumberFormat()->setFormatCode('@');
        }
        // 枚举列数据验证下拉（性别/民族/婚姻/学历/政治面貌/招聘渠道）
        $this->attachValidation($sheet, $headers, '性别', StaffProfile::GENDERS);
        $this->attachValidation($sheet, $headers, '民族', StaffProfile::NATIONS);
        $this->attachValidation($sheet, $headers, '婚姻状况', StaffProfile::MARITAL);
        $this->attachValidation($sheet, $headers, '学历', StaffProfile::EDUCATS);
        $this->attachValidation($sheet, $headers, '政治面貌', StaffProfile::POLITICS);
        $this->attachValidation($sheet, $headers, '招聘渠道', StaffProfile::RECRUITS);

        // ===== Sheet2：填写说明 =====
        $help = $book->createSheet(); $help->setTitle('填写说明');
        $rules = [
            ['列名', '是否必填', '填写说明'],
            ['姓名', '必填', '同一项目下不可重名；已存在的“姓名+项目”将按本行内容更新'],
            ['性别 / 民族 / 婚姻状况 / 学历 / 政治面貌 / 招聘渠道', '可空', '已内置下拉选择；内容必须与下拉项一致，否则整批拒绝'],
            ['所属项目', '必填', '必须与系统“项目档案”中的项目名完全一致（如：物业公司总部 / 临沂万城花开）'],
            ['所属部门', '可空', '可填：客服部/工程部/秩序部/环境部/总经理办公室；留空则按“岗位”关键词自动匹配'],
            ['岗位', '建议填', '如“客服管家/工程维修/秩序保安/保洁/项目经理”，用于自动归部门与核算'],
            ['固定工资 / 基本工资', '建议填', '元/月，数值型（可填小数）；固定工资=岗位固定月薪，基本工资用于基本工资与绩效工资核算；留空按 0 处理'],
            ['本人联系方式', '可空', '11 位手机号，填写则校验格式（1 开头 11 位数字）'],
            ['入职 / 转正 / 离职日期', '可空', '格式 YYYY-MM-DD；有离职日期且≤今天自动判为离职，次月停止核算'],
            ['身份证号', '可空', '18 位，须通过校验位校验；用于员工自助查询工资条（已设为文本格式，不会变科学计数法）'],
            ['出生日期', '可空', '格式 YYYY-MM-DD；留空则按身份证号第 7-14 位自动推算'],
            ['毕业院校 / 所学专业 / 毕业时间 / 资格证书 / 家庭住址', '可空', '自由文本；资格证书如“物业管理员证/电工证”等，直接填写即可'],
            ['紧急联系人 / 紧急联系人电话', '可空', '联系电话建议 11 位手机号，填写则校验格式'],
            ['籍贯', '可空', '籍贯省市（如：山东临沂）；用于人力资源报表“籍贯分布（按市聚合）”，同一市不同县会自动聚合为市'],
            ['银行卡号', '可空', '用于工资发放（已设为文本格式，长数字不会变科学计数法）'],
            ['直属上级(姓名)', '可空', '按姓名在全库（不限项目）匹配人员；上级必须在系统档案中存在，否则整批拒绝'],
            ['养老/医疗/失业/公积金/大病(仅参考)', '可空', '仅作员工档案参考；每月实际扣缴金额在“考勤表”里填写并参与核算'],
            ['专项附加扣除 6 列', '可空', '元/月，对应个税专项附加：租房租金、住房贷款利息、子女教育、赡养老人、继续教育、婴幼儿照护'],
            ['必填项校验', '说明', '姓名、所属项目始终必填；固定工资、基本工资及其余字段可由管理员在“系统设置→人员档案字段设置”中勾选为必填。任一必填为空、身份证/手机/日期/枚举校验失败、上级不存在、工资非数字 → 整批拒绝导入'],
            ['', '', ''],
            ['操作步骤', '', '① 本模板第 2 行为示例，正式导入前请删除；② 数据从第 2/3 行起逐行填写；③ 保存为 .xlsx 后在“人员档案”页点“批量上传人员”'],
        ];
        $help->fromArray($rules, null, 'A1');
        $help->getStyle('A1:C1')->getFont()->setBold(true);
        $help->getColumnDimension('A')->setWidth(30); $help->getColumnDimension('B')->setWidth(14); $help->getColumnDimension('C')->setWidth(95);
        $help->getStyle('C2:C19')->getAlignment()->setWrapText(true);
        $book->setActiveSheetIndex(0); // 打开默认显示导入表
        return $this->xlsxResponse($book, '人员批量导入模板.xlsx');
    }

    /**
     * 历史工资导入模板：与系统“工资表导出”完全一致的 35 列完整格式。
     * 预置全年 12 个月份 Sheet（Sheet 名=YYYY-MM），填哪月用哪月，空 Sheet 导入时自动跳过。
     * 导入后作为归档行进入 payroll_results，明细页/汇总页/导出均可完整展示，
     * 且后续月份累计预扣个税自动包含这些历史月份。
     */
    public function payrollHistory(Request $request)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $year = (int) $request->input('year', now()->year);

        // 与 ExportController::COLUMNS 完全一致（导入端按同样列名精确映射）
        $headers = ['序号', '项目', '部门', '岗位', '姓名', '人员状态', '固定月薪', '基本工资', '应出勤', '实际出勤',
            '绩效系数', '应发基本工资', '应发绩效工资', '病假工资', '夜班/话费补贴', '餐补', '其他补贴', '月度奖励',
            '已发福利', '月度扣罚', '迟到早退扣款', '缺卡扣款', '其他扣款', '工装扣款', '应发工资合计', '养老保险',
            '医疗保险', '失业保险', '住房公积金', '大病', '五险一金合计', '专项附加扣除', '本月个税', '实发工资', '备注'];
        // 示例行：仅放在 1 月 Sheet 作格式示范，导入前删除
        $example = [1, '物业公司总部', '客服部', '客服管家', '张三(示例,导入前删除本行)', '正式',
            4200, 3000, 26, 26, 1, 3000, 1500, 0, 100, 300, 0, 200, 0, 0, 0, 0, 0, 0,
            5100, 384, 96, 24, 576, 0, 1080, 0, 30, 3990, ''];

        $book = new Spreadsheet();
        $colCount = count($headers);
        $lastLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCount);
        $widths = [6, 14, 12, 12, 16, 9, 10, 10, 8, 8, 8, 11, 11, 10, 12, 8, 10, 10, 10, 10, 11, 10, 10, 10,
            12, 10, 10, 10, 11, 8, 12, 12, 10, 11, 14];
        $moneyCols = [7, 8, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34];
        $bandOf = function (int $idx) {
            return match (true) {
                $idx <= 8 => 'DDEBF7',  // 基本信息
                $idx <= 11 => 'F2F2F2', // 出勤统计
                $idx <= 25 => 'E2EFDA', // 应发项目
                $idx <= 31 => 'FFF2CC', // 五险一金
                default => 'FCE4D6',    // 个税/实发/备注
            };
        };

        // 预置 1-12 月共 12 个 Sheet
        for ($m = 1; $m <= 12; $m++) {
            $ym = sprintf('%04d-%02d', $year, $m);
            $sheet = $m === 1 ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($ym);

            // 第1行：大标题
            $sheet->mergeCells("A1:{$lastLetter}1");
            $sheet->setCellValue('A1', $ym . ' 工资表');
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
            $sheet->getStyle('A1')->getAlignment()->setHorizontal('center')->setVertical('center');
            $sheet->getRowDimension(1)->setRowHeight(28);

            // 第2行：表头（分区配色，与导出工资表一致）
            $sheet->fromArray($headers, null, 'A2');
            for ($c = 1; $c <= $colCount; $c++) {
                $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
                $style = $sheet->getStyle("{$letter}2");
                $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($bandOf($c));
                $style->getFont()->setBold(true)->setSize(10);
                $style->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
                $style->getBorders()->getAllBorders()
                    ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)
                    ->getColor()->setRGB('BFBFBF');
            }
            $sheet->getRowDimension(2)->setRowHeight(34);

            // 第3行：仅 1 月放示例；金额格式只设第3行（不预置整列，避免12个Sheet产生数十万样式单元格撑爆内存）
            if ($m === 1) {
                $sheet->fromArray($example, null, 'A3');
                $sheet->getStyle("A3:{$lastLetter}3")->getFill()
                    ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
                $sheet->getStyle("A3:{$lastLetter}3")->getFont()->setItalic(true)->getColor()->setRGB('808080');
            }
            foreach ($moneyCols as $mc) {
                $l = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($mc);
                $sheet->getStyle("{$l}3")->getNumberFormat()->setFormatCode('#,##0.00');
            }

            $sheet->freezePane('F3');
            foreach ($widths as $i => $w) {
                $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
                $sheet->getColumnDimension($letter)->setWidth($w);
            }
        }

        // 填写说明
        $help = $book->createSheet(); $help->setTitle('填写说明');
        $rules = [
            ['项目', '说明'],
            ['月份区分', '本模板已预置 ' . $year . ' 年 1-12 月共 12 个 Sheet（名称 2026-01 … 2026-12），每个 Sheet 就是一个月的工资表；你在哪个月的 Sheet 里填数据，就导入哪个月，不用的月份留空即可（导入时自动跳过）'],
            ['表格结构', '每个 Sheet 第1行大标题、第2行表头请勿删除或改名；数据从第3行开始；不要新增/删除/调换列顺序'],
            ['示例行', '仅 2026-01 的第3行有一行灰色示例，正式填写前删除该行；其余月份直接从第3行开始填'],
            ['列格式', '列名与系统“导出当前项目表”的工资表完全一致——如果你线下就是用系统导出表做的工资，整列复制到对应月份 Sheet 即可'],
            ['必填列', '项目、姓名、应发工资合计、本月个税；其余列无数据可留空（金额留空按0，序号自动重排可忽略）'],
            ['项目 / 姓名', '必须与系统完全一致：项目取“项目档案”名称，姓名取“人员档案”姓名，系统按“姓名+项目”匹配人员'],
            ['部门/岗位/状态/月薪', '部门、岗位、人员状态、固定月薪、基本工资照实填写；留空时部门/岗位/月薪自动取人员档案当前值，状态默认“正式”'],
            ['五险一金', '养老/医疗/失业/住房公积金/大病 五列与“五险一金合计”列都填写时，计税以“五险一金合计”为准，五个明细列仅用于展示'],
            ['应发 / 实发', '应发工资合计按线下实际应发填；实发工资留空时系统按 应发-五险一金合计-个税-已发福利 自动计算'],
            ['年中入职', '入职日期之前月份的行自动跳过，无需手工删除；但人员档案入职日期必须准确（钉钉花名册同步）'],
            ['', ''],
            ['操作步骤', '① 在对应月份 Sheet（如 2026-01～2026-08）从第3行起填入当月工资，删除 1 月示例行；② 未使用月份保持空白；③ 保存 .xlsx；④ 在“薪资核算”页点“导入历史工资”上传，一次导入所有已填月份'],
            ['跨年说明', '若要导入其他年份的数据，下载模板时页面会按当前所选核算月份的年份生成；也可自行把 Sheet 改名成对应年份（如 2025-03），名称为 YYYY-MM 或 M月 均可识别'],
            ['导入效果', '历史月份作为归档行写入：核算明细页、工资表导出均完整展示35列，汇总页年度累计/预算执行率自动包含历史月，之后核算下一月时个税累计口径与线下衔接'],
        ];
        $help->fromArray($rules, null, 'A1');
        $help->getStyle('A1:B1')->getFont()->setBold(true);
        $help->getColumnDimension('A')->setWidth(26); $help->getColumnDimension('B')->setWidth(105);
        $help->getStyle('B2:B15')->getAlignment()->setWrapText(true);
        $book->setActiveSheetIndex(0);
        return $this->xlsxResponse($book, $year . '年历史工资导入模板.xlsx');
    }

    /** 为指定表头列追加下拉数据验证 */
    private function attachValidation($sheet, array $headers, string $headLabel, array $options): void
    {
        $col = array_search($headLabel, $headers, true);
        if ($col === false) return;
        $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col + 1);
        $validation = $sheet->getDataValidation("{$letter}2:{$letter}1000");
        $validation->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
        $validation->setFormula1('"' . implode(',', array_slice($options, 0, 100)) . '"');
        $validation->setAllowBlank(true);
        $validation->setShowDropDown(true);
    }

    public function budget(Request $request)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $year = (int) $request->input('year', now()->year);
        $book = new Spreadsheet(); $sheet = $book->getActiveSheet(); $sheet->setTitle('预算');
        $sheet->fromArray(array_merge(['项目'], array_map(fn ($m) => $m . '月', range(1, 12)), ['年度总预算']), null, 'A1');
        return $this->xlsxResponse($book, $year . '年度预算导入模板.xlsx');
    }

    public function attendance(Request $request)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ym = $request->string('ym')->toString();
        // 项目角色的 project 入口即被强制覆盖为自己的项目，虚拟哨兵永远到不了这里，跨项目数据天然隔离
        $project = $this->isProjectScope($account) ? (string) $account->project_name : $request->string('project')->toString();
        $group = \App\Services\PayrollCalculator::ATT_VIRTUAL_GROUPS[$project] ?? null;
        if ($project === '' || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '月份或项目无效'], 400);
        }
        // 虚拟选项时标题/文件名用中文组名（project 本身是哨兵值，不能直接展示）
        $titleName = $group['label'] ?? $project;
        $book = new Spreadsheet(); $sheet = $book->getActiveSheet(); $sheet->setTitle('考勤表');

        $daysInMonth = (int) date('t', strtotime($ym . '-01'));
        // 基本信息区：列序与考勤导出一致（序号|[项目]|部门|岗位|姓名|员工状态|入职日期）
        // 虚拟组跨项目含"项目"列；单项目省略"项目"列；部门列用于合并显示
        $baseCols = $group
            ? ['序号', '项目', '部门', '岗位', '姓名', '员工状态', '入职日期']
            : ['序号', '部门', '岗位', '姓名', '员工状态', '入职日期'];
        $baseEndLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($baseCols));
        $dateCols = [];
        for ($day = 1; $day <= $daysInMonth; $day++) $dateCols[] = (string) $day;
        // 出勤统计：应出勤(手填)、实际出勤(天)、月度绩效系数(挪至实际出勤后)、是否满勤、各假缺卡旷工迟到早退
        $statCols = ['应出勤(手填)', '实际出勤(天)', '月度绩效系数', '是否满勤', '事假(天)', '病假(天)', '产假(天)',
            '带薪假(天)', '缺卡(次)', '旷工(天)', '迟到(次)', '早退(次)'];
        // 奖惩/补贴/五险一金/扣款：新增「已发福利/奖励」（与工资表口径一致，核算中计入应发计税、实发再减回）；
        // 删除缺卡扣款、迟到早退扣款（薪酬核算自动按次数计），保留其他扣款与工装扣款
        // 奖励组 → 补贴组 → 五险一金组 → 扣罚组 → 自定义组（新增「补发工资」，计入应发/计税/实发）
        // 奖励组 → 补贴组 → 扣罚组 → 五险一金组（与考勤导出列序完全一致）
        $moneyCols = ['月度奖励', '已发福利/奖励', '补发工资',
            '餐补', '夜班/话费补贴', '职称/证书补贴',
            '月度扣罚', '其他扣款', '工装扣款',
            '养老保险', '医疗保险', '失业保险', '住房公积金', '大病'];
        $tailCols = ['备注'];
        $__cfSnap = \Illuminate\Support\Facades\DB::table('legacy_json_snapshots')->where('file_name', 'calc_rules.json')->first();
        $__cfPayload = $__cfSnap ? (json_decode((string)$__cfSnap->payload, true) ?: []) : [];
        $__cfFields = $__cfPayload['rules']['custom_fields'] ?? [];
        $__cfCols = [];
        foreach ($__cfFields as $__cf) { if (!empty($__cf['enabled'])) $__cfCols[] = $__cf['name']; }
        $lastCol = count($baseCols) + count($dateCols) + count($statCols) + count($moneyCols) + count($__cfCols) + count($tailCols);
        $lastLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastCol);
        $headers = array_merge($baseCols, $dateCols, $statCols, $moneyCols, $__cfCols, $tailCols);

        // ---- 列区间（与用户模板分区一一对应）----
        $dateStart = count($baseCols) + 1;               // 每日出勤首列
        $dateEnd = count($baseCols) + count($dateCols);   // 每日出勤末列
        $statStart = $dateEnd + 1;                        // 出勤统计首列
        $statEnd = $dateEnd + count($statCols);
        $moneyStart = $statEnd + 1;                       // 奖惩/补贴/五险一金/扣款首列
        $moneyEnd = $statEnd + count($moneyCols) + count($__cfCols);
        $tailStart = $moneyEnd + 1;                       // 备注
        $tailEnd = $lastCol;

        // 分区配色（与用户模板完全一致）
        $COL_BASE = 'DDEBF7';   // 基本信息：浅蓝
        $COL_DATE = 'E2EFDA';   // 每日出勤：浅绿
        $COL_STAT = 'F2F2F2';   // 出勤统计：浅灰
        $COL_MONEY = 'FFF2CC';  // 自定义项：浅黄
        $COL_TAIL = 'EDEDED';   // 备注：浅灰
        $COL_REWARD = 'E2EFDA';  // 奖励项：浅绿
        $COL_SUBSIDY = 'DDEBF7'; // 补贴项：浅蓝
        $COL_INSUR = 'EDEDF0';   // 五险一金：浅灰
        $COL_PUNISH = 'FCE4E4';  // 扣罚项：浅红

        // ===== 第1行：大标题 =====
        $sheet->mergeCells("A1:{$lastLetter}1");
        $sheet->setCellValue('A1', "【{$titleName}】" . substr($ym, 0, 4) . '年' . (int) substr($ym, 5, 2) . "月考勤表（月度上传模板）");
        $sheet->getStyle('A1')->getFont()->setName('微软雅黑')->setBold(true)->setSize(14);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $sheet->getRowDimension(1)->setRowHeight(26);

        // ===== 第2行：符号图例（动态读符号库，设置里改符号后这里自动同步）=====
        $legendParts = [];
        $symItems = \App\Services\PayrollCalculator::symbols();
        foreach ($symItems as $sym => $meta) {
            $name = trim((string)($meta['name'] ?? $meta['label'] ?? ''));
            if ($sym !== '' && $name !== '') $legendParts[] = "\"{$sym}\"{$name}";
        }
        if (empty($legendParts)) {
            foreach (\App\Http\Controllers\Api\ConfigController::defaultSymbols() as $it) {
                $sym = (string)($it['symbol'] ?? '');
                $name = (string)($it['name'] ?? '');
                if ($sym !== '' && $name !== '') $legendParts[] = "\"{$sym}\"{$name}";
            }
        }
        $legendText = implode('  ', $legendParts);
        // 按次符号（缺卡/迟到/早退）可重复填写的说明（如「□□」= 当天 2 次）
        $repeatNote = \App\Services\PayrollCalculator::repeatSymbolNote($symItems);
        if ($repeatNote !== '') $legendText .= '　｜　' . $repeatNote . '（每日格子下拉已内置 2 次/3 次组合，直接从下拉选择）';
        $legendRow = 2;
        $sheet->mergeCells("A{$legendRow}:{$lastLetter}{$legendRow}");
        $sheet->setCellValue("A{$legendRow}", $legendText);
        $sheet->getStyle("A{$legendRow}")->getFont()->setName('微软雅黑')->setSize(10)->getColor()->setRGB('334155');
        $sheet->getStyle("A{$legendRow}")->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $sheet->getStyle("A{$legendRow}:{$lastLetter}{$legendRow}")->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
        $sheet->getRowDimension($legendRow)->setRowHeight($repeatNote !== '' ? 30 : 22);

        // ===== 第3行：五个分区标题 =====
        $d1 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateStart);
        $d2 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateEnd);
        $s1 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart);
        $s2 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statEnd);
        // 奖励/补贴/扣罚/五险一金/自定义 五个分组的列区间（第3行各自独立合并）
        $mw = fn($off) => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($moneyStart + $off);
        $m1 = $mw(0);                        // 奖励组起始
        $rw2 = $mw(2);                       // 奖励组结束（月度奖励/已发福利/补发工资）
        $sb1 = $mw(3); $sb2 = $mw(5);        // 补贴组（餐补/夜班话费/职称证书）
        $pu1 = $mw(6); $pu2 = $mw(8);        // 扣罚组（月度扣罚/其他扣款/工装扣款）
        $in1 = $mw(9); $in2 = $mw(13);       // 五险一金（养老/医疗/失业/公积金/大病）
        $m2 = $mw(count($moneyCols) + count($__cfCols) - 1);
        $cu1 = count($__cfCols) > 0 ? $mw(count($moneyCols)) : null;
        $cu2 = count($__cfCols) > 0 ? $mw(count($moneyCols) + count($__cfCols) - 1) : null;
        $t1 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($tailStart);
        $t2 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($tailEnd);
        $sheet->mergeCells("A3:{$baseEndLetter}3");
        $sheet->setCellValue('A3', '基本信息');
        $sheet->mergeCells("{$d1}3:{$d2}3");
        $sheet->setCellValue("{$d1}3", '每日出勤记录（符号录入）');
        $sheet->mergeCells("{$s1}3:{$s2}3");
        $sheet->setCellValue("{$s1}3", '出勤统计（系统自动核算，无需填写）');
        $sheet->mergeCells("{$m1}3:{$rw2}3");
        $sheet->setCellValue("{$m1}3", '奖励项（人力填写）');
        $sheet->mergeCells("{$sb1}3:{$sb2}3");
        $sheet->setCellValue("{$sb1}3", '补贴项（人力填写）');
        $sheet->mergeCells("{$pu1}3:{$pu2}3");
        $sheet->setCellValue("{$pu1}3", '扣罚项（人力填写）');
        $sheet->mergeCells("{$in1}3:{$in2}3");
        $sheet->setCellValue("{$in1}3", '五险一金（人力填写）');
        if ($cu1 && $cu2) {
            $sheet->mergeCells("{$cu1}3:{$cu2}3");
            $sheet->setCellValue("{$cu1}3", '自定义项（人力填写）');
        }
        $sheet->mergeCells("{$t1}3:{$t2}3");
        $sheet->setCellValue("{$t1}3", '备注');
        $sheet->getStyle("A3:{$lastLetter}3")->getFont()->setName('微软雅黑')->setBold(true)->setSize(10);
        $sheet->getStyle("A3:{$lastLetter}3")->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $sheet->getStyle("A3:{$lastLetter}3")->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        $fill = fn($range, $rgb) => $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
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
        $sheet->getStyle("A4:{$lastLetter}4")->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        $sheet->getRowDimension(4)->setRowHeight(30);

        // ===== 第5行：星期（日期段 G-AJ 不合并；统计/奖惩/备注段与第4行表头纵向合并，消除空白防误填）=====
        $sheet->mergeCells("A5:{$baseEndLetter}5");
        $sheet->setCellValue('A5', '星期');
        $sheet->getStyle("A5:{$baseEndLetter}5")->getFont()->setName('微软雅黑')->setSize(9);
        $fill("A5:{$baseEndLetter}5", $COL_BASE);
        $weekNames = ['日', '一', '二', '三', '四', '五', '六'];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $col = $dateStart + $day - 1;
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
            $sheet->setCellValue("{$letter}5", $weekNames[(int) date('w', strtotime(sprintf('%s-%02d', $ym, $day)))]);
            $sheet->getStyle("{$letter}5")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($COL_DATE);
        }
        $sheet->getStyle("A5:{$lastLetter}5")->getAlignment()->setHorizontal('center')->setVertical('center');
        $sheet->getStyle("A5:{$lastLetter}5")->getFont()->getColor()->setRGB('808080');
        $sheet->getStyle("A5:{$lastLetter}5")->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        $sheet->getRowDimension(5)->setRowHeight(16);

        // 非日期段表头与星期行纵向合并（出勤统计/奖惩金额/备注），合并后这些区域第5行不可再编辑
        $vm = function ($from, $to) use ($sheet) {
            for ($i = $from; $i <= $to; $i++) {
                $L = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
                $sheet->mergeCells("{$L}4:{$L}5");
            }
        };
        $vm($statStart, $statEnd);   // 出勤统计段
        $vm($moneyStart, $moneyEnd); // 奖励/补贴/五险一金/扣罚/自定义段
        $vm($tailStart, $tailEnd);   // 备注段
        // 被合并区域底色与表头保持一致
        $fill("{$s1}5:{$s2}5", $COL_STAT);
        $fill("{$m1}5:{$rw2}5", $COL_REWARD);
        $fill("{$sb1}5:{$sb2}5", $COL_SUBSIDY);
        $fill("{$pu1}5:{$pu2}5", $COL_PUNISH);
        $fill("{$in1}5:{$in2}5", $COL_INSUR);
        if ($cu1 && $cu2) $fill("{$cu1}5:{$cu2}5", $COL_MONEY);
        $fill("{$t1}5:{$t2}5", $COL_TAIL);

        // ===== 第6行起：人员数据 =====
        // 离职人员过滤：仅包含未离职（resign_date 为空）或离职日期 >= 当月1日的人员
        // （如 8/20 离职出现在 8 月模板、9 月模板不出现）
        $resignGuard = function ($q) use ($ym) {
            $q->where(function ($qq) { $qq->where('status', '!=', '离职')->whereNull('resign_date'); })->orWhere('resign_date', '>=', $ym . '-01');
        };
        // 入职日期晚于当月月末的人员不进模板（与工资核算的跳过规则对齐：12/2 入职不出现在 11 月模板）；
        // 入职日为空/缺失的保持原有行为不拦截
        $monthEnd = date('Y-m-t', strtotime($ym . '-01'));
        $hireGuard = function ($q) use ($monthEnd) {
            $q->whereNull('hire_date')->orWhere('hire_date', '<=', $monthEnd);
        };
        if ($group) {
            // 虚拟组：全公司当月分类口径人员（与工资核算同源 categoryMap），按项目分组排列；
            // 物业总部人员（含管理标记）走物业总部自己的项目入口，排除避免重复数据源
            $catMap = \App\Services\PayrollCalculator::categoryMap($ym);
            $category = $group['category'];
            $staff = \Illuminate\Support\Facades\DB::table('payroll_staff')->where('deleted', false)
                ->where($resignGuard)->where($hireGuard)->orderBy('project_name')->orderBy('name')->get()
                ->filter(function ($p) use ($catMap, $category) {
                    if (($catMap[(int) $p->legacy_id] ?? 'staff') !== $category) return false;
                    return !($category === 'manager' && $p->project_name === \App\Services\PayrollCalculator::HQ_PROJECT);
                })->values();
        } else {
            $staff = \Illuminate\Support\Facades\DB::table('payroll_staff')
                ->where('project_name', $project)->where('deleted', false)
                ->where($resignGuard)->where($hireGuard)
                ->orderBy('name')->get();
        }
        // PHP 端排序：项目→部门→岗位→姓名（与考勤导出/工资导出口径一致）
        foreach ($staff as $person) {
            $person->_dept = \App\Services\PayrollCalculator::deptName($person->dept_path ?? null, $person->project_name);
        }
        $staffArr = $staff->all();
        usort($staffArr, function ($a, $b) {
            foreach (['project_name', '_dept', 'position', 'name'] as $k) {
                $cmp = strcmp((string)($a->$k ?? ''), (string)($b->$k ?? ''));
                if ($cmp !== 0) return $cmp;
            }
            return 0;
        });
        $staff = collect($staffArr);
        // 虚拟组预填：把各项目考勤块中这些人已上传的符号/手填数据带出，支持"下载查看→修改→回传"
        $prefill = [];
        if ($group && $staff->isNotEmpty()) {
            $blocks = \Illuminate\Support\Facades\DB::table('payroll_attendance')->where('year_month', $ym)
                ->whereIn('project_name', $staff->pluck('project_name')->unique()->all())->get();
            foreach ($blocks as $b) {
                $prefill[$b->project_name] = $this->jsonValue((string) $b->rows) ?: [];
            }
        }
        // 表头名 => record key，仅人力可手填列（统计列是公式，绝不带出）
        $writableKeys = ['req_attend', 'coef', 'reward', 'backpay', 'punish', 'meal_sub', 'night_sub', 'title_sub',
            'pen', 'med', 'une', 'house', 'big', 'other_deduct', 'uniform_deduct', 'welfare', 'remark'];
        $labelToKey = [];
        foreach (\App\Http\Controllers\Api\AttendanceController::FIELD_MAP as $label => $key) {
            if (in_array($key, $writableKeys, true)) $labelToKey[$label] = $key;
        }
        foreach ($__cfCols as $cf) { $labelToKey[$cf] = 'cf_' . $cf; }
        $row = 6;
        // 统计列公式（第2行标注"系统自动核算"，此处写入 Excel 公式让模板打开即自动统计；应出勤列保持手填不带公式）
        $dStartLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateStart); // 日期首列
        $dEndLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateEnd);   // 日期末列
        $reqLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart);
        $actLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 1);
        // 从符号库动态生成统计公式：
        //  - 普通符号：COUNTIF 精确匹配
        //  - 按次符号（缺卡/迟到/早退）允许重复填写（如「□□」）：出勤/应出勤按"格子是否含该符号"只计 1 天，
        //    分类次数用 SUMPRODUCT 统计该符号在整行中出现的总次数（「□□」计 2 次）
        $symItems = \App\Services\PayrollCalculator::symbols();
        $byCat = []; $actualParts = [];
        $presence = function (string $sym, bool $rep): string {
            return $rep
                ? 'SUMPRODUCT(--ISNUMBER(FIND("' . $sym . '",{rng})))'
                : 'COUNTIF({rng},"' . $sym . '")';
        };
        $occurrences = function (string $sym, bool $rep): string {
            return $rep
                ? 'SUMPRODUCT(LEN({rng})-LEN(SUBSTITUTE({rng},"' . $sym . '","")))'
                : 'COUNTIF({rng},"' . $sym . '")';
        };
        foreach ($symItems as $sym => $meta) {
            $cat = (string)($meta['category'] ?? '');
            $w = (float)($meta['value'] ?? 1);
            $rep = \App\Services\PayrollCalculator::isRepeatableSymbol($meta);
            if ($cat !== '') $byCat[$cat][] = ['sym' => (string)$sym, 'rep' => $rep];
            if (!empty($meta['in_actual'])) {
                $actualParts[] = ($w == 1.0 ? '' : $w . '*') . $presence((string)$sym, $rep);
            }
        }
        $catF = function(string $cat) use ($byCat, $occurrences) {
            if (empty($byCat[$cat])) return '0';
            return implode('+', array_map(fn($it) => $occurrences($it['sym'], $it['rep']), $byCat[$cat]));
        };
        $actF = $actualParts ? implode('+', $actualParts) : '0';
        $formulaRows = max($staff->count(), 1);
        for ($i = 0; $i < $formulaRows; $i++) {
            $r = $row + $i;
            $range = "\${$dStartLetter}{$r}:\${$dEndLetter}{$r}";
            $sheet->setCellValue("{$actLetter}{$r}", '=' . str_replace('{rng}', $range, $actF));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 3) . $r,
                '=IF(' . $reqLetter . $r . '="","",IF(' . $actLetter . $r . '>=' . $reqLetter . $r . ',"是","否"))');
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 4) . $r, '=' . str_replace('{rng}', $range, $catF('事假')));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 5) . $r, '=' . str_replace('{rng}', $range, $catF('病假')));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 6) . $r, '=' . str_replace('{rng}', $range, $catF('产假')));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 7) . $r, '=' . str_replace('{rng}', $range, $catF('年假调休')));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 8) . $r, '=' . str_replace('{rng}', $range, $catF('缺卡')));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 9) . $r, '=' . str_replace('{rng}', $range, $catF('旷工')));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 10) . $r, '=' . str_replace('{rng}', $range, $catF('迟到')));
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 11) . $r, '=' . str_replace('{rng}', $range, $catF('早退')));
        }
        foreach ($staff as $index => $person) {
            // 基础列动态写入（单项目省"项目"列），列序与考勤导出一致
            $hireDate = $person->hire_date ? substr((string)$person->hire_date, 0, 10) : '';
            $baseValues = $group
                ? [$index + 1, $person->project_name ?: '', $person->_dept, $person->position ?: '', $person->name, $person->status ?: '正式', $hireDate]
                : [$index + 1, $person->_dept, $person->position ?: '', $person->name, $person->status ?: '正式', $hireDate];
            $sheet->fromArray($baseValues, null, "A{$row}");
            if ($group) {
                // 带出该人所属项目块中已上传的数据（仅日期符号与人力手填列）
                $rec = $prefill[$person->project_name][$person->name] ?? null;
                if (is_array($rec)) {
                    foreach (array_values($rec['days'] ?? []) as $i => $sym) {
                        if ($i >= $daysInMonth) break;
                        $sym = trim((string) $sym);
                        if ($sym !== '') {
                            $sheet->setCellValue(
                                \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateStart + $i) . $row, $sym);
                        }
                    }
                    foreach ($labelToKey as $label => $key) {
                        if (!array_key_exists($key, $rec)) continue;
                        $val = $rec[$key];
                        if ($val === null || $val === '') continue;
                        $colIdx = array_search($label, $headers, true);
                        if ($colIdx !== false) {
                            $sheet->setCellValue(
                                \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 1) . $row, $val);
                        }
                    }
                }
            }
            $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getBorders()->getAllBorders()
                ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
            $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getAlignment()->setVertical('center');
            $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getFont()->setName('微软雅黑')->setSize(10);
            $row++;
        }

        // ===== 部门合并单元格（与考勤导出一致，居中显示）=====
        $deptColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($group ? 3 : 2);
        $dataStart = 6;
        $dataEnd = $row - 1;
        if ($dataEnd >= $dataStart) {
            $mergeStart = $dataStart;
            $prevDept = $sheet->getCell($deptColLetter . $dataStart)->getValue();
            for ($r = $dataStart + 1; $r <= $dataEnd + 1; $r++) {
                $curDept = $r <= $dataEnd ? $sheet->getCell($deptColLetter . $r)->getValue() : null;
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

        // ===== 每日出勤符号下拉框（从 symbols.json 读取，与上传解析一致）=====
        $symbols = [];
        $symSnap = \Illuminate\Support\Facades\DB::table('legacy_json_snapshots')->where('file_name', 'symbols.json')->first();
        if ($symSnap) {
            foreach (($this->jsonValue((string) $symSnap->payload)['items'] ?? []) as $it) {
                if (!empty($it['symbol'])) $symbols[] = (string) $it['symbol'];
            }
        }
        if (!$symbols) {
            // 符号库缺失时回退到默认配置（与 resetSymbols 一致，避免硬编码漂移）
            foreach ((\App\Http\Controllers\Api\ConfigController::defaultSymbols()) as $it) {
                if (!empty($it['symbol'])) $symbols[] = (string) $it['symbol'];
            }
        }
        // 与数据首行（$dataStart）保持一致：曾因硬编码 7 漏掉首行人员的下拉框
        $dropStart = $dataStart;
        $dropEnd = max(6 + $formulaRows + 15, $dropStart + 9); // 覆盖人员行并预留增行余量
        // 符号下拉（2026-12-30 二次调整）：只能从下拉里选，禁止手填。
        // 下拉项 = 符号库全部符号 + 按次符号（缺卡/迟到/早退等）的 2 次/3 次组合（如「□□」「□□□」「迟迟」「早早早」），
        // 这样既满足"按天记多次"的业务口径，又不会像自定义公式那样需要手工输入。
        $symbolList = array_values(array_unique(array_filter(
            array_map(fn ($s) => (string) $s, $symbols),
            fn ($s) => $s !== '' && strpos($s, ',') === false
        )));
        $repeatSyms = [];
        foreach ($symItems as $sym => $meta) {
            $sym = trim((string) $sym);
            if ($sym !== '' && strpos($sym, ',') === false
                && \App\Services\PayrollCalculator::isRepeatableSymbol($meta)) {
                $repeatSyms[] = $sym;
            }
        }
        $repeatSyms = array_values(array_unique($repeatSyms));
        $twiceOpts = array_map(fn ($s) => $s . $s, $repeatSyms);
        $thriceOpts = array_map(fn ($s) => str_repeat($s, 3), $repeatSyms);
        // Excel 内联下拉源上限 255 字符：超限时先舍弃 3 次组合，再舍弃 2 次组合
        $listFormula = fn (array $items) => '"' . implode(',', $items) . '"';
        $options = array_merge($symbolList, $twiceOpts, $thriceOpts);
        if (mb_strlen($listFormula($options)) > 255) $options = array_merge($symbolList, $twiceOpts);
        if (mb_strlen($listFormula($options)) > 255) $options = $symbolList;
        $comboSample = implode('、', array_slice(array_merge($twiceOpts, $thriceOpts), 0, 8));
        for ($c = $dateStart; $c <= $dateEnd; $c++) {
            $cLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
            $validation = $sheet->getDataValidation("{$cLetter}{$dropStart}:{$cLetter}{$dropEnd}");
            $validation->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
            $validation->setFormula1($listFormula($options));
            $validation->setAllowBlank(true);
            $validation->setShowErrorMessage(true);
            // PhpSpreadsheet 的 showDropDown 与 Excel 的 XML 属性相反：这里 true 才会写出
            // showDropDown="0"，Excel/WPS 才会显示单元格右侧的下拉箭头
            $validation->setShowDropDown(true);
            $validation->setErrorStyle(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::STYLE_STOP);
            $validation->setErrorTitle('考勤符号有误');
            $validation->setError('只能从下拉列表中选择符号'
                . ($comboSample !== '' ? '（缺卡/迟到/早退已内置 2 次、3 次组合，如 ' . $comboSample . '）' : '')
                . '，不能手工输入其他内容。');
            $validation->setShowInputMessage(true);
            $validation->setPromptTitle('请从下拉选择');
            $validation->setPrompt('点单元格右侧箭头选择；多次缺卡/迟到/早退请选 2 次或 3 次组合。');
        }

        // ===== 列宽（岗位宽一点，员工状态窄一点，与所有表格统一）=====
        foreach ($baseCols as $bi => $h) {
            $w = match($h) {
                '序号' => 5, '项目' => 14, '部门' => 12, '岗位' => 14, '姓名' => 10,
                '员工状态' => 8, '入职日期' => 12, default => 11,
            };
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($bi + 1))->setWidth($w);
        }
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateStart + $day - 1))->setWidth(3.4);
        }
        // 出勤统计区列宽（12列：应出勤6 实际出勤6 月度绩效7 满勤6 事假5 病假5 产假5 带薪假6 缺卡5 旷工5 迟到5 早退5）
        $statWidths = [6, 6, 7, 6, 5, 5, 5, 6, 5, 5, 5, 5];
        foreach ($statWidths as $i => $w) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + $i))->setWidth($w);
        }
        // 奖惩/补贴/扣罚/五险一金区列宽（14列，顺序须与 $moneyCols 一致：
        // 月度奖励9 已发福利10 补发工资9 餐补6 夜班10 职称10 月度扣罚9 其他扣款8 工装8 养老10 医疗10 失业10 公积金11 大病8）
        // 社保公积金列加宽：原 8/7 数值稍大即显示 ###，用户反馈显示不全
        $moneyWidths = [9, 10, 9, 6, 10, 10, 9, 8, 8, 10, 10, 10, 11, 8];
        foreach ($moneyWidths as $i => $w) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($moneyStart + $i))->setWidth($w);
        }
        // 备注列
        $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($tailStart))->setWidth(18);
        $sheet->freezePane('E6');
        // 工作表保护：统计列锁定，填写列可编辑
        $unlock = \PhpOffice\PhpSpreadsheet\Style\Protection::PROTECTION_UNPROTECTED;
        $maxRow = max(6 + $formulaRows + 30, 70);
        $dL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateStart);
        $dR = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateEnd);
        $reqL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart);
        $coefL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($statStart + 2);
        $mL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($moneyStart);
        $mR = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($moneyEnd);
        $tL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($tailStart);
        $sheet->getStyle("{$dL}6:{$dR}{$maxRow}")->getProtection()->setLocked($unlock);
        $sheet->getStyle("{$reqL}6:{$reqL}{$maxRow}")->getProtection()->setLocked($unlock);
        $sheet->getStyle("{$coefL}6:{$coefL}{$maxRow}")->getProtection()->setLocked($unlock);
        $sheet->getStyle("{$mL}6:{$mR}{$maxRow}")->getProtection()->setLocked($unlock);
        $sheet->getStyle("{$tL}6:{$tL}{$maxRow}")->getProtection()->setLocked($unlock);
        $sheet->getProtection()->setSheet(true);
        $sheet->getProtection()->setPassword('');
        return $this->xlsxResponse($book, '考勤表模板_' . $titleName . '_' . $ym . '.xlsx');
    }

    /* ================= 维保模块模板 ================= */

    /** 维保合同批量导入模板（type=fire 消防 / elevator 电梯） */
    public function maintenanceContracts(Request $request)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $type = $request->input('type') === 'elevator' ? 'elevator' : 'fire';
        $isFire = $type === 'fire';
        $typeLabel = $isFire ? '消防' : '电梯';

        $headers = [
            '项目名称*', '合同编号', '签约方*', '签约主体(甲方)', '乙方负责人', '乙方联系电话',
            '签约金额(元)*', '签订日期', '生效开始(必填)', '到期日期',
            $isFire ? '建筑面积(㎡,必填)' : '电梯台数(必填)', '单价(元/' . ($isFire ? '㎡' : '台') . ')',
            '含配件耗材(是/否)', '维保服务内容', '备注',
        ];
        $example = [
            '示例项目', 'HX-' . date('Y') . '-001', '(选一个下拉)', '甲方公司全称', '张三', '13800000000',
            120000, date('Y-m-d'), date('Y-m-d', strtotime('+1 day')), date('Y-m-d', strtotime('+1 year')),
            $isFire ? 8000 : 6, $isFire ? 15 : 2000,
            '是', '季度维保、配件更换', '示例行（导入前删除本行）',
        ];

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet(); $sheet->setTitle($typeLabel . '维保合同');
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($example, null, 'A2');
        $this->paintHeader($sheet, $headers, 1000);

        $widths = [14, 16, 18, 22, 10, 14, 14, 12, 12, 12, 16, 12, 14, 24, 18];
        foreach ($headers as $i => $h) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1))->setWidth($widths[$i] ?? 14);
        }
        $sheet->freezePane('A2');

        // 下拉：签约方（仅有效 type 匹配）+ 含配件耗材
        $partners = DB::table('maintenance_partners')->orderBy('name')->get();
        $validPartners = $partners->filter(function ($p) use ($isFire) {
            return $p->type === 'both' || ($isFire && $p->type === 'fire') || (!$isFire && $p->type === 'elevator');
        })->pluck('name')->values()->all();
        $this->attachValidation($sheet, $headers, '签约方*', $validPartners);
        $this->attachValidation($sheet, $headers, '含配件耗材(是/否)', ['是', '否']);

        // Sheet2 填写说明
        $help = $book->createSheet(); $help->setTitle('填写说明');
        $help->fromArray([
            ['列名', '是否必填', '填写说明'],
            ['项目名称', '必填', '必须与系统项目档案中的项目名完全一致'],
            ['合同编号', '可空', '自由文本；留空则保存为空'],
            ['签约方', '必填', '只能从下拉中选择（已根据当前维保类型过滤）'],
            ['签约主体(甲方)', '可空', '甲方单位全称'],
            ['乙方负责人 / 乙方联系电话', '可空', '联系人姓名与 11 位手机号'],
            ['签约金额(元)', '必填', '>0 的数值'],
            ['签订日期 / 生效开始 / 到期日期', '日期格式', '生效开始必填；到期日期可空（留空将列为「无到期日」异常）'],
            [($isFire ? '建筑面积(㎡)' : '电梯台数'), '必填', '>0 的数值'],
            ['单价', '建议填', '金额÷面积/台数，可空'],
            ['含配件耗材', '可空', '填「是」或「否」；留空按「否」处理'],
            ['维保服务内容 / 备注', '可空', '自由文本'],
        ], null, 'A1');
        $this->paintHeader($help, ['列名', '是否必填', '填写说明']);

        return $this->xlsxResponse($book, $typeLabel . '维保合同批量导入模板_' . date('Ymd') . '.xlsx');
    }

    /** 维保设备批量导入模板 */
    public function maintenanceDevices(Request $request)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $type = $request->input('type') === 'elevator' ? 'elevator' : 'fire';
        $isFire = $type === 'fire';
        $typeLabel = $isFire ? '消防' : '电梯';

        $headers = $isFire
            ? ['项目名称*', '设备编号*', '系统类型', '覆盖面积(㎡)', '年检日期', '备注']
            : ['项目名称*', '设备编号*', '载重(kg)', '层站', '年检日期', '备注'];
        $example = $isFire
            ? ['示例项目', 'XF-01', '火灾自动报警系统', 8000, date('Y-m-d'), '示例行（导入前删除本行）']
            : ['示例项目', 'DT-01', 1000, '18层18站', date('Y-m-d'), '示例行（导入前删除本行）'];

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet(); $sheet->setTitle($typeLabel . '设备台账');
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($example, null, 'A2');
        $this->paintHeader($sheet, $headers, 500);
        foreach ($headers as $i => $h) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1))->setWidth(18);
        }
        $sheet->freezePane('A2');

        $help = $book->createSheet(); $help->setTitle('填写说明');
        $help->fromArray([
            ['列名', '是否必填', '填写说明'],
            ['项目名称', '必填', '必须与系统项目档案中的项目名完全一致'],
            ['设备编号', '必填', '同项目下不可重名；已有「项目+编号」将按本行内容更新'],
            [$isFire ? '系统类型' : '载重(kg)', '建议填', '如：火灾自动报警系统 / 1000'],
            [$isFire ? '覆盖面积(㎡)' : '层站', '建议填', '如：8000 / 18层18站'],
            ['年检日期', '可空', '格式 YYYY-MM-DD；30 天内到期或已过期会推送预警'],
            ['备注', '可空', '自由文本'],
        ], null, 'A1');
        $this->paintHeader($help, ['列名', '是否必填', '填写说明']);

        return $this->xlsxResponse($book, $typeLabel . '设备台账批量导入模板_' . date('Ymd') . '.xlsx');
    }

    /** 签约方批量导入模板 */
    public function maintenancePartners(Request $request)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;

        $headers = ['名称*', '业务类型*', '联系人', '联系电话', '资质有效期', '备注'];
        $example = ['示例维保公司', '消防+电梯', '张三', '13800000000', date('Y-m-d', strtotime('+6 month')), '示例行（导入前删除本行）'];

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet(); $sheet->setTitle('签约方');
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($example, null, 'A2');
        $this->paintHeader($sheet, $headers, 500);
        foreach ($headers as $i => $h) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1))->setWidth(18);
        }
        $sheet->freezePane('A2');
        $this->attachValidation($sheet, $headers, '业务类型*', ['消防', '电梯', '消防+电梯']);

        $help = $book->createSheet(); $help->setTitle('填写说明');
        $help->fromArray([
            ['列名', '是否必填', '填写说明'],
            ['名称', '必填', '签约方唯一标识；同名将按本行内容更新'],
            ['业务类型', '必填', '只能从下拉中选择：消防 / 电梯 / 消防+电梯'],
            ['联系人 / 联系电话', '可空', '姓名与 11 位手机号'],
            ['资质有效期', '可空', '格式 YYYY-MM-DD；30 天内到期或已过期会推送预警（仅总部）'],
            ['备注', '可空', '自由文本'],
        ], null, 'A1');
        $this->paintHeader($help, ['列名', '是否必填', '填写说明']);

        return $this->xlsxResponse($book, '签约方批量导入模板_' . date('Ymd') . '.xlsx');
    }

    /** 表头样式：深蓝底白字加粗居中，2 行冻结，浅灰示例 */
    private function paintHeader($sheet, array $headers, int $maxRow = 1000): void
    {
        $count = count($headers);
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($count);
        // 表头：深蓝底白字加粗居中
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true)->setSize(10)->setColor(new Color('FFFFFFFF'));
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2F5496');
        $sheet->getStyle("A1:{$last}1")->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $sheet->getRowDimension(1)->setRowHeight(30);
        // 示例行：浅灰斜体
        $sheet->getStyle("A2:{$last}2")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
        $sheet->getStyle("A2:{$last}2")->getFont()->setItalic(true)->getColor()->setRGB('808080');
        // 边框
        $sheet->getStyle("A1:{$last}{$maxRow}")->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        $sheet->getStyle("A1:{$last}{$maxRow}")->getBorders()->getAllBorders()->getColor()->setRGB('D9D9D9');
        $sheet->getStyle("A1:{$last}{$maxRow}")->getAlignment()->setVertical('center')->setWrapText(true);
    }

    private function xlsxResponse(Spreadsheet $book, string $filename)
    {
        $stream = fopen('php://memory', 'w+b'); (new Xlsx($book))->save($stream); rewind($stream);
        return response()->streamDownload(fn () => fpassthru($stream), $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
