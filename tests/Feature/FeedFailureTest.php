<?php

namespace Tests\Feature;

use App\Models\UsageEvent;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeedFailureTest extends TestCase
{
    private const FEED = 'https://example.test/feed';

    private const CHECK_PAGE = '<!DOCTYPE html><html><head><title>One moment, please...</title></head><body><form><input name="wsidchk"></form></body></html>';

    private const BLOCKED_TEXT = 'security software is blocking our request';

    /** @return array<string, array{string, int, array<string, string>}> */
    public static function blockPages(): array
    {
        return [
            'check page sent as a success' => [self::CHECK_PAGE, 200, []],
            'flat refusal from the check page software' => ['<html><head><title>403 Forbidden</title></head><body><hr><center>openresty</center></body></html>', 403, []],
            'cloudflare block page' => ['<html><head><title>Attention Required! | Cloudflare</title></head></html>', 403, []],
            'cloudflare challenge' => ['<html><head><title>Just a moment...</title></head></html>', 403, ['cf-mitigated' => 'challenge']],
        ];
    }

    #[Test]
    #[DataProvider('blockPages')]
    public function block_pages_are_explained_and_recorded_on_the_pdf_route(string $body, int $status, array $headers): void
    {
        Http::fake(['example.test/feed' => Http::response($body, $status, $headers)]);

        $this->get('/pdf?json=' . self::FEED)->assertStatus(422)->assertSee(self::BLOCKED_TEXT);

        $this->assertRecorded('pdf_generated', 'blocked', $status);
    }

    #[Test]
    #[DataProvider('blockPages')]
    public function block_pages_are_explained_and_recorded_on_the_form(string $body, int $status, array $headers): void
    {
        Http::fake(['example.test/feed' => Http::response($body, $status, $headers)]);

        $this->assertFormError(self::BLOCKED_TEXT);

        $this->assertRecorded('form_opened', 'blocked', $status);
    }

    #[Test]
    public function an_ordinary_refusal_is_not_called_a_block(): void
    {
        Http::fake(['example.test/feed' => Http::response('<title>403 Forbidden</title>', 403)]);

        $this->get('/pdf?json=' . self::FEED)->assertStatus(422)->assertSee('forbidden (403)');

        $this->assertRecorded('pdf_generated', 'fetch_failed', 403);
    }

    #[Test]
    public function a_working_feed_that_mentions_block_page_text_still_works(): void
    {
        Http::fake(['example.test/feed' => Http::response([
            ['name' => 'One moment, please', 'notes' => 'wsidchk', 'slug' => 'a', 'day' => 1, 'time' => '19:00', 'address' => '100 Main St', 'types' => ['O']],
        ], 200)]);

        $this->get('/pdf?json=' . self::FEED)->assertOk();
    }

    #[Test]
    public function the_form_records_the_feed_status(): void
    {
        Http::fake(['example.test/feed' => Http::response(['error' => 'HTTP/1.1 401 Unauthorized'], 401)]);

        $this->assertFormError('Data is protected');

        $this->assertRecorded('form_opened', 'fetch_failed', 401);
    }

    #[Test]
    public function the_form_records_an_unreadable_feed_as_a_parse_failure(): void
    {
        Http::fake(['example.test/feed' => Http::response('<html>Our meetings</html>', 200)]);

        $this->assertFormError('Could not parse JSON data');

        $this->assertRecorded('form_opened', 'parse_failed', null);
    }

    /** @return array<string, array{array<mixed>, string}> */
    public static function errorMessages(): array
    {
        return [
            'wordpress error' => [['code' => 'rest_forbidden', 'message' => 'Sorry, not allowed.', 'data' => ['status' => 403]], 'Sorry, not allowed.'],
            'error key' => [['error' => 'Feed disabled'], 'Feed disabled'],
            'nothing readable' => [['status' => false], 'instead of meetings'],
        ];
    }

    #[Test]
    #[DataProvider('errorMessages')]
    public function an_error_message_instead_of_meetings_is_a_failure(array $body, string $expected): void
    {
        Http::fake(['example.test/feed' => Http::response($body, 200)]);

        $this->get('/pdf?json=' . self::FEED)->assertStatus(422)->assertSee($expected);
        $this->assertRecorded('pdf_generated', 'parse_failed', null);

        $this->assertFormError($expected);
    }

    #[Test]
    public function meetings_keyed_by_id_are_still_accepted(): void
    {
        Http::fake(['example.test/feed' => Http::response([
            '12' => ['name' => 'A', 'slug' => 'a', 'day' => 1, 'time' => '19:00', 'address' => '100 Main St', 'types' => ['O']],
            '40' => ['name' => 'B', 'slug' => 'b', 'day' => 2, 'time' => '19:00', 'address' => '100 Main St', 'types' => ['O']],
        ], 200)]);

        $this->get('/pdf?json=' . self::FEED)->assertOk();

        $this->assertSame(2, UsageEvent::first()->meeting_count);
    }

    #[Test]
    public function text_from_a_feed_is_never_returned_as_a_web_page(): void
    {
        Http::fake(['example.test/feed' => Http::response('<script>alert(1)</script>', 200)]);

        $response = $this->get('/pdf?json=' . self::FEED)->assertStatus(422);

        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
    }

    private function assertFormError(string $expected): void
    {
        $this->get('/?json=' . self::FEED)
            ->assertOk()
            ->assertInertia(fn ($page) =>
                $page->component('Home')
                    ->where('screen', 1)
                    ->where('error', fn (string $error): bool => str_contains($error, $expected))
            );
    }

    private function assertRecorded(string $event, string $outcome, ?int $status): void
    {
        $row = UsageEvent::query()->latest('id')->first();

        $this->assertSame([$event, $outcome, $status], [$row->event, $row->outcome, $row->upstream_status]);
    }
}
