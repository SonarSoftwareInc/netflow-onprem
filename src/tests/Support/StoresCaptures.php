<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Puts nfcapd files on a fake disk, where the collector would have written them.
 */
trait StoresCaptures
{
    /**
     * Recorded on 2024-08-28. Contains, among others:
     *   10.40.0.32  sent 2795 bytes (two destinations)
     *   192.168.1.1 sent 156 bytes to 192.168.1.0, which sent 212 bytes back
     *   192.168.1.0 also received 30324 and sent 33010 + 9168 bytes
     */
    private function ipv4Capture(): string
    {
        return storage_path("app/testData/ORIG-nfcapd.202408281445");
    }

    /**
     * 2001:db8:1::10 sent 1500 bytes to 2001:db8:ffff::1, which sent 4500 bytes back.
     */
    private function ipv6Capture(): string
    {
        return base_path("tests/Fixtures/nfcapd.ipv6");
    }

    /**
     * @param string $time Start of the capture, as YmdHi
     * @return string The path that the collector reports to the application
     */
    private function storeCapture(string $time, ?string $source = null): string
    {
        $path = sprintf(
            "/netflowData/%s/%s/%s/nfcapd.%s",
            substr($time, 0, 4),
            substr($time, 4, 2),
            substr($time, 6, 2),
            $time
        );
        Storage::put($path, file_get_contents($source ?? $this->ipv4Capture()));

        return $path;
    }
}
