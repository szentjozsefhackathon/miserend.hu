<?php

namespace Html\Church;

use Carbon\Carbon;

class Church extends \Html\Html {

    /**
     * #830: a plébánia-család közös miserendjének útvonala.
     *
     * borazslo három szót vetett fel: `plebania`, `kozosseg`, `hierarchy`. A
     * `plebania` maradt, mert a látogatók így hívják — a gyökér ugyan olykor fília
     * vagy oldallagosan ellátott plébánia, de az URL nem adatmodell (a `/templom/:id`
     * sem attól helyes, hogy minden misézőhely templom).
     *
     * EGY helyen áll, hogy a döntés megváltoztatása egyetlen sor legyen: a `Path`
     * innen veszi az útvonalat, az Angular pedig a válaszból. A `?csalad=1` a
     * váltás után is működik, tehát a régi linkek nem törnek el.
     */
    const CSALAD_UTVONAL = 'plebania';

    /**
     * Hány óráig ne próbáljuk újra oldalletöltéskor a területi adat pótlását.
     * Két cron-fordulónyi (a \OSM::checkBoundaries 3 óránként fut).
     */
    const BOUNDARY_RECHECK_HOURS = 6;

    // Database fields from templomok table
    public $id;
    public $nev;
    public $ismertnev;
    public $orszag;
    public $megye;
    public $varos;
    public $cim;
    public $megkozelites;
    public $plebania;
    public $pleb_url;
    public $pleb_eml;
    public $egyhazmegye;
    public $espereskerulet;
    public $leiras;
    public $megjegyzes;
    public $miseaktiv;
    public $misemegj;
    public $bucsu;
    public $frissites;
    public $kontakt;
    public $kontaktmail;
    public $adminmegj;
    public $letrehozta;
    public $megbizhato;
    public $created_at;
    public $modositotta;
    public $moddatum;
    public $log;
    public $ok;
    public $eszrevetel;
    public $updated_at;
    public $deleted_at;
    public $osmid;
    public $osmtype;
    public $lat;
    public $lon;
    
    // Computed/relationship properties
    public $writeAcess;
    public $readAcess;
    public $photos;
    public $kozossegek;
    public $confessions;
    public $adorations;
    public $religious_administration;
    public $names;
    public $alternative_names;
    public $fullName;
    public $location;
    public $links;
    public $readAccess;
    public $writeAccess;
    public $accessibility;
    public $cardDonation;
    public $glutenFreeCommunion;
    public $hasWorkAccess;
    public $church;
    public $neighbours;
    public $updated;
    public $isChurchHolder;
    public $favorite;
    public $alert;
    public $ancestors;
    public $descendants;
    public $fullNetwork;
    public $miserendLista;
    public $miserendDoboz;
    public $javitas = false;
    public $jsonLd;

