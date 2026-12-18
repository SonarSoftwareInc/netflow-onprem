<?php

namespace Tests\Feature\Jobs;

use App\Jobs\ExpireNetflowData;
use App\Models\NetflowOnPremise;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ExpireNetflowDataTest extends TestCase
{
    use RefreshDatabase;

    private string $dataPath;

    private string $capture;

    protected function setUp(): void
    {
        parent::setUp();

        // nfexpire deletes captures and rewrites .nfstat, so it runs on a copy of the tracked fixture
        $this->dataPath = sys_get_temp_dir() . "/" . uniqid("netflow-expire-", true);
        File::copyDirectory(storage_path("app/testData"), $this->dataPath);
        $this->capture = "{$this->dataPath}/2024/08/28/nfcapd.202408281445";
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dataPath);

        parent::tearDown();
    }

    #[Test]
    public function nothing_processed_if_netflow_not_initialized(): void
    {
        $this->assertEquals(0, NetflowOnPremise::count());
        $this->assertTrue(File::exists($this->capture));

        $process = new ExpireNetflowData($this->dataPath);
        $process->handle();

        $this->assertTrue(File::exists($this->capture));
    }

    // The file being tested is 3821 bytes and contains data from 2024-08-28 14:26:41 - 2024-08-28 14:44:34
    #[Test]
    #[TestWith(["1000w","1", true])]
    #[TestWith(["1H","100000", true])]
    #[TestWith(["1H","1", true])]
    #[TestWith(["1000w","100000", false])]
    public function expiration_honors_max_life_and_size_settings(
        string $maxLife,
        string $maxSize,
        bool $shouldRemove
    ): void {
        NetflowOnPremise::factory()->create();
        $this->assertTrue(File::exists($this->capture));

        Config::set("sonar.netflow.max_life", $maxLife);
        Config::set("sonar.netflow.max_size", $maxSize);

        $process = new ExpireNetflowData($this->dataPath);
        $process->handle();

        $this->assertSame(! $shouldRemove, File::exists($this->capture));
    }

    #[Test]
    public function a_failing_expiration_is_an_error(): void
    {
        NetflowOnPremise::factory()->create();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("NFEXPIRE ERROR");

        (new ExpireNetflowData("/does/not/exist"))->handle();
    }
}
