<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hire Experts: the expert reports that the work is finished; the admin then checks and closes the job. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->timestamp('work_done_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->dropColumn('work_done_at');
        });
    }
};
