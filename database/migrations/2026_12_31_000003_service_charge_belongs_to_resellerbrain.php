<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The service charge of an ad job is ResellerBrain's and only an admin sets it. Until now fee_flat / fee_slabs were what the expert typed and
 * the dropshipper paid them + a percent. They now hold the final charge, so what dropshippers see stays the same. fee_markup_percent is not used any more.
 */
return new class extends Migration
{
    private const OLD = 'expert_fees_before_2026_12_31'; // to go back

    public function up(): void
    {
        DB::transaction(function () {
            if (DB::table('app_settings')->where('key', self::OLD)->exists()) {
                return; // never add the percent twice
            }
            $general = (float) (DB::table('app_settings')->where('key', 'expert_fee_markup_percent')->value('value') ?? 5);
            $old = [];
            foreach (DB::table('marketer_profiles')->whereNotNull('fee_model')->get(['id', 'fee_flat', 'fee_slabs', 'fee_markup_percent']) as $p) {
                $percent = (float) ($p->fee_markup_percent ?? $general);
                $final = fn ($fee) => (float) ceil(round((float) $fee * (1 + $percent / 100), 2));
                $slabs = $p->fee_slabs ? json_decode($p->fee_slabs, true) : null;
                $old[$p->id] = ['fee_flat' => $p->fee_flat, 'fee_slabs' => $p->fee_slabs];
                DB::table('marketer_profiles')->where('id', $p->id)->update([
                    'fee_flat' => $p->fee_flat === null ? null : $final($p->fee_flat),
                    'fee_slabs' => $slabs ? json_encode(array_map(fn ($s) => ['fee' => $final($s['fee'])] + $s, $slabs)) : $p->fee_slabs,
                ]);
            }
            DB::table('app_settings')->insert(['key' => self::OLD, 'value' => json_encode($old), 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            foreach (json_decode((string) DB::table('app_settings')->where('key', self::OLD)->value('value'), true) ?: [] as $id => $fees) {
                DB::table('marketer_profiles')->where('id', $id)->update($fees);
            }
            DB::table('app_settings')->where('key', self::OLD)->delete();
        });
    }
};
