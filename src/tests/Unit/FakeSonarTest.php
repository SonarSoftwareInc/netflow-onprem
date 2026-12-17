<?php

namespace Tests\Unit;

use App\Helpers\GraphQL;
use App\Models\NetflowOnPremise;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * There is no real Sonar instance to test against, so the fake has to notice requests that Sonar would reject.
 */
final class FakeSonarTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function requestsSonarRejects(): array
    {
        $create = "mutation m(\$input: CreateNetflowOnPremiseMutationInput) { createNetflowOnPremise(input: \$input) { id } }";
        $collector = ["name" => "Collector", "ip" => "192.0.2.1"];

        return [
            "unknown operation" => ["query q { netflow_collectors { entities { id } } }", [], "no query or mutation"],
            "unknown returned field" => [str_replace("{ id }", "{ id port }", $create), $collector, "does not have"],
            "unknown input field" => [$create, [...$collector, "port" => 2055], "does not accept"],
            "missing input field" => [$create, ["name" => "Collector"], "requires 'ip'"],
            "invalid input value" => [$create, [...$collector, "ip" => "collector.example"], "invalid ip"],
            "wrong input type" => [str_replace("CreateNetflow", "UpdateNetflow", $create), $collector, "Wrong input type"],
            "missing id" => ["mutation m { deleteNetflowOnPremise(id: ) { success } }", [], "requires an id"],
        ];
    }

    #[Test]
    #[DataProvider("requestsSonarRejects")]
    public function requests_that_sonar_would_reject_fail_the_test(string $query, array $input, string $reason): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($reason);

        app(GraphQL::class)->post(["query" => $query, "variables" => ["input" => $input]]);
    }

    #[Test]
    public function ids_are_returned_as_strings_and_only_requested_fields_are_included(): void
    {
        $netflow = new NetflowOnPremise(["name" => "Collector", "ip" => "192.0.2.1"]);

        $response = app(GraphQL::class)->post($netflow->createMutation());

        $this->assertSame(
            ["data" => ["createNetflowOnPremise" => ["id" => "501", "name" => "Collector", "ip" => "192.0.2.1"]]],
            json_decode($response->getBody(), true)
        );
    }
}
