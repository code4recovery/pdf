<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeedRequestTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function feedRoutes(): array
    {
        return ['form' => ['/'], 'pdf' => ['/pdf']];
    }

    #[Test]
    #[DataProvider('feedRoutes')]
    public function meeting_feeds_are_requested_over_ipv4(string $route): void
    {
        $meetings = json_decode(file_get_contents(base_path('tests/Fixtures/meetings.json')), true);

        $options = $this->captureRequestOptions($meetings, fn () => $this->get($route . '?json=https://example.test/feed')->assertOk());

        $this->assertSame('v4', $options['force_ip_resolve'] ?? null);
    }

    #[Test]
    #[DataProvider('feedRoutes')]
    public function google_sheets_requests_keep_the_default_ip_version(string $route): void
    {
        $sheet = ['values' => [['Day', 'Time', 'Types', 'Name'], ['Monday', '7:00 PM', 'Open', 'Test Group']]];

        $options = $this->captureRequestOptions($sheet, fn () => $this->get($route . '?json=' . urlencode('https://docs.google.com/spreadsheets/d/ABC/edit')));

        $this->assertArrayNotHasKey('force_ip_resolve', $options);
    }

    /**
     * @param  array<mixed>  $body
     * @return array<string, mixed> The options the single outgoing request was sent with
     */
    private function captureRequestOptions(array $body, callable $visit): array
    {
        $captured = [];

        Http::fake(function (Request $request, array $options) use (&$captured, $body) {
            $captured[] = $options;

            return Http::response($body, 200);
        });

        $visit();

        $this->assertCount(1, $captured);

        return $captured[0];
    }
}
