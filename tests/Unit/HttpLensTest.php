<?php

namespace Tests\Unit;

use Afsunday\HttpLens\HttpLens;
use GuzzleHttp\Psr7\Uri;
use Tests\TestCase;

class HttpLensTest extends TestCase
{
    /** @test */
    public function it_can_parse_json_content()
    {
        $jsonContent = '{"name": "Reza", "age": 30}';
        $contentType = 'application/json';

        $result = HttpLens::parseContent('request', $jsonContent, $contentType);

        $this->assertEquals(['name' => 'Reza', 'age' => 30], $result);
    }

    /** @test */
    public function it_keeps_xml_as_text()
    {
        $xmlContent = '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><name>Mehrdad</name></s:Body></s:Envelope>';

        foreach (['application/xml', 'text/xml', 'application/soap+xml'] as $contentType) {
            $this->assertSame($xmlContent, HttpLens::parseContent('request', $xmlContent, $contentType));
        }
    }

    /** @test */
    public function it_keeps_broken_json_and_json_text_as_text()
    {
        $this->assertSame('{"message": "cut o', HttpLens::parseContent('response', '{"message": "cut o', 'application/json'));
        $this->assertSame('"ok"', HttpLens::parseContent('response', '"ok"', 'application/json'));
        $this->assertSame('0', HttpLens::parseContent('response', '0', 'text/plain'));
    }

    /** @test */
    public function it_keeps_long_numbers_exact()
    {
        $result = HttpLens::parseContent('response', '{"reference": 12345678901234567890123}', 'application/json');

        $this->assertSame(['reference' => '12345678901234567890123'], $result);
    }

    /** @test */
    public function it_does_not_split_xml_or_broken_json_sent_as_form_data()
    {
        foreach (['<a><password>x</password></a>', '{"password":"x",}'] as $content) {
            $this->assertSame($content, HttpLens::parseContent('request', $content, 'application/x-www-form-urlencoded'));
        }
    }

    /** @test */
    public function it_can_parse_form_urlencoded_content()
    {
        $formContent = 'name=John&age=30&email=john@example.com';
        $contentType = 'application/x-www-form-urlencoded';

        $result = HttpLens::parseContent('request', $formContent, $contentType);

        $this->assertEquals([
            'name' => 'John',
            'age' => '30',
            'email' => 'john@example.com',
        ], $result);
    }

    /** @test */
    public function it_does_not_save_multipart_or_binary_content()
    {
        $expected = 'Not saved: binary or multipart content (6 bytes).';

        foreach (['multipart/form-data', 'image/jpeg', 'application/pdf'] as $contentType) {
            $this->assertSame($expected, HttpLens::parseContent('request', 'secret', $contentType));
        }

        $this->assertSame($expected, HttpLens::parseContent('request', "sec\0et", 'text/plain'));
    }

    /** @test */
    public function it_returns_plain_text_for_unknown_content_type()
    {
        $content = 'plain text content';
        $contentType = 'text/plain';

        $result = HttpLens::parseContent('request', $content, $contentType);

        $this->assertEquals($content, $result);
    }

    /** @test */
    public function it_returns_null_for_empty_content()
    {
        $result = HttpLens::parseContent('request', '', 'application/json');

        $this->assertNull($result);
    }

    /** @test */
    public function it_can_obfuscate_array_data()
    {
        $data = [
            'username' => 'john_doe',
            'password' => 'secret123',
            'email' => 'john@example.com',
            'token' => 'abc123xyz',
        ];

        $result = HttpLens::obfuscate($data);

        $this->assertEquals([
            'username' => 'john_doe',
            'password' => '***',
            'email' => 'john@example.com',
            'token' => '***',
        ], $result);
    }

    /** @test */
    public function it_can_obfuscate_nested_array_data()
    {
        $data = [
            'user' => [
                'name' => 'John',
                'password' => 'secret123',
                'profile' => [
                    'token' => 'abc123',
                ],
            ],
        ];

        $result = HttpLens::obfuscate($data);

        $this->assertEquals([
            'user' => [
                'name' => 'John',
                'password' => '***',
                'profile' => [
                    'token' => '***',
                ],
            ],
        ], $result);
    }

