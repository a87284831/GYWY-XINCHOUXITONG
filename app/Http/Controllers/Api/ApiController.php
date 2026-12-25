<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class ApiController extends Controller
{
    protected function account(Request $request): ?object
    {
        $token = trim((string) $request->header('X-Token'));
        if ($token === '') {
            return null;
        }
        $accountId = Cache::get('payroll_api_token:' . $token);
        if (!$accountId) {
            return null;
        }
        return DB::table('payroll_accounts')->where('id', $accountId)->first();
    }

    protected function requireAccount(Request $request): mixed
    {
        $account = $this->account($request);
        return $account ?: response()->json(['ok' => false, 'error' => '未登录'], 401);
    }

    /**
     * 权限点断言：admin 与 * 直通，其余按 payroll_roles.permissions 判定。
     * 只鉴权不改数据；项目范围隔离仍由各接口的 isProjectScope() 负责，二者叠加生效。
     * PAYROLL_PERM_ENFORCE=false 时进入观察模式：越权只记日志不拦截，供紧急回退用。
     */
    protected function requirePerm(Request $request, string $perm): mixed
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if (($account->role ?? '') === 'admin') return $account;

        $role  = DB::table('payroll_roles')->where('role_key', $account->role)->first();
        $perms = $role ? ($this->jsonValue($role->permissions) ?: []) : [];
        if (in_array('*', $perms, true) || in_array($perm, $perms, true)) return $account;

        if (!env('PAYROLL_PERM_ENFORCE', true)) {
            \Illuminate\Support\Facades\Log::warning('perm.observe', [
                'user' => $account->username, 'role' => $account->role,
                'perm' => $perm, 'path' => $request->path(),
            ]);
            return $account;
        }
        return response()->json(['ok' => false, 'error' => '无权限执行该操作'], 403);
    }

    protected function isProjectScope(object $account): bool
    {
        $role = DB::table('payroll_roles')->where('role_key', $account->role)->first();
        return $role?->scope === 'project';
    }

    protected function jsonValue(?string $value, mixed $default = []): mixed
    {
        if ($value === null || $value === '') {
            return $default;
        }
        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
    }

    protected function tokenFor(object $account): string
    {
        $token = Str::random(64);
        Cache::put('payroll_api_token:' . $token, $account->id, now()->addHours(8));
        return $token;
    }

    /** 写入平台操作日志（op_logs，与采购/登录日志同表），失败不影响主流程 */
    protected function logOp(Request $request, string $action, string $detail = ''): void
    {
        try {
            $account = $this->account($request);
            DB::table('op_logs')->insert([
                'user_id' => $account ? (int) $account->id : 0,
                'username' => $account ? mb_substr((string) ($account->username ?: $account->name), 0, 50) : '系统',
                'role' => $account ? mb_substr((string) $account->role, 0, 20) : '-',
                'action' => mb_substr($action, 0, 50),
                'detail' => mb_substr($detail, 0, 500),
                'created_at' => DB::raw('CURRENT_TIMESTAMP'),
            ]);
        } catch (\Throwable $e) {
            // 日志失败不影响主流程
        }
    }

    protected function cellValue(object $sheet, int $column, int $row): mixed
    {
        $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column) . $row;
        $cell = $sheet->getCell($coordinate);
        // 公式单元格返回计算值（模板统计列带 COUNTIF 公式时，上传解析需读结果而非公式字符串）
        if (str_starts_with((string) $cell->getValue(), '=')) {
            try {
                $v = $cell->getCalculatedValue();
                return $v;
            } catch (\Throwable $e) {
                return null;
            }
        }
        return $cell->getValue();
    }
}
