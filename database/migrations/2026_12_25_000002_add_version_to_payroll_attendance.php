<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * payroll_attendance 增加乐观锁版本号：
 * 在线编辑并发保存时，后提交者若基于旧版本则拒绝，避免整块 rows 覆盖丢失他人修改。
 * 存量数据默认 0，前端读到 0 后保存即从 1 开始递增，向后兼容。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_attendance', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(0)->after('locked_by');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_attendance', function (Blueprint $table) {
            $table->dropColumn('version');
        });
    }
};
