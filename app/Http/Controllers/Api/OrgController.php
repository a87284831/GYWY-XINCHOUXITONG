<?php

namespace App\Http\Controllers\Api;

use App\Services\OrgService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrgController extends ApiController
{
    public function __construct(private readonly OrgService $org) {}

    /** GET /api/org/tree — 组织树（含各节点人数统计） */
    public function tree(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $nodes = DB::table('org_nodes')->orderBy('sort_order')->get()->all();
        $staff = DB::table('payroll_staff')->select('org_id', 'deleted', 'project_name')->get();
        $counts = ['in' => [], 'out' => []];
        foreach ($staff as $s) {
            if ($s->org_id === null) continue;
            $key = (int)$s->org_id;
            $counts['in'][$key] = ($counts['in'][$key] ?? 0) + ((bool)$s->deleted ? 0 : 1);
            $counts['out'][$key] = ($counts['out'][$key] ?? 0) + ((bool)$s->deleted ? 1 : 0);
        }
        $byParent = [];
        foreach ($nodes as $n) {
            $byParent[(string)($n->parent_id ?? 'root')][] = $n;
        }
        $build = function ($parentId) use (&$build, $byParent, $counts) {
            $list = $byParent[$parentId] ?? [];
            $out = [];
            foreach ($list as $n) {
                if (!empty($n->hidden)) continue; // 隐藏节点：整棵子树不显示
                $children = $build((string)$n->id);
                $id = (int)$n->id;
                $out[] = [
                    'id' => $id, 'parent_id' => $n->parent_id, 'type' => $n->type, 'name' => $n->name,
                    'code' => $n->code, 'manager_staff_id' => $n->manager_staff_id,
                    'sort_order' => $n->sort_order, 'enabled' => (bool)$n->enabled,
                    'hidden' => (bool)($n->hidden ?? false),
                    'contact' => $n->contact, 'phone' => $n->phone, 'address' => $n->address,
                    'aliases' => $this->jsonValue($n->aliases) ?: [], 'note' => $n->note,
                    'path' => $this->org->path($id),
                    'count_in' => $counts['in'][$id] ?? 0, 'count_out' => $counts['out'][$id] ?? 0,
                    'children' => $children,
                ];
            }
            return $out;
        };
        $tree = $build('root');
        // 项目档案信息并入 project 节点供右侧详情展示
        return response()->json(['ok' => true, 'tree' => $tree,
            'projects' => DB::table('payroll_projects')->orderBy('id')->get()]);
    }

    // 组织架构手动维护接口（createNode/updateNode/moveNode/setStatus/deleteNode/migrate/moveStaff）
    // 已于 2026-12-09 整体移除：组织架构数据只由钉钉同步写入，手动调动曾直接改写
    // payroll_staff.project_name（影响核算项目归属）且会被次日同步静默覆盖。
    // 只读接口保留：tree / staffUnder / transferLogs（历史调动记录）/ positions / staffOptions / accountsPending。

    /** GET /api/org/staff?node_id=..&kw=.. — 节点下人员（含子孙），带部门筛选 */
    public function staffUnder(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $query = DB::table('payroll_staff');
        if ($this->isProjectScope($account)) {
            $query->where('project_name', $account->project_name);
        } elseif ($request->filled('project')) {
            $query->where('project_name', $request->string('project'));
        }
        if ($request->filled('org_id')) {
            $ids = $this->org->descendants((int)$request->input('org_id'));
            $query->whereIn('org_id', $ids);
        } elseif ($request->filled('dept')) {
            $query->where('dept_path', 'like', '%' . $request->string('dept') . '%');
        }
        if ($request->filled('kw')) {
            $kw = $request->string('kw');
            $query->where(fn($q) => $q->where('name', 'like', '%' . $kw . '%')
                ->orWhere('position', 'like', '%' . $kw . '%'));
        }
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        $rows = $query->orderBy('project_name')->orderBy('name')->get();
        $staff = $rows->map(fn($row) => [
            'id' => $row->legacy_id, 'name' => $row->name, 'project' => $row->project_name,
            'position' => $row->position ?: '', 'status' => $row->status ?: '正式',
            'org_id' => $row->org_id, 'dept_path' => $row->dept_path, 'leader_id' => $row->leader_id,
            'deleted' => (bool)$row->deleted,
            'category' => \App\Services\StaffCategory::derive((array)$row, date('Y-m-d')),
            'fixed_monthly' => (float)$row->fixed_monthly, 'base_salary' => (float)$row->base_salary,
        ]);
        return response()->json(['ok' => true, 'staff' => $staff]);
    }

    /** GET /api/org/transfer-logs?staff_id=.. — 人员调动履历（历史记录只读，调动已改为钉钉同步唯一来源） */
    public function transferLogs(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $query = DB::table('org_transfer_logs')->orderByDesc('id');
        if ($request->filled('staff_id')) $query->where('staff_legacy_id', (int)$request->input('staff_id'));
        return response()->json(['ok' => true, 'logs' => $query->limit(200)->get()]);
    }

    /** GET /api/org/positions?node_id=.. — 部门常用岗位（去重自该部门人员） */
    public function positions(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $query = DB::table('payroll_staff')->whereNotNull('position')->where('position', '!=', '');
        if ($request->filled('node_id')) {
            $query->whereIn('org_id', $this->org->descendants((int)$request->input('node_id')));
        } elseif ($request->filled('project')) {
            $query->where('project_name', $request->string('project'));
        }
        $positions = $query->distinct()->pluck('position')->values()->all();
        return response()->json(['ok' => true, 'positions' => $positions]);
    }

    /** GET /api/org/staff-options — 可选人员（含部门/岗位），供选领导/选人绑定 */
    public function staffOptions(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $query = DB::table('payroll_staff')->where('deleted', false);
        // 离职人员不进选人下拉（口径与核算一致：钉钉离职名单 status='离职' 为权威，PayrollCalculator 同源）
        $query->where(fn($q) => $q->whereNull('status')->orWhere('status', '<>', '离职'));
        if ($this->isProjectScope($account)) $query->where('project_name', $account->project_name);
        if ($request->filled('kw')) {
            $kw = $request->string('kw');
            $query->where(fn($q) => $q->where('name', 'like', '%' . $kw . '%')
                ->orWhere('position', 'like', '%' . $kw . '%'));
        }
        // 不设 limit：截断会让部分项目的人在下拉里消失（生产 1408 人曾因 limit(300) 只见 6/18 个项目）
        $rows = $query->orderBy('project_name')->orderBy('name')->get();
        return response()->json(['ok' => true, 'staff' => $rows->map(function ($r) {
            $d = $this->jsonValue($r->data) ?: [];
            return [
                'id' => $r->legacy_id, 'name' => $r->name, 'project' => $r->project_name,
                'position' => $r->position ?: '', 'dept_path' => $r->dept_path,
                'level' => (string) ($d['level'] ?? ''),
                'department' => (string) ($d['department'] ?? ($r->dept_path ?? '')),
                'hire_date' => (string) ($r->hire_date ?? ''),
                'regular_date' => (string) ($r->regular_date ?? ''),
                'fixed_monthly' => (string) ($r->fixed_monthly ?? ''),
                'base_salary' => (string) ($r->base_salary ?? ''),
                'emergency_contact' => (string) ($d['emergency_contact'] ?? ''),
                'emergency_phone' => (string) ($d['emergency_phone'] ?? ''),
                'education' => (string) ($d['education'] ?? ''),
                'ethnicity' => (string) ($d['ethnicity'] ?? ''),
            ];
        })]);
    }

    /** GET /api/org/accounts-pending — 待关联账号清单 */
    public function accountsPending(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $pending = DB::table('payroll_accounts')->where('username', '!=', 'admin')
            ->whereNull('staff_id')->get();
        return response()->json(['ok' => true, 'accounts' => $pending->map(fn($a) => [
            'id' => $a->legacy_id, 'username' => $a->username, 'name' => $a->name,
            'role' => $a->role, 'enabled' => (bool)$a->enabled,
        ])]);
    }
}
