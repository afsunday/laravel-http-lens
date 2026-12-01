<?php

namespace Tests\Feature;

use Afsunday\HttpLens\HttpLens;
use Afsunday\HttpLens\Models\HttpLog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\RejectionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * The connection failures and timeouts here are real. They use a local port, not a fake.
 */
class ConnectionTest extends TestCase
{
    /** @test */
    public function it_logs_a_refused_connection()
    {
        $address = $this->closedAddress();

        $this->assertConnectionFails(fn () => Http::get("http://{$address}/pay?token=SECRET&user[password]=SECRET"));

        $log = HttpLog::sole();
        $this->assertSame(0, $log->status);
        $this->assertIsInt($log->duration_ms);
        $this->assertStringContainsString('cURL error 7', $log->response_body);
        $this->assertStringContainsString("http://{$address}/pay", $log->response_body);
        $this->assertStringNotContainsString('SECRET', json_encode($log->toArray()));
    }

    /** @test */
    public function it_hides_secrets_when_the_error_contains_the_full_url()
    {
        $handler = HttpLens::middleware()(fn ($request) => Create::rejectionFor(
            new ConnectException("cURL error 28: Timed out for {$request->getUri()}", $request)
        ));

        try {
            (new Client(['handler' => $handler]))->get('https://api.example.com/pay?user%5Bpassword%5D=SECRET%20SECRET&id=5');
            $this->fail('The request should have failed.');
        } catch (ConnectException $e) {
            $this->assertStringContainsString('SECRET', $e->getMessage());
        }

        $this->assertSame(
            'cURL error 28: Timed out for https://api.example.com/pay?user[password]=***&id=5',
            HttpLog::sole()->response_body
        );
    }

    /** @test */
    public function it_logs_a_timeout_with_its_duration()
    {
        [$server, $address] = $this->silentServer();

        $this->assertConnectionFails(fn () => Http::timeout(1)->post("http://{$address}/pay", ['amount' => 100, 'password' => 'SECRET']));

        $log = HttpLog::sole();
        $this->assertSame(0, $log->status);
        $this->assertGreaterThanOrEqual(900, $log->duration_ms);
        $this->assertStringContainsString('cURL error 28', $log->response_body);
        $this->assertSame(['amount' => 100, 'password' => '***'], $log->request_body);

        fclose($server);
    }

    /** @test */
    public function it_logs_a_guzzle_timeout()
    {
        [$server, $address] = $this->silentServer();

        try {
            (new Client(['handler' => HttpLens::handlerStack(), 'timeout' => 1]))->get("http://{$address}/pay");
            $this->fail('The request should have timed out.');
        } catch (GuzzleException $e) {
            $this->assertStringContainsString('cURL error 28', $e->getMessage());
        }

        $this->assertSame(0, HttpLog::sole()->status);

        fclose($server);
    }

    /** @test */
    public function it_logs_every_retry()
    {
        $address = $this->closedAddress();

        $this->assertConnectionFails(fn () => Http::retry(3, 1)->get("http://{$address}/pay"));

        $this->assertSame([0, 0, 0], HttpLog::pluck('status')->all());
    }

    /** @test */
    public function it_logs_error_replies_and_the_app_still_gets_the_error()
    {
        Http::fake(['*' => Http::sequence()->push(['message' => 'Bad login'], 401)->push('<h1>Server error</h1>', 500)]);

        foreach ([401, 500] as $status) {
            try {
                Http::get('https://api.example.com/pay')->throw();
                $this->fail('The request should have failed.');
            } catch (RequestException $e) {
                $this->assertSame($status, $e->response->status());
            }
        }

        $this->assertSame([401, 500], HttpLog::orderBy('id')->pluck('status')->all());
        $this->assertSame([['message' => 'Bad login'], '<h1>Server error</h1>'], HttpLog::orderBy('id')->get()->pluck('response_body')->all());
    }

    /** @test */
    public function it_logs_an_error_thrown_before_the_request_is_sent()
    {
        $handler = HttpLens::middleware()(fn () => throw new RuntimeException('Blocked, token=SECRET'));

        try {
            (new Client(['handler' => $handler]))->get('https://api.example.com/pay');
            $this->fail('The error should have reached the app.');
        } catch (RuntimeException $e) {
            $this->assertSame('Blocked, token=SECRET', $e->getMessage());
        }

        $this->assertSame(0, HttpLog::sole()->status);
        $this->assertSame('Blocked, token=***', HttpLog::sole()->response_body);
    }

    /** @test */
    public function it_passes_on_a_failure_that_is_not_an_exception()
    {
        $handler = HttpLens::middleware()(fn () => Create::rejectionFor('cancelled'));

        try {
            (new Client(['handler' => $handler]))->get('https://api.example.com/pay');
            $this->fail('The failure should have reached the app.');
        } catch (RejectionException $e) {
            $this->assertSame('cancelled', $e->getReason());
        }

        $this->assertSame('cancelled', HttpLog::sole()->response_body);
    }

    protected function assertConnectionFails(callable $request): void
    {
        try {
            $request();
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('cURL error', $e->getMessage());

            return;
        }

        $this->fail('The request should have failed to connect.');
    }

    /**
     * A server that accepts connections but never replies.
     *
     * @return array{resource, string}
     */
    protected function silentServer(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');

        return [$server, stream_socket_get_name($server, false)];
    }

    /**
     * A local address with nothing listening on it.
     */
    protected function closedAddress(): string
    {
        [$server, $address] = $this->silentServer();
        fclose($server);

        return $address;
    }
}