    public function __construct($path) {
        global $user;

        $tid = $path[0];

        $church = \Eloquent\Church::find($tid);
        if(!$church AND $user->checkRole('miserend')) {
            $church = \Eloquent\Church::withTrashed()->find($tid);
            if($church)
                addMessage ('Ez a templom törölve van. Nem létezik. Elhunyt. Vége.','danger');            
        }
            
        if(!$church) {
            throw new \Exception("Church with tid = '$tid' does not exist.");
        }

        $church = $church->append(['readAccess','writeAccess','accessibility','cardDonation','glutenFreeCommunion']);
        
        if (!$church->readAccess) {
            throw new \Exception("Read access denied to church tid = '$tid'");
        }

        // #409: a gondnok eddig is szerkeszthette a nem-publikus templomát, de azt
        // olvasta közben, hogy „Csak adminisztrátorok számára látható" — neki mást kell
        // mondani, mint egy adminisztrátornak.
        $notice = \Eloquent\Church::visibilityNotice(
            (string) $church->ok,
            (bool) $user->checkRole('miserend'),
            (bool) $church->writeAccess
        );
        if ($notice !== null) {
            addMessage($notice[0], $notice[1]);
        }

        $church->photos = $church->photos()->get();
		
				
		$church->kozossegek = $church->kozossegek;
       $church->confessions = $church->confessions; 

        $church->adorations = $church->adorations()
            ->where('date', '>=', date('Y-m-d'))
            ->orderBy('date', 'ASC')
            ->orderBy('starttime', 'ASC')
            ->limit(5)
            ->get()
            ->toArray();
        		   		
        /*
         * Ha a templomnak még nincs területi adata, megpróbáljuk itt helyben pótolni —
         * de csak akkor, ha nem próbáltuk nemrég.
         *
         * Enélkül minden egyes oldalletöltés kiment az Overpasshoz, és mivel a
         * területi adat épp azoknál hiányzik, ahol a lekérés rendre nem jár sikerrel,
         * ez ugyanazt a hiábavaló hívást ismételgette a látogató várakoztatásával. Az
         * Overpass ráadásul mindössze 2 párhuzamos slotot ad, tehát a felesleges
         * hívásokkal a saját cronunk elől vettük el a helyet.
         *
         * A rendszeres pótlás a cron dolga (\OSM::checkBoundaries, 3 óránként); ez itt
         * csak az „épp most vitték fel" esetet gyorsítja.
         */
        try {
            $recentlyChecked = $church->boundaries_checked_at
                && strtotime($church->boundaries_checked_at) > strtotime('-' . self::BOUNDARY_RECHECK_HOURS . ' hours');

            if( $church->lat != '' AND !isset($church->location->city) AND !$recentlyChecked) {
                (new \OSM())->checkBoundariesForOne($church);
            }
        } catch (\Throwable $e) {
            // A látogatót nem érdekli, és nem is tud vele mit kezdeni: a területi adat
            // hiánya nem akadályozza meg abban, hogy megnézze a miserendet.
            error_log('Templomoldal: az OSM területi adatok lekérése nem sikerült (templom '
                . $church->id . '): ' . $e->getMessage());
        }

        $church->MgetReligious_administration();
        
        // A `neighbours` accessor NINCS gyorsítótárazva: minden olvasása újra lefuttatja a
        // lekérdezést (1 sor a distances-ből + koordinátánként egy templom-keresés, max 60).
        // Itt korábban egy `if (count($church->neighbours) < 1)` állt, aminek a TÖRZSE
        // teljes egészében ki volt kommentelve — a feltétele viszont lefutott, és ezzel
        // minden templomoldal kétszer fizette ki ugyanazt a lekérdezés-sorozatot.
        // Az egyetlen valódi olvasás lentebb van: $this->neighbours = $church->neighbours.
  
								
        copyArrayToObject($church->toArray(), $this);

        // #505: az adatlap admin/szerkesztő nézetében jelezzük, van-e a templomnak
        // aktív (engedélyezett) gondnoka. A részletes lista a _panelholders.twig-ben marad.
        //
        // #819: a SZÁRMAZTATOTT gondnokok is beleszámítanak. Egy saját gondnok nélküli
        // fília eddig „nincs gondnok"-ot mutatott, pedig a plébánosa hozzáfér — a
        // felirat épp az ellenkezőjét állította annak, ami igaz.
        $this->activeHolderCount = $church->activeHolderCount();

        // #830: a sablon innen tudja meg, melyik szó az útvonal — így a döntés
        // megváltoztatása egyetlen konstans átírása marad.
        $this->csaladUtvonal = self::CSALAD_UTVONAL;

        global $_tidsToWorkWith;
        if(in_array($this->id, $_tidsToWorkWith)) {
            $this->hasWorkAccess = false;
        } else {
            $this->hasWorkAccess = true;
        }
		$this->church = ['hasPendingSuggestionPackage' => $church->hasPendingSuggestionPackage, 'remarksicon' => $church->remarksicon, 'id' => $church->id, 'church:type' => $church['church:type'] ?? null]; // A church/_adminlinks.twig számára kell ez. Bocsi.
        $this->neighbours = $church->neighbours;
        
        
        if(isset($this->location->city))
            $this->setTitle($this->names[0] . " (" . $this->location->city['name'] . ")");
        else 
            $this->setTitle($this->names[0]);
        
        $this->updated = $this->frissites ? str_replace('-', '.', $this->frissites) . '.' : ''; // #174-B: frissites nullable

        /*
          $staticmap = "kepek/staticmaps/" . $tid . "_227x140.jpeg";
          if (file_exists($staticmap))
          $cim .= "<a href=\"http://www.openstreetmap.org/?mlat=$lat&mlon=$lng#map=15/$lat/$lng\" target=\"_blank\"><img src='/kepek/staticmaps/" . $tid . "_227x140.jpeg'></a>";
          else
          $cim .= "<br/>";
         */
                
        $ogKep = self::ogImagePhoto($this->photos ?? []);
        if ($ogKep !== null) {
            $this->addExtraMeta("og:image", self::ogImage($ogKep));
        }

        if ($user->checkFavorite($tid)) {
            $this->favorite = 1;
        }
                        
  $this->alert = (new \ExternalApi\NapilelkibatyuApi())->LiturgicalAlert();
        
        $this->isChurchHolder = $user->getHoldingData($this->id);

        // Hierarchikus kapcsolatok
        $this->ancestors   = $church->ancestors;
        $this->descendants = $church->descendants;
        $this->fullNetwork = $church->fullNetwork;

        // A miserend a HTML-ben is benne van (lista), és a két év adatából a böngésző építi
        // fel a lapozható dobozt. A plébánia közös lapján a fíliák miséi is látszanak: ott az
        // egy templom listája félrevezetne, ezért a naptár marad.
        // Van olyan miserend is, amit a szerver ma nem tud jól kibontani, ott szintén (ScheduleBox::canShow()).
        // Javítani a szerkeszthető naptárban lehet: a doboz „Javítás” gombja oda visz (?javitas=1).
        $this->javitas = \Request::get('javitas') === '1';
        if ($church->miseaktiv == 1 && !$this->javitas && !self::isFamilyPage() && \ScheduleBox::canShow($church)) {
            try {
                $ma = Carbon::now()->startOfDay();
                $naptar = \ScheduleBox::calendar($church, $ma);
                $this->miserendLista = \WeekSchedule::churchPageList($church, $ma, $naptar);
                $this->miserendDoboz = \ScheduleBox::data($church, $ma, $naptar)
                    + ['imadasLent' => count($this->adorations) > 0, 'leirasLent' => (bool) $this->misemegj];
            } catch (\Throwable $e) {
                // Egy hibás szabály miatt ne legyen elérhetetlen az oldal: a naptár megmarad.
                $this->miserendLista = $this->miserendDoboz = null;
                error_log('Templomoldal: a miserendlista nem készült el (templom '
                    . $church->id . '): ' . $e->getMessage());
            }
        }
        $this->jsonLd = self::jsonLd($church, $this->miserendLista);
    }

