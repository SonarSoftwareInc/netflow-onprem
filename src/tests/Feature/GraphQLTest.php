<?php

namespace Tests\Feature;

use App\Helpers\GraphQL;
use App\Models\NetflowOnPremise;
use GuzzleHttp\Exception\ClientException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class GraphQLTest extends TestCase
{
    #[Test]
    public function requests_are_posted_to_the_configured_instance_with_the_api_token(): void
    {
        app(GraphQL::class)->post((new NetflowOnPremise(["name" => "Collector", "ip" => "192.0.2.1"]))->createMutation());

        $this->assertCount(1, $this->sonar->requests);
        $request = $this->sonar->requests[0];
        $this->assertSame("POST", $request->getMethod());
        $this->assertSame("https://sonar.test/api/graphql", (string)$request->getUri());
        $this->assertSame("Bearer test-token", $request->getHeaderLine("Authorization"));
        $this->assertSame("application/json", $request->getHeaderLine("Content-Type"));
    }

    #[Test]
    public function an_invalid_token_is_an_error(): void
    {
        config(["sonar.token" => "expired"]);

        $this->expectException(ClientException::class);
        $this->expectExceptionCode(401);

        app(GraphQL::class)->post((new NetflowOnPremise(["name" => "Collector", "ip" => "192.0.2.1"]))->createMutation());
    }
}
