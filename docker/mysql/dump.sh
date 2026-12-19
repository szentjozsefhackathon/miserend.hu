#!/usr/bin/env bash
set -euo pipefail

# ------------------------------------------------------------------
# Full safe dump: schema + per-table data, templomok sanitization
# ------------------------------------------------------------------
#
# #921: a cal_masses.celebrant (ki tartja a misét) személyes adat. Fejlesztői dumpba
# csak NULL-ként kerülhet, bármelyik eszközzel készül a dump.

HOST="${DB_HOST:-127.0.0.1}"
USER="${DB_USER:-root}"
PASS="${DB_PASSWORD:-pw}"
DB="${DB:-miserend}"

# Output files
SCHEMA_OUT="initdb.d/02-schema.sql"
DATA_DIR="initdb.d/data"
mkdir -p "$DATA_DIR"

# Tables whose DATA must be skipped entirely
ignore_tables=(
  chat
  church_holders
  favorites
  emails
  remarks
  user
  distances
  lookup_boundary_church
  lookup_church_osm
  osm
  messages
  osmtags
  stats_externalapi
  tokens
)

MYSQL="mariadb -h $HOST -u $USER -p$PASS $DB"
DUMP="mariadb-dump -h $HOST -u $USER -p$PASS"

# ------------------------------------------------------------------
# #921: cal_masses a celebráns neve nélkül
# ------------------------------------------------------------------
# Az éles sorokhoz nem nyúlunk: a cal_masses adata egy eldobható adatbázisba másolt,
# kitakarított példányból megy ki (l. 2. lépés). Külön adatbázis, hogy se a séma-dumpba,
# se a táblalistába ne kerüljön, és a tábla neve is maradhasson. Az EXIT-csapda hibánál is
# eldobja. Minden más előtt fut: ha elszáll (pl. még nincs meg az oszlop), éles adathoz
# még nem nyúltunk.
SAFE_DB="${DB}_dump_tmp"
trap '$MYSQL -e "DROP DATABASE IF EXISTS ${SAFE_DB}" || true' EXIT
echo "Copying cal_masses without celebrant names..."
$MYSQL <<SQL
DROP DATABASE IF EXISTS ${SAFE_DB};
CREATE DATABASE ${SAFE_DB};
CREATE TABLE ${SAFE_DB}.cal_masses LIKE cal_masses;
INSERT INTO ${SAFE_DB}.cal_masses SELECT * FROM cal_masses;
UPDATE ${SAFE_DB}.cal_masses SET celebrant = NULL;
SQL

# ------------------------------------------------------------------
# 0) TEMP: handle templomok
# ------------------------------------------------------------------
echo "Backing up templomok..."
$MYSQL <<'SQL'
DROP TABLE IF EXISTS templomok_full;
CREATE TABLE templomok_full LIKE templomok;
INSERT INTO templomok_full SELECT * FROM templomok;

UPDATE templomok
SET
  kontakt      = '',
  kontaktmail  = '',
  adminmegj    = '',
  letrehozta   = '',
  modositotta  = '',
  log          = '';
SQL

# ------------------------------------------------------------------
# 1) SCHEMA-ONLY DUMP (no DROP TABLE)
# ------------------------------------------------------------------
echo "Dumping schema..."
$DUMP \
  --single-transaction \
  --routines \
  --triggers \
  --events \
  --no-tablespaces \
  --no-data \
  --skip-add-drop-table \
  "$DB" > "$SCHEMA_OUT"

sed -i 's/CREATE TABLE `/CREATE TABLE IF NOT EXISTS `/g' $SCHEMA_OUT

echo "✅ Schema dump complete: $SCHEMA_OUT"

# ------------------------------------------------------------------
# 2) DATA-ONLY DUMP (per table)
# ------------------------------------------------------------------
# Get all tables
TABLES=($($MYSQL -N -s -e "SELECT table_name FROM information_schema.tables WHERE table_schema='${DB}';"))

for t in "${TABLES[@]}"; do
  # Skip ignored tables
  if [[ " ${ignore_tables[*]} " == *" $t "* ]]; then
    echo "Skipping data dump for ignored table $t"
    continue
  fi

  # Skip templomok_full
  if [[ "$t" == "templomok_full" ]]; then
    continue
  fi

  # #921: a cal_masses a kitakarított másolatból megy ki (l. fent).
  src_db="$DB"
  if [[ "$t" == "cal_masses" ]]; then
    src_db="$SAFE_DB"
  fi

  echo "Dumping data for table $t..."
  $DUMP \
    --single-transaction \
    --no-create-info \
    --skip-triggers \
    --no-tablespaces \
    "$src_db" "$t" > "$DATA_DIR/$t.sql"
done

# ------------------------------------------------------------------
# 3) RESTORE ORIGINAL templomok DATA
# ------------------------------------------------------------------
$MYSQL <<'SQL'
UPDATE templomok t
JOIN templomok_full f USING (id)
SET
  t.kontakt      = f.kontakt,
  t.kontaktmail  = f.kontaktmail,
  t.adminmegj    = f.adminmegj,
  t.letrehozta   = f.letrehozta,
  t.modositotta  = f.modositotta,
  t.log          = f.log;

DROP TABLE templomok_full;
SQL

echo "✅ Data dumps complete in $DATA_DIR/"
