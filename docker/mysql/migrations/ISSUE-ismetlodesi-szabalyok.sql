-- #ISSUE: a weboldal naptára és a szerver ugyanarra a szabályra más napot ad.
--
-- A 2026. januári átállás (az azóta törölt `Html\Calendar\Migrate`) három szabály-alakot
-- hagyott hátra, amit a naptár (rrule.js, RFC 5545) másképp bont ki, mint a szerver
-- (`SimpleRRule`: misék indexe, keresés, API). Az iCal és az sqlite-export a szabályt
-- adja tovább, azt a kliens az RFC szerint bontja ki, mint a naptár. A szerkesztő
-- egyiket sem hozza létre.
--
-- 1. Éves szabály hét-nappal. Az egynapos időszakok (Újév) miséi éves szabályt kaptak,
--    de a régi sor hét-napja bennmaradt: `{"freq": "yearly", "count": 1, "byweekday":
--    ["TH"]}` (2026. jan. 1. csütörtök volt). A szerver éves szabálynál nem nézi a
--    BYDAY-t, jan. 1-jét adja. Az rrule.js szűrőnek veszi, 2027. jan. 1. pedig péntek:
--    a naptárban aznap nincs alkalom. A szerkesztő éves szabályt BYDAY nélkül ment.
--    Ugyanígy járt néhány egynapos régi sor (dec. 31., „szilveszter körül"), amit az
--    átállás az „Egész évben" időszakba tett: jan. 1-jei éves szabály lett belőle, a régi
--    sor hét-napjával. A keresés ezeket is jan. 1-jén mutatja, a hét-nap levétele után a
--    naptár is. A valódi dátumuk az átálláskor elveszett. A 0. lépés kilistázza azokat,
--    ahol a hét-nap nem a dátum napja: ezeket kézzel kell javítani, a régi `misek`
--    mentéséből vagy a templommal egyeztetve. Fejlesztői adaton 33 sor: 23 az Újév
--    időszakban, 3 időszak nélkül, 7 az „Egész évben" időszakban (ebből 5 a listán).
--
-- 2. Időszak nélküli éves szabály záródátummal. A dátumos ünnepek (`bymonth` +
--    `bymonthday`) UNTIL-ja 2026-ra szól. A szerver minden évre legenerálja őket, az
--    UNTIL-t nem nézi; a naptár 2026 után egyiket sem mutatja.
--
-- 3. Több hét-nap a hónap n. napján. Az átállás összevonta a csak napban eltérő régi
--    sorokat, így az „első péntek" és az „első szombat" egy szabály lett: `bysetpos: 1,
--    byweekday: ["FR", "SA"]`. A régi miserend és a szerver naponként veszi az elsőt;
--    az rrule.js az RFC szerint a két nap közül a hónap legelsőjét, havonta egyet. A
--    szerkesztő ezt nem tudja ábrázolni (egy napot enged választani), mentéskor a többit
--    eldobná. Naponként külön misére bontom; az ismételt nap (`["FR", "FR"]`) egy lesz.
--
-- Az importált misékhez nem nyúlok, azokat a napi szinkron úgyis felülírja.
-- Idempotens: a WHERE-ek csak a még érintett sorokat fogják meg.
-- A módosított sorok `updated_at`-ja a mai nap, így a misék indexét a következő
-- `updateMasses` újraépíti.
--
-- FUTTATÁS (egyszer, deploy után). A jelszó a konténer környezetéből jön: a puszta `-p`
-- a csőre kötött fájl első sorát olvasná be jelszónak.
--   docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--     < docker/mysql/migrations/ISSUE-ismetlodesi-szabalyok.sql
-- A kimenet elején a 0. lépés listája áll (mentsd el), a végén az ellenőrzés.

-- 0) Lista a kimenetbe: éves szabály, amelyen a hét-nap nem a dátum napja. Ezek valódi
--    dátuma más volt; az 1. lépés után a hét-nap sem marad meg.
SELECT `id`, `church_id`, `period_id`, `start_date`, `rrule`, `comment`
  FROM `cal_masses`
 WHERE `external_calendar_id` IS NULL
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'yearly'
   AND JSON_CONTAINS_PATH(`rrule`, 'one', '$.byweekday')
   AND NOT JSON_CONTAINS(JSON_EXTRACT(`rrule`, '$.byweekday'),
         JSON_QUOTE(ELT(WEEKDAY(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.dtstart'))) + 1,
                        'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU')))
 ORDER BY `church_id`, `id`;

-- 1) Éves szabály: a hét-nap le.
UPDATE `cal_masses`
   SET `rrule` = JSON_REMOVE(`rrule`, '$.byweekday'),
       `updated_at` = CURDATE()
 WHERE `external_calendar_id` IS NULL
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'yearly'
   AND JSON_CONTAINS_PATH(`rrule`, 'one', '$.byweekday');

