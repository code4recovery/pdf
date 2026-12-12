<?php

namespace Tests\Feature;

use App\Models\UsageEvent;
use App\Models\UsageMonthly;
use App\Models\User;
use App\Support\UsageReport;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UsageFailuresTest extends TestCase
{
    #[Test]
    public function guests_are_redirected_to_login(): void
    {
        $this->get('/usage/failures')->assertRedirect('/login');
    }

    #[Test]
    public function failures_page_lists_each_site(): void
    {
        UsageEvent::factory()->create(['feed_host' => 'broken.org', 'outcome' => 'blocked', 'upstream_status' => 200]);

        $this->actingAs(User::factory()->create())
            ->get('/usage/failures')
            ->assertOk()
            ->assertInertia(fn ($page) =>
                $page->component('UsageFailures', false)
                    ->has('sites', 1)
                    ->where('sites.0.host', 'broken.org')
                    ->where('sites.0.outcome', 'blocked')
            );
    }

    #[Test]
    public function a_site_shows_its_counts_latest_reason_and_last_success(): void
    {
        $host = ['feed_host' => 'mixed.org'];

        UsageEvent::factory()->create([...$host, 'created_at' => '2026-09-01 10:00:00']);
        UsageEvent::factory()->create([...$host, 'event' => 'form_opened', 'created_at' => '2026-09-03 10:00:00']);
        UsageEvent::factory()->count(3)->create([...$host, 'outcome' => 'fetch_failed', 'upstream_status' => 500, 'created_at' => '2026-09-04 10:00:00']);
        UsageEvent::factory()->create([...$host, 'event' => 'form_opened', 'outcome' => 'blocked', 'upstream_status' => 200, 'created_at' => '2026-09-05 10:00:00']);

        $this->assertSame([[
            'host' => 'mixed.org',
            'form_failures' => 1,
            'pdf_failures' => 3,
            'outcome' => 'blocked',
            'upstream_status' => 200,
            'last_failure' => '2026-09-05',
            'last_success' => '2026-09-03',
        ]], app(UsageReport::class)->failingSites());
    }

    #[Test]
    public function sites_without_feed_failures_are_left_out(): void
    {
        UsageEvent::factory()->create(['feed_host' => 'fine.org']);
        UsageEvent::factory()->create(['feed_host' => 'cover.org', 'outcome' => 'cover_rejected']);
        UsageEvent::factory()->create(['feed_host' => 'crash.org', 'outcome' => 'error']);

        $this->assertSame([], app(UsageReport::class)->failingSites());
    }

    #[Test]
    public function a_pdf_with_no_meetings_is_not_a_success(): void
    {
        UsageEvent::factory()->create(['feed_host' => 'empty.org', 'meeting_count' => 0]);
        UsageEvent::factory()->create(['feed_host' => 'empty.org', 'outcome' => 'parse_failed']);

        $this->assertNull(app(UsageReport::class)->failingSites()[0]['last_success']);
    }

    #[Test]
    public function rolled_up_months_are_included(): void
    {
        $month = ['event' => 'pdf_generated', 'source_type' => 'tsml', 'feed_hash' => str_repeat('a', 64), 'feed_host' => 'old.org', 'referrer_host' => ''];

        UsageMonthly::create([...$month, 'month' => '2026-01-01', 'outcome' => 'success', 'count' => 5]);
        UsageMonthly::create([...$month, 'month' => '2026-02-01', 'outcome' => 'parse_failed', 'count' => 4]);
        UsageEvent::factory()->create(['feed_host' => 'old.org', 'outcome' => 'fetch_failed', 'upstream_status' => 401, 'created_at' => '2026-08-09 08:00:00']);

        $this->assertSame([[
            'host' => 'old.org',
            'form_failures' => 0,
            'pdf_failures' => 5,
            'outcome' => 'fetch_failed',
            'upstream_status' => 401,
            'last_failure' => '2026-08-09',
            'last_success' => '2026-01-01',
        ]], app(UsageReport::class)->failingSites());
    }

    #[Test]
    public function sites_are_ordered_by_failures_and_unreadable_addresses_are_grouped(): void
    {
        UsageEvent::factory()->count(2)->create(['feed_host' => null, 'outcome' => 'fetch_failed']);
        UsageEvent::factory()->count(3)->create(['feed_host' => 'worse.org', 'outcome' => 'fetch_failed']);

        $this->assertSame(['worse.org', null], array_column(app(UsageReport::class)->failingSites(), 'host'));
    }
}
