#!/usr/bin/env bash
# A dump.sh próbája (#998) eldobható MariaDB-konténerekben. A fejlesztői adatbázishoz
# nem nyúl, a repó initdb.d-jét csak olvassa.
#
#   docker/mysql/dump-test.sh [a próbált dump.sh útvonala]
#
# 1. Friss adatbázis az initdb.d-ből, a kényes táblákban "szivargas" jelű minta-adattal.
# 2. Futás közbeni hiba: a forrás és a kimenet változatlan, ideiglenes adatbázis nem marad.
#    Fájlba irányított kimenettel (dump.sh > mentes.sql) el sem indul.
# 3. Rendes futás: a forrás változatlan, a kimenetben nincs minta-adat, a jelszó nincs
#    a parancssorban.
# 4. A kimenetből felépített friss adatbázis elindul, és ugyanazok a sorok vannak benne.
set -euo pipefail
cd "$(dirname "$0")"
TESTED="$(cd "$(dirname "${1:-dump.sh}")" && pwd)/$(basename "${1:-dump.sh}")"
IMAGE="${IMAGE:-mariadb:12}"
PW=probajelszo
ID="dumptest-$$"
WORK="$(mktemp -d)"
cleanup() {
  docker rm -f "$ID-src" "$ID-new" >/dev/null 2>&1 || true
  docker network rm "$ID" >/dev/null 2>&1 || true
  rm -rf "$WORK"
}
trap cleanup EXIT

hibak=0
ok()   { echo "  ok    $*"; }
hiba() { echo "  HIBA  $*"; hibak=$((hibak + 1)); }

start_db() { # konténer initdb-könyvtár
  docker run -d --name "$1" --network "$ID" -e MARIADB_ROOT_PASSWORD="$PW" \
    -e MARIADB_DATABASE=miserend -v "$2:/docker-entrypoint-initdb.d:ro" "$IMAGE" >/dev/null
  for _ in $(seq 1 600); do
    if docker logs "$1" 2>&1 | grep -q "init process done" \
      && docker exec -e MYSQL_PWD="$PW" "$1" mariadb -h127.0.0.1 -uroot -e "SELECT 1" >/dev/null 2>&1; then
      return 0
    fi
    [ "$(docker inspect -f '{{.State.Running}}' "$1")" = true ] || break
    sleep 2
  done
  docker logs "$1" 2>&1 | tail -20 >&2
  return 1
}
sql() { # konténer, majd a mariadb kliens argumentumai
  local c="$1"; shift
  docker exec -i -e MYSQL_PWD="$PW" "$c" mariadb -uroot -N -B miserend "$@"
}
# Az adatbázisok listája és a forrás minden táblájának ellenőrzőösszege.
state() {
  sql "$ID-src" -e "SELECT GROUP_CONCAT(schema_name ORDER BY schema_name) FROM information_schema.schemata"
  sql "$ID-src" -e "CHECKSUM TABLE $(sql "$ID-src" -e "SET SESSION group_concat_max_len = 65536;
    SELECT GROUP_CONCAT(CONCAT('\`', table_name, '\`') ORDER BY table_name) FROM information_schema.tables
    WHERE table_schema = 'miserend' AND table_type = 'BASE TABLE'")"
}
run_dump() { # [parancs] [docker run kapcsoló]; a FAIL_TABLE-t dumpolva a mariadb-dump elhasal
  rm -f "$WORK/argv.log"
  docker run --rm --init ${2:-} --network "$ID" --user "$(id -u):$(id -g)" -v "$WORK:/work" -w /work \
    -e DB_HOST="$ID-src" -e DB_PASSWORD="$PW" -e FAIL_TABLE="${FAIL_TABLE:-}" \
    -e PATH="/work/shim:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin" \
    "$IMAGE" bash -c "${1:-bash /work/dump.sh}" > "$WORK/run.log" 2>&1
}
# A kimeneti könyvtár újra a repó initdb.d-jének másolata: minden próba ehhez mér.
fresh_out() { rm -rf "$WORK/initdb.d"; cp -R initdb.d "$WORK/initdb.d"; }

echo "Próbált szkript: $TESTED"
cp "$TESTED" "$WORK/dump.sh"
fresh_out
mkdir "$WORK/shim"
# A kliensek parancssorát naplózza (ezt látná a ps), és kérésre elbuktatja a dumpot.
cat > "$WORK/shim/mariadb" <<'SH'
#!/bin/sh
echo "$(basename "$0") $*" >> /work/argv.log
if [ "$(basename "$0")" = mariadb-dump ] && [ -n "$FAIL_TABLE" ]; then
  for a in "$@"; do [ "$a" = "$FAIL_TABLE" ] && { echo "kikényszerített hiba: $a" >&2; exit 1; }; done
