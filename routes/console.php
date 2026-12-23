<?php

use App\Service\CarrybeeCatchUpService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('carrybee:catch-up {--limit= : Max consignments to check} {--consignment= : Check one consignment id now} {--dry-run : Show what CarryBee reports without changing anything}', function (CarrybeeCatchUpService $catchUp) {
    $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
    $summary = $catchUp->run($limit, $this->option('consignment') ?: null, (bool) $this->option('dry-run'));
    if ($this->option('dry-run')) {
        $this->warn('Dry run: nothing was changed.');
    }

    $this->info("Checked {$summary['checked']}, updated {$summary['updated']}, failed {$summary['failed']}.");
    foreach ($summary['details'] as $row) {
        $line = ($row['consignment_id'] ?? '?') . ' -> ' . (isset($row['events']) ? implode(' | ', $row['events']) : ($row['error'] ?? $row['note'] ?? 'no change'));
        $this->line('  ' . $line);
    }
})->purpose('Ask CarryBee for the current state of quiet consignments and apply it');

Artisan::command('carrybee:reconcile {--account= : platform or vendor-{id}; all accounts when empty} {--refresh : Fetch stored paid invoices again}', function (\App\Service\CarrybeeReconcileService $reconcile) {
    // Old CarryBee accounts are synced together with their vendor's main account.
    $keys = $this->option('account') ? [$this->option('account')] : collect(app(\App\Service\CarrybeeInvoiceReportService::class)->accounts())->filter(fn ($a) => empty($a['old']))->pluck('key')->all();
    foreach ($keys as $key) {
        $r = $reconcile->syncAccount($key, (bool) $this->option('refresh'));
        $changed = collect($r['orders'])->filter(fn ($o) => !empty($o['changes']))->count();
        $flags = collect($r['orders'])->sum(fn ($o) => count($o['flags']));
        $this->info("{$key}: {$r['invoices']} invoices, {$r['lines']} lines fetched, " . count($r['orders']) . " orders checked, {$changed} corrected, {$flags} flagged.");
        if ($r['error']) {
            $this->warn("  {$r['error']}");
        }
    }
})->purpose('Match order payouts with CarryBee final invoices');

Artisan::command('facebook:check-pages', function (\App\Service\FacebookGraphService $graph) {
    // Every connected page: does Facebook still accept its token? If not, mark it and tell the dropshipper.
    $ok = $broken = $skipped = 0;
    \App\Models\FacebookPage::where(fn ($q) => $q->where('status', \App\Models\FacebookPage::STATUS_CONNECTED)->orWhereNull('status'))
        ->orderBy('id')->chunkById(100, function ($pages) use ($graph, &$ok, &$broken, &$skipped) {
            foreach ($pages as $page) {
                try {
                    $graph->verifyPage($page);
                    $ok++;
                } catch (\App\Service\FacebookApiException $e) {
                    if ($e->needsReconnect()) {
                        $page->markNeedsReconnect($e->getMessage());
                        $broken++;
                    } else {
                        $skipped++; // Facebook hiccup: try again tomorrow, don't alarm the user
                    }
                } catch (\Throwable) {
                    $skipped++;
                }
            }
        });
    $this->info("Facebook pages: {$ok} fine, {$broken} need reconnect, {$skipped} could not be checked.");
})->purpose('Check connected Facebook pages and alert dropshippers whose page must be reconnected');

Artisan::command('seller-team:verify {--dry-run : Only list who would get a seller code}', function (\App\Service\SellerTeamService $team) {
    // One-time backfill (safe to re-run): dropshippers who already have 10+ delivered orders get their seller code.
    $done = 0;
    \App\Models\User::where('user_type', 'dropshipper')->whereNull('seller_verified_at')->orderBy('id')
        ->chunkById(200, function ($users) use ($team, &$done) {
            foreach ($users as $u) {
                $n = $team->deliveredOrders($u->id);
                if ($n < \App\Service\SellerTeamService::ORDERS_TO_VERIFY) {
                    continue;
                }
                if ($this->option('dry-run')) {
                    $this->line("  #{$u->id} {$u->name}: {$n} delivered");
                } else {
                    $team->checkVerification($u);
                }
                $done++;
            }
        });
    $this->info(($this->option('dry-run') ? 'Would verify ' : 'Verified ') . "{$done} dropshipper(s).");
})->purpose('Give seller codes to dropshippers who already have 10 delivered orders');

// Nursing funnel: inactive dropshippers → leads; orders again → lead closed as reactivated;
// nursing cases moved on from their delivered / completed orders (safety net for the order hook).
Artisan::command('leads:sync-inactive', function (\App\Service\NursingService $nursing) {
    $stats = $nursing->syncInactiveLeads();
    $moved = 0;
    \App\Models\NursingCase::whereNotIn('stage', ['dropped', 'professional'])->get()
        ->each(function ($case) use ($nursing, &$moved) {
            $before = $case->stage;
            $nursing->syncProgress($case);
            $moved += $case->fresh()->stage !== $before ? 1 : 0;
        });
    $this->info("Inactive leads: {$stats['created']} created, {$stats['reopened']} reopened, {$stats['reactivated']} reactivated, {$stats['skipped']} skipped. Nursing cases moved: {$moved}.");
})->purpose('Add inactive dropshippers to the leads list and move nursing cases on from their orders');

// Needs the server cron: * * * * * php /path/to/artisan schedule:run
/* ---------------------------------------------------------------- dropshipper activity */

