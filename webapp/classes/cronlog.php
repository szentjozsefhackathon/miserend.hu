<?php

/**
 * Egy cron-munka előrehaladási naplója: ezt kapja a munka `$logger`-ként.
 *
 * Az updateMasses() és a két pótindexelő (reindexMissingMasses,
 * reindexChurchesWithoutLocation) `?callable $logger`-t vár, a futtató viszont nem adott
 * át semmit, így minden sorukat a néma alapértelmezés nyelte el. A /health-ről indított
 * kézi futásból ezért csak a „completed in 31 minutes” látszott, a félórás
 * mise-újraindexelés közben semmi.
 *
 * Hová megy egy sor:
 *  - a kimenetre: kézi futásnál a böngészőbe, a cron-loopban a `[cron]` sorok közé;
 *  - böngészős futásnál a szerver-naplóba is (`[miserend] cron …:`), mert egy félórás
 *    futást a böngésző ritkán vár ki, a `docker logs` viszont megmarad. CLI-ben nem: a
 *    cron-loop a stderr-t is a saját kimenetébe fűzi (`2>&1`), ott minden sor kétszer
 *    jelenne meg.
 *
 * Ritkítás: legfeljebb percenként egy sor. A teljes újraindexelés 100-as darabonként öt
 * sort ír, hibás darabnál templomonként ötöt — ritkítás nélkül ez futásonként több száz
 * sor lenne a cron-loop kimenetében. Az első sor (miért indult a munka) azonnal kimegy,
 * a visszatartott utolsó (jellemzően az összegzés) a finish()-ben.
 */
class CronLog {

    /** Két kiírt sor között legalább ennyi másodperc telik el. */
    public const MIN_INTERVAL = 60;

    private ?float $lastEmitAt = null;
    private ?string $pending = null;
    /** Az utolsó kiírás óta visszatartott sorok száma (a $pending-gel együtt). */
    private int $held = 0;

    /** @var callable(): float */
    private $clock;
    /** @var callable(string): void */
    private $write;
    /** @var callable(string): void */
    private $serverLog;

    /**
     * @param string        $job       a munka neve a naplóban, pl. `\Distance->updateSome()`
     * @param bool          $web       böngészőből indult-e a futás
     * @param callable|null $clock     fn(): float, másodpercben — a teszt állítja
     * @param callable|null $write     fn(string $html): void — alapból echo + flush
     * @param callable|null $serverLog fn(string $sor): void — alapból error_log
     */
    public function __construct(
        private string $job,
        private bool $web,
        ?callable $clock = null,
        ?callable $write = null,
        ?callable $serverLog = null
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
        $this->write = $write ?? static function (string $html): void {
            echo $html;
            flush();
        };
        $this->serverLog = $serverLog ?? static function (string $sor): void {
            error_log($sor);
        };
    }

    /**
     * @param string $sapi a futtató környezet, alapból a PHP_SAPI. Paraméter, hogy a teszt a
     *                     böngészős futást is mérhesse. A `cli-server` (a PHP beépített
     *                     webszervere) HTTP-kérést szolgál ki, az is böngészős futás.
     */
    public static function forJob(string $job, string $sapi = PHP_SAPI): self {
        return new self($job, $sapi !== 'cli');
    }

    /**
     * Vár-e a metódus naplót? Csak a `$logger` nevű, callable (vagy típus nélküli)
     * paramétert vesszük annak — a többi callable mást jelent (pl. az
     * importAllExternalCalendars() `$calendarImporter`-e). Ha a metódusnak más kötelező
     * paramétere is van, nem nyúlunk hozzá: azt a futtató eddig sem tudta meghívni.
     */
    public static function acceptsLogger(object|string $target, string $method): bool {
        try {
            $ref = new \ReflectionMethod($target, $method);
        } catch (\ReflectionException $e) {
            return false;
        }

        $accepts = false;
        foreach ($ref->getParameters() as $param) {
            if ($param->getName() === 'logger') {
                $type = $param->getType();
                $accepts = $type === null || ($type instanceof \ReflectionNamedType
                    && in_array($type->getName(), ['callable', 'mixed'], true));
            } elseif (!$param->isOptional()) {
                return false;
            }
        }
        return $accepts;
    }

    public function __invoke($message): void {
        $message = (string) $message;
        $now = ($this->clock)();

        if ($this->lastEmitAt !== null && $now - $this->lastEmitAt < self::MIN_INTERVAL) {
            $this->pending = $message;
            $this->held++;
            return;
        }
        $this->emit($message, $this->held, $now);
    }

    /** A munka végén hívandó: a visszatartott utolsó sor is kimegy. */
    public function finish(): void {
        if ($this->pending !== null) {
            $this->emit($this->pending, $this->held - 1, ($this->clock)());
        }
    }

    private function emit(string $message, int $skipped, float $now): void {
        $this->lastEmitAt = $now;
        $this->pending = null;
        $this->held = 0;

        if ($skipped > 0) {
            $message .= " (előtte $skipped naplósor kimaradt)";
        }

        // nl2br: a kihagyott templomok összegzése többsoros.
        ($this->write)(nl2br(htmlspecialchars($message), false) . "<br>\n");
        if ($this->web) {
            ($this->serverLog)('[miserend] cron ' . $this->job . ': ' . $message);
        }
    }
}
