#!/usr/bin/env bash
set -euo pipefail

# ------------------------------------------------------------------
# A NYILVÁNOS fejlesztői seed előállítása egy adatbázisból:
#   initdb.d/02-schema.sql      a teljes séma, adat nélkül
#   initdb.d/data/<tábla>.sql   az export_tables táblák adata, kitakarítva
#
# NEM mentés: a dump a repóba kerül, a szabványos kimenetre csak üzenetek.
# Mentéshez mariadb-dump kell.
#
# #998: a forrás-adatbázist csak olvassa. Ami takarítást kér, az már kitakarítva
# másolódik egy eldobható adatbázisba (${DB}_dump_tmp), és onnan megy ki; a csapda
# hibánál és megszakításnál is eldobja. Ehhez kell a jog az adatbázis létrehozására
# (a root-nak megvan). A kimenet ideiglenes könyvtárba készül, és csak sikeres futás
# végén kerül a helyére. Próba: dump-test.sh.
#
#   DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=pw DB=miserend bash docker/mysql/dump.sh
# ------------------------------------------------------------------

HOST="${DB_HOST:-127.0.0.1}"
USER="${DB_USER:-root}"
PASS="${DB_PASSWORD:-pw}"
DB="${DB:-miserend}"

# #998: a régi migrációs fejlécek mentésnek ajánlották (`bash docker/mysql/dump.sh >
# backup.sql`), de az ilyen fájlba csak üzenetek kerülnek. Kézzel gépelt átirányításnál
# (a kimenet fájlba megy, a hibakimenet terminálra) nem fut.
if [ -f /dev/stdout ] && [ -t 2 ]; then
  echo "A dump.sh nem mentés: a kimenetére csak üzenetek kerülnek. Mentéshez mariadb-dump kell." \
    "A futás naplója: bash docker/mysql/dump.sh | tee dump.log" >&2
  exit 1
fi

# Bárhonnan indítva a docker/mysql/initdb.d-be ír.
cd "$(dirname "$0")"
SCHEMA_OUT="initdb.d/02-schema.sql"
DATA_DIR="initdb.d/data"

# Csak ezeknek a tábláknak az ADATA kerül a seedbe. Új tábla alapból kimarad:
# felvenni csak akkor szabad, ha nincs benne személyes adat vagy titok.
#
# Szándékosan nincs itt:
#   személyes adat:  user, chat, church_holders, favorites, remarks, emails,
#                    messages, notification_digest_items, cal_suggestion_packages,
#                    cal_suggestions, updates, stats_searches
#   titok:           tokens, church_update_tokens
#   futási állapot:  crons, distances, osm, lookup_church_osm, lookup_boundary_church,
#                    stats_externalapi, stats_pageviews, templomok_full
#   confessions      #285: a kézi kapcsolás sorában ott a kapcsoló user_id-ja és a
#                    gyóntató pap neve. A seed data/confessions.sql-je marad; frissíteni
#                    csak az érzékelős sorokat szabad:
#                      mariadb-dump --no-create-info --where="user_id IS NULL" miserend confessions
# A data/ alatti user.sql, chat.sql és church_holders.sql kézzel írt minta.
export_tables=(
  attributes
  boundaries
  cal_generated_periods
  cal_masses
  cal_period_years
  cal_periods
  church_links
  church_relationships
  egyhazmegye
  espereskerulet
  events
  external_calendars
  keyword_shortcuts
  lookup_osm_enclosed
  megye
  orszagok
  photos
  szentsegimadasok
  templomok
  varosok
)

# Személyes vagy titkos oszlopok a fenti táblákban: "tábla.oszlop=kifejezés". A
# kifejezést a forrássorból számolja, és az oszlop helyett ez megy ki. Ha az oszlop
# nincs meg (pl. még nem futott a migrációja), a szabály kimarad.
#
# Külső naptár: a privát Google-cím titkos tokent hordoz (/private-…/basic.ics), más
# címben token vagy e-mail-cím lehet. Csak a Google-csoportnaptár publikus címe megy ki;
# a többi helyett egy nem létező cím, kikapcsolva.
PUBLIC_ICAL='^https://calendar[.]google[.]com/calendar/ical/[A-Za-z0-9._-]+(%40|@)group[.]calendar[.]google[.]com/public/basic[.]ics$'
sanitize=(
  "templomok.kontakt=''"
  "templomok.kontaktmail=''"
  "templomok.adminmegj=''"
  "templomok.letrehozta=''"
  "templomok.modositotta=''"
  "templomok.log=''"
  # A felelős az éles belépési név. Helyette a data/user.sql kézzel írt `esztergom`
  # felhasználója marad az Esztergom-Budapesti főegyházmegye felelőse, ahogy a seedben.
  "egyhazmegye.felelos=IF(id = 3, 'esztergom', '')"
  "egyhazmegye.email=''"
  # #921: ki tartja a misét
  "cal_masses.celebrant=NULL"
  "external_calendars.url=IF(url REGEXP '$PUBLIC_ICAL', url, CONCAT('https://naptar.invalid/', id, '.ics'))"
  "external_calendars.active=IF(url REGEXP '$PUBLIC_ICAL', active, 0)"
  # #959: az importhiba szövege
  "external_calendars.last_error=NULL"
  "external_calendars.last_error_at=NULL"
  # #946: ki töltötte fel, és ki hagyta jóvá a képet
  "photos.uploaded_by_user_id=NULL"
  "photos.reviewed_by_user_id=NULL"
)

