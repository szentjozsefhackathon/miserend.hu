# Deploy-lépések

A `docker/mysql/migrations/` alatt hat SQL-fájl áll, és eddig **semmi nem mondta meg,
melyik futott már le**. Ez élesben veszélyes: aki deployol, vagy kihagy egy szükséges
lépést (és valami némán elromlik), vagy újrafuttat egy megtörténtet (és nem tudja, hogy
az baj-e).

Ez a jegyzet ezt pótolja. **Minden lépéshez tartozik egy ellenőrző lekérdezés**, ami
megmondja, kell-e még — így nem kell emlékezni arra, mi történt korábban.

A migrációk **nem futnak le maguktól**. Az `docker/mysql/initdb.d/` csak ÚJ adatbázisnál
fut (fejlesztői környezet); az éles adatbázis a `migrations/` fájlokat kézzel kapja meg.

## Hogyan használd

```bash
# ellenőrzés
docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' < ellenorzo.sql

# futtatás
docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' < docker/mysql/migrations/<fájl>.sql
```

A konténer neve a szerver `.env`-jében álló `PROJECT`-től függ, a `docker ps` mutatja. A
mariadb:12-ben nincs `mysql` parancs, a `-p` jelszókérés pedig csővel a fájl első sorát
olvasná jelszónak; ezért a konténer saját `MYSQL_ROOT_PASSWORD`-jét kapja.

