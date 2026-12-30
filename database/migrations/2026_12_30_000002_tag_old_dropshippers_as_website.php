<?php

use App\Service\MarketingSourceService;
use Illuminate\Database\Migrations\Migration;

// Dropshippers who registered before marketing channels were counted: channel = website (the owner's decision).
return new class extends Migration
{
    public function up(): void
    {
        app(MarketingSourceService::class)->tagOldDropshippers();
    }

    public function down(): void
    {
        // Rows without a link and without an answer were only made here.
        \Illuminate\Support\Facades\DB::table('user_sources')->where('channel', 'website')
            ->whereNull('link_channel')->whereNull('heard_from')->delete();
    }
};
