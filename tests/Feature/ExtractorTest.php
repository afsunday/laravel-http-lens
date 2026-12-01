<?php

namespace Tests\Feature;

use Afsunday\HttpLens\Extractor;
use Afsunday\HttpLens\Models\HttpLog;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Tests\TestCase;

class ExtractorTest extends TestCase
{
    /** @test */
    public function it_saves_what_the_domain_extractor_returns()
    {
        config(['httplens.extractors' => ['api.example.com' => PathExtractor::class]]);
        Http::fake(['*' => Http::response(['id' => 7, 'noise' => 'x'], 201)]);

        Http::post('https://api.example.com/users', ['name' => 'John', 'noise' => 'x']);
        Http::post('https://other.test/users', ['name' => 'John']);

        [$custom, $default] = HttpLog::orderBy('id')->get()->all();

        $this->assertSame(['sent' => 'John', 'to' => '/users'], $custom->request_body);
        $this->assertSame(['id' => 7, 'status' => 201, 'from' => '/users'], $custom->response_body);
        $this->assertSame(['name' => 'John'], $default->request_body);
        $this->assertSame(['id' => 7, 'noise' => 'x'], $default->response_body);
    }

    /** @test */
    public function it_uses_the_default_for_a_method_the_extractor_leaves_out()
    {
        config(['httplens.extractors' => ['*.example.com' => ResponseOnlyExtractor::class]]);
        Http::fake(['*' => Http::response(['id' => 7])]);

        Http::post('https://api.example.com/users', ['name' => 'John', 'password' => 'SECRET']);

        $log = HttpLog::first();
        $this->assertSame(['name' => 'John', 'password' => '***'], $log->request_body);
        $this->assertSame('shortened', $log->response_body);
    }

    /** @test */
    public function it_uses_the_first_matching_extractor()
    {
        config(['httplens.extractors' => [
            'api.example.com' => PathExtractor::class,
            '*' => ResponseOnlyExtractor::class,
        ]]);
        Http::fake(['*' => Http::response(['id' => 7])]);

        Http::get('https://api.example.com/users');
        Http::get('https://other.test/users');

        [$first, $second] = HttpLog::orderBy('id')->get()->all();
        $this->assertSame(7, $first->response_body['id']);
        $this->assertSame('shortened', $second->response_body);
    }

    /** @test */
    public function it_still_hides_sensitive_values_the_extractor_returns()
    {
        config(['httplens.extractors' => ['*' => LeakyExtractor::class]]);
        Http::fake(['*' => Http::response('ok')]);

        Http::post('https://api.example.com/users', ['a' => 1]);

        $log = HttpLog::first();
        $this->assertSame(['login' => ['password' => '***', 'user' => 'john']], $log->request_body);
        $this->assertSame('token=***', $log->response_body);
    }

    /** @test */
    public function it_reads_xml_inside_soap_and_hides_the_login()
    {
        config(['httplens.extractors' => ['bank.example.com' => BankExtractor::class]]);

        $login = '<PaymentRequest><reference>TESTREF001</reference><clientid>SECRET+/==</clientid>'
            . '<username>SECRET&amp;1</username><password>SECRET</password></PaymentRequest>';
        $request = '<soapenv:Envelope xmlns:pay="http://bank.example.com/payments"><soapenv:Body><pay:CheckPayment>'
            . '<pay:data>' . htmlspecialchars($login) . '</pay:data></pay:CheckPayment></soapenv:Body></soapenv:Envelope>';
        $reply = '<soap:Envelope><soap:Body><CheckPaymentResponse><CheckPaymentResult>'
            . '&lt;Response&gt;&lt;Code&gt;99&lt;/Code&gt;&lt;Message&gt;Wrong username or password&lt;/Message&gt;&lt;/Response&gt;'
            . '</CheckPaymentResult></CheckPaymentResponse></soap:Body></soap:Envelope>';

        Http::fake(['*' => Http::response($reply, 200, ['Content-Type' => 'text/xml; charset=utf-8'])]);

        $received = Http::withBody($request, 'text/xml')->post('https://bank.example.com/payments');

        $this->assertSame($reply, $received->body());
        Http::assertSent(fn ($sent) => $sent->body() === $request);

        $log = HttpLog::first();
        $this->assertStringNotContainsString('SECRET', json_encode($log->toArray()));
        $this->assertStringContainsString('<reference>TESTREF001</reference>', $log->request_body);
        $this->assertStringContainsString('<clientid>***</clientid>', $log->request_body);
        $this->assertStringContainsString('<username>***</username><password>***</password>', $log->request_body);
        $this->assertStringContainsString('<Code>99</Code><Message>Wrong username or password</Message>', $log->response_body);
    }

