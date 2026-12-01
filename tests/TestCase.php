<?php

namespace Tests;

use Afsunday\HttpLens\HttpLensServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDatabase();
    }

    protected function getPackageProviders($app)
    {
        return [
            HttpLensServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('httplens.enabled', true);
        $app['config']->set('httplens.guzzle.enabled', true);
        $app['config']->set('httplens.table_name', 'http_logs');
        $app['config']->set('httplens.db_connection', 'testing');
        $app['config']->set('httplens.exclude_urls', []);
        $app['config']->set('httplens.obfuscates', ['*' => ['password', 'token']]);
        $app['config']->set('httplens.clean_days', 30);
    }

    protected function setUpDatabase(): void
    {
        Schema::create('http_logs', function (Blueprint $table) {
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
    }
}
