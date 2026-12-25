<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * payroll_staff 补索引：
 *  - name：工资条公开查询、重名消歧按姓名检索，此前全表扫描
 *  - deleted：几乎所有人员查询都有 where('deleted', false)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_staff', function (Blueprint $table) {
            $table->index('name', 'idx_staff_name');
            $table->index('deleted', 'idx_staff_deleted');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_staff', function (Blueprint $table) {
            $table->dropIndex('idx_staff_name');
            $table->dropIndex('idx_staff_deleted');
        });
    }
};
