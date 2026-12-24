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
legfeljebb megvárni a következő futást, vagy meglökni parancssorból, a szerveren a repó
gyökeréből:
`docker compose --env-file .env -f docker/compose.yml exec miserend php index.php q=cron cron_init=1`.
A deploy ugyanezt hívja, a `.env` betöltése után. A `--env-file .env` ezért kell: abból
jön a projektnév (`PROJECT`), nélküle a compose a `miserend` projektet keresi.
Böngészőből a /health „Időzített feladatok” gombjai indítanak futást (a szinkront is
lefuttatják), csak `miserend` jogú belépéssel. A gomb CSRF-tokenes POST-ot küld; a cron-cím
közvetlen megnyitása (GET, például `/index.php?q=cron&cron_init=1`) 403-at ad.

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

### `1000-egyszeri-alkalom-idoszak.sql`

Az egyszeri alkalomról leveszi a régi időszakot és kizárásokat (#1000). Az ismétlődőből
egyszerire átírt mise megtartotta őket, és az időszak-példányok első napjára került, a
saját napján nem jelent meg. A dátumhoz nem nyúl. A kódtól független, a deploy előtt is
futtatható; újrafuttatható. Az `updated_at` a mai budapesti nap lesz, így a következő
`updateMasses` teljes újraindexelést indít.

Előbb kilistázza, amit átír. Ahol az `idoszak_elejen` 1, ott a mise napja egy
időszak-példány első napja: azt a régi szerkesztő újramentése odatolhatta, az eredeti
napot kézzel kell megnézni.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM cal_masses
 WHERE (period_id IS NOT NULL OR experiod IS NOT NULL OR manual_experiod IS NOT NULL)
   AND (rrule IS NULL OR JSON_TYPE(rrule) NOT IN ('OBJECT', 'ARRAY') OR JSON_LENGTH(rrule) = 0
        OR (JSON_VALUE(rrule, '$.freq') = 'daily' AND JSON_VALUE(rrule, '$.count') = 1));
-- >0 -> még kell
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

### `959-naptar-import-hiba.sql`

Két oszlop az `external_calendars`-ra: a naptár legutóbbi importhibája és ideje (#959). Csak
hozzáad. **A kóddal együtt, vagy előtte kell lefutnia**: enélkül minden naptár mentése
`Unknown column` hibával elhasal, a cron piros marad, a /health pedig a naptár-lista helyén
ezt a hibát írja ki.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME='external_calendars' AND COLUMN_NAME='last_error';
-- 0 -> még kell
```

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

### `979-ismetlodesi-szabalyok.sql` — **2027. jan. 1. előtt**

A 2026. januári átállásból maradt három szabály-alakot javítja a `cal_masses`-ban, amit a
weboldal naptára és az iCal/sqlite-ot olvasó kliensek másképp bontanak ki, mint a
keresés és az API (éves szabály hét-nappal, időszak nélküli éves szabály záródátummal,
több hét-nap a hónap n. napján). Nélküle az újévi misék egy része jan. 1-jén hiányzik a
templom naptárából. A részletek a fájl fejlécében.

```bash
docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
  < docker/mysql/migrations/979-ismetlodesi-szabalyok.sql
```

Csak a nem importált misékhez nyúl, és idempotens. A keresés és az API ugyanazokat a
napokat adja. Szándékosan változik az iCal és az sqlite v5 szabálya, a horariosdemisa-export
(`service_times`) pedig az éves szabályú misénél a dátum napját írja ki, nem a régi
hét-napot. A „hónap n. napja" szabályokat naponként külön misére bontja, ezek új
azonosítót kapnak. A módosított sorok `updated_at`-ja miatt a misék indexét a következő
cron-futás teljesen újraépíti, ehhez nincs teendő.

A kimenet elején lista áll azokról az éves misékről, amelyeken a hét-nap nem a dátum
napja. Az átállás ezeket jan. 1-jére tette, a valódi dátumuk a régi `misek` mentéséből
vagy a templomtól tudható. A futtatás után a hét-nap sem marad meg: a listát mentsd el,
és a misét kézzel javítsd.

**Kell-e még?**
```sql
SELECT COUNT(*) FROM cal_masses
 WHERE external_calendar_id IS NULL
   AND ((LOWER(JSON_UNQUOTE(JSON_EXTRACT(rrule, '$.freq'))) = 'yearly'
         AND (JSON_CONTAINS_PATH(rrule, 'one', '$.byweekday')
              OR (period_id IS NULL AND JSON_CONTAINS_PATH(rrule, 'one', '$.until')
                  AND JSON_TYPE(JSON_EXTRACT(rrule, '$.bymonth')) = 'ARRAY'
                  AND JSON_TYPE(JSON_EXTRACT(rrule, '$.bymonthday')) = 'ARRAY')))
     OR (LOWER(JSON_UNQUOTE(JSON_EXTRACT(rrule, '$.freq'))) = 'monthly'
         AND JSON_TYPE(JSON_EXTRACT(rrule, '$.bysetpos')) IN ('INTEGER', 'DOUBLE', 'STRING')
         AND JSON_LENGTH(JSON_EXTRACT(rrule, '$.byweekday')) > 1));
-- >0 -> kell futtatni
```

---

### `890-idozona-europe-budapest.sql` — **KARBANTARTÁSI ABLAK KELL, olvasd el végig**

A munkamenet-időzóna `+05:00`-ról `Europe/Budapest`-re áll (`webapp/functions.php`), és a
történelmi, PHP által írt TIMESTAMP oszlopokat ez a migráció tolja helyre. **A kettő
együtt jár**: külön-külön futtatva a fél rendszer 3-4 órával elcsúszik.

**Előfeltétel — ezt a deploy ELŐTT nézd meg, nem közben:**
```sql
SELECT (SELECT COUNT(*) FROM mysql.time_zone_name)                   AS zonak,
       CONVERT_TZ('2026-07-15 10:00:00','Europe/Budapest','+05:00')  AS nyar,
       CONVERT_TZ('2026-01-15 10:00:00','Europe/Budapest','+05:00')  AS tel;
-- elvárt: zonak > 0, nyar = '2026-07-15 13:00:00', tel = '2026-01-15 14:00:00'
-- NULL vagy eltérés -> a tz-tábla hiányzik. NE menj tovább, töltsd be:
--   docker exec miserend-prod-mysql-1 sh -c 'mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" mysql'
```
A MariaDB a tz-táblát CSAK üres adatkönyvtárnál tölti be, a prod deploy pedig soha nem
üríti a volume-ot — tehát nem lehet feltételezni, hogy megvan. Ha hiányzik, a `CONVERT_TZ`
NEM hibázik, hanem NULL-t ad; a migráció saját őre emiatt áll meg (ERROR 1048).

**A #910 és #913 telepítési sorrendje:** ez a migráció abból indul ki, hogy a
`church_update_tokens.created_at` és az `updates.timestamp` értékét még a MySQL írta.
A #910 ezt PHP-írásra cseréli. Ezért előbb a #913 időzóna-váltását és migrációját kell
végrehajtani; a #910 utána, vagy ugyanabban a leállásban telepíthető. Ha a #910 már
futott a régi `+05:00` kapcsolaton, a két oszlop történelmi adata vegyes: állj meg,
és különítsd el az azóta keletkezett sorokat a telepítési időpont alapján. A jelenlegi
migráció ezeket az oszlopokat kihagyja, így ezt az esetet önmagában nem javítja.

**Sorrend (az alkalmazás és a cronok az utóellenőrzés végéig ÁLLJANAK):**
1. építsd fel vagy töltsd le a javított image-et; még ne indítsd el
2. `docker compose ... stop miserend`, és a hoszt crontab `q=cron` sora kikommentelve;
   várd meg a már futó alkalmazás- és cronfolyamatok leállását
3. friss mentés a leállított írók mellett:
   `docker exec miserend-prod-mysql-1 sh -c 'mariadb-dump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --databases miserend' | gzip > ~/miserend-PRE-890.sql.gz`
4. `docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' < docker/mysql/migrations/890-idozona-europe-budapest.sql`
5. utóellenőrzés (lent), továbbra is leállított alkalmazással
6. csak sikeres ellenőrzés után indítsd a **javított image-et** és engedélyezd a cront;
   a `docker compose start` önmagában a régi konténert indítaná újra, nem cseréli az image-et

**Kell-e még?**
```sql
SELECT COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA='miserend' AND TABLE_NAME='tz_migracio_890';
-- 0 -> még kell
-- 1 -> a naplótábla létezik; ez önmagában NEM bizonyít sikeres migrációt
```
Ha a naplótábla létezik, ellenőrizd a tartalmát is:
```sql
SELECT COUNT(*) AS oszlopok, COUNT(DISTINCT tabla) AS tablak
FROM tz_migracio_890;
-- teljes futás után: oszlopok = 53, tablak = 23
```
A tábla létrehozása a tranzakció előtt történik, ezért egy hibás futás után üresen is
megmaradhat. A nulla bejegyzés nem kész migráció; a részlegesen kitöltött napló pedig
külön vizsgálatot igényel. A sikeres klienskilépést és az alábbi adatellenőrzést is
meg kell várni.

A migráció **idempotens**: a `tz_migracio_890` napló miatt a második futás nulla sort ír.
Enélkül nem lenne az — az eltolt időbélyeg ugyanolyan hihető, mint az eredeti. **A naplótáblát
ezért ne dobd el**: nélküle egy újrafuttatás még egyszer eltolna mindent.

**Utóellenőrzés, még leállított alkalmazás mellett.** A migráció ELŐTT jegyezd fel néhány
sor értékét egy `+05:00`-s munkamenetből; utána ugyanannak kell visszajönnie egy
`Europe/Budapest`-esből:
```sql
SET time_zone='Europe/Budapest';
SELECT MAX(created_at) FROM photos;      -- egyezzen a migráció előtti +05:00-s értékkel
SELECT MAX(timeout)    FROM tokens;      -- ha ez 3-4 órával korábbi, mindenki kilépett
SELECT MAX(deadline_at) FROM crons;      -- ha korábbi, egyszerre indul minden cron
```

Elasticsearch-újraindexelés **nem kell**: a mise-index a `cal_masses.start_date` varchar
mezőből épül, amihez a migráció nem nyúl, a `crons.lastsuccess_at` pedig vele együtt
mozdul, tehát az újraindexelési kapu nem billen át. Ez viszont csak akkor igaz, ha a
kódjavítás és a migráció között NEM futott cron — ezért kell a leállás.

**Amit szándékosan NEM javít:** a DATETIME oszlopokat (`chat.datum`, `user.regdatum`,
`user.lastlogin`, `user.lastactive`, `remarks.admindatum`, `templomok.moddatum`) és a
MySQL órájával írt `church_update_tokens.created_at` / `updates.timestamp` oszlopokat.
Az indoklás a migrációs fájl fejlécében van.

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

### Képek: metaadat-tisztítás (#947) és tájolás (#945)

A #947 előtt az 1200×800-nál kisebb kép bájtra pontosan, minden metaadatával került ki a
nyilvános címére (gépmodell, készítés ideje, XMP, akár GPS), a törölt képek fájljai pedig a
lemezen és a régi URL-jükön maradtak. Az új feltöltések már tiszták; a meglévőket a
`tools/photo-metadata-clean.php` nézi át. **Alapból csak számol**, és metaadat-értéket
(koordinátát, nevet) soha nem ír ki.

A parancsok bármelyik könyvtárból futnak. A konténer élesben `miserend-prod-miserend-1`,
fejlesztőin `miserend-miserend-1`; a `docker exec` `www-data`-ként fut (a compose így
indítja), ugyanazzal a joggal, mint a feltöltés.

```bash
K=miserend-prod-miserend-1
T=/miserend/webapp/tools/photo-metadata-clean.php

# 0. írhatók-e a templomok könyvtárai, és megvan-e mindenhol a kicsi/ (#893)
docker exec $K php /miserend/webapp/tools/photo-dir-check.php
#    0: rendben. 1: előbb a kiírt paranccsal javítsd — a nem írható könyvtárat és a
#    kicsi/ nélküli templom forgatandó képét a tisztító kihagyja, és hibaként jelenti.

# 1. felmérés — semmit nem ír
docker exec $K php $T
#    1: van tennivaló (ez a várt). 0: nincs. 2: nincs meg a képkönyvtár.

# 2. mentés a hosztra, a konténerből kiolvasva; előtte: elfér-e
docker exec $K du -sh /miserend/webapp/kepek/templomok
df -h ~
M=~/kepek-$(date +%F).tgz
docker exec $K tar czf - -C /miserend/webapp/kepek templomok > "$M" \
    && tar tzf "$M" > /dev/null && echo "mentés rendben: $M"
#    Ha nem írja ki, hogy rendben, NE menj tovább.

# 3. próba 20 fájlon; a listából pár képet nézz meg böngészőben
docker exec $K php $T --apply --limit=20 --list
#    1 a várt (maradt tennivaló), de a HIBA-blokk legyen üres.

# 4. teljes futás — újrafuttatható
docker exec $K php $T --apply
#    0: kész. 1: a HIBA-blokk mondja meg, mi maradt. A memóriakorlátba nem férő régi,
#    nagy képekhez:  docker exec $K php -d memory_limit=1G $T --apply

# 5. a törölt képek kint maradt fájljai: előbb átnézni, aztán törölni
docker exec $K php $T --list
docker exec $K php $T --delete-orphans
#    0: kész. 1: maradt árva kép. Az egy óránál fiatalabbat nem törli (lehet, hogy épp
#    most töltik fel): ha csak ilyen maradt, egy óra múlva futtasd újra.
```

Élő oldal mellett is futtatható: a friss árvát nem törli, a futás közben törölt képet nem
hozza vissza. A nem kép árva fájlt (pl. `.txt`) nem törli, és a kilépési kódot sem rontja:
azt a `tools/photo-audit.php` mutatja meg.

**A mentés ugyanazokat a metaadatokat tartalmazza**, amiket eltávolítunk: az ellenőrzés
után töröld (`rm "$M"`). A fájlnevek nem változnak, tehát az URL-ek, az API és az
sqlite-export sem. Visszaállítás a mentésből:
`docker exec -i $K tar xzf - -C /miserend/webapp/kepek < "$M"`.

Amit a szkript nem tud megjavítani: az 1200×800 fölötti képeket eddig is újrakódoltuk, és
közben a tájolásjelző elveszett — ami így oldalra fordult, azt újra kell tölteni.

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

Enélkül a szenzoros végpont (gyóntatás-érzékelő) azonosítás nélkül fogad adatot, és csak
figyelmeztetést ír a naplóba (`[miserend] LoRaWAN: nincs beállítva LORAWAN_TOKEN`). Élesben
állítsd be. Környezeti változó, nem migráció.

### Elasticsearch

Ezekhez **nincs teendő**: a `reindexMissingMasses` és — a #826 óta — a
`reindexChurchesWithoutLocation` cron magától pótolja a kimaradt dokumentumokat.

Teljes újraépítés csak akkor kell, ha a **mapping** változik. Indítása a `/health`
„Időzített feladatok” táblájából, a sor nevére kattintva:

- `\ExternalApi\ElasticsearchApi::updateChurches()` — templomok
- `\ExternalApi\ElasticsearchApi::updateMasses()` — misék, 30+ perc, 500e+ esemény

A `cron_id` környezetenként más: élesben a 39-es a szentségimádás-cron, nem a misék.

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
