<?php

namespace Tests;

use App\Helpers\GraphQL;
use GuzzleHttp\HandlerStack;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeSonar;

abstract class TestCase extends BaseTestCase
{
    protected FakeSonar $sonar;

    protected function setUp(): void
    {
        parent::setUp();

        // Set here rather than read from .env, so that tests can never reach a real Sonar instance.
        config([
            "sonar.url" => "https://sonar.test",
            "sonar.token" => "test-token",
        ]);
        $this->sonar = new FakeSonar("test-token");
        $this->app->bind(GraphQL::class, fn () => new GraphQL(HandlerStack::create($this->sonar)));
    }
}
