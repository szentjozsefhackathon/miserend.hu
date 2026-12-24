<?php

use PHPUnit\Framework\TestCase;

/**
 * A szentségimádás-cron minden futáskor frissen tölt le.
 *
 * A forrás cache-e egy nap. Az ablak elejéhez kötött határidővel (Cron::nextDeadline) a
 * következő futás egy napon belül is indulhat (pl. tegnap 02:05:20-kor töltött le, ma
 * 02:05-kor indul). A cache-t olvasó cron ilyenkor a tegnapi HTML-ből építette volna újra
 * a táblát, és ezt sikeres futásként könyvelte volna el.
 */
class SzentsegimadasCronTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/szentsegimadas-cron-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '*') ?: []);
        rmdir($this->dir);
    }

    /** Letöltést számoló példány, mellette egy 21 órás (tehát érvényes) cache-fájl. */
    private function api(): \ExternalApi\szentsegimadasApi
    {
        $api = new class extends \ExternalApi\szentsegimadasApi {
            public int $letoltesek = 0;

            // Nem megy ki a hálózatra, ezért az offline kapcsoló (CI) se állítsa meg.
            protected function isInternalService(): bool
            {
                return true;
            }

            function downloadData()
            {
                $this->letoltesek++;
                $this->responseCode = 200;
                // Nincs benne <ul class="talalatok">: a run() így se ES-hez, se DB-hez nem nyúl.
                $this->rawData = '<html><body>mai</body></html>';
            }
        };
        $api->cacheDir = $this->dir;
        $api->loadCacheFilePath();
        file_put_contents($api->cacheFilePath, '<html><body>tegnapi</body></html>');
        touch($api->cacheFilePath, strtotime('-21 hours'));

        return $api;
    }

    public function testTheCronDownloadsDespiteAValidCache(): void
    {
        $api = $this->api();

        \ExternalApi\szentsegimadasApi::cron($api);

        self::assertSame(1, $api->letoltesek);
    }

    /** Ellenpróba: ugyanebben a helyzetben a cache-t használó futás nem tölt le. */
    public function testWithTheCacheTheSameRunWouldReuseYesterdaysPage(): void
    {
        $api = $this->api();

        $api->run();

        self::assertSame(0, $api->letoltesek);
    }
}
