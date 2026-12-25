<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConfigController extends ApiController
{
    public function saveRules(Request $request): JsonResponse
    {
        $rules = $request->input('rules', []);
        if (!is_array($rules)) return response()->json(['ok' => false, 'error' => '规则数据格式错误'], 400);
        if ($error = $this->validatePayRatios($rules)) return $error;
        if ($error = $this->validateFormulaAndTax($rules)) return $error;
        return $this->saveSnapshot($request, 'calc_rules.json', ['rules' => $rules]);
    }

    /** 季度/半年度比例必须在 0~100%（0~1）区间；超出会直接导致超发/少发。 */
    private function validatePayRatios(array $rules): ?JsonResponse
    {
        $payRules = $rules['pay_rules'] ?? [];
        if (!is_array($payRules)) return response()->json(['ok' => false, 'error' => '绩效发放规则格式错误'], 400);
        foreach ($payRules as $type => $rule) {
            if (!is_array($rule) || ($rule['cycle'] ?? 'monthly') !== 'quarterly') continue;
            $groups = [];
            if (is_array($rule['levels'] ?? null)) $groups[] = $rule['levels'];
            if (is_array($rule['default'] ?? null)) $groups[] = ['default' => $rule['default']];
            foreach ($groups as $group) {
                foreach ($group as $grade => $item) {
                    if (!is_array($item)) continue;
                    foreach (['quarter_ratio', 'half_year_ratio'] as $key) {
                        if (!array_key_exists($key, $item)) continue;
                        $value = $item[$key];
                        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 1) {
                            $label = $key === 'quarter_ratio' ? '季度比例' : '半年度比例';
                            return response()->json([
                                'ok' => false,
                                'error' => "{$type} / {$grade} 的{$label}必须在 0~100% 之间",
                            ], 400);
                        }
                    }
                }
            }
        }
        return null;
    }

    /**
     * 保存前校验公式与税率档：
     *  - 公式用样例变量试算：写错在保存时就拦下，不留到核算时才整月报错；
     *  - 税率档阈值递增、税率 0~1、速算扣除数非负：档位乱序会让 taxAmount 命中错误的档，静默算错个税。
     */
    private function validateFormulaAndTax(array $rules): ?JsonResponse
    {
        $brackets = $rules['tax']['brackets'] ?? null;
        if (is_array($brackets) && $brackets) {
            $prev = -1.0; $i = 0;
            foreach ($brackets as $br) {
                $i++;
                $limit = (float) ($br[0] ?? 0); $rate = (float) ($br[1] ?? 0); $quick = (float) ($br[2] ?? 0);
                if ($limit <= 0) return response()->json(['ok' => false, 'error' => "第 {$i} 档税率阈值必须大于 0"], 400);
                if ($limit <= $prev) return response()->json(['ok' => false, 'error' => "税率档阈值必须递增，第 {$i} 档顺序有误（乱序会按错误的档计税）"], 400);
                if ($rate < 0 || $rate > 1) return response()->json(['ok' => false, 'error' => "第 {$i} 档税率必须在 0~1 之间"], 400);
                if ($quick < 0) return response()->json(['ok' => false, 'error' => "第 {$i} 档速算扣除数不能为负"], 400);
                $prev = $limit;
            }
        }
        // 样例变量：内置变量 + 公式里出现的标识符（含自定义薪酬字段）一律给 100。
        // 这样只拦"语法错误/非法函数/除零"这类真问题，不会误拦引用自定义字段的合法公式；
        // 变量名是否真实存在由核算时的严格校验兜底（未定义变量会中止整月并明确提示）。
        foreach (['gross' => '应发', 'net' => '实发'] as $key => $label) {
            $expr = trim((string) ($rules['formula'][$key] ?? ''));
            if ($expr === '') continue;
            $sample = [];
            foreach (\App\Services\CalcRules::vars() as $varKey) $sample[$varKey] = 100.0;
            if (preg_match_all('/[A-Za-z_][A-Za-z0-9_]*|[\x{4e00}-\x{9fff}]+/u', $expr, $m)) {
                foreach ($m[0] as $tok) $sample[$tok] = $sample[$tok] ?? 100.0;
            }
            try {
                // 用纯计算的 Expr 试算（CalcRules::evaluate 是实例方法且会读库，保存前校验不需要）
                \App\Services\Expr::evaluate(\App\Services\CalcRules::normalizeFormula($expr), $sample);
            } catch (\Throwable $e) {
                return response()->json(['ok' => false, 'error' => "{$label}公式试算失败：{$e->getMessage()}"], 400);
            }
        }
        return null;
    }

    public function saveSymbols(Request $request): JsonResponse
    {
        $items = $request->input('items', []);
        if (!is_array($items)) return response()->json(['ok' => false, 'error' => '符号数据格式错误'], 400);
        if ($error = $this->validateSymbolItems($items)) return $error;
        // 改 in_actual / in_required / value 会改变未归档月份的核算结果：先把受影响人数与月份报出来，
        // 前端二次确认后带 confirm=1 再保存，避免"改一个勾选项，工资静默变化"。
        $impact = \App\Services\PayrollCalculator::symbolImpact($this->currentSymbolItems(), $items);
        if ($impact['people'] > 0 && !$request->boolean('confirm')) {
            $months = [];
            foreach ($impact['months'] as $ym => $n) $months[] = "{$ym}（{$n}人）";
            return response()->json([
                'ok' => false, 'need_confirm' => true, 'affected' => $impact,
                'error' => '修改符号属性会影响未归档月份的核算：' . implode('、', $months)
                    . "，共 {$impact['people']} 人。确认无误后请再次保存（confirm=1）。",
            ], 409);
        }
        return $this->saveSnapshot($request, 'symbols.json', ['items' => array_values($items)], true, $this->symbolArchivedWarning($items));
    }

    public function resetSymbols(Request $request): JsonResponse
    {
        $items = self::defaultSymbols();
        // 恢复默认同样要过校验与历史兼容扫描：默认库没有的自定义符号若仍被未归档月份考勤使用，不能静默丢弃
        if ($error = $this->validateSymbolItems($items)) return $error;
        return $this->saveSnapshot($request, 'symbols.json', ['items' => $items], true, $this->symbolArchivedWarning($items));
    }

    /** 当前生效的符号库（用于比较属性变更影响面） */
    private function currentSymbolItems(): array
    {
        $snap = DB::table('legacy_json_snapshots')->where('file_name', 'symbols.json')->first();
        $data = $snap ? ($this->jsonValue($snap->payload) ?: []) : [];
        $items = $data['items'] ?? [];
        return is_array($items) ? $items : [];
    }

    public function importSymbols(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if (!$request->hasFile('file')) return response()->json(['ok' => false, 'error' => '未收到配置文件'], 400);
        try {
            $data = json_decode($request->file('file')->get(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            return response()->json(['ok' => false, 'error' => '配置文件解析失败'], 400);
        }
        $items = is_array($data) && isset($data['items']) ? $data['items'] : $data;
        if (!is_array($items)) return response()->json(['ok' => false, 'error' => '配置文件解析失败'], 400);
        // 导入与正常保存共用同一套校验：非空、0~1、字面查重、历史兼容扫描，避免绕过防线
        if ($error = $this->validateSymbolItems($items)) return $error;
        return $this->saveSnapshot($request, 'symbols.json', ['items' => array_values($items)], true, $this->symbolArchivedWarning($items));
    }

    /** 已归档月份的字面失配提示（不拦截，仅随保存结果返回给前端展示） */
    private function symbolArchivedWarning(array $items): ?string
    {
        $notices = \App\Services\PayrollCalculator::symbolArchivedNotices($items);
        return $notices ? implode("\n", $notices) : null;
    }

    /**
     * 符号库统一校验（保存与导入共用）。返回 null 表示通过，否则返回 400 响应。
     */
    private function validateSymbolItems(array $items): ?JsonResponse
    {
        // 基础校验：必填、计勤值范围、字面查重（重复符号在 map 构建时后者静默覆盖前者 → 核算错乱）
        $seen = [];
        foreach ($items as $i => $it) {
            if (!is_array($it)) return response()->json(['ok' => false, 'error' => '符号数据格式错误'], 400);
            $sym = trim((string) ($it['symbol'] ?? ''));
            $name = trim((string) ($it['name'] ?? ''));
            if ($sym === '' || $name === '') {
                return response()->json(['ok' => false, 'error' => '第' . ($i + 1) . '行：符号或名称不能为空'], 400);
            }
            if (isset($seen[$sym])) {
                return response()->json(['ok' => false, 'error' => "符号字面重复：「{$sym}」同时出现在第" . ($seen[$sym] + 1) . '行和第' . ($i + 1) . '行。重复符号会互相覆盖导致核算错乱，请改用不同字面'], 400);
            }
            $seen[$sym] = $i;
            if (!isset($it['value']) || !is_numeric($it['value']) || (float) $it['value'] < 0 || (float) $it['value'] > 1) {
                return response()->json(['ok' => false, 'error' => "「{$sym}」的计勤值必须是 0~1 的数值（1=全勤、0.5=半天、0=不计勤）"], 400);
            }
        }

        // 兼容性检查：**未归档月份**考勤中出现过的符号字面必须仍能被新符号库识别（含勾号别名容错），
        // 否则这些月份重算时对应符号被静默跳过 → 出勤少算 → 工资错误。
        // 已归档月份工资冻结不再拦截，降级为保存成功后的提示（symbolArchivedNotices）。
        $conflicts = \App\Services\PayrollCalculator::symbolConflicts($items);
        if ($conflicts) {
            return response()->json(['ok' => false, 'error' => "保存被阻止：以下符号在未归档月份的考勤中实际使用，但新符号库无法识别（会导致相应月份工资核算错误）：\n" . implode("\n", $conflicts) . "\n请先修正符号库，或先在考勤管理中重新上传使用新符号的考勤表"], 400);
        }

        return null;
    }

    public function savePayslip(Request $request): JsonResponse
    {
        return $this->saveSnapshot($request, 'payslip_config.json', ['config' => $request->input('config', [])]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        return $this->saveSnapshot($request, 'settings.json', $request->input('settings', []));
    }

    /**
     * 写配置快照。
     *
     * $replace=true 时整份覆盖（符号库等"全量提交"配置必须用整份覆盖：
     * array_replace_recursive 对数字索引数组不会截断，删除末项会不生效、删中间项会残留重复）。
     * $replace=false 保留深合并，供 settings 这类"分区局部提交"的配置使用，
     * 避免保存安全设置时把公司信息等其他分区冲掉。
     */
    private function saveSnapshot(Request $request, string $file, array $payload, bool $replace = false, ?string $warning = null): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '仅管理员可修改配置'], 403);
        if ($replace) {
            $data = $payload;
        } else {
            $old = DB::table('legacy_json_snapshots')->where('file_name', $file)->first();
            $data = $old ? ($this->jsonValue($old->payload) ?: []) : [];
            $data = array_replace_recursive($data, $payload);
        }
        DB::table('legacy_json_snapshots')->updateOrInsert(['file_name' => $file], [
            'payload' => json_encode($data, JSON_UNESCAPED_UNICODE), 'imported_at' => now(),
        ]);
        $actionMap = ['calc_rules.json' => '薪酬设置', 'symbols.json' => '符号库设置', 'payslip_config.json' => '工资条设置', 'settings.json' => '系统设置'];
        $this->logOp($request, $actionMap[$file] ?? '系统设置', "保存配置 {$file}");
        $res = ['ok' => true] + $data;
        if ($warning !== null) $res['warning'] = $warning;
        return response()->json($res);
    }

    public static function defaultSymbols(): array
    {
        return [
            ['symbol' => '√', 'name' => '正常出勤', 'in_required' => true, 'in_actual' => true, 'value' => 1, 'category' => '正常'],
            ['symbol' => '休', 'name' => '公休/休息日', 'in_required' => false, 'in_actual' => false, 'value' => 0, 'category' => '公休'],
            ['symbol' => '事', 'name' => '事假', 'in_required' => true, 'in_actual' => false, 'value' => 0, 'category' => '事假'],
            ['symbol' => '病', 'name' => '病假', 'in_required' => true, 'in_actual' => false, 'value' => 0, 'category' => '病假'],
            ['symbol' => '旷', 'name' => '旷工', 'in_required' => true, 'in_actual' => false, 'value' => 0, 'category' => '旷工'],
        ];
    }
}
