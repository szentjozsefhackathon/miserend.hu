<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * A kereső a #951 kiadása után két órával is a régi karácsonyi időpontokat adta:
 * a javítás kint volt, az újraindexelés viszont a 6 órás ütemre várt.
 */
class SearchRefreshAfterDeployTest extends TestCase {

    private \ExternalApi\ElasticsearchApi $elastic;
    private array $meta;
    private ?string $massSearch;

    protected function setUp(): void {
        parent::setUp();
        // Az adatbázisból kereső változat munkáit a MassSearchTest nézi.
        $this->massSearch = $_SERVER['MASS_SEARCH'] ?? null;
        $_SERVER['MASS_SEARCH'] = 'elastic';
        $this->elastic = new \ExternalApi\ElasticsearchApi();
        if (!$this->elastic->isexistsIndex('mass_index')
            || (int) $this->elastic->checkIndex('mass_index')->{'docs.count'} === 0) {
            $this->markTestSkipped('Nincs feltöltött mass_index ebben a környezetben.');
        }
        $this->meta = $this->elastic->getIndexMeta('mass_index');

        DB::connection()->beginTransaction();
        DB::table('crons')->update(['deadline_at' => date('Y-m-d H:i:s', strtotime('+3 hours')), 'attempts' => 0]);
    }

    protected function tearDown(): void {
        if (isset($this->meta)) {
            DB::connection()->rollBack();
            $this->elastic->setIndexMeta('mass_index', $this->meta);
        }
        unset($_REQUEST['cron_init']);
        if ($this->massSearch === null) {
            unset($_SERVER['MASS_SEARCH']);
        } else {
            $_SERVER['MASS_SEARCH'] = $this->massSearch;
        }
        parent::tearDown();
    }

    /** Amit a deploy hív, adott verziójú indexszel. @return string[] a most esedékes munkák, sorrendben */
    private function dueAfterDeploy(int $schema): array {
        $this->elastic->setIndexMeta('mass_index', ['schema' => $schema] + $this->meta);
        $_REQUEST['cron_init'] = 1;
        ob_start();
        try {
            new \Html\Cron();
        } finally {
            ob_end_clean();
        }
        return \Eloquent\Cron::nextJobs()->get()->map(static fn($job) => $job->class . '::' . $job->function)->all();
    }

    public function testAnOutdatedIndexIsRebuiltFirst(): void {
        // Egy másik munka már órák óta esedékes, az újraindexelést pedig a 10 bukás kizárta.
        DB::table('crons')->where('function', 'updateChurches')->update(['deadline_at' => date('Y-m-d H:i:s', strtotime('-3 hours'))]);
        DB::table('crons')->where('function', 'updateMasses')->update(['attempts' => 10, 'updated_at' => date('Y-m-d H:i:s')]);

        self::assertSame(
            ['\ExternalApi\ElasticsearchApi::updateMasses', '\Api\Sqlite::cron', '\ExternalApi\ElasticsearchApi::updateChurches'],
            $this->dueAfterDeploy(\ExternalApi\ElasticsearchApi::MASS_INDEX_SCHEMA - 1)
        );
    }

    public function testACurrentIndexStartsNothing(): void {
        self::assertSame([], $this->dueAfterDeploy(\ExternalApi\ElasticsearchApi::MASS_INDEX_SCHEMA));
    }
}
