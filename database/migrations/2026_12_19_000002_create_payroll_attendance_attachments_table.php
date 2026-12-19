<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_attendance_attachments')) return;
        Schema::create('payroll_attendance_attachments', function (Blueprint $table) {
            $table->id();
            $table->string('project_name', 120)->default('');
            $table->string('year_month', 7)->default('');
            $table->string('original_name', 255)->default('');
            $table->string('file_name', 255);
            $table->string('thumb_name', 255)->nullable();
            $table->string('mime', 60)->default('');
            $table->unsignedBigInteger('size')->default(0);
            $table->string('note', 255)->default('');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('uploader_name', 120)->default('');
            $table->timestamps();
            $table->index(['year_month', 'project_name'], 'idx_att_ym_project');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_attendance_attachments');
    }
};
