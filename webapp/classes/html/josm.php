<?php

namespace Html;

use Illuminate\Database\Capsule\Manager as DB;

class Josm extends Html {
    public $cron;
    public $multipleOSMids;
    public $osmWBadChurch;
    public $countOsmData;
    public $churchesWNoOsm;
    public $churchesWBadOsm;
    public $churchesWBad;
    public $osmtags;

    public function __construct($path) {

        if (\Request::Boolean('update')) {
            // A frissítés a cron OSM-szinkronját futtatja: eldobja a cache-t, globális
            // Overpass-lekérdezést indít, és ötezer templom OSM-adatát írja át, időablak
            // nélkül. Eddig a /josm?update=1 ezt bárkinek elindította. Ugyanaz az őr,
            // mint a cron-oldalon, és még a lekérdezés előtt áll.
            global $user;
            if (!\Html\Cron::mayRun(static::sapi(), $user)) {
                if (!headers_sent()) {
                    http_response_code(403);
                }
                throw new \Exception('Az OSM-szinkron webes indításához miserend jogú bejelentkezés kell.');
            }

            // POST és CSRF-token, mint a cron-oldalon: a `token` süti a felső szintű
            // GET-navigációval idegen oldalról is elmegy. A gombok tokenes POST-ot küldenek.
            if (static::sapi() !== 'cli') {
                \Csrf::guard();
            }

            // A cron zárját veszem fel: eddig a kézi frissítés az éjszakai szinkronnal (és
            // bármely más cron-munkával) egyszerre is futhatott, ugyanazokat a templomokat
            // írva. Ha foglalt, nem várok: az admin üzenetet kap, a lap a régi adattal jön.
            if (!\Html\Cron::acquireLock()) {
                addMessage('Most fut egy időzített feladat (például az éjszakai OSM-szinkron), ezért a frissítés nem indult el. Próbáld újra pár perc múlva.', 'warning');
            } else {
                try {
                    set_time_limit('300');

                    // A szinkron jelentése nyersen kiírja az OSM url:miserend értékeit, és azokat
                    // bárki beállíthatja az OSM-ben. Ez az oldal HTML, ezért a kimenetet escapelem
                    // (a cron-oldal ugyanezért szöveg). A puffert hiba esetén is lezárom, különben a
                    // hibaoldal is rajta menne át.
                    $szint = ob_get_level();
                    ob_start([self::class, 'escapeltKimenet']);
                    try {
                        $this->frissites();
                    } finally {
                        while (ob_get_level() > $szint) {
                            ob_end_flush();
                        }
                    }
                } finally {
                    \Html\Cron::releaseLock();
                }
            }
        }

        $this->setTitle('OSM összeköttetés');
        $this->template = 'josm.twig';        

        // Behúzzuk az adatot, hogy lássuk mikor futott le utoljára
        $this->cron = \Eloquent\Cron::where('class','\OSM')
                ->where('function','syncUrlMiserendFromOSM')->first();

       $overpass = new \ExternalApi\OverpassApi();
       /*
        * #840: hiányos válaszból NE rajzoljunk összevetést.
        *
        * Élesben egy svájci tükör 1 elemes válasza jött vissza a cache-ből — ebből ez az
        * oldal azt a következtetést vonta le, hogy ötezer templomunknak nincs OSM-adata.
        * A „nem tudjuk" és a „nincs" nem ugyanaz; az elsőt kell mondani.
        */
       $overpass->queryTimeout = 120;
       $overpass->minElements = \OSM::expectedUrlMiserendElements();
       $overpass->downloadUrlMiserend();
        // #573: az Overpass API gyakran túlterhelt és üres/hibás választ ad. Korábban
        // ilyenkor kivételt dobtunk → az EGÉSZ /josm oldal elszállt. Most inkább
        // barátságos üzenettel, az OSM-függő részeket üresen hagyva betöltjük az oldalt
        // (a DB-alapú rész — osmtags, cron-utolsó-futás — így is látszik).
        if ($overpass->hasError() || empty($overpass->jsonData->elements)) {
            addMessage('Az OSM (Overpass) adatok most nem elérhetők (valószínűleg túlterhelt). Az OSM-összevetés átmenetileg üres — próbáld újra pár perc múlva.', 'error');
            $this->multipleOSMids = [];
            $this->osmWBadChurch = [];
            $this->countOsmData = 0;
            $this->churchesWNoOsm = collect([]);
            $this->churchesWBadOsm = collect([]);
            $this->churchesWBad = collect([]);
        } else {

		$urlmiserends = [];
		foreach($overpass->jsonData->elements as $element) {
			preg_match("/(\/|=)([0-9]{1,})(\/|)$/i",$element->tags->{'url:miserend'},$match);
			if(!isset($match[2])) {
				// Ezt igazából megvizsgálja a checkOsmElements tehát nem kell ide.
			} else {
				if(!isset($urlmiserends[$match[2]])) $urlmiserends[$match[2]] = [];
				$urlmiserends[$match[2]][] = $element;		
			}
		}
		
		$this->multipleOSMids = [];
		foreach ($urlmiserends as $church_id => $id) {
			if(count($id) > 1) {
				$this->multipleOSMids[] = [
					'church' => \Eloquent\Church::find($church_id),
					'OSMids' => $id
				];
			}
		}		
		
        list($goodIDs, $this->osmWBadChurch) = $this->checkOsmElements($overpass->jsonData->elements);
        $this->countOsmData = count($overpass->jsonData->elements);
        
        $this->churchesWNoOsm = \Eloquent\Church::where('ok','i')
                ->whereNotIn('id',$goodIDs)
                ->where(function ($query) {
                    $query->whereNull('osmtype')
                        ->orWhereNull('osmid');
                })
                ->orderByCity()->orderBy('nev')
                ->get();
        
        $this->churchesWBadOsm = \Eloquent\Church::where('ok','i')
                ->whereNotIn('id',$goodIDs)
                ->whereNotNull('osmtype')->whereNotNull('osmid')
                ->orderByCity()->orderBy('nev')
                ->get();
        
        $this->churchesWBad = \Eloquent\Church::where('ok','i')
                ->whereNotIn('id',$goodIDs)
                ->get();
        }
			
    
        /*
         * OSM tag variácók
         *
         * #840: a `fromOSM = 1` MOSTANTÓL azt jelenti, hogy a kulcs OSM-címke — nem azt,
         * hogy ki írta a sort utoljára (l. `\Eloquent\Attribute::isOsmKey()`). A szűrés
         * tehát maradhat, és most már azt is jelenti, amit mond.
         *
         * Miért kell egyáltalán szűrni: a lenti overpass-turbo link és a sablonban lévő
         * taginfo-hivatkozás a KULCSBÓL épül. A saját névterű kulcsaink
         * (`communion:gluten_free:*`) OSM-címkeként jelennének meg, halott taginfo-linkkel
         * és nulla találatot adó Overpass-lekérdezéssel.
         */
		$attributes = DB::table('attributes')
			->select('attributes.*','templomok.osmtype', 'templomok.osmid')
			->join('templomok','templomok.id', '=', 'attributes.church_id')
			->where('fromOSM',1)
			->orderBy('key')
			->orderBy('value')
			->orderBy('church_id')
			->get();
			
		$osmtags = [];
		foreach($attributes as $item) {
			if(!isset($osmtags[$item->key])) {
				$osmtags[$item->key] = [
					'count' => 0,
					'dist' => 0,
					'name' => $item->key,
					'overpassturbo' => "http://overpass-turbo.eu/?Q=". urlencode('	[out:json][timeout:25];nwr["url:miserend"]["'.$item->key.'"];out geom;')."&R",
					'values' => []
				];
			}
	
			$osmtags[$item->key]['count']++;
			
			if(!array_key_exists($item->value, $osmtags[$item->key]['values']) ) {
				$osmtags[$item->key]['values'][$item->value] = [
					'value' =>  $item->value,
					'overpassturbo' => "http://overpass-turbo.eu/?Q=". urlencode('	[out:json][timeout:25];nwr["url:miserend"]["'.$item->key.'"="'.$item->value.'"];out geom;')."&R",
					'churches' => []
					
				];
				$osmtags[$item->key]['dist']++;
			}
			$osmtags[$item->key]['values'][$item->value]['churches'][] = $item;	
				
			
		}
		//printr($osmtags);
		
		$this->osmtags = $osmtags;
				
		
               
    }