Artisan::command('activity:sync-types', function (\App\Service\ActivityEventService $events) {
    $this->info('Activity types in sync: ' . $events->syncTypes());
})->purpose('Copy the trackable dropshipper actions from ActivityEventCatalog into activity_event_types');

Artisan::command('activity:rollup {--day= : Dhaka date (Y-m-d)} {--today : Only today} {--days=2 : How many past days to rebuild}', function (\App\Service\ActivityEventService $events) {
    if ($this->option('day')) {
        $events->rollup($this->option('day'));
        $this->info('Rolled up ' . $this->option('day'));

        return;
    }
    if ($this->option('today')) {
        $events->rollup(now('Asia/Dhaka')->toDateString());
        $this->info('Rolled up today');

        return;
    }
    $events->syncTypes();
    // Yesterday and the day before (late batches), then today.
    for ($i = max(1, (int) $this->option('days')); $i >= 0; $i--) {
        $day = now('Asia/Dhaka')->subDays($i)->toDateString();
        $events->rollup($day);
        $this->line("  {$day} done");
    }
})->purpose('Build daily activity summaries from the raw dropshipper events');

Artisan::command('activity:prune', function (\App\Service\ActivityEventService $events) {
    $r = $events->prune();
    $this->info('Partitions dropped: ' . (implode(', ', $r['partitions_dropped']) ?: 'none') . "; raw rows deleted: {$r['raw_deleted']}; daily user rows deleted: {$r['daily_user_rows_deleted']}");
})->purpose('Delete raw activity older than 90 days and per-dropshipper summaries older than 12 months');

Artisan::command('activity:partition', function (\App\Service\ActivityEventService $events) {
    $added = $events->ensurePartitions(2);
    $this->info($added ? 'Added partitions: ' . implode(', ', $added) : 'Partitions already in place (or the table is not partitioned).');
})->purpose('Create monthly partitions for activity_events ahead of time');

// Claude for admins: only accounts added here, on the server, can connect. See docs/claude-connector.md.
Artisan::command('connector:admin-add {account : Email or user id of the admin}', function () {
    $account = trim((string) $this->argument('account'));
    $user = ctype_digit($account) ? \App\Models\User::find((int) $account) : \App\Models\User::where('email', $account)->first();
    if (!$user || !$user->canManagePlatformAccounts()) {
        $this->error('No active admin account found for this. Use the email or the user id of an admin.');

        return 1;
    }
    $secret = \App\Service\Connector\Totp::newSecret();
    $this->info("Admin: {$user->name} (user {$user->id})");
    $this->line('1. Open Google Authenticator (or a similar app) on your phone, tap +, then "Enter a setup key".');
    $this->line('2. Account name: ResellerBrain Admin. Key: ' . implode(' ', str_split($secret, 4)) . '. Type: Time based.');
    $this->line('Do not share this key or send it in a chat.');
    if (\App\Service\Connector\Totp::matchingStep($secret, (string) $this->ask('3. Type the 6-digit code the app shows now')) === null) {
        $this->error('The code is not right, so nothing was saved. Delete that entry in the app and run this command again.');

        return 1;
    }
    \App\Models\ConnectorAdmin::updateOrCreate(['user_id' => $user->id], ['totp_secret' => $secret, 'totp_last_step' => null]);
    app(\App\Service\Connector\ConnectorAuthService::class)->disconnect($user, \App\Service\Connector\ConnectorAudience::Admin);
    \App\Models\ConnectorAdminLog::note($user->id, 'added to the list', 'On the server');
    $this->info('Done. This admin can now connect Claude with the address ' . \App\Service\Connector\ConnectorAudience::Admin->resourceUrl());

    return 0;
})->purpose('Let one admin account connect Claude, with codes from an authenticator app');

Artisan::command('connector:admin-remove {account : Email or user id}', function () {
    $account = trim((string) $this->argument('account'));
    $user = ctype_digit($account) ? \App\Models\User::find((int) $account) : \App\Models\User::where('email', $account)->first();
    if (!$user || !\App\Models\ConnectorAdmin::where('user_id', $user->id)->delete()) {
        $this->error('This account is not on the list.');

        return 1;
    }
    app(\App\Service\Connector\ConnectorAuthService::class)->disconnect($user, \App\Service\Connector\ConnectorAudience::Admin);
    \App\Models\ConnectorAdminLog::note($user->id, 'removed from the list', 'On the server');
    $this->info("Removed {$user->name}. Claude is disconnected for this account.");

    return 0;
})->purpose('Stop one admin account from connecting Claude and end its connections');

Schedule::command('leads:sync-inactive')->dailyAt('08:00')->withoutOverlapping()->onOneServer();
Schedule::command('facebook:check-pages')->dailyAt('09:00')->withoutOverlapping()->onOneServer();
Schedule::command('carrybee:catch-up')->everyThirtyMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('carrybee:reconcile')->dailyAt('04:30')->withoutOverlapping()->onOneServer();

// Dropshipper activity (Dhaka time): nightly summaries, near-live today, monthly cleanup and partitions
Schedule::command('activity:rollup')->dailyAt('00:20')->timezone('Asia/Dhaka')->withoutOverlapping()->onOneServer();
Schedule::command('activity:rollup --today')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('activity:prune')->monthlyOn(1, '03:10')->timezone('Asia/Dhaka')->withoutOverlapping()->onOneServer();
Schedule::command('activity:partition')->monthlyOn(25, '03:30')->timezone('Asia/Dhaka')->withoutOverlapping()->onOneServer();
