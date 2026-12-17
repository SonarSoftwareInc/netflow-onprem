<?php

namespace Tests\Feature\Jobs;

use App\Jobs\ProcessNetflowData;
use App\Models\Account;
use App\Models\DataUsage;
use App\Models\NetflowOnPremise;
use Exception;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use Tests\Support\StoresCaptures;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ProcessNetflowDataTest extends TestCase
{
    use RefreshDatabase;
    use StoresCaptures;

    #[Test]
    public function nothing_processed_if_netflow_not_initialized(): void
    {
        $this->assertEquals(0, NetflowOnPremise::count());
        $this->assertEquals(0, DataUsage::count());

        $process = new ProcessNetflowData("");
        $process->handle();

        $this->assertEquals(0, DataUsage::count());
    }

    #[Test]
    public function invalid_file_for_processing_causes_exception(): void
    {
        NetflowOnPremise::factory()->create();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("File does not exist: 'NOT REAL NAME'");

        $process = new ProcessNetflowData("NOT REAL NAME");
        $process->handle();
    }

    #[Test]
    public function zero_byte_files_are_quietly_ignored(): void
    {
        NetflowOnPremise::factory()->create();
        $this->assertEquals(0, DataUsage::count());

        $process = new ProcessNetflowData("testData/file.zerobytes");
        $process->handle();

        $this->assertEquals(0, DataUsage::count());
    }

    #[Test]
    public function a_valid_file_updates_statistics_creates_usage_and_saves_account_counters(): void
    {
        $this->sonar->assignIp(3, "10.40.0.32");
        $netflow = $this->initialize();
        $this->assertNull($netflow->last_processed_filename);

        $this->process($this->storeCapture("202408281445"));

        $netflow->refresh();
        $statistics = [
            "last" => [
                "bytes_in" => 0,
                "bytes_out" => 2795,
                "flows" => 2,
            ],
            "total" => [
                "files" => 1,
                "bytes_in" => 0,
                "bytes_out" => 2795,
                "flows" => 2,
            ],
            "usage_records" => 2,
        ];
        $this->assertEquals($statistics, $netflow->statistics);
        $this->assertSame("nfcapd.202408281445", $netflow->last_processed_filename);

        // A new account starts with an empty record, because Sonar needs two counters to calculate usage
        $this->assertSame(
            [[3, 0, 0], [3, 0, 2795]],
            DataUsage::orderBy("id")->get()->map(fn ($usage) => [
                $usage->account_id,
                $usage->bytes_in,
                $usage->bytes_out,
            ])->all()
        );
        // The last matching flow was seen at 14:44:23.990
        $this->assertSame("2024-08-28 14:44:23", DataUsage::max("end_time"));

        $this->assertAccountCounters(3, 0, 2795);

        $reported = $this->sonar->netflowOnPremises[$netflow->id];
        $this->assertEquals($statistics, json_decode($reported["statistics"], true));
        $this->assertSame("nfcapd.202408281445", $reported["last_processed_filename"]);
        $this->assertSame(3821, $reported["last_processed_size"]);
        $this->assertNotNull($reported["last_processed_timestamp"]);
    }

    #[Test]
    public function traffic_between_two_accounts_is_counted_for_both(): void
    {
        $this->sonar->assignIp(3, "192.168.1.1");
        $this->sonar->assignIp(4, "192.168.1.0");
        $this->initialize();

        $this->process($this->storeCapture("202408281445"));

        $this->assertAccountCounters(3, 212, 156);
        $this->assertAccountCounters(4, 30324 + 156, 33010 + 9168 + 212);
    }

    #[Test]
    public function ipv6_traffic_is_counted_for_the_account_with_the_prefix(): void
    {
        $this->sonar->assignIp(3, "2001:db8:1::/48");
        $this->initialize();

        $this->process($this->storeCapture("202408281445", $this->ipv6Capture()));

        $this->assertAccountCounters(3, 4500, 1500);
    }

    #[Test]
    public function counters_keep_growing_with_each_file(): void
    {
        $this->sonar->assignIp(3, "10.40.0.32");
        $netflow = $this->initialize();

        $this->process($this->storeCapture("202408281445"));
        $this->process($this->storeCapture("202408281450"));

        $this->assertAccountCounters(3, 0, 2 * 2795);
        $this->assertSame([0, 2795, 2 * 2795], DataUsage::orderBy("id")->pluck("bytes_out")->all());
        $statistics = $netflow->refresh()->statistics;
        $this->assertSame(2795, $statistics["last"]["bytes_out"]);
        $this->assertSame(2 * 2795, $statistics["total"]["bytes_out"]);
        $this->assertSame(2, $statistics["total"]["files"]);
    }

    #[Test]
    public function files_missed_since_the_last_one_are_processed_too(): void
    {
        $this->sonar->assignIp(3, "10.40.0.32");
        $netflow = $this->initialize();
        $this->process($this->storeCapture("202408282350"));

        // The application was not told about 23:55, and the collector was not running at 00:00
        $this->storeCapture("202408282355");
        $this->process($this->storeCapture("202408290005"));

        $netflow->refresh();
        $this->assertSame("nfcapd.202408290005", $netflow->last_processed_filename);
        $this->assertSame(3, $netflow->statistics["total"]["files"]);
        $this->assertAccountCounters(3, 0, 3 * 2795);
    }

    #[Test]
    public function files_without_traffic_for_any_account_still_count_as_processed(): void
    {
        $this->sonar->assignIp(3, "203.0.113.0/24");
        $netflow = $this->initialize();

        $this->process($this->storeCapture("202408281445"));

        $netflow->refresh();
        $this->assertSame("nfcapd.202408281445", $netflow->last_processed_filename);
        $this->assertSame(1, $netflow->statistics["total"]["files"]);
        $this->assertSame(0, $netflow->statistics["total"]["flows"]);
        $this->assertEquals(0, DataUsage::count());
    }

    #[Test]
    public function a_file_waits_until_sonar_returns_ip_assignments(): void
    {
        $netflow = $this->initialize();
        $file = $this->storeCapture("202408281445");

        $this->process($file);
        $this->assertNull($netflow->refresh()->last_processed_filename);

        $this->sonar->assignIp(3, "10.40.0.32");
        $this->sonar->denied = ["account_ip_assignments"];
        $this->process($file);
        $this->assertNull($netflow->refresh()->last_processed_filename);
        $this->assertEquals(0, DataUsage::count());

        $this->sonar->denied = [];
        $this->process($file);
        $this->assertSame("nfcapd.202408281445", $netflow->refresh()->last_processed_filename);
        $this->assertAccountCounters(3, 0, 2795);
    }

    #[Test]
    public function a_file_can_be_retried_after_sonar_was_unreachable(): void
    {
        $this->sonar->assignIp(3, "10.40.0.32");
        $netflow = $this->initialize();
        $file = $this->storeCapture("202408281445");

        $this->sonar->offline = true;
        try {
            $this->process($file);
            $this->fail("The connection error was hidden, so the queue would not retry the job");
        } catch (ConnectException) {
            $this->assertNull($netflow->refresh()->last_processed_filename);
            $this->assertEquals(0, DataUsage::count());
        }

        $this->sonar->offline = false;
        $this->process($file);

        $this->assertAccountCounters(3, 0, 2795);
    }

    #[Test]
    public function usage_is_not_counted_twice_if_sonar_rejects_the_progress_update(): void
    {
        $this->sonar->assignIp(3, "10.40.0.32");
        $this->initialize();
        $this->sonar->denied = ["updateNetflowOnPremise"];
        try {
            $this->process($this->storeCapture("202408281445"));
            $this->fail("The rejected update was hidden");
        } catch (Exception $e) {
            $this->assertSame("Insufficient authorization to access resource.", $e->getMessage());
        }

        $this->sonar->denied = [];
        $this->process($this->storeCapture("202408281450"));

        $this->assertAccountCounters(3, 0, 2 * 2795);
    }

    #[Test]
    public function a_corrupt_capture_is_an_error_and_is_not_marked_as_processed(): void
    {
        $this->sonar->assignIp(3, "10.40.0.32");
        $netflow = $this->initialize();
        $file = $this->storeCapture("202408281445");
        Storage::put($file, substr_replace(Storage::get($file), "ZZZZZZZZ", 400, 8));

        try {
            $this->process($file);
            $this->fail("The unreadable file was ignored");
        } catch (Exception $e) {
            $this->assertStringStartsWith("NFDUMP ERROR", $e->getMessage());
        }

        $this->assertNull($netflow->refresh()->last_processed_filename);
    }

    #[Test]
    public function the_first_file_needs_a_name_with_a_timestamp(): void
    {
        $this->initialize();
        Storage::put("/netflowData/capture.2024.08.28", "data");

        $this->expectExceptionMessage("unknown filename format: 'capture.2024.08.28'");

        $this->process("/netflowData/capture.2024.08.28");
    }

    #[Test]
    public function ipv6_ranges_match_without_expansion_and_prefer_specific_assignments(): void
    {
        $job = new ProcessNetflowData("");

        $assignments = [
            (object)["subnet" => "2001:db8::/64", "account_id" => 10],
            (object)["subnet" => "2001:db8::1", "account_id" => 20],
        ];

        $this->invokePrivateMethod($job, "createAccountMap", [$assignments]);

        $map = $this->readAccountMap($job);
        $this->assertArrayHasKey(6, $map);
        $this->assertCount(1, $map[6]["prefixes"][64]);
        $this->assertCount(1, $map[6]["single"]);

        $this->assertSame(20, $this->invokePrivateMethod($job, "lookupAccountId", ["2001:db8::1"]));
        $this->assertSame(10, $this->invokePrivateMethod($job, "lookupAccountId", ["2001:db8::1234"]));
        $this->assertNull($this->invokePrivateMethod($job, "lookupAccountId", ["2001:db8:1::1"]));
    }

    #[Test]
    public function ipv4_and_ipv6_networks_are_resolved_via_prefix_matching(): void
    {
        $job = new ProcessNetflowData("");

        $assignments = [
            (object)["subnet" => "192.0.2.0/31", "account_id" => 1],
            (object)["subnet" => "192.0.2.2", "account_id" => 2],
            (object)["subnet" => "2001:db8::/126", "account_id" => 3],
        ];

        $this->invokePrivateMethod($job, "createAccountMap", [$assignments]);

        $this->assertSame(1, $this->invokePrivateMethod($job, "lookupAccountId", ["192.0.2.1"]));
        $this->assertSame(2, $this->invokePrivateMethod($job, "lookupAccountId", ["192.0.2.2"]));
        $this->assertNull($this->invokePrivateMethod($job, "lookupAccountId", ["192.0.2.255"]));
        $this->assertSame(3, $this->invokePrivateMethod($job, "lookupAccountId", ["2001:db8::1"]));
    }

    #[Test]
    public function invalid_assignments_are_ignored_and_do_not_create_broad_matches(): void
    {
        $job = new ProcessNetflowData("");

        $assignments = [
            (object)["subnet" => "2001:db8::/foo", "account_id" => 10],
            (object)["subnet" => "2001:db8::/64abc", "account_id" => 11],
            (object)["subnet" => "not-an-ip", "account_id" => 12],
            (object)["subnet" => "2001:db8::/64", "account_id" => 13],
        ];

        $this->invokePrivateMethod($job, "createAccountMap", [$assignments]);

        $this->assertSame(13, $this->invokePrivateMethod($job, "lookupAccountId", ["2001:db8::1234"]));
        $this->assertNull($this->invokePrivateMethod($job, "lookupAccountId", ["2001:db9::1"]));
    }

    private function initialize(): NetflowOnPremise
    {
        Storage::fake();
        $this->artisan("sonar:netflow:initialize")
            ->assertSuccessful();

        return NetflowOnPremise::sole();
    }

    private function process(string $file): void
    {
        (new ProcessNetflowData($file))->handle();
    }

    private function assertAccountCounters(int $accountId, int $bytesIn, int $bytesOut): void
    {
        $account = Account::findOrFail($accountId);
        $this->assertSame([$bytesIn, $bytesOut], [$account->bytes_in, $account->bytes_out]);
    }

    /**
     * @param array<int, mixed> $arguments
     */
    private function invokePrivateMethod(object $object, string $method, array $arguments = []): mixed
    {
        $reflection = new ReflectionClass($object);
        $methodReflection = $reflection->getMethod($method);
        $methodReflection->setAccessible(true);

        return $methodReflection->invokeArgs($object, $arguments);
    }

    private function readAccountMap(ProcessNetflowData $job): array
    {
        $reflection = new ReflectionClass($job);
        $property = $reflection->getProperty("accountMap");
        $property->setAccessible(true);

        /** @var array $map */
        $map = $property->getValue($job);

        return $map;
    }
}
