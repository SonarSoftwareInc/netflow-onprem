<?php

namespace Tests\Feature;

use App\Jobs\ProcessNetflowData;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class HttpTest extends TestCase
{
    #[Test]
    public function application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    #[Test]
    public function calling_process_data_accepts_filename_and_dispatches_job(): void
    {
        Queue::fake();

        $response = $this->postJson(
            "/api/process_data",
            [
                "file" => "nfcapd.202408150000",
            ],
            [
                "Accept" => "application/json",
                "Content-type" => "application/json",
            ]
        );
        $response->assertStatus(200);

        Queue::assertPushedOn(
            "default",
            ProcessNetflowData::class,
            function ($job) {
                return $job->file === "nfcapd.202408150000";
            }
        );

    }

    #[Test]
    public function only_one_process_data_job_is_queued_at_a_time(): void
    {
        Queue::fake();

        $this->postJson("/api/process_data", ["file" => "nfcapd.202408150000"])->assertStatus(200);
        $this->postJson("/api/process_data", ["file" => "nfcapd.202408150005"])->assertStatus(200);

        Queue::assertPushed(ProcessNetflowData::class, 1);
    }

    #[Test]
    public function calling_process_data_without_a_file_does_not_dispatch_a_job(): void
    {
        Queue::fake();

        $this->postJson("/api/process_data", ["path" => "nfcapd.202408150000"])
            ->assertStatus(200);

        Queue::assertNothingPushed();
    }

    #[Test]
    #[TestWith(["172.30.68.1", true])]
    #[TestWith(["172.30.68.254", true])]
    #[TestWith(["172.30.67.255", false])]
    #[TestWith(["172.30.69.1", false])]
    #[TestWith(["192.168.3.19", false])]
    #[TestWith(["203.0.113.10", false])]
    #[TestWith(["2001:db8::1", false])]
    public function process_data_is_only_available_inside_the_docker_network(string $ip, bool $allowed): void
    {
        Queue::fake();

        $this->withServerVariables(["REMOTE_ADDR" => $ip])
            ->postJson("/api/process_data", ["file" => "nfcapd.202408150000"])
            ->assertStatus($allowed ? 200 : 403);

        Queue::assertPushed(ProcessNetflowData::class, $allowed ? 1 : 0);
    }
}