# Sorok, amelyek nem mehetnek ki: "tábla.oszlop=feltétel", a feltételnek megfelelő sor marad.
# Csak kitakarított táblánál él, és ha az oszlop nincs meg, a szabály kimarad.
keep_rows=(
  # #946: a jóváhagyásra váró kép (cím, fájlnév) még nem nyilvános
  "photos.status=status = 'approved'"
)

# A jelszót a kliensek a környezetből veszik: a parancssorban a `ps` bárkinek megmutatná.
export MYSQL_PWD="$PASS"
MYSQL=(mariadb -h "$HOST" -u "$USER" -N -B)
DUMP=(mariadb-dump -h "$HOST" -u "$USER" --single-transaction --no-tablespaces)

SAFE_DB="${DB}_dump_tmp"
SAFE_CREATED=0
OUT_TMP="$(mktemp -d)"
cleanup() {
  if [ "$SAFE_CREATED" = 1 ]; then
    "${MYSQL[@]}" -e "DROP DATABASE IF EXISTS \`$SAFE_DB\`" \
      || echo "FIGYELEM: a(z) $SAFE_DB adatbázist kézzel kell eldobni." >&2
  fi
  rm -rf "$OUT_TMP"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# A tábla oszlopai, a takarítandók helyén a szabály kifejezésével. Ha volt ilyen, a
# tábla kitakarítva kerül a SAFE_DB-be, és onnan megy ki (SRC_DB); különben a forrásból.
copy_sanitized() {
  local t="$1" cols col rule expr names="" values="" where="1" n=0
  cols="$("${MYSQL[@]}" -e "SELECT column_name FROM information_schema.columns
    WHERE table_schema = '$DB' AND table_name = '$t' AND is_generated = 'NEVER'
    ORDER BY ordinal_position")"
  while IFS= read -r col; do
    expr="\`$col\`"
    for rule in "${sanitize[@]}"; do
      if [ "${rule%%=*}" = "$t.$col" ]; then
        expr="${rule#*=}"
        n=$((n + 1))
      fi
    done
    for rule in "${keep_rows[@]}"; do
      if [ "${rule%%=*}" = "$t.$col" ]; then where="${rule#*=}"; fi
    done
    names="$names${names:+, }\`$col\`"
    values="$values${values:+, }$expr"
  done <<< "$cols"

  SRC_DB="$DB"
  [ "$n" -gt 0 ] || return 0
  "${MYSQL[@]}" -e "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
    CREATE TABLE \`$SAFE_DB\`.\`$t\` LIKE \`$DB\`.\`$t\`;
    INSERT INTO \`$SAFE_DB\`.\`$t\` ($names) SELECT $values FROM \`$DB\`.\`$t\` WHERE $where;"
  SRC_DB="$SAFE_DB"
}

existing=" $("${MYSQL[@]}" -e "SELECT table_name FROM information_schema.tables
  WHERE table_schema = '$DB' AND table_type = 'BASE TABLE'" | tr '\n' ' ') "
if [[ "$existing" != *" templomok "* ]]; then
  echo "A(z) '$DB' adatbázisban nincs templomok tábla, ebből nem készül seed." >&2
  exit 1
fi

# A régi dump.sh a templomok kapcsolati mezőit helyben ürítette, és a templomok_full-ból
# töltötte vissza. Ha ebben sorok vannak, az egy félbeszakadt futás nyoma.
if [[ "$existing" == *" templomok_full "* ]] \
  && [ "$("${MYSQL[@]}" -e "SELECT COUNT(*) FROM \`$DB\`.templomok_full")" -gt 0 ]; then
  echo "FIGYELEM: a templomok_full nem üres: egy korábbi dump.sh-futás félbeszakadt." \
    "Mielőtt eldobod, nézd meg, épek-e a templomok kapcsolati mezői." >&2
fi

SAFE_CREATED=1
"${MYSQL[@]}" -e "DROP DATABASE IF EXISTS \`$SAFE_DB\`; CREATE DATABASE \`$SAFE_DB\`"

# A templomok_full a régi szkript maradéka: a sémába se kerüljön.
echo "Séma: $SCHEMA_OUT"
"${DUMP[@]}" --routines --triggers --events --no-data --skip-add-drop-table \
  --ignore-table="$DB.templomok_full" "$DB" \
  | sed 's/CREATE TABLE `/CREATE TABLE IF NOT EXISTS `/g' > "$OUT_TMP/02-schema.sql"

mkdir -p "$OUT_TMP/data"
for t in "${export_tables[@]}"; do
  if [[ "$existing" != *" $t "* ]]; then
    echo "Nincs ilyen tábla, kihagyom: $t"
    continue
  fi
  copy_sanitized "$t"
  if [ "$SRC_DB" = "$SAFE_DB" ]; then echo "Adat: $t (kitakarítva)"; else echo "Adat: $t"; fi
  "${DUMP[@]}" --no-create-info --skip-triggers --complete-insert \
    "$SRC_DB" "$t" > "$OUT_TMP/data/$t.sql"
done

mkdir -p "$DATA_DIR"
mv "$OUT_TMP/02-schema.sql" "$SCHEMA_OUT"
mv "$OUT_TMP"/data/*.sql "$DATA_DIR"/
echo "Kész: $SCHEMA_OUT és $DATA_DIR/. A listán kívüli táblák data/ fájljai változatlanok."
