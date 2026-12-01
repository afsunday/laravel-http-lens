<?php

namespace Tests\Feature;

use Afsunday\HttpLens\HttpLens;
use Afsunday\HttpLens\Models\HttpLog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DomainLoggingTest extends TestCase
{
    protected const URLS = [
        'https://api.example.com/users',
        'https://eu.example.org/users',
        'https://example.org/users',
        'https://api.example.com.attacker.test/users',
        'https://other.test/?next=api.example.com',
    ];

    /** @test */
    public function it_logs_every_domain_by_default()
    {
        $this->assertSame(self::URLS, $this->loggedUrls());
    }

    /** @test */
    public function it_logs_only_the_chosen_domains()
    {
        config(['httplens.domains' => ['api.example.com', '*.example.org']]);

        $this->assertSame([self::URLS[0], self::URLS[1]], $this->loggedUrls());
    }

    /** @test */
    public function it_logs_nothing_when_the_list_is_empty()
    {
        config(['httplens.domains' => []]);

        $this->assertSame([], $this->loggedUrls());
    }

    /** @test */
    public function it_still_leaves_out_excluded_urls()
    {
        config(['httplens.domains' => ['api.example.com', 'other.test'], 'httplens.exclude_urls' => ['api.example.com/users']]);

        $this->assertSame([self::URLS[4]], $this->loggedUrls());
    }

    /** @test */
    public function it_reads_the_domains_from_the_env_file()
    {
        $this->assertSame(['*'], httplens_csv('HTTPLENS_TEST_DOMAINS', '*'));

        try {
            $_SERVER['HTTPLENS_TEST_DOMAINS'] = ' api.example.com, *.example.org ,';
            $this->assertSame(['api.example.com', '*.example.org'], httplens_csv('HTTPLENS_TEST_DOMAINS', '*'));

            $_SERVER['HTTPLENS_TEST_DOMAINS'] = '';
            $this->assertSame([], httplens_csv('HTTPLENS_TEST_DOMAINS', '*'));
        } finally {
            unset($_SERVER['HTTPLENS_TEST_DOMAINS']);
        }
    }

    /** @test */
    public function it_uses_the_same_domains_for_guzzle()
    {
        config(['httplens.domains' => ['api.example.com']]);

        $stack = HttpLens::handlerStack();
        $stack->setHandler(new MockHandler([new Response, new Response]));
        $client = new Client(['handler' => $stack]);

        $client->get(self::URLS[0]);
        $client->get(self::URLS[3]);

        $this->assertSame([self::URLS[0]], HttpLog::pluck('url')->all());
    }

    /**
     * @return array<int, string>
     */
    protected function loggedUrls(): array
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        foreach (self::URLS as $url) {
            $this->assertTrue(Http::get($url)->json('ok'));
        }

        return HttpLog::orderBy('id')->pluck('url')->all();
    }
}
