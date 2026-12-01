<?php

namespace Tests\Feature;

use Afsunday\HttpLens\HttpLens;
use Afsunday\HttpLens\HttpLensServiceProvider;
use Afsunday\HttpLens\Models\HttpLog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Logging must never change or break the app's request.
 */
class SafetyTest extends TestCase
{
    /** @test */
    public function the_request_works_when_the_table_is_missing()
    {
        Exceptions::fake();
        Schema::drop('http_logs');
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::post('https://api.example.com/pay', ['password' => 'SECRET'])->json('ok'));

        Exceptions::assertReportedCount(1);
        Exceptions::assertNotReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'SECRET'));
    }

    /** @test */
    public function the_request_works_when_the_table_is_dropped_before_the_reply()
    {
        Exceptions::fake();
        Http::fake(function () {
            Schema::drop('http_logs');

            return Http::response(['ok' => true]);
        });

        $this->assertTrue(Http::get('https://api.example.com/pay')->json('ok'));
    }

    /** @test */
    public function the_request_works_when_reporting_fails_too()
    {
        Schema::drop('http_logs');
        Http::fake(['*' => Http::response(['ok' => true])]);
        $this->app[ExceptionHandler::class]->reportable(fn (\Throwable $e) => throw new RuntimeException('The log file is read-only.'));

        $this->assertTrue(Http::get('https://api.example.com/pay')->json('ok'));
    }

    /** @test */
    public function an_error_reporter_that_sends_requests_does_not_loop()
    {
        Schema::drop('http_logs');
        Http::fake(['*' => Http::response(['ok' => true])]);
        $this->app[ExceptionHandler::class]->reportable(function (\Throwable $e) {
            Http::post('https://alerts.example.com', ['text' => 'An error happened']);

            return false;
        });

        $this->assertTrue(Http::get('https://api.example.com/pay')->json('ok'));
        Http::assertSentCount(2);
    }

    /** @test */
    public function logging_works_again_after_a_failure()
    {
        Exceptions::fake();
        Http::fake(['*' => Http::response(['ok' => true])]);

        config(['httplens.table_name' => 'missing']);
        Http::get('https://api.example.com/first');
        config(['httplens.table_name' => 'http_logs']);
        Http::get('https://api.example.com/second');

        $this->assertSame(['https://api.example.com/second'], HttpLog::pluck('url')->all());
    }

    /** @test */
    public function the_status_is_saved_when_the_reply_cannot_be()
    {
        Exceptions::fake();
        DB::statement("CREATE TRIGGER reject_big BEFORE UPDATE ON http_logs WHEN length(NEW.response_body) > 100 BEGIN SELECT RAISE(ABORT, 'too big'); END");
        Http::fake(['*' => Http::response(str_repeat('a', 500), 502)]);

        $this->assertSame(500, strlen(Http::get('https://api.example.com/pay')->body()));

        $log = HttpLog::sole();
        $this->assertSame(502, $log->status);
        $this->assertIsInt($log->duration_ms);
        $this->assertSame('Not saved: the response could not be stored.', $log->response_body);
    }

    /** @test */
    public function a_streamed_reply_is_not_read()
    {
        $body = new NoSeekStream(Utils::streamFor('streamed reply'));
        $response = $this->client(new Response(200, [], $body))->get('https://api.example.com/file', ['stream' => true]);

        $this->assertSame('streamed reply', $response->getBody()->getContents());

        $this->client(new Response(200, [], 'seekable reply'))->get('https://api.example.com/file', ['stream' => true]);

        $this->assertSame(
            array_fill(0, 2, 'Not saved: the body is streamed or too large.'),
            HttpLog::all()->pluck('response_body')->all()
        );
    }

    /** @test */
    public function a_request_body_that_can_only_be_read_once_is_still_sent()
    {
        $sent = null;
        $handler = HttpLens::middleware()(function ($request) use (&$sent) {
            $sent = $request->getBody()->getContents();

            return Create::promiseFor(new Response);
        });

        (new Client(['handler' => $handler]))->post('https://api.example.com/file', [
            'body' => new NoSeekStream(Utils::streamFor('upload once')),
        ]);

        $this->assertSame('upload once', $sent);
        $this->assertSame('Not saved: the body is streamed or too large.', HttpLog::sole()->request_body);
        $this->assertNull(HttpLog::sole()->response_body);
    }

    /** @test */
    public function the_position_of_each_body_is_put_back()
    {
        $body = Utils::streamFor('0123456789');
        $body->seek(4);

        $response = $this->client(new Response(200, [], $body))->get('https://api.example.com/file');

        $this->assertSame('456789', $response->getBody()->getContents());
        $this->assertSame('0123456789', HttpLog::sole()->response_body);
    }

    /** @test */
    public function bodies_that_are_too_large_are_not_saved()
    {
        config(['httplens.max_body_size' => 10]);
        Http::fake(['*' => Http::response('12345678901')]);

        $response = Http::withBody('1234567890', 'text/plain')->post('https://api.example.com/file');

        $this->assertSame('12345678901', $response->body());
        $this->assertSame('1234567890', HttpLog::sole()->request_body);
        $this->assertSame('Not saved: the body is streamed or too large.', HttpLog::sole()->response_body);
    }

    /** @test */
    public function excluded_content_types_win_over_an_extractor()
    {
        config([
            'httplens.extractors' => ['*' => PathExtractor::class],
            'httplens.response_body_exclude_content_types' => ['Text/Csv'],
        ]);
        Http::fake(['*' => Http::response('a,b', 200, ['Content-Type' => 'text/csv; charset=utf-8'])]);

        Http::get('https://api.example.com/file');

        $this->assertSame(['content excluded by configuration'], HttpLog::sole()->response_body);
    }

    /** @test */
    public function replies_and_urls_with_invalid_characters_are_saved()
    {
        Http::fake(['*' => Http::response("Pay\xB1ment failed", 400, ['X-Note' => "caf\xE9"])]);

        Http::get('https://api.example.com/pay?name=%B1');

        $this->assertSame(400, HttpLog::sole()->status);
        $this->assertSame('Pay?ment failed', HttpLog::sole()->response_body);
        $this->assertTrue(mb_check_encoding(HttpLog::sole()->url, 'UTF-8'));
    }

    /** @test */
    public function long_urls_fit_their_column_and_secrets_in_them_are_hidden()
    {
        Http::fake(['*' => Http::response('ok')]);

        Http::get('https://john:SECRET@api.example.com/' . str_repeat('a', 3000));
        Http::get('https://api.example.com/?user[password]=SECRET&token=SECRET%20SECRET&data[token]=SECRET&data=1');
        Http::get('https://api.example.com/?' . rawurlencode('{"password":"SECRET"}'));

        $urls = HttpLog::pluck('url');
        $this->assertStringNotContainsString('SECRET', $urls->implode(' '));
        $this->assertLessThanOrEqual(2048, $urls->map(fn ($url) => mb_strlen($url))->max());
    }

    /** @test */
    public function sensitive_headers_are_hidden()
    {
        config(['httplens.obfuscates' => ['*' => ['authorization', 'set-cookie', 'token']]]);
        Http::fake(['*' => Http::response('ok', 302, [
            'Set-Cookie' => ['a=SECRET', 'b=SECRET'],
            'Location' => 'https://example.com/?token=SECRET',
        ])]);

        Http::withToken('SECRET')->withoutRedirecting()->get('https://api.example.com/pay');

        $log = HttpLog::sole();
        $this->assertStringNotContainsString('SECRET', json_encode($log->toArray()));
        $this->assertSame(['***'], $log->request_headers['Authorization']);
        $this->assertSame(['***', '***'], $log->response_headers['Set-Cookie']);
    }

    /** @test */
    public function the_apps_own_guzzle_client_is_kept()
    {
        $this->app->forgetInstance(Client::class);
        $this->app->bind(Client::class, fn () => new Client(['base_uri' => 'https://own.example.com']));

        (new HttpLensServiceProvider($this->app))->register();

        $this->assertSame('https://own.example.com', (string) $this->app->make(Client::class)->getConfig('base_uri'));
    }

    /** @test */
    public function a_rollback_keeps_the_log_when_it_has_its_own_connection()
    {
        $file = tempnam(sys_get_temp_dir(), 'httplens');
        config(['database.connections.httplens' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''], 'httplens.db_connection' => 'httplens']);
        $migration = require __DIR__ . '/../../database/migrations/create_spy_http_logs_table.php.stub';
        $migration->up();
        $migration = require __DIR__ . '/../../database/migrations/add_duration_ms_to_spy_http_logs_table.php.stub';
        $migration->up();
        Http::fake(['*' => Http::response('ok')]);

        try {
            DB::transaction(function () {
                Http::get('https://api.example.com/pay');

                throw new RuntimeException('Roll back');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(1, HttpLog::count());
        $this->assertSame(0, DB::connection('testing')->table('http_logs')->count());

        DB::purge('httplens');
        unlink($file);
    }

    protected function client(Response ...$responses): Client
    {
        $stack = HttpLens::handlerStack();
        $stack->setHandler(new MockHandler($responses));

        return new Client(['handler' => $stack]);
    }
}