fi
exec "/usr/bin/$(basename "$0")" "$@"
SH
cp "$WORK/shim/mariadb" "$WORK/shim/mariadb-dump"
chmod +x "$WORK/shim/mariadb" "$WORK/shim/mariadb-dump"

docker network create "$ID" >/dev/null
echo "Forrás-adatbázis az initdb.d-ből..."
start_db "$ID-src" "$PWD/initdb.d" || { echo "A forrás nem indult el." >&2; exit 1; }

# Minta-adat. A cal_masses.celebrant (#921), a confessions kézi oszlopai (#285) és az
# external_calendars.last_error (#959) még nyitott PR-ekből jön: itt kézzel kerülnek fel.
sql "$ID-src" <<'SQL'
SET foreign_key_checks = 0;
ALTER TABLE cal_masses ADD COLUMN IF NOT EXISTS celebrant VARCHAR(100) DEFAULT NULL;
ALTER TABLE confessions ADD COLUMN IF NOT EXISTS `until` DATETIME NULL,
  ADD COLUMN IF NOT EXISTS user_id INT(11) NULL, ADD COLUMN IF NOT EXISTS confessor VARCHAR(100) NULL;
ALTER TABLE external_calendars ADD COLUMN IF NOT EXISTS last_error TEXT NULL,
  ADD COLUMN IF NOT EXISTS last_error_at DATETIME NULL;
UPDATE photos SET uploaded_by_user_id = 987654, reviewed_by_user_id = 987654 ORDER BY id LIMIT 5;

UPDATE templomok SET kontakt = 'Szivargas Kapcsolattarto', kontaktmail = 'szivargas.kontakt@example.com',
  adminmegj = 'szivargas adminmegj', letrehozta = 'szivargas_l', modositotta = 'szivargas_m',
  `log` = 'szivargas log' ORDER BY id LIMIT 50;
UPDATE egyhazmegye SET felelos = 'szivargas_f', email = 'szivargas.ehm@example.com' WHERE id IN (1, 3);
UPDATE cal_masses SET celebrant = 'Szivargas Celebrans' ORDER BY id LIMIT 20;
UPDATE external_calendars SET last_error = 'szivargas importhiba', last_error_at = NOW() ORDER BY id LIMIT 1;
INSERT INTO external_calendars (church_id, name, url) VALUES
  (1254, 'privat', 'https://calendar.google.com/calendar/ical/c_abc%40group.calendar.google.com/private-szivargas0123456789/basic.ics'),
  (1254, 'gmail', 'https://calendar.google.com/calendar/ical/szivargas.plebanos%40gmail.com/public/basic.ics'),
  (1254, 'token', 'https://naptar.example.com/feed.ics?token=szivargas');
INSERT INTO photos (church_id, filename, title, uploaded_by_user_id, status) VALUES
  (1254, 'szivargas-fuggo.jpg', 'szivargas fuggo kep', 2, 'pending');
INSERT INTO confessions (deduplicationId, church_id, local_id, fulldata, status, user_id, confessor)
  VALUES (UUID(), 1254, 1, '{}', 'ON', 2, 'Szivargas Gyontato');
INSERT INTO cal_suggestion_packages (church_id, sender_name, sender_email, sender_message)
  VALUES (1254, 'Szivargas Bekuldo', 'szivargas.bekuldo@example.com', 'szivargas uzenet');
INSERT INTO cal_suggestions (package_id, mass_state, changes)
  VALUES (LAST_INSERT_ID(), 'NEW', '{"comment": "szivargas javaslat"}');
INSERT INTO notification_digest_items (uid, email, type, church_id, title, url)
  VALUES (2, 'szivargas.digest@example.com', 'remark', 1254, 'szivargas', '/templom/1254');
INSERT INTO church_update_tokens (token, uid, church_id, email_batch_id, expires_at)
  VALUES ('szivargas-token', 2, 1254, 'szivargas-batch', NOW() + INTERVAL 7 DAY);
INSERT INTO tokens (type, name, uid) VALUES ('login', 'szivargas-login', 2);
INSERT INTO emails (type, `to`, subject, body) VALUES ('proba', 'szivargas.level@example.com', 'szivargas', 'szivargas');
INSERT INTO remarks (nev, login, email, church_id, leiras)
  VALUES ('Szivargas Eszrevetel', 'szivargas', 'szivargas.eszrevetel@example.com', 1254, 'szivargas');
