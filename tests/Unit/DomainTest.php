<?php

namespace Tests\Unit;

use Afsunday\HttpLens\Support\Domain;
use PHPUnit\Framework\TestCase;

class DomainTest extends TestCase
{
    /** @test */
    public function it_matches_all_one_or_sub_domains()
    {
        $this->assertTrue(Domain::matches('*', 'api.example.com'));
        $this->assertTrue(Domain::matches('api.example.com', 'api.example.com'));
        $this->assertTrue(Domain::matches(' API.Example.com ', 'api.example.COM.'));
        $this->assertTrue(Domain::matches('*.example.com', 'api.example.com'));
        $this->assertTrue(Domain::matches('*.example.com', 'eu.api.example.com'));
    }

    /** @test */
    public function it_accepts_a_full_url_and_uses_only_its_host()
    {
        $this->assertTrue(Domain::matches('https://api.example.com:8443/v1?a=b', 'api.example.com'));
        $this->assertTrue(Domain::matches('localhost:8000', 'localhost'));
        $this->assertTrue(Domain::matches('https://*.example.com/v1', 'api.example.com'));
    }

    /** @test */
    public function it_does_not_match_other_or_lookalike_domains()
    {
        $this->assertFalse(Domain::matches('example.com', 'api.example.com'));
        $this->assertFalse(Domain::matches('example.com', 'badexample.com'));
        $this->assertFalse(Domain::matches('example.com', 'example.com.attacker.test'));
        $this->assertFalse(Domain::matches('*.example.com', 'example.com'));
        $this->assertFalse(Domain::matches('*.example.com', 'badexample.com'));
        $this->assertFalse(Domain::matches('', 'example.com'));
        $this->assertFalse(Domain::matches('', ''));
    }
}
