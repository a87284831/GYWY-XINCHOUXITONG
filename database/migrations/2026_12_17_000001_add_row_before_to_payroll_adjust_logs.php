<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 微调日志补充「调整前」关键合计快照（row_before）：
 * 前端微调日志需要展示「调整前实发 → 调整后实发」对比，旧表只存了 row_after。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_adjust_logs') && !Schema::hasColumn('payroll_adjust_logs', 'row_before')) {
            Schema::table('payroll_adjust_logs', function (Blueprint $table) {
                $table->json('row_before')->nullable()->comment('微调前关键合计快照（gross/net/actual_tax/soc_total）');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payroll_adjust_logs') && Schema::hasColumn('payroll_adjust_logs', 'row_before')) {
            Schema::table('payroll_adjust_logs', function (Blueprint $table) {
                $table->dropColumn('row_before');
            });
        }
    }
};
