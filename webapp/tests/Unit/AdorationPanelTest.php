<?php

use PHPUnit\Framework\TestCase;

/**
 * #938: a templomoldal „Szentségimádások a következő időben” paneljének küszöbe.
 *
 * A panelt a templomoldal `adorations|length > 0` feltétellel teszi ki, a panel belül
 * viszont `> 1`-et nézett. Egyetlen jövőbeli alkalomnál tehát megjelent a panel, és azt
 * írta ki, hogy „Nem tudunk szentségimádásról”, pedig épp arról az egyről kellett volna
 * szólnia. (Ugyanez a hiba volt a szomszédos templomok paneljén: ChurchNeighboursPanelTest.)
 */
class AdorationPanelTest extends TestCase {

    private const SABLON = 'church/_paneladorations.twig';
    private const NINCS = 'Nem tudunk szentségimádásról';

    private function render(int $darab): string {
        $alkalmak = [];
        for ($i = 1; $i <= $darab; $i++) {
            $alkalmak[] = [
                'date' => date('Y-m-d', strtotime('+' . $i . ' days')),
                'starttime' => '18:00',
                'endtime' => '19:00',
                'type' => '',
                'info' => 'Alkalom ' . $i,
            ];
        }

        return $GLOBALS['twig']->render(self::SABLON, ['adorations' => $alkalmak]);
    }

    /** A javítás lényege: egyetlen alkalom is megjelenik. */
    public function testASingleAdorationIsListed(): void {
        $html = $this->render(1);

        self::assertStringContainsString('Alkalom 1', $html);
        self::assertStringContainsString('18:00', $html);
        self::assertStringNotContainsString(self::NINCS, $html,
            'egy alkalomnál azt írta ki, hogy nem tud róla: visszajött a `length > 1` küszöb');
    }

    public function testSeveralAdorationsAreAllListed(): void {
        $html = $this->render(3);

        foreach (['Alkalom 1', 'Alkalom 2', 'Alkalom 3'] as $alkalom) {
            self::assertStringContainsString($alkalom, $html);
        }
        self::assertStringNotContainsString(self::NINCS, $html);
    }

    /** Alkalom nélkül marad a tájékoztató szöveg. */
    public function testWithoutAdorationsTheNoticeStays(): void {
        self::assertStringContainsString(self::NINCS, $this->render(0));
    }
}