A cronok viszont **maguktól** szinkronizálódnak: a `\Eloquent\Cron::init()` minden
cron-futásnál felveszi a `webapp/fajlok/crons.php`-ból hiányzó sorokat, és a
`pruneRemoved()` kitakarítja a onnan kivetteket (#638). Új cronhoz tehát nincs teendő —
legfeljebb megvárni a következő futást, vagy meglökni: `/index.php?q=cron&cron_init=1`.

---

## Séma-migrációk

### `174-b-nullable-dates.sql`

Dátum-oszlopokat enged NULL-ra (`boundaries.created_at`, `church_holders.updated_at`,
és társaik). A régi séma `0000-00-00`-t tárolt, amit a mai MySQL nem fogad el.

**Kell-e még?**
```sql
SELECT IS_NULLABLE FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME='boundaries' AND COLUMN_NAME='created_at';
-- 'NO'  -> még kell
-- 'YES' -> megvolt
```

### `javaslat-kezeloje.sql`

Két oszlop a javaslat-csomagokra: ki és mikor bírálta el. Enélkül az adminfelület
„vendég"-et mutat kezelőként.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME='cal_suggestion_packages'
   AND COLUMN_NAME='handled_by_user_id';
-- 0 -> még kell
```

### `706-sema-elteresek.sql`

Eldobja a megszűnt `misek` táblát, és pár oszlop-definíciót a séma-referenciához igazít.
**Adatot dob el** (`misek`) — előtte érdemes meggyőződni róla, hogy tényleg nem használjuk.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME='misek';
-- 1 -> még kell
```

### `431-alkalom-sajat-helyszin.sql`

Három oszlop a `cal_masses`-re: az alkalom saját helyszíne, ha nem a templomban van
(#431). A #813-mal együtt kell kimennie — **enélkül a naptár mentése elszáll**.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME='cal_masses' AND COLUMN_NAME='location_lat';
-- 0 -> még kell
```

### `748-distances-normalizalas.sql`

A `distances` tábla oda-vissza duplikátumait szedi ki. Nem sürgős, csak helyet és
számolást spórol.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM distances d JOIN distances m
  ON m.fromLat=d.toLat AND m.fromLon=d.toLon
 AND m.toLat=d.fromLat AND m.toLon=d.fromLon;
-- >0 -> van még duplikátum
```

### `957-53-het.sql` — **2026. dec. 28. előtt kell**

A mentett páratlan heti listák végére fűzi az 53. hetet (#957). A 2026-os ISO-évnek 53 hete
van (dec. 28. – 2027. jan. 3.), és ezen a héten se páros, se páratlan heti alkalom nem volt a
keresőben, az API-ban, az sqlite-exportban és az iCal-ban. Csak adatot ír; a függő
javaslatokat is javítja, hogy elfogadáskor ne a régi lista íródjon vissza.

A deploy után rögtön, napközben futtasd:
```bash
docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
  < docker/mysql/migrations/957-53-het.sql
```

A javított misék `updated_at`-je a futtatás napja lesz: ettől a következő
`\ExternalApi\ElasticsearchApi::updateMasses()` teljes újraindexelést csinál (6 órán belül
magától). Gyorsabban a /health „Időzített feladatok” táblájából: előbb az `updateMasses()`,
majd ha végzett, az `\Api\Sqlite::cron()` (a v4 az ES-ből töltődik). Az iCal kérésre
számol, az azonnal jó.

Hogy az `updateMasses()` végzett-e, a megnyíló lap utolsó sora mondja meg:
- `completed in` 30+ perc: kész, a migrált sorokat olvasta. Jöhet az `\Api\Sqlite::cron()`.
- `completed in` pár másodperc vagy perc: az őr kihagyta. Napra kerekít, így egy éjfélen
  átnyúló futás elnyelheti a változást. A migráció újrafuttatása ezen nem segít, mert már
  nincs mit javítania. Ez igen, utána indítsd újra:
  ```sql
  UPDATE cal_masses SET updated_at = CURDATE()
   WHERE JSON_CONTAINS(JSON_EXTRACT(rrule, '$.byweekno'), '53');
  ```
- `Már fut egy cron-munka, ezt a kört kihagyom.`: a zár, nem az őr; SQL nem kell. Várd meg a
  futó munkát, és ugyanaznap indítsd újra: a mai `updated_at` miatt akkor is teljes futás
  lesz. Az `\Api\Sqlite::cron()`-nál ugyanígy.

**Kell-e még?** Az első a misék, a második a függő javaslatok régi páratlan listáit számolja.
```sql
SELECT COUNT(*) FROM cal_masses
 WHERE REPLACE(JSON_EXTRACT(rrule, '$.byweekno'), ' ', '')
     = '[1,3,5,7,9,11,13,15,17,19,21,23,25,27,29,31,33,35,37,39,41,43,45,47,49,51]';
SELECT COUNT(*) FROM cal_suggestions s
  JOIN cal_suggestion_packages p ON p.id = s.package_id
 WHERE p.state = 'PENDING'
   AND REPLACE(JSON_EXTRACT(s.changes, '$.rrule.byweekno'), ' ', '')
     = '[1,3,5,7,9,11,13,15,17,19,21,23,25,27,29,31,33,35,37,39,41,43,45,47,49,51]';
-- bármelyik >0 -> még kell
```

**Dec. 28. előtt nézd meg újra, legkésőbb dec. 27-én délelőtt.** A migráció előtt
megnyitott szerkesztőlap a régi listát küldheti vissza, mentéskor vagy javaslatként. Ha a
„Kell-e még?” bármelyik száma >0, futtasd újra a `957-53-het.sql`-t, utána az
`updateMasses()`-t és az `\Api\Sqlite::cron()`-t, mint fent.

### `496-497-498-oszlopok-eldobasa.sql` — **ezt olvasd el, mielőtt futtatod**

Eldobja a `templomok.orszag`, `.megye`, `.varos` oszlopokat és az `orszagok`, `megye`,
`varosok` táblákat. A helynevek ezután kizárólag az OSM-határokból jönnek.

**Visszafordíthatatlan.** Előtte a fájl átmenti a koordináta nélküli templomok helyadatát
a `megjegyzes` mezőbe — az az egyetlen hely, ahol utána megmarad.

**Előfeltétel:** minden fogyasztónak a származtatott neveken kell mennie. A kódban ez kész
(#805 óta), de a **határ-adatnak is késznek kell lennie**: ha egy templomnak nincs
boundary-ja, a neve a drop után üres lesz.

```sql
-- Hány aktív templomnak NINCS közigazgatási határa? Ennyien veszítik el a helynevüket.
SELECT COUNT(*) FROM templomok t
 WHERE t.ok='i' AND NOT EXISTS (
   SELECT 1 FROM lookup_boundary_church l
     JOIN boundaries b ON b.id=l.boundary_id AND b.boundary='administrative'
    WHERE l.church_id=t.id);
```

A /health `Van közigazgatási határa` sora ugyanezt mutatja, felületről (#827).
**Ne a fölötte lévő sort nézd**: az bármilyen határt beszámít — az OSM sokféle határt ad
(`postal_code`, `judicial`, `wine_community`), a `religious_administration` határokat
pedig mi hozzuk létre minden templomhoz. Emiatt ott 100% állhat úgy is, hogy közben
templomok százainak nincs közigazgatási határa.

> A **fejlesztői** adatbázisban ez a szám ijesztően alacsony (nálam 6 az 5035-ből),
> mert a seed nem tartalmazza a határ-szinkron eredményét, és az Overpass-lekérdezés
> nem futott le. Ezt a lépést **csak élesen** van értelme megítélni.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME='templomok' AND COLUMN_NAME='varos';
-- 1 -> még nem futott le
```

### `958-ejfeli-mise.sql`

A 24:00-ra mentett éjféli misét a következő nap 00:00-jára írja át, a napját eggyel
későbbre (#958). Ezek a régi `misek` táblából jöttek; a #958 előtti kód a megadott nap
00:00-jára, egy nappal korábbra tette őket. A kódtól független, a deploy előtt is
futtatható. Az `updated_at` a mai budapesti nap lesz, így a következő `updateMasses`
teljes újraindexelést indít.

A végén két listát ír ki, mindkettőnek üresnek kell lennie. Az első a 24 órás maradék,
amit a migráció nem tudott egyértelműen átírni. A második a szenteste 00 órás mise
(karácsonyi szabály, 24-e, 00:xx): ez ugyanúgy a 23-áról 24-ére virradó éjjel jelenik
meg, de nem 24:00, ezért a migráció nem nyúl hozzá. Így írta ki a régi szerkesztő a
24:00-ás sort, ha a listájából megnyitva újramentették. **Az üres első lista tehát nem
bizonyítja, hogy az éjféli misék rendben vannak.** A fájl újrafuttatható; dec. 24. előtt
érdemes még egyszer lefuttatni.

A második lista sorát a helyes éjféli mise alakjára kell javítani (00:00,
`bymonthday [25]`), a szerkesztőben (nap „Karácsony”, időpont 00:00) vagy így:

```sql
UPDATE cal_masses
   SET rrule = JSON_SET(rrule, '$.bymonthday', JSON_ARRAY(25)),
       updated_at = COALESCE(DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', 'Europe/Budapest')), CURDATE())
 WHERE id IN (...);
```

Ha a sor `mar_van_ejfeli` oszlopa nem üres, a templomnak már van 25-ei éjféli miséje:
javítás után kettő látszik, a fölöslegeset kézzel kell törölni. Utána a /health
„Időzített feladatok” alól `updateMasses`, majd `\Api\Sqlite::cron()`.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM cal_masses
 WHERE start_date REGEXP '[T ]24:'
    OR JSON_UNQUOTE(JSON_EXTRACT(rrule, '$.dtstart')) REGEXP '[T ]24:';
-- >0 -> még kell; ha futtatás után is >0, azt a sort kézzel kell eldönteni
-- 0 esetén is nézd meg a fájl 4. lekérdezését (szenteste 00 órás misék)
```

### `nevkereso-tablak.sql`

Két új tábla a templomkeresőnek: `search_words` és `search_word_churches`, és két index a
`boundaries` neveire. Akkor kell, ha a keresés az adatbázisból megy (`NAME_SEARCH=sql` vagy
`MASS_SEARCH=sql` a szerver `.env` fájljában, utána `docker compose up -d`). Az alapértelmezett
`elastic` mellett nincs teendő: a táblákhoz se mentés, se cron nem nyúl. Meglévő adatot nem
módosít, újrafuttatható. Az átállás és a visszaút lépései az „Elasticsearch” résznél vannak.

A táblák üresek, átállás előtt és után is fel kell tölteni őket (néhány másodperc, bármikor
megismételhető, a beállítástól függetlenül):

```bash
docker exec -w /miserend/webapp <konténer> php -r '$_SERVER["REQUEST_METHOD"] = "GET"; require "load.php"; NameIndex::refreshAll();'
```

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME IN ('search_words', 'search_word_churches');
-- 2-nél kevesebb -> még kell
SELECT COUNT(*) FROM search_word_churches;
-- 0 -> még fel kell tölteni
```

### `mise-idopontok.sql`

Két új tábla a misekereséshez: `cal_mass_dates` (minden miseidőpont egy sor) és
`cal_mass_dates_stale` (frissítésre váró templomok). Csak hozzáad. Akkor kell, ha
`MASS_SEARCH=sql`; a beírt szavakhoz a `nevkereso-tablak.sql` táblái is kellenek. Az
alapértelmezett `elastic` mellett nincs teendő: a táblákhoz se mentés, se cron nem nyúl. Az
átállás és a visszaút lépései az „Elasticsearch” résznél vannak.

A feltöltés (egy-két perc, közben az oldal használható, a beállítástól függetlenül bármikor
megismételhető):

```bash
docker exec <konténer> php -r 'chdir("/miserend/webapp"); $_SERVER["REQUEST_METHOD"] = false; require "load.php"; MassDateTable::refreshAll();'
```

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME IN ('cal_mass_dates', 'cal_mass_dates_stale');
-- 2-nél kevesebb -> még kell
SELECT COUNT(*) FROM cal_mass_dates;
-- 0 -> a feltöltés még hátravan
```

---

## Nem SQL, de deploy után kell

### Séma-referencia újragenerálása

A `webapp/schema-reference.json` a `docker/mysql/initdb.d` pillanatképe. Ha az változik és
ez nem, a /health „a referencia elavult"-at mond, és az összevetés eredménye
**se pozitív, se negatív irányban nem megbízható**.

**FRISSEN ÉPÍTETT konténerben** kell futtatni, különben az ujjlenyomat megint nem egyezik
(az a régi image initdb.d-jéből készül):

```bash
docker exec <konténer> php /miserend/webapp/tools/schema-reference.php
```

### `157-mise-kulso-naptar.sql`

A `cal_masses` új oszlopot kap (`external_calendar_id`), és a meglévő importált misék
visszamenőleg megkapják a templomuk naptárát.

Eddig a `comment` mező pontos értéke jelölte az importált misét. Ez foglalta a mezőt (a
naptár leírása nem fért bele), és templomonként EGY naptárra korlátozott: az import a
templom összes jelölt miséjét törölte, tehát a második naptár kitörölte az elsőét.

A visszamenőleges hozzárendelés csak ott fut, ahol a templomnak pontosan egy naptára van.
Ahol több, ott a régi sorokat a `comment`-es tartalék jelölés viszi tovább az első
importig — nem vesznek el, és nem is válnak szerkeszthetővé.

**Kell-e még?**
```sql
SELECT COUNT(*) AS hianyzik
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'cal_masses'
  AND COLUMN_NAME = 'external_calendar_id';
-- 0 → kell futtatni
```

Adatvesztés nincs: csak hozzáad. A futtatás után az első naptár-szinkron a leírást és a
helyszínt is átveszi, tehát a meglévő importált misék a következő cron-futáskor
gazdagodnak — külön teendő nélkül.

---

### `LORAWAN_TOKEN`

A szenzoros végpont (gyóntatás-érzékelő) enélkül nem fogad adatot. Környezeti változó,
nem migráció.

### Elasticsearch

**Átállás az adatbázisra.**

1. A `nevkereso-tablak.sql` és a `mise-idopontok.sql` futtatása.
2. A táblák feltöltése a két fájlnál leírt paranccsal.
3. `NAME_SEARCH=sql` és `MASS_SEARCH=sql` a szerver `.env` fájljában, utána `docker compose up -d`.
4. A táblák feltöltése még egyszer: ez hozza be, amit a 2. és a 3. lépés között mentettek.

Innentől mentéskor és a cronokkal maguktól frissülnek. Ha a két beállítás közül csak az egyik
`sql`, a lépések ugyanezek. Ha egyszer visszaálltál `elastic`-ra, a következő átállásnál a 2-4.
lépés megint kell, mert közben a táblák nem frissülnek.

Ha mindkettő `sql`, az oldalnak nem kell Elasticsearch: nem kérdezi, és az indexeit sem frissíti, a crons-táblában maradt sorai rögtön
visszatérnek. Amíg az egyik `elastic`, minden index frissül, mint eddig. A /health mindig annak a
keresőnek az állapotát mutatja, amelyik dolgozik.

**Visszaút.** Az index az átállás napján megállt, ezért előbb újra kell építeni (30+ perc). A két
`-e` miatt ez a parancs az Elasticsearch-csel dolgozik, közben az oldal még az adatbázisból keres:

```bash
docker exec -e NAME_SEARCH=elastic -e MASS_SEARCH=elastic <konténer> php -r 'chdir("/miserend/webapp"); $_SERVER["REQUEST_METHOD"] = false; require "load.php"; use ExternalApi\ElasticsearchApi as E; $ids = Eloquent\Church::where("ok", "i")->pluck("id")->all(); $hidden = Eloquent\Church::withTrashed()->whereNotIn("id", $ids)->pluck("id")->all(); E::updateChurches(); E::deleteChurches($hidden); (new E)->deleteMasses($hidden); E::updateMasses([], $ids);'
```

Ha lefutott, a két beállítás vissza `elastic`-ra, utána `docker compose up -d`. Amit az újraépítés
közben mentettek, azt a következő `updateMasses` (6 óránként) hozza be.

A többi pont arra az esetre szól, amikor az Elasticsearch is dolgozik.

Ezekhez **nincs teendő**: a `reindexMissingMasses` és — a #826 óta — a
`reindexChurchesWithoutLocation` cron magától pótolja a kimaradt dokumentumokat.

Teljes újraépítés csak akkor kell, ha a **mapping** változik:

```
/index.php?q=cron&cron_id=38   # templomok
/index.php?q=cron&cron_id=39   # misék — 30+ perc, 500e+ esemény
```

Vigyázat: a „templomok `location` nélkül" szám **nem** feltétlenül újraindexelést kíván.
Akinek nincs koordinátája az adatbázisban, azon az újraindexelés nem segít — a /health
a #826 óta külön is megmondja, melyikből mennyi van.

### Határok újraszinkronja

Ha a határ-logika változik (admin_level-kezelés, ISO-kód), a meglévő kapcsolatok
elavulnak. Ilyenkor a sorbaállítás:

```sql
UPDATE templomok SET boundaries_checked_at = NULL;
```

A `\OSM::checkBoundaries()` cron ezután fokozatosan újrakérdezi őket az Overpass-tól.
**Nem gyors**: több ezer templom, ütemezetten. Csak akkor csináld, ha tényleg változott a
logika — egyébként fölöslegesen terheli az Overpass-t.
