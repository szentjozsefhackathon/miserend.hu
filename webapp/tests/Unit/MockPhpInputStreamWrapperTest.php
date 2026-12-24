<?php

use PHPUnit\Framework\TestCase;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;

require_once __DIR__ . '/../../classes/MockPhpInputStreamWrapper.php';

/**
 * A restorePhpInput() eddig csak leregisztrálta a php:// wrappert, a beépítettet nem tette
 * vissza. Az Api-tesztek után így a folyamat végéig nem volt php://memory: a PHPUnit nem
 * tudta megírni a bukás diffjét, az összehasonlító bukásokból két warning lett, és a futás
 * 0-val lépett ki.
 */
class MockPhpInputStreamWrapperTest extends TestCase {

    protected function tearDown(): void {
        MockPhpInputStreamWrapper::restorePhpInput();
        parent::tearDown();
    }

    public function testAMockAdjaAPhpInputot(): void {
        MockPhpInputStreamWrapper::mockPhpInput('{"a":1}');

        self::assertSame('{"a":1}', file_get_contents('php://input'));
    }

    public function testAVisszaallitasUtanABeepitettWrapperDolgozik(): void {
        MockPhpInputStreamWrapper::mockPhpInput('x');
        MockPhpInputStreamWrapper::restorePhpInput();

        $this->assertBeepitettPhpWrapper();
    }

    /* Ezt építi a PHPUnit, amikor egy assertSame/assertEquals elbukik. */
    public function testAVisszaallitasUtanElkeszulAPhpunitDiffje(): void {
        MockPhpInputStreamWrapper::mockPhpInput('x');
        MockPhpInputStreamWrapper::restorePhpInput();

        $diff = (new Differ(new UnifiedDiffOutputBuilder()))->diff("régi\n", "új\n");

        self::assertStringContainsString('-régi', $diff);
        self::assertStringContainsString('+új', $diff);
    }

    /* A LoginTest minden teszt után hívja, akkor is, ha nem volt mock. */
    public function testMockNelkulEsTobbszorHivvaIsCsendes(): void {
        $hibak = [];
        set_error_handler(function (int $szint, string $uzenet) use (&$hibak): bool {
            $hibak[] = $uzenet;
            return true;
        });
        try {
            MockPhpInputStreamWrapper::restorePhpInput();
            MockPhpInputStreamWrapper::restorePhpInput();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $hibak);
        $this->assertBeepitettPhpWrapper();
    }

    /* Az ApiTest kivételt váró tesztjei restore nélkül mockolnak újra. */
    public function testKetMockUtanIsEgyVisszaallitasEleg(): void {
        MockPhpInputStreamWrapper::mockPhpInput('első');
        MockPhpInputStreamWrapper::mockPhpInput('második');
        self::assertSame('második', file_get_contents('php://input'));

        MockPhpInputStreamWrapper::restorePhpInput();

        $this->assertBeepitettPhpWrapper();
    }

    private function assertBeepitettPhpWrapper(): void {
        self::assertContains('php', stream_get_wrappers());

        $memory = fopen('php://memory', 'r+b');
        self::assertIsResource($memory);
        self::assertSame('PHP', stream_get_meta_data($memory)['wrapper_type']);
        self::assertSame(5, fwrite($memory, 'abcde'));
        rewind($memory);
        self::assertSame('abcde', stream_get_contents($memory));
        fclose($memory);
    }
}
