<?php

namespace Tests\Feature\Jobs;

use App\Jobs\ProcessDataUsage;
use App\Jobs\ProcessNetflowData;
use App\Models\Account;
use App\Models\DataUsage;
use App\Models\NetflowOnPremise;
use Carbon\Carbon;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StoresCaptures;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ProcessDataUsageTest extends TestCase
{
    use RefreshDatabase;
    use StoresCaptures;

    #[Test]
    public function nothing_processed_if_netflow_not_initialized(): void
    {
        $this->assertEquals(0, NetflowOnPremise::count());
        Account::factory()->create([
            "id" => 3,
        ]);
        DataUsage::factory()->create([
            "end_time" => Carbon::now("UTC")->toISOString(),
            "account_id" => 3,
        ]);
        $this->assertEquals(1, DataUsage::count());

        $process = new ProcessDataUsage();
        $process->handle();

        $this->assertEquals(1, DataUsage::count());
        $this->assertSame([], $this->sonar->requests);
    }

    #[Test]
    public function once_initialized_data_is_processed_and_statistics_updated(): void
    {
        Storage::fake();
        $this->sonar->assignIp(3, "2001:db8:1::/48");
        $this->sonar->assignIp(3, "10.40.0.32");
        $this->artisan("sonar:netflow:initialize")
            ->assertSuccessful();

        (new ProcessNetflowData($this->storeCapture("202408281440", $this->ipv6Capture())))->handle();
        (new ProcessDataUsage())->handle();
        (new ProcessNetflowData($this->storeCapture("202408281445", $this->ipv4Capture())))->handle();
        (new ProcessDataUsage())->handle();

        $this->assertEquals(0, DataUsage::count());
        // Sonar calculates usage from the growth of the counters, so the last one has to cover both files
        $latest = last($this->sonar->dataUsage);
        $this->assertSame("2024-08-28T14:44:23+00:00", $latest["time"]);
        $this->assertSame(3, $latest["account_id"]);
        $this->assertSame(4500, $latest["inbytes"]);
        $this->assertSame(1500 + 2795, $latest["outbytes"]);
        $this->assertSame(NetflowOnPremise::sole()->ip, $latest["data_source_identifier"]);
    }

    #[Test]
    public function usage_is_sent_with_the_fields_sonar_stores(): void
    {
        NetflowOnPremise::factory()->create(["ip" => "192.0.2.1"]);
        $this->storeUsage(3, "2024-08-28 14:44:19", 100, 2795);

        (new ProcessDataUsage())->handle();

        $this->assertSame(
            [[[
                "time" => "2024-08-28T14:44:19.000000Z",
                "inbytes" => 100,
                "outbytes" => 2795,
                "account_id" => 3,
                "data_source_identifier" => "192.0.2.1",
                "data_source_parent" => "Netflow On Premise",
            ]]],
            $this->sonar->received("createDataUsages")
        );
    }

    #[Test]
    public function large_backlogs_are_sent_oldest_first_in_batches_of_1000(): void
    {
        NetflowOnPremise::factory()->create();
        $start = Carbon::parse("2024-08-28 00:00:00");
        // Stored newest first, to prove that the order comes from the time
        foreach (range(1000, 0) as $second) {
            $this->storeUsage(3, $start->clone()->addSeconds($second)->toDateTimeString(), $second, 0);
        }

        (new ProcessDataUsage())->handle();

        $batches = $this->sonar->received("createDataUsages");
        $this->assertSame([1000, 1], array_map("count", $batches));
        $this->assertSame(range(0, 1000), array_column(array_merge(...$batches), "inbytes"));
        $this->assertEquals(0, DataUsage::count());
    }

    #[Test]
    public function an_accounts_starting_zero_reaches_sonar_before_its_first_reading(): void
    {
        NetflowOnPremise::factory()->create();
        $start = Carbon::parse("2024-08-28 14:40:00");
        // Accounts are not stored in time order, so the database has to sort, which can swap rows with equal times
        foreach (range(1, 50) as $accountId) {
            $time = $start->clone()->addSeconds($accountId * 37 % 50)->toDateTimeString();
            $this->storeUsage($accountId, $time, 0, 0);
            $this->storeUsage($accountId, $time, 100, 2795);
        }

        (new ProcessDataUsage())->handle();

        // Sonar only keeps the first of the two, and measures the first interval from it
        $this->assertCount(50, $this->sonar->dataUsage);
        $this->assertSame([0], array_values(array_unique(array_column($this->sonar->dataUsage, "inbytes"))));
    }

    #[Test]
    public function usage_is_kept_if_sonar_rejects_it(): void
    {
        NetflowOnPremise::factory()->create();
        $this->storeUsage(3, "2024-08-28 14:44:19", 100, 2795);
        $this->sonar->denied = ["createDataUsages"];

        (new ProcessDataUsage())->handle();

        $this->assertEquals(1, DataUsage::count());
        $this->assertCount(1, $this->sonar->requests);

        $this->sonar->denied = [];
        (new ProcessDataUsage())->handle();

        $this->assertEquals(0, DataUsage::count());
        $this->assertCount(1, $this->sonar->dataUsage);
    }

    #[Test]
    public function only_accepted_batches_are_removed(): void
    {
        NetflowOnPremise::factory()->create();
        $start = Carbon::parse("2024-08-28 00:00:00");
        foreach (range(0, 999) as $second) {
            $this->storeUsage(3, $start->clone()->addSeconds($second)->toDateTimeString(), $second, 0);
        }
        // The account in the second batch does not exist in Sonar, which makes it reject that whole batch
        $this->storeUsage(4, $start->clone()->addSeconds(1000)->toDateTimeString(), 1000, 0);
        $this->sonar->accountIds = [3];

        (new ProcessDataUsage())->handle();

        $this->assertCount(1000, $this->sonar->dataUsage);
        $this->assertSame([4], DataUsage::pluck("account_id")->all());
        $this->assertCount(2, $this->sonar->requests);
    }

    #[Test]
    public function usage_is_kept_if_sonar_is_unreachable(): void
    {
        NetflowOnPremise::factory()->create();
        $this->storeUsage(3, "2024-08-28 14:44:19", 100, 2795);
        $this->sonar->offline = true;

        try {
            (new ProcessDataUsage())->handle();
            $this->fail("The connection error was hidden, so the queue would not retry the job");
        } catch (ConnectException) {
            $this->assertEquals(1, DataUsage::count());
        }
    }

    private function storeUsage(int $accountId, string $time, int $bytesIn, int $bytesOut): void
    {
        if (is_null(Account::find($accountId))) {
            Account::factory()->create(["id" => $accountId]);
            $this->sonar->accountIds[] = $accountId;
        }
        DataUsage::create([
            "account_id" => $accountId,
            "end_time" => $time,
            "bytes_in" => $bytesIn,
            "bytes_out" => $bytesOut,
        ]);
    }
}
