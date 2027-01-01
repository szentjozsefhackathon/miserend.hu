<?php

namespace Api;

use Carbon\Carbon;

class NearbyMasses extends Api
{
    public $title = 'Közeli misék időtartományban';
    public $format = 'json';
    public $requiredVersion = ['>=', 4];

    public $fields = [
        'lat' => ['required' => true, 'validation' => ['float' => ['minimum' => -90, 'maximum' => 90]]],
        'lon' => ['required' => true, 'validation' => ['float' => ['minimum' => -180, 'maximum' => 180]]],
        'radius' => ['required' => true, 'validation' => ['float' => ['minimum' => 0.1, 'maximum' => 200]]],
        'from' => ['required' => true, 'validation' => 'string'],
        'until' => ['required' => true, 'validation' => 'string'],
        'limit' => ['validation' => ['integer' => ['minimum' => 1, 'maximum' => 100]], 'default' => 50],
        // #938: ugyanaz a kategóriaszűrő, mint a search végponton (#299). A listát
        // szándékosan nem a Search osztályból vesszük: a collectApiEndpoints() kihagyja a
        // már betöltött végpontfájlt, egy keresztbe hivatkozás tehát eltüntethetné a listából.
        'categories' => [
            'validation' => ['list' => ['enum' => ['MASS', 'ADORATION', 'CONFESSION', 'OTHER']]],
            'description' => 'mely eseményfajtákra szűrünk: MASS (misefélék), ADORATION (szentségimádás), CONFESSION (gyóntatás), OTHER (egyéb imaalkalom). Megadás nélkül mindegyikre',
            'example' => ['ADORATION'],
        ],
    ];

    public function docs(): array
    {
        return [
            'description' => <<<HTML
            <p>Adott pont körüli, sugáron és időtartományon belüli miséket adja vissza távolság szerint.</p>
            <p>A <code>categories</code> megadásával szentségimádásra, gyóntatásra vagy egyéb imaalkalomra
            is szűrhetsz, például <code>"categories":["ADORATION"]</code>. Ha a <code>MASS</code> nincs a kért
            kategóriák között, a már folyó alkalom is találat: a 19 és 22 óra közötti szentségimádás 20 órakor
            is. Ilyenkor a <code>start_date</code> korábbi lehet a <code>from</code>-nál. A folyó alkalmat csak
            ott ismerjük fel, ahol a hossza meg van adva.</p>
            HTML,
            // #928: a tételek mezői eddig nem voltak leírva.
            'response' => <<<HTML
            <ul>
                <li>„error”: <strong>0</strong>, ha nincs hiba, <strong>1</strong>, ha van. Hibánál a „text” írja le, mi a baj.</li>
                <li>„sum”: a feltételeknek megfelelő alkalmak száma. Több is lehet, mint ahány tétel a „limit” miatt kimegy.</li>
                <li>„misek”: az alkalmak, a legközelebbi templommal kezdve. Egy tétel mezői:
                    <ul>
                        <li><code>id</code>: a mise azonosítója, ugyanaz, mint a v5 <code>church</code> miséinek <code>mise_id</code>-je;</li>
                        <li><code>start_date</code>: a kezdés ISO 8601 alakban, a <code>from</code> időzónájában;</li>
                        <li><code>title</code>: a mise megnevezése, ahogy a templom megadta (a v5 <code>church</code>-ben <code>megnevezes</code>);</li>
                        <li><code>distance_km</code>: a templom távolsága a megadott ponttól, kilométerben;</li>
                        <li><code>church</code>: <code>id</code>, <code>name</code>, <code>city</code>, <code>lat</code>, <code>lon</code>.</li>
                    </ul>
                </li>
                <li><strong>v5-től</strong> a tételek a mise jellemzőit is hordozzák, ugyanúgy, mint a v5 <code>church</code> misék:
                    <code>ritus</code> (string), <code>nyelvek</code> (string[], egy nyelvnél is lista), <code>tipusok</code> (string[]),
                    <code>megjegyzes</code> (string, üres, ha nincs), <code>hossz_perc</code> (egész, 0, ha nincs megadva) és
                    <code>kategoria</code> (<code>MASS</code>, <code>ADORATION</code>, <code>CONFESSION</code>, <code>OTHER</code>,
                    vagy null, ha a megnevezésből nem ismerhető fel). A v4 tételei változatlanok.</li>
            </ul>
            HTML,
        ];
    }

    public function run(): void
    {
        parent::run();
        $this->getInputJson();

        $from = Carbon::parse($this->input['from']);
        $until = Carbon::parse($this->input['until']);
        if ($until->lessThan($from)) {
            throw new \Exception('Field until must not be earlier than from.');
        }

        $search = new \Search('masses');
        $search->timezone = $from->getTimezone()->getName();

        // #938: a kategóriaszűrő ugyanaz a klauzula, mint a search végponton (#299, #157).
        $categories = $this->selectedCategories();
        $massDefinitions = new \MassDefinitions();
        $clause = $categories ? $massDefinitions->categoryQueryClause($categories) : null;
        if ($clause !== null) {
            $search->addMust($clause);
        }

        // #938: csak mise nélküli kategóriánál a már folyó alkalom is találat. A misére
        // keresés, és a kategória nélküli is, a kezdésre szűr, mint eddig.
        if ($massDefinitions->onlyNonMassCategories($categories)) {
            $search->timeRangeOverlapping($from->format('c'), $until->format('c'));
        } else {
            $search->timeRange($from->format('c'), $until->format('c'));
        }
        $search->nearby((float) $this->input['lat'], (float) $this->input['lon'], (float) $this->input['radius']);
        $results = $search->getResults(0, (int) ($this->input['limit'] ?? 50));

        /*
         * #928: v5-től a mise jellemzői is kimennek. Egy templomban egyszerre kezdődő két
         * mise eddig két egyforma „18:00 Szentmise” tétel volt; a nyelv, a típus és a
         * megjegyzés különbözteti meg őket. Az adat már a találatban van, csak eldobtuk.
         *
         * A v4 tételei nem változnak (#56: a régebbi verziók válasza változatlan).
         */
        $v5 = (int) $this->version >= 5;

        $masses = [];
        foreach ($results as $result) {
            $church = \Eloquent\Church::find($result->church_id);
            if (!$church) continue;
            $masses[] = [
                'id' => (int) $result->mass_id,
                'start_date' => $result->start_date,
                'title' => $result->title,
                ...($v5 ? \Eloquent\CalMass::apiAttributesFromIndex($result) : []),
                'distance_km' => $result->distance_km,
                'church' => [
                    'id' => (int) $church->id,
                    'name' => $church->names[0] ?? '',
                    // #497: a település a boundary-ból, visszaeséssel a régi oszlopra.
                    'city' => $church->locationCityName(),
                    'lat' => (float) $church->lat,
                    'lon' => (float) $church->lon,
                ],
            ];
        }

        $this->return = ['error' => $search->searchFailed ? 1 : 0, 'sum' => $search->total, 'misek' => $masses];
        if ($search->searchFailed) $this->return['text'] = 'A keresőmotor nem érhető el.';
    }

    /**
     * @return string[] a kért kategóriák; üres tömb, ha nincs szűkítés
     */
    private function selectedCategories(): array {
        if (!isset($this->input['categories']) || !is_array($this->input['categories'])) {
            return [];
        }

        return array_values(array_unique(array_filter($this->input['categories'], 'is_string')));
    }
}
