<?php

namespace Tests\Feature\Commands;

use App\Models\NetflowOnPremise;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class InitializeNetflowTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function initializing_netflow_succeeds_if_environment_variables_setup(): void
    {
        $this->assertEquals(0, NetflowOnPremise::count());

        $this->artisan("sonar:netflow:initialize")
            ->assertSuccessful();

        $netflow = NetflowOnPremise::sole();
        $this->assertEquals(env("SONAR_NETFLOW_NAME", "Env SONAR_NETFLOW_NAME unset"), $netflow->name);
        $this->assertEquals(env("SONAR_NETFLOW_IP", "127.0.0.1"), $netflow->ip);
        $this->assertNull($netflow->last_processed_timestamp);
        $this->assertNull($netflow->last_processed_filename);
        $this->assertNull($netflow->last_processed_size);

        // Later updates are sent for this ID, so it has to be the one Sonar assigned
        $this->assertCount(1, $this->sonar->netflowOnPremises);
        $registered = $this->sonar->netflowOnPremises[$netflow->id];
        $this->assertSame($netflow->name, $registered["name"]);
        $this->assertSame($netflow->ip, $registered["ip"]);
    }

    #[Test]
    public function running_command_a_second_time_fails(): void
    {
        $this->artisan("sonar:netflow:initialize")
            ->assertSuccessful();
        $netflow = NetflowOnPremise::sole();

        $this->artisan("sonar:netflow:initialize")
            ->assertFailed();

        $this->assertSame($netflow->id, NetflowOnPremise::sole()->id);
        $this->assertCount(1, $this->sonar->requests);
    }

    #[Test]
    public function running_command_a_second_time_with_force_succeeds(): void
    {
        $this->artisan("sonar:netflow:initialize")
            ->assertSuccessful();
        $oldId = NetflowOnPremise::sole()->id;

        $this->artisan("sonar:netflow:initialize --force")
            ->assertSuccessful();

        $netflow = NetflowOnPremise::sole();
        $this->assertNotEquals($oldId, $netflow->id);
        $this->assertEquals(env("SONAR_NETFLOW_NAME", "Env SONAR_NETFLOW_NAME unset"), $netflow->name);
        $this->assertEquals(env("SONAR_NETFLOW_IP", "127.0.0.1"), $netflow->ip);
        $this->assertSame([$netflow->id], array_keys($this->sonar->netflowOnPremises));
    }

    #[Test]
    public function force_registers_a_collector_that_was_never_initialized(): void
    {
        $this->artisan("sonar:netflow:initialize --force")
            ->assertSuccessful();

        $this->assertSame([NetflowOnPremise::sole()->id], array_keys($this->sonar->netflowOnPremises));
    }

    #[Test]
    #[TestWith(["deleteNetflowOnPremise"])]
    #[TestWith(["createNetflowOnPremise"])]
    public function force_can_be_repeated_after_sonar_rejected_part_of_it(string $rejected): void
    {
        $this->artisan("sonar:netflow:initialize")
            ->assertSuccessful();
        $oldId = NetflowOnPremise::sole()->id;

        $this->sonar->denied = [$rejected];
        $this->artisan("sonar:netflow:initialize --force")
            ->assertFailed();

        $this->sonar->denied = [];
        $this->artisan("sonar:netflow:initialize --force")
            ->assertSuccessful();

        $netflow = NetflowOnPremise::sole();
        $this->assertNotEquals($oldId, $netflow->id);
        $this->assertSame([$netflow->id], array_keys($this->sonar->netflowOnPremises));
    }

    #[Test]
    public function nothing_is_stored_if_sonar_rejects_the_registration(): void
    {
        $this->sonar->netflowOnPremises[7] = ["id" => 7, "ip" => env("SONAR_NETFLOW_IP", "127.0.0.1")];

        $this->artisan("sonar:netflow:initialize")
            ->expectsOutputToContain("Your input failed validation.")
            ->assertFailed();

        $this->assertEquals(0, NetflowOnPremise::count());
    }

    #[Test]
    public function nothing_is_stored_if_the_sonar_user_lacks_permission(): void
    {
        $this->sonar->denied = ["createNetflowOnPremise"];

        $this->artisan("sonar:netflow:initialize")
            ->expectsOutputToContain("Insufficient authorization to access resource.")
            ->assertFailed();

        $this->assertEquals(0, NetflowOnPremise::count());
    }

    #[Test]
    public function initializing_can_be_repeated_after_sonar_was_unreachable(): void
    {
        $this->sonar->offline = true;
        try {
            $this->artisan("sonar:netflow:initialize")->run();
            $this->fail("The connection error was hidden");
        } catch (ConnectException) {
            $this->assertEquals(0, NetflowOnPremise::count());
        }

        $this->sonar->offline = false;
        $this->artisan("sonar:netflow:initialize")
            ->assertSuccessful();

        $this->assertEquals(1, NetflowOnPremise::count());
    }
}
