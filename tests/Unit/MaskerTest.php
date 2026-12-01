<?php

namespace Tests\Unit;

use Afsunday\HttpLens\Support\Masker;
use Tests\TestCase;

class MaskerTest extends TestCase
{
    /** @test */
    public function it_hides_values_in_every_text_format()
    {
        $cases = [
            'xml' => '<password>SECRET</password>',
            'xml with a prefix' => '<ns:password>SECRET</ns:password>',
            'xml with attributes' => '<password type="a>b" old="SECRET">SECRET</password>',
            'xml in capitals' => "<PASSWORD>\nSECRET\n</PASSWORD >",
            'xml cdata' => '<password><![CDATA[SECRET<b>SECRET</b>]]></password>',
            'xml attribute' => '<login password="SECRET"/>',
            'escaped xml' => '<x>&lt;password&gt;SECRET&lt;/password&gt;</x>',
            'escaped xml with a prefix' => '<x>&lt;a:password b="c"&gt;SECRET&lt;/a:password&gt;</x>',
            'double escaped xml' => '<x>&amp;lt;password&amp;gt;SECRET&amp;lt;/password&amp;gt;</x>',
            'xml cut off' => '<x><password>SECRET and SECRET',
            'json' => '{"password":"SECRET","a":1,}',
            'json with spaces' => '{"password" : "SECRET SECRET",}',
            'json with quotes inside' => '{"password":"SECRET\"SECRET",}',
            'json number' => '{"token":12345SECRET,}',
            'json cut off' => '{"a":1,"password":"SECRET SECR',
            'json inside a json string' => '"{\"password\":\"SECRET SECRET\",\"a\":1}"',
            'form' => 'a=1&password=SECRET&b=2',
            'form with brackets' => 'user[password]=SECRET&user%5Btoken%5D=SECRET',
            'plain text' => 'password: SECRET',
            'plain text with an and sign' => 'password: SEC&SECRET',
            'php array' => "'password' => 'SECRET SECRET',",
            'bearer' => 'token: Bearer SECRET',
            'invalid characters' => "\xB1\x31 password=SECRET",
        ];

        foreach ($cases as $name => $text) {
            $hidden = $this->masker()->maskText($text);

            $this->assertStringNotContainsString('SECR', $hidden, $name);
            $this->assertStringContainsString('***', $hidden, $name);
        }
    }

    /** @test */
    public function it_keeps_everything_else_readable()
    {
        $cases = [
            'Invalid username or password',
            '<Code>99</Code><Message>Wrong username or password</Message>',
            '<password/><name>John</name>',
            '<password /><name>John</name>',
            '&lt;password /&gt;&lt;name&gt;John&lt;/name&gt;',
            '<password-hint>first pet</password-hint>',
            '<passwords>2</passwords>',
            'password_hint=first-pet&my-token=1',
            '<input name="password" value="John">',
            '<label>Password:</label> <b>John</b>',
        ];

        foreach ($cases as $text) {
            $this->assertSame($text, $this->masker()->maskText($text));
        }
    }

    /** @test */
    public function it_hides_only_the_value()
    {
        $cases = [
            '<a><ns:password x="1">SECRET</ns:password><b>1</b></a>' => '<a><ns:password>***</ns:password><b>1</b></a>',
            '&lt;password&gt;SECRET&lt;/password&gt;&lt;b&gt;1' => '&lt;password&gt;***&lt;/password&gt;&lt;b&gt;1',
            '{"password":"SECRET","a":1,}' => '{"password":"***","a":1,}',
            'a=1&password=SECRET&b=2' => 'a=1&password=***&b=2',
            'cURL error 28: Timed out for https://example.com/?token=SECRET&b=2' => 'cURL error 28: Timed out for https://example.com/?token=***&b=2',
        ];

        foreach ($cases as $text => $expected) {
            $this->assertSame($expected, $this->masker()->maskText($text));
            $this->assertSame($expected, $this->masker()->maskText($expected));
        }
    }

    /** @test */
    public function it_hides_values_in_text_inside_arrays()
    {
        $data = [
            'xml' => '<password>SECRET</password>',
            'nested' => ['json' => '{"token":"SECRET"}'],
            'token' => ['SECRET', ['deep' => 'SECRET']],
            'number' => 5,
            'nothing' => null,
        ];

        $hidden = $this->masker()->mask($data);

        $this->assertStringNotContainsString('SECRET', json_encode($hidden));
        $this->assertSame(['***', '***'], $hidden['token']);
        $this->assertSame(5, $hidden['number']);
        $this->assertNull($hidden['nothing']);
    }

    /** @test */
    public function it_hides_before_cutting_long_text()
    {
        config()->set('httplens.field_max_length', 30);

        $this->assertSame('<password>***</password>' . str_repeat('a', 6) . '...', $this->masker()->mask('<password>' . str_repeat('SECRET', 50) . '</password>' . str_repeat('a', 50)));
    }

    /** @test */
    public function it_handles_large_text()
    {
        $secret = str_repeat('SECRET \\" <b> ', 70000);

        foreach (["<password>{$secret}</password>", "password='{$secret}'", json_encode(['password' => $secret]), "<password>{$secret}"] as $text) {
            $this->assertStringNotContainsString('SECRET', $this->masker()->maskText($text));
        }
    }

    /** @test */
    public function it_saves_nothing_when_hiding_fails()
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');

        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');

            $this->assertSame(Masker::FAILED, $this->masker()->maskText('<a><password>SECRET</password></a>'));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }

    protected function masker(): Masker
    {
        return new Masker(['password', 'token'], '***');
    }
}