INSERT INTO user (login, email, nev) VALUES ('szivargas', 'szivargas.user@example.com', 'Szivargas User');
INSERT INTO updates (uid, tid) VALUES (2, 1254);
INSERT INTO stats_searches (date, keyword, hits, count) VALUES (CURDATE(), 'szivargas kereses', 1, 1);
SQL
before="$(state)"

echo "Futás közbeni hiba (a templomok dumpja elhasal):"
if FAIL_TABLE=templomok run_dump; then hiba "a szkript hiba ellenére 0-val lépett ki"; else ok "nem 0 a kilépési kód"; fi
[ "$(state)" = "$before" ] && ok "a forrás változatlan" || hiba "a forrás megváltozott"
diff -rq initdb.d "$WORK/initdb.d" >/dev/null && ok "a kimenet változatlan" || hiba "félkész kimenet maradt"

echo "Fájlba irányított kimenet (a régi migrációs fejlécek így ajánlották mentésnek):"
fresh_out
# -t: a hibakimenet terminál, mint kézi gépelésnél.
if run_dump 'bash /work/dump.sh > /work/mentes.sql' -t; then hiba "lefutott, mintha mentés volna"
else ok "nem fut"; fi
[ "$(state)" = "$before" ] && ok "a forrás változatlan" || hiba "a forrás megváltozott"
diff -rq initdb.d "$WORK/initdb.d" >/dev/null && ok "a kimenet változatlan" || hiba "a kimenet megváltozott"

echo "Rendes futás:"
fresh_out
if run_dump; then ok "0 a kilépési kód"; else hiba "a szkript elhasalt"; tail -20 "$WORK/run.log" >&2; fi
[ "$(state)" = "$before" ] && ok "a forrás változatlan, ideiglenes adatbázis nem maradt" || hiba "a forrás megváltozott"
leak="$(grep -rli szivargas "$WORK/initdb.d" || true)"
grep -q 987654 "$WORK/initdb.d/data/photos.sql" && hiba "felhasználó-azonosító a képeknél" || ok "a képeknél nincs felhasználó-azonosító"
[ -z "$leak" ] && ok "nincs minta-adat a kimenetben" || hiba "minta-adat a kimenetben: $(echo $leak)"
if [ ! -s "$WORK/argv.log" ]; then hiba "nincs parancssor-napló"
elif grep -q -- "$PW" "$WORK/argv.log"; then hiba "a jelszó a parancssorban"
else ok "a jelszó nincs a parancssorban"; fi
grep -q "group.calendar.google.com/public/basic.ics" "$WORK/initdb.d/data/external_calendars.sql" \
  && ok "a publikus naptárcím megmaradt" || hiba "eltűnt a publikus naptárcím"
grep -qi "templomok_full" "$WORK/initdb.d/02-schema.sql" && hiba "a templomok_full a sémában" || ok "nincs templomok_full a sémában"

echo "Friss adatbázis a kimenetből:"
if start_db "$ID-new" "$WORK/initdb.d"; then
  ok "elindult"
  for t in templomok cal_masses photos external_calendars egyhazmegye; do
    # A jóváhagyásra váró kép szándékosan marad ki.
    a="$(sql "$ID-src" -e "SELECT COUNT(*) FROM \`$t\` $([ "$t" = photos ] && echo "WHERE status = 'approved'")")"
    b="$(sql "$ID-new" -e "SELECT COUNT(*) FROM \`$t\`")"
    [ "$a" = "$b" ] && ok "$t: $b sor" || hiba "$t: $a sor helyett $b"
  done
  n="$(sql "$ID-new" -e "SELECT COUNT(*) FROM external_calendars WHERE url LIKE 'https://naptar.invalid/%' AND active = 0")"
  [ "$n" = 3 ] && ok "a 3 nem publikus naptár kikapcsolt helykitöltőt kapott" || hiba "kitakarított naptár: $n, nem 3"
  f="$(sql "$ID-new" -e "SELECT GROUP_CONCAT(id, ':', felelos ORDER BY id) FROM egyhazmegye WHERE felelos <> ''")"
  [ "$f" = "3:esztergom" ] && ok "egyházmegyei felelős csak a minta-felhasználó" || hiba "egyházmegyei felelősök: $f"
else
  hiba "a kimenetből nem áll fel adatbázis"
fi

if [ "$hibak" -gt 0 ]; then echo "$hibak HIBA"; exit 1; fi
echo "Minden rendben."
