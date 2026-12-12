<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Models\UsageEvent;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs a real server on this machine, because the check happens inside curl and never runs for a faked response.
 */
class PrivateAddressTest extends TestCase
{
    private Process $server;

    private int $port;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->log = tempnam(sys_get_temp_dir(), 'feed-log');
        $this->server = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, base_path('tests/Fixtures/private-feed.php')], null, ['FEED_LOG' => $this->log]);
        $this->server->start();
        $this->server->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'started'));
    }

    protected function tearDown(): void
    {
        $this->server->stop(0);
        unlink($this->log);

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function privateHosts(): array
    {
        return ['address' => ['127.0.0.1'], 'name' => ['localhost'], 'address as a number' => ['2130706433']];
    }

    #[Test]
    #[DataProvider('privateHosts')]
    public function feeds_on_private_addresses_are_refused_before_anything_is_sent(string $host): void
    {
        $url = "http://{$host}:{$this->port}/feed";

        $this->get('/pdf?json=' . $url)->assertStatus(422)->assertSee(Controller::PRIVATE_ADDRESS_MESSAGE, false);
        $this->get('/?json=' . $url)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('screen', 1)->where('error', Controller::PRIVATE_ADDRESS_MESSAGE));

        $this->assertSame([], $this->requestsReceived());
        $this->assertSame(['fetch_failed', 'fetch_failed'], UsageEvent::query()->pluck('outcome')->all());
    }

    #[Test]
    public function private_addresses_work_in_local_development(): void
    {
        $this->app['env'] = 'local';

        $this->get("/pdf?json=http://127.0.0.1:{$this->port}/feed")->assertOk();

        $this->assertSame(['/feed'], $this->requestsReceived());
    }

    /**
     * No public site can be used here, so the first address is waved through as if it were public.
     */
    #[Test]
    public function a_redirect_to_a_private_address_is_refused(): void
    {
        Http::fake(function ($request, array $options) use (&$check) {
            $check = $options['curl'][CURLOPT_PREREQFUNCTION];

            return Http::response([], 200);
        });
        $this->get('/?json=https://example.test/feed');

        $calls = 0;
        $firstAllowed = function (...$arguments) use (&$calls, $check): int {
            return ++$calls === 1 ? CURL_PREREQFUNC_OK : $check(...$arguments);
        };

        try {
            (new Client())->get("http://127.0.0.1:{$this->port}/redirect", ['curl' => [CURLOPT_PREREQFUNCTION => $firstAllowed]]);
            $this->fail('The redirect was followed.');
        } catch (GuzzleException) {
            $this->assertSame(['/redirect'], $this->requestsReceived());
        }
    }

    #[Test]
    public function only_web_addresses_are_requested(): void
    {
        $response = $this->get('/pdf?json=file://' . base_path('composer.json'));

        $response->assertStatus(422);
        $this->assertStringNotContainsString('laravel/framework', $response->getContent());
    }

    /** @return list<string> */
    private function requestsReceived(): array
    {
        return file($this->log, FILE_IGNORE_NEW_LINES);
    }
}
