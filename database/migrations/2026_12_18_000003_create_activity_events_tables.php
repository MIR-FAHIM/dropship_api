<?php

use App\Service\ActivityEventService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dropshipper-panel activity (page visits and button actions), built for high volume.
 *
 *   activity_event_types   lookup: which actions exist (2-byte id per row instead of text)
 *   activity_pages         lookup: page paths, numbers removed (/app/productdetails/683 -> /app/productdetails/:id)
 *   activity_events        raw rows, ~30 bytes each, kept 90 days, one MySQL partition per month
 *   activity_daily_totals  per day x action: events + unique users (kept forever, for charts)
 *   activity_daily_pages   per day x page: views + visitors (kept forever)
 *   activity_daily_users   per day x dropshipper x action: count (kept 12 months, for "who" lists)
 *
 * Times are stored in UTC like the rest of the app; reports use Dhaka days.
 * users.id is INT on this project, so user columns are unsignedInteger without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_event_types', function (Blueprint $table) {
            $table->smallIncrements('id');
            $table->string('code', 60)->unique();
            $table->string('section', 20)->index();
            $table->string('label_bn', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('activity_pages', function (Blueprint $table) {
            $table->smallIncrements('id');
            $table->string('path', 120)->unique();
            $table->timestamp('created_at')->nullable();
        });

        // Raw events. The primary key includes created_at so MySQL can split the table by month.
        $mysql = DB::getDriverName() === 'mysql';
        Schema::create('activity_events', function (Blueprint $table) use ($mysql) {
            if ($mysql) {
                $table->unsignedBigInteger('id', true);   // auto increment, primary key is (id, created_at) below
            } else {
                $table->id();                             // SQLite (tests): plain key, no partitions
            }
            $table->dateTime('created_at');
            $table->unsignedInteger('user_id');
            $table->unsignedSmallInteger('event_type_id');
            $table->unsignedSmallInteger('page_id')->nullable();
            $table->unsignedInteger('subject_id')->nullable();   // product / order / ... id
            $table->string('value', 80)->nullable();             // search words, tab, period ...
            $table->unsignedTinyInteger('device')->default(0);   // 0 unknown, 1 mobile, 2 desktop, 3 app

            if ($mysql) {
                // With an explicit primary command Laravel does not add "primary key" to the id column itself.
                $table->primary(['id', 'created_at']);
            }
            $table->index('created_at');
            $table->index(['user_id', 'created_at']);
            $table->index(['event_type_id', 'created_at']);
        });

        Schema::create('activity_daily_totals', function (Blueprint $table) {
            $table->date('day');
            $table->unsignedSmallInteger('event_type_id');
            $table->unsignedInteger('events')->default(0);
            $table->unsignedInteger('unique_users')->default(0);
            $table->primary(['day', 'event_type_id']);
        });

        Schema::create('activity_daily_pages', function (Blueprint $table) {
            $table->date('day');
            $table->unsignedSmallInteger('page_id');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('visitors')->default(0);
            $table->primary(['day', 'page_id']);
        });

        Schema::create('activity_daily_users', function (Blueprint $table) {
            $table->date('day');
            $table->unsignedInteger('user_id');
            $table->unsignedSmallInteger('event_type_id');
            $table->unsignedInteger('count')->default(0);
            $table->primary(['day', 'user_id', 'event_type_id']);
            $table->index(['event_type_id', 'day']);
            $table->index(['user_id', 'day']);
        });

        // One partition per month (this month + the next 2, then a catch-all). MySQL only;
        // other databases (tests) keep a normal table and are pruned with DELETE.
        if ($mysql) {
            DB::statement(ActivityEventService::initialPartitionSql());
        }

        app(ActivityEventService::class)->syncTypes();
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_daily_users');
        Schema::dropIfExists('activity_daily_pages');
        Schema::dropIfExists('activity_daily_totals');
        Schema::dropIfExists('activity_events');
        Schema::dropIfExists('activity_pages');
        Schema::dropIfExists('activity_event_types');
    }
};
