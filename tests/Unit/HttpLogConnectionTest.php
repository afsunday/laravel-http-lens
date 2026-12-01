<?php

namespace Tests\Unit;

use Afsunday\HttpLens\Models\HttpLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HttpLogConnectionTest extends TestCase
{
    /** @test */
    public function it_uses_the_configured_db_connection_key()
    {
        config()->set('database.connections.httplens_testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        Schema::connection('httplens_testing')->create('httplens_http_logs', function (Blueprint $table) {
            $table->id();
            $table->string('url');
            $table->string('method');
            $table->json('request_headers')->nullable();
            $table->json('request_body')->nullable();
            $table->unsignedSmallInteger('status')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->json('response_body')->nullable();
            $table->json('response_headers')->nullable();
            $table->timestamps();
        });

        config()->set('httplens.db_connection', 'httplens_testing');
        config()->set('httplens.table_name', 'httplens_http_logs');

        $log = HttpLog::create([
            'url' => 'https://api.example.com/users',
            'method' => 'GET',
        ]);

        $this->assertSame('httplens_testing', $log->getConnectionName());
        $this->assertDatabaseHas('httplens_http_logs', [
            'url' => 'https://api.example.com/users',
        ], 'httplens_testing');
    }
}