   function checkOsmElements($elements) {
       $osmWBadTag = array();
       $goodOsmChurchIds = array();
       
        $c = 0;
        foreach ($elements as $element) {
            //$c++; if($c > 1900) break;
            //printr($element);
            if (isset($element->center->lat)) {
            $element->lat = $element->center->lat;
            }
            if (isset($element->center->lon)) {
                $element->lon = $element->center->lon;
            }
            
            // #410: ugyanaz a robusztusabb regex mint az osm.php/churchesinboundary.php-ban:
            // http/https/www (nem horgonyzott), opcionális `?`, =/ szeparátor,
            // 6+ jegyű ID, trailing path engedélyezve.
            // #510: az uj.miserend.hu-t NEM matcheljük (negatív lookbehind) ->
            // $osmWBadTag-ba kerül, borazslo kézzel javítja azt a néhányat.
            preg_match('#(?<!uj\.)miserend\.hu/?\??templom(?:=|/)(\d+)#i', $element->tags->{'url:miserend'} ?? '', $match);
            if(!isset($match[1])) {
                $osmWBadTag[] = $element;
            } else {
                $church = \Eloquent\Church::find($match[1]);
                if($church) {
                    $goodOsmChurchIds[] = $match[1];
                } else {
                    $osmWBadTag[] = $element;
                }
                
            }
        }
       return array($goodOsmChurchIds, $osmWBadTag);
       
   } 
   
    /**
     * Az OSM-szinkron: friss Overpass-letöltés, majd a cron munkája. A hívó tartja a
     * cron zárját. Külön metódus, hogy a teszt hálózat nélkül mérhesse az őröket és a zárat.
     */
    protected function frissites(): void {
        // Szeretnénk, ha may a syncUrlMiserendFromOSM() a legfrissebb változatot töltené le
        // Ezért amit ott le fog húzni, azt most gyorsan lehúzzuk neki előre.
        // Mert itt tudjuk jól állítani a cache idejét
        $overpass = new \ExternalApi\OverpassApi();
        $overpass->cache = '1 sec';
        // #840: ugyanaz az elvárás, mint a cronban — a frissítés ne írjon hiányos
        // választ a cache-be, amiből aztán a szinkron dolgozna.
        $overpass->queryTimeout = 120;
        $overpass->minElements = \OSM::expectedUrlMiserendElements();
        $overpass->downloadUrlMiserend();

        $job = \Eloquent\Cron::where('class','\OSM')->where('function','syncUrlMiserendFromOSM')->first();
        $job->run();
    }

    /** A futtató környezet. Külön metódus, hogy a teszt webes kérést is mérhessen. */
    protected static function sapi(): string {
        return PHP_SAPI;
    }

    /** A frissítés szöveges kimenete HTML-oldalon: escapelve, a sortörésekkel. */
    public static function escapeltKimenet(string $kimenet): string {
        return nl2br(htmlspecialchars($kimenet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }

                     
}

?>