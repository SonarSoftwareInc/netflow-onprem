<?php

namespace Tests\Feature\Models;

use App\Helpers\GraphQL;
use App\Models\NetflowOnPremise;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class NetflowOnPremiseTest extends TestCase
{
    private const PROGRESS = [
        "last_processed_timestamp" => "2024-08-28 14:50:00",
        "last_processed_filename" => "nfcapd.202408281445",
        "last_processed_size" => 3821,
    ];

    #[Test]
    public function progress_can_be_reported_and_read_back(): void
    {
        $netflow = $this->register();
        $netflow->fill([...self::PROGRESS, "statistics" => ["usage_records" => 2]]);

        $this->send($netflow->updateMutation());

        $this->assertSame(
            [
                "id" => (string)$netflow->id,
                "name" => "Collector",
                "ip" => "192.0.2.1",
                ...self::PROGRESS,
                "statistics" => "{\"usage_records\":2}",
            ],
            $this->send($netflow->readQuery())["netflow_on_premises"]["entities"][0]
        );
    }

    #[Test]
    public function progress_is_cleared_in_sonar_if_nothing_has_been_processed(): void
    {
        $netflow = $this->register();
        $this->send($netflow->fill([...self::PROGRESS, "statistics" => []])->updateMutation());

        $netflow->fill(array_fill_keys(array_keys(self::PROGRESS), null));
        $this->send($netflow->updateMutation());

        $registered = $this->sonar->netflowOnPremises[$netflow->id];
        $this->assertSame(
            [null, null, null],
            array_values(array_intersect_key($registered, self::PROGRESS))
        );
    }

    private function register(): NetflowOnPremise
    {
        $netflow = new NetflowOnPremise(["name" => "Collector", "ip" => "192.0.2.1"]);
        $netflow->id = $this->send($netflow->createMutation())["createNetflowOnPremise"]["id"];

        return $netflow;
    }

    private function send(array $request): array
    {
        $body = json_decode(app(GraphQL::class)->post($request)->getBody(), true);
        $this->assertArrayNotHasKey("errors", $body);

        return $body["data"];
    }
}