-- 2) Időszak nélküli éves szabály: a záródátum le. A szerver ilyenkor is évente generál.
UPDATE `cal_masses`
   SET `rrule` = JSON_REMOVE(`rrule`, '$.until'),
       `updated_at` = CURDATE()
 WHERE `external_calendar_id` IS NULL
   AND `period_id` IS NULL
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'yearly'
   AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonth')) = 'ARRAY'
   AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonthday')) = 'ARRAY'
   AND JSON_CONTAINS_PATH(`rrule`, 'one', '$.until');

-- A 3a és a 3b egy tranzakció: ha a 3b elakad (zár, megszakadt kapcsolat), a 3a beszúrása
-- is visszavonódik, így az újrafuttatás nem szúrja be másodszor a leválasztott napokat.
START TRANSACTION;

-- 3a) A hónap n. napjára szóló szabály második, harmadik… hét-napja külön misébe kerül,
--     minden más mezője az eredetié.
INSERT INTO `cal_masses`
  (`church_id`, `external_calendar_id`, `period_id`, `title`, `types`, `rite`, `start_date`,
   `duration`, `rrule`, `experiod`, `manual_experiod`, `exdate`, `lang`, `comment`,
   `location_lat`, `location_lon`, `location_name`, `created_at`, `updated_at`)
SELECT m.`church_id`, m.`external_calendar_id`, m.`period_id`, m.`title`, m.`types`, m.`rite`,
       m.`start_date`, m.`duration`, JSON_SET(m.`rrule`, '$.byweekday', JSON_ARRAY(d.`nap`)),
       m.`experiod`, m.`manual_experiod`, m.`exdate`, m.`lang`, m.`comment`,
       m.`location_lat`, m.`location_lon`, m.`location_name`, CURDATE(), CURDATE()
  FROM `cal_masses` m
  JOIN (
    SELECT DISTINCT h.`id`, j.`nap`
      FROM `cal_masses` h
      JOIN JSON_TABLE(h.`rrule`, '$.byweekday[*]' COLUMNS (`nap` VARCHAR(8) PATH '$')) AS j
     WHERE h.`external_calendar_id` IS NULL
       AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(h.`rrule`, '$.freq'))) = 'monthly'
       AND JSON_TYPE(JSON_EXTRACT(h.`rrule`, '$.bysetpos')) IN ('INTEGER', 'DOUBLE', 'STRING')
       AND j.`nap` <> JSON_UNQUOTE(JSON_EXTRACT(h.`rrule`, '$.byweekday[0]'))
  ) d ON d.`id` = m.`id`
 ORDER BY m.`id`, d.`nap`;

-- 3b) Az eredeti misében csak az első hét-nap marad.
UPDATE `cal_masses`
   SET `rrule` = JSON_SET(`rrule`, '$.byweekday',
                          JSON_ARRAY(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.byweekday[0]')))),
       `updated_at` = CURDATE()
 WHERE `external_calendar_id` IS NULL
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'monthly'
   AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bysetpos')) IN ('INTEGER', 'DOUBLE', 'STRING')
   AND JSON_LENGTH(JSON_EXTRACT(`rrule`, '$.byweekday')) > 1;

COMMIT;

-- Ellenőrzés: mindhárom 0-t kell adjon.
SELECT
  (SELECT COUNT(*) FROM `cal_masses`
    WHERE `external_calendar_id` IS NULL
      AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'yearly'
      AND JSON_CONTAINS_PATH(`rrule`, 'one', '$.byweekday')) AS eves_het_nappal,
  (SELECT COUNT(*) FROM `cal_masses`
    WHERE `external_calendar_id` IS NULL AND `period_id` IS NULL
      AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'yearly'
      AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonth')) = 'ARRAY'
      AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonthday')) = 'ARRAY'
      AND JSON_CONTAINS_PATH(`rrule`, 'one', '$.until')) AS idoszak_nelkuli_eves_zarodatummal,
  (SELECT COUNT(*) FROM `cal_masses`
    WHERE `external_calendar_id` IS NULL
      AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'monthly'
      AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bysetpos')) IN ('INTEGER', 'DOUBLE', 'STRING')
      AND JSON_LENGTH(JSON_EXTRACT(`rrule`, '$.byweekday')) > 1) AS havi_tobb_het_nappal;
