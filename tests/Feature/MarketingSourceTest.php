<?php

namespace Tests\Feature;

use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Marketing channels: visits and registrations per channel, and the admin report. */
class MarketingSourceTest extends TestCase
{
    use RefreshDatabase;

    private function h(string $type): array
    {
        $user = User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => 0]);

        return ['Authorization' => 'Bearer '.ApiTokenService::create($user, ['basic'])['plain']];
    }

    private function visit(string $visitor, string $channel, array $more = [], array $headers = [])
    {
        return $this->postJson('/api/activity/track', ['action' => 'channel_visit', 'visitor' => $visitor, 'channel' => $channel] + $more, $headers);
    }

    private function register(array $extra = []): User
    {
        static $n = 0;
        $n++;
        $id = $this->postJson('/api/dropshipper-register', $extra + [
            'name' => "New {$n}", 'email' => "ms{$n}@test.com", 'phone' => '0181100'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'password' => 'secret12',
        ])->assertCreated()->json('data.user.id');

        return User::findOrFail($id);
    }

    public function test_a_visit_counts_once_a_day_and_bots_members_and_junk_do_not(): void
    {
        $this->visit('visitor-1111', 'fb_comment', ['campaign' => 'eid<script> offer', 'page' => '/take-care?x=1', 'referrer' => 'l.facebook.com'])->assertNoContent();
        $this->visit('visitor-1111', 'fb_comment', ['campaign' => 'eid<script> offer']);
        $this->visit('visitor-1111', 'youtube');
        $this->visit('visitor-2222', 'fb_comment', [], ['User-Agent' => 'facebookexternalhit/1.1']);
        $this->visit('visitor-3333', 'fb_comment', [], $this->h('dropshipper'));
        $this->visit('visitor-4444', 'made_up')->assertStatus(422);
        $this->visit('<b>', 'fb_comment')->assertStatus(422);

        $this->assertSame(2, DB::table('marketing_visits')->count());
        $this->assertDatabaseHas('marketing_visits', ['channel' => 'fb_comment', 'campaign' => 'eidscript offer', 'page' => '/take-care', 'referrer' => 'l.facebook.com']);
    }

    public function test_the_link_decides_the_channel_then_the_answer(): void
    {
        $at = now()->getTimestampMs();
        $link = $this->register(['source' => ['channel' => 'yt_comment', 'campaign' => 'video-5', 'page' => '/take-care', 'at' => $at], 'heard_from' => 'whatsapp']);
        $answer = $this->register(['source' => ['channel' => 'website', 'at' => $at], 'heard_from' => 'fb_comment']);
        $direct = $this->register(['source' => ['channel' => 'website', 'at' => $at]]);
        $junk = $this->register(['source' => 'x', 'heard_from' => ['a']]);
        $odd = $this->register(['source' => ['channel' => 'fb_page', 'campaign' => ['a'], 'page' => ['b'], 'referrer' => 5, 'at' => '99999999999999999999']]);

        $this->assertSame('yt_comment', DB::table('user_sources')->where('user_id', $link->id)->value('channel'));
        $this->assertSame('fb_comment', DB::table('user_sources')->where('user_id', $answer->id)->value('channel'));
        $this->assertSame('website', DB::table('user_sources')->where('user_id', $direct->id)->value('channel'));
        $this->assertDatabaseMissing('user_sources', ['user_id' => $junk->id]);
        $this->assertNull(DB::table('user_sources')->where('user_id', $odd->id)->value('visited_at'));
    }

    public function test_old_dropshippers_are_tagged_as_website_and_later_ones_are_not_touched(): void
    {
        $user = fn ($type, $at) => User::factory()->create(['user_type' => $type, 'created_at' => $at]);
        $old = $user('dropshipper', now()->subDays(10));
        $vendor = $user('vendor', now()->subDays(10));
        $this->visit('visitor-1111', 'fb_post');
        $known = $this->register(['source' => ['channel' => 'fb_post']]);
        $app = $user('dropshipper', now()->addMinute());

        $service = app(\App\Service\MarketingSourceService::class);
        $this->assertSame([1, 0], [$service->tagOldDropshippers(), $service->tagOldDropshippers()]);
        $this->assertSame('website', DB::table('user_sources')->where('user_id', $old->id)->value('channel'));
        $this->assertSame('fb_post', DB::table('user_sources')->where('user_id', $known->id)->value('channel'));
        $this->assertSame(0, DB::table('user_sources')->whereIn('user_id', [$vendor->id, $app->id])->count());

        $today = now('Asia/Dhaka');
        $by = collect($service->report($today->copy()->subDays(20)->toDateString(), $today->copy()->addDay()->toDateString())['channels'])->keyBy('channel');
        $this->assertSame([1, 1], [$by['website']['registered'], $by['website']['before_tracking']]);
        $this->assertSame([1, 0], [$by['fb_post']['registered'], $by['fb_post']['before_tracking']]);
    }

    public function test_report_follows_people_from_visit_to_delivered_order(): void
    {
        $this->visit('visitor-1111', 'fb_post', ['campaign' => 'a']);
        $this->visit('visitor-1111', 'fb_post', ['campaign' => 'b']);
        $this->visit('visitor-2222', 'fb_post', ['campaign' => 'a']);
        $buyer = $this->register(['source' => ['channel' => 'fb_post', 'campaign' => 'a']]);
        $buyer->forceFill(['banned' => 0])->save();
        $buyer->orders()->createMany([['status' => 9], ['status' => 1]]);
        $this->register(['heard_from' => 'fb_post']);
        $this->register(); // e.g. the mobile app

        $data = $this->getJson('/api/marketing-sources/report', $this->h('admin'))->assertOk()
            ->assertJsonPath('data.total.visitors', 2)->assertJsonPath('data.total.registered', 3)->json('data');
        $by = collect($data['channels'])->keyBy('channel');
        $post = $by['fb_post'];
        $this->assertSame([2, 2, 1, 1, 1, 1, 2, 1], [$post['visitors'], $post['registered'], $post['by_answer'], $post['active'], $post['ordered'], $post['got_delivery'], $post['orders'], $post['delivered_orders']]);
        $this->assertSame(['a', 2, 1], [$post['campaigns'][0]['campaign'], $post['campaigns'][0]['visitors'], $post['campaigns'][0]['registered']]);
        $this->assertSame(1, $by['unknown']['registered']);
        $this->assertCount(3, $data['people']);

        $this->getJson('/api/marketing-sources/report?date_from=2026-01-05&date_to=2026-01-01', $this->h('admin'))->assertStatus(422);
        $this->getJson('/api/marketing-sources/report', $this->h('dropshipper'))->assertForbidden();
        $this->getJson('/api/marketing-sources/report')->assertUnauthorized();
    }
}