    /** #830: a plébánia-család közös lapja (`/plebania/:id` vagy `?csalad=1`)? */
    private static function isFamilyPage(): bool {
        return \Request::get('csalad') === '1'
            || preg_match('#(^|/)' . self::CSALAD_UTVONAL . '/[0-9]+#i', (string) \Request::get('q')) === 1;
    }

    /** Az alkalom helye: a saját helyszíne, ha van (#431), egyébként a templom. */
    private static function eventPlace(?array $hely, string $templomNev, array $templomCim): array {
        if (!$hely) {
            return ['@type' => 'Place', 'name' => $templomNev, 'address' => $templomCim];
        }
        // Máshol tartott alkalomnál a templom címe nem igaz: csak az megy ki, amit a helyről tudunk.
        return array_filter([
            '@type' => 'Place',
            'name'  => $hely['nev'],
            'geo'   => $hely['lat'] === null ? null
                : ['@type' => 'GeoCoordinates', 'latitude' => $hely['lat'], 'longitude' => $hely['lon']],
        ]);
    }

    /** A templom és a következő hét nap alkalmai a keresőmotoroknak (schema.org). */
    private static function jsonLd(\Eloquent\Church $church, ?array $lista): string {
        $location = $church->location;
        $url = DOMAIN . '/templom/' . $church->id;
        $nev = $church->names[0];
        $cim = array_filter([
            '@type'           => 'PostalAddress',
            'streetAddress'   => trim((string) ($location->address ?: $church->cim)),
            'addressLocality' => $location->city['name'] ?? '',
            'addressCountry'  => $location->country['name'] ?? '',
        ]);

        $adat = [
            '@context' => 'https://schema.org',
            '@type'    => 'CatholicChurch',
            'name'     => $nev,
            'url'      => $url,
            'address'  => $cim,
        ];
        if ((float) $church->lat && (float) $church->lon) {
            $adat['geo'] = [
                '@type'     => 'GeoCoordinates',
                'latitude'  => (float) $church->lat,
                'longitude' => (float) $church->lon,
            ];
        }
        foreach ($lista['napok'] ?? [] as $nap) {
            foreach ($nap['alkalmak'] as $alkalom) {
                if ($alkalom['ismeretlen']) {
                    continue; // ismeretlen időpontot nem adunk a keresőnek
                }
                $adat['event'][] = [
                    '@type'     => 'Event',
                    'name'      => $alkalom['cim'],
                    'startDate' => $alkalom['kezdet'],
                    'location'  => self::eventPlace($alkalom['hely'], $nev, $cim),
                ];
            }
        }

        // JSON_HEX_TAG: a <script> blokkot egy név sem zárhatja le.
        return json_encode($adat, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Ennél kisebb képet a Facebook nem fogad el megosztási előnézetnek (og:image).
     */
    const OG_IMAGE_MIN_PX = 200;

    /**
     * Melyik kép kerüljön a megosztási előnézetbe?
     *
     * Az első, az oldal sorrendjében, amelyik legalább 200×200-as. A sorrend az álló
     * képeket veszi előre, és a régi, kézzel feltöltött álló képek gyakran 200 pontnál
     * keskenyebbek (pl. 197×300): a fejlesztői adatban 4303 képes, nyilvános templomból
     * 440-nél ilyen az első kép, és 347-nél van mellette elég nagy is. Ha egyik kép sem
     * ismerten elég nagy, marad az első: kis kép is jobb, mint a semmi.
     *
     * @param iterable<\Eloquent\Photo> $photos a templom képei, az oldal sorrendjében
     */
    static function ogImagePhoto(iterable $photos): ?\Eloquent\Photo {
        $elso = null;
        foreach ($photos as $photo) {
            $elso ??= $photo;
            if ((int) $photo->width >= self::OG_IMAGE_MIN_PX && (int) $photo->height >= self::OG_IMAGE_MIN_PX) {
                return $photo;
            }
        }
        return $elso;
    }

    /**
     * A megosztási előnézet (og:image) képének abszolút címe.
     *
     * Eddig egy nem létező `fajlnev` mezőt olvastunk. Az Eloquent erre hiba helyett
     * null-t ad, így az og:image a templom képkönyvtára lett (`/kepek/templomok/<id>/`,
     * amire 403 jön), ráadásul relatív címmel: a megosztott templomoldal előnézetében
     * soha nem volt kép. A címet a megosztó oldal (Facebook, Messenger stb.) tölti le,
     * nem a böngésző, ezért abszolút — ahogy az sqlite-export `kep` mezőjében is.
     *
     * A fájlnevet kódoljuk: a régi, kézzel feltöltött képek között van szóközös, ékezetes
     * és szögletes zárójeles név is, és a meta-tag tartalmát az addExtraMeta() nem escape-eli.
     */
    static function ogImage(\Eloquent\Photo $photo): string {
        return DOMAIN . '/kepek/templomok/' . $photo->church_id . '/' . rawurlencode((string) $photo->filename);
    }

    static function factory($path) {
        if (isset($path[1])) {
            $urlmapping = ['new' => 'edit'];
            if (array_key_exists($path[1], $urlmapping)) {
                $class = $urlmapping[$path[1]];
            } else {
                $class = $path[1];
            }
            $className = "\Html\\Church\\" . $class;
        } else {
            $className = "\Html\\Church\\Church";
        }
        return new $className($path);
    }

}