    /** @test */
    public function it_gives_the_extractor_copies_so_the_app_still_gets_its_data()
    {
        config(['httplens.extractors' => ['*' => GreedyExtractor::class]]);
        Http::fake(['*' => Http::response('the reply')]);

        $response = Http::withBody('the request', 'text/plain')->post('https://api.example.com/users');

        $this->assertSame('the reply', $response->toPsrResponse()->getBody()->getContents());
        Http::assertSent(fn ($sent) => $sent->toPsrRequest()->getBody()->getContents() === 'the request');

        $log = HttpLog::first();
        $this->assertSame('the request', $log->request_body);
        $this->assertSame('the reply', $log->response_body);
    }

    /** @test */
    public function it_never_saves_or_reports_the_body_when_an_extractor_fails()
    {
        Exceptions::fake();
        Http::fake(['*' => Http::response('SECRET reply')]);

        foreach ([BrokenExtractor::class, 'App\\MissingExtractor', ['not a class']] as $extractor) {
            config(['httplens.extractors' => ['*' => $extractor]]);

            $response = Http::withBody('SECRET request', 'text/plain')->post('https://api.example.com/users');

            $this->assertSame('SECRET reply', $response->body());
        }

        $this->assertCount(3, $logs = HttpLog::all());

        foreach ($logs as $log) {
            $this->assertSame(200, $log->status);
            $this->assertSame('Not saved: the body could not be read.', $log->request_body);
            $this->assertSame('Not saved: the body could not be read.', $log->response_body);
        }

        Exceptions::assertReportedCount(6);
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'ExtractorTest.php:'));
        Exceptions::assertNotReported(fn (RuntimeException $e) => str_contains((string) $e, 'SECRET'));
    }
}

class PathExtractor extends Extractor
{
    public function request(string $body, RequestInterface $request): mixed
    {
        return ['sent' => json_decode($body)?->name ?? null, 'to' => $request->getUri()->getPath()];
    }

    public function response(string $body, ResponseInterface $response, RequestInterface $request): mixed
    {
        return ['id' => json_decode($body)->id, 'status' => $response->getStatusCode(), 'from' => $request->getUri()->getPath()];
    }
}

class ResponseOnlyExtractor extends Extractor
{
    public function response(string $body, ResponseInterface $response, RequestInterface $request): mixed
    {
        return 'shortened';
    }
}

class LeakyExtractor extends Extractor
{
    public function request(string $body, RequestInterface $request): mixed
    {
        return collect(['login' => (object) ['password' => 'SECRET', 'user' => 'john']]);
    }

    public function response(string $body, ResponseInterface $response, RequestInterface $request): mixed
    {
        return 'token=SECRET';
    }
}

class BankExtractor extends Extractor
{
    public function request(string $body, RequestInterface $request): mixed
    {
        return $this->xml($body, ['clientid', 'username', 'password']);
    }

    public function response(string $body, ResponseInterface $response, RequestInterface $request): mixed
    {
        return $this->xml($body);
    }
}

class GreedyExtractor extends Extractor
{
    public function request(string $body, RequestInterface $request): mixed
    {
        $content = $request->getBody()->getContents();
        $request->getBody()->close();

        return $content;
    }

    public function response(string $body, ResponseInterface $response, RequestInterface $request): mixed
    {
        $content = $response->getBody()->getContents();
        $response->getBody()->close();
        $request->getBody()->close();

        return $content;
    }
}

class BrokenExtractor extends Extractor
{
    public function request(string $body, RequestInterface $request): mixed
    {
        throw new RuntimeException("Could not read {$body}");
    }

    public function response(string $body, ResponseInterface $response, RequestInterface $request): mixed
    {
        throw new RuntimeException("Could not read {$body}");
    }
}
