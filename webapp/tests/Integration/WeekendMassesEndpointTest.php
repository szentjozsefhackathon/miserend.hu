<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * Az ajax/weekendmasses végpont: egy templom hétvégi miséi a térkép buborékába.
 * Valódi HTTP-hívások a futó példány ellen.
 */
class WeekendMassesEndpointTest extends TestCase {

    private const EMPTY = ['saturday' => [], 'sunday' => []];

    private function fetch(string $path): array {
        $base = rtrim(getenv('PANTHER_EXTERNAL_BASE_URI') ?: 'http://127.0.0.1:8000', '/');
        $json = @file_get_contents($base . $path);
        if ($json === false) {
            self::markTestSkipped('A futó példány nem érhető el.');
        }
        return json_decode($json, true);
    }

    /** Egy templom, amelynek a kereső szerint van miséje a mostani hétvégén. */
    private function churchWithMasses(): array {
        $ids = \Eloquent\Church::where('ok', 'i')->where('miseaktiv', 1)->orderBy('id')->limit(100)->pluck('id')->all();
        foreach (\Eloquent\Church::weekendMassesForChurches($ids) as $id => $weekend) {
            if ($weekend !== self::EMPTY) {
                return [$id, $weekend];
            }
        }
        self::markTestSkipped('A keresőben nincs mise a mostani hétvégére.');
    }

    public function testSameMassesAsTheSearchKnows(): void {
        [$id, $weekend] = $this->churchWithMasses();

        self::assertSame($weekend, $this->fetch('/ajax/weekendmasses?id=' . $id));
    }

    public function testHiddenChurchAndBadIdGiveNothing(): void {
        [$id] = $this->churchWithMasses();

        // A save() a keresőből is törölné, itt épp az kell, hogy ott maradjon.
        DB::table('templomok')->where('id', $id)->update(['ok' => 'n']);
        try {
            self::assertSame(self::EMPTY, $this->fetch('/ajax/weekendmasses?id=' . $id));
        } finally {
            DB::table('templomok')->where('id', $id)->update(['ok' => 'i']);
        }
        foreach (['', '?id=abc', '?id[]=1', '?id=-1'] as $query) {
            self::assertSame(self::EMPTY, $this->fetch('/ajax/weekendmasses' . $query), $query);
        }
    }

    /** A terület válasza a keresőt nem kérdezi, ezért hétvégi misét sem ad. */
    public function testTheAreaAnswerHasNoWeekendMasses(): void {
        $churches = $this->fetch('/ajax/churchesinbbox?bbox=47.40;18.95;47.60;19.20');

        self::assertNotEmpty($churches);
        self::assertArrayNotHasKey('weekend_masses', $churches[0]);
    }
}
