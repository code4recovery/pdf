<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Models\UsageEvent;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeedRateLimitTest extends TestCase
{
    /** A feed that fails straight away, so no test has to render 20 PDFs. */
    private const FORM = '/?json=https://broken.test/feed';

    private const PDF = '/pdf?json=https://broken.test/feed';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['broken.test/feed' => Http::response(null, 500)]);
    }

    #[Test]
    public function pdf_requests_over_the_limit_are_refused_without_requesting_the_feed(): void
    {
        $this->visit(self::PDF, 20, 422);

        $this->get(self::PDF)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertSee(Controller::TOO_MANY_REQUESTS_MESSAGE);

        Http::assertSentCount(20);
    }

    #[Test]
    public function form_requests_over_the_limit_return_to_the_form_with_a_message(): void
    {
        $this->visit(self::FORM, 20, 200);

        $this->get(self::FORM)
            ->assertStatus(429)
            ->assertInertia(fn ($page) =>
                $page->component('Home')
                    ->where('screen', 1)
                    ->where('error', Controller::TOO_MANY_REQUESTS_MESSAGE)
            );

        Http::assertSentCount(20);
    }

    #[Test]
    public function form_and_pdf_requests_share_one_limit(): void
    {
        $this->visit(self::FORM, 10, 200);
        $this->visit(self::PDF, 10, 422);

        $this->get(self::PDF)->assertStatus(429);
    }

    #[Test]
    public function each_visitor_has_their_own_limit(): void
    {
        $this->visit(self::PDF, 20, 422);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(self::PDF)->assertStatus(422);
    }

    #[Test]
    public function the_limit_resets_after_a_minute(): void
    {
        $this->visit(self::PDF, 20, 422);
        $this->get(self::PDF)->assertStatus(429);

        $this->travel(61)->seconds();

        $this->get(self::PDF)->assertStatus(422);
    }

    #[Test]
    public function opening_the_empty_form_does_not_count(): void
    {
        $this->visit('/', 25, 200);

        $this->get(self::FORM)->assertOk();
    }

    #[Test]
    public function refused_requests_are_not_recorded_as_usage(): void
    {
        $this->visit(self::PDF, 20, 422);
        $this->get(self::PDF)->assertStatus(429);

        $this->assertSame(20, UsageEvent::count());
    }

    private function visit(string $url, int $times, int $expectedStatus): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->get($url)->assertStatus($expectedStatus);
        }
    }
}