    /** @test */
    public function it_hides_values_in_text_and_keeps_the_words()
    {
        $result = HttpLens::obfuscate('Invalid password or token. password=secret123 token: abc123');

        $this->assertSame('Invalid password or token. password=*** token: ***', $result);
    }

    /** @test */
    public function it_can_obfuscate_uri_query_parameters()
    {
        $uri = new Uri('https://api.example.com/users?name=john&password=secret&token=abc123');

        $result = HttpLens::obfuscate($uri);

        $this->assertInstanceOf(Uri::class, $result);
        $this->assertSame('name=john&password=***&token=***', urldecode($result->getQuery()));
    }

    /** @test */
    public function it_hides_a_login_in_the_url()
    {
        $result = (string) HttpLens::obfuscate(new Uri('https://john:secret123@api.example.com/users'));

        $this->assertStringNotContainsString('john', $result);
        $this->assertStringNotContainsString('secret123', $result);
    }

    /** @test */
    public function it_can_use_custom_mask_for_obfuscation()
    {
        $data = ['password' => 'secret123'];
        config()->set('httplens.obfuscation_mask', '[$1 hidden]');

        $this->assertEquals(['password' => '[$1 hidden]'], HttpLens::obfuscate($data));
        $this->assertEquals('password=[$1 hidden]', HttpLens::obfuscate('password=secret123'));
    }

    /** @test */
    public function it_returns_original_data_when_no_obfuscation_keys_match()
    {
        $data = ['username' => 'john', 'email' => 'john@example.com'];

        $result = HttpLens::obfuscate($data);

        $this->assertEquals($data, $result);
    }

    /** @test */
    public function it_applies_domain_specific_obfuscation_rules()
    {
        config()->set('httplens.obfuscates', [
            '*' => ['password', 'token'],
            'api.example.com' => ['api_key', 'secret'],
        ]);

        $uri = new Uri('https://api.example.com/users');
        $data = [
            'password' => 'secret123',
            'api_key' => 'abc123',
            'secret' => 'zzz999',
            'email' => 'john@example.com',
        ];

        $result = HttpLens::obfuscate($data, $uri);

        $this->assertEquals([
            'password' => '***',
            'api_key' => '***',
            'secret' => '***',
            'email' => 'john@example.com',
        ], $result);
    }

    /** @test */
    public function it_applies_domain_rules_to_subdomains_and_ignores_spaces()
    {
        config()->set('httplens.obfuscates', httplens_rule_map('HTTPLENS_TEST_RULES', '*: password , token|*.example.com: Api_Key'));

        $data = ['password' => 'a', 'TOKEN' => 'b', 'api_key' => 'c'];

        $this->assertSame(['password' => '***', 'TOKEN' => '***', 'api_key' => '***'], HttpLens::obfuscate($data, new Uri('https://eu.example.com')));
        $this->assertSame(['password' => '***', 'TOKEN' => '***', 'api_key' => 'c'], HttpLens::obfuscate($data, new Uri('https://example.org')));
    }

    /** @test */
    public function it_hides_common_secrets_by_default()
    {
        config()->set('httplens.obfuscates', (require __DIR__ . '/../../config/httplens.php')['obfuscates']);

        $fields = ['Authorization', 'Cookie', 'Set-Cookie', 'X-Api-Key', 'password', 'secretKey', 'access_token', 'pin'];

        foreach ($fields as $field) {
            $this->assertSame([$field => '***'], HttpLens::obfuscate([$field => 'secret123']), $field);
        }
    }

    /** @test */
    public function it_parses_rule_map_from_direct_string()
    {
        $rules = httplens_rule_map('HTTPLENS_TEST_RULE_MAP', 'pass|*:password|domain1.com:api_key|domain2.com:secret');

        $this->assertEquals([
            '*' => ['pass', 'password'],
            'domain1.com' => ['api_key'],
            'domain2.com' => ['secret'],
        ], $rules);
    }
}
