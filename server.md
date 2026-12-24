# Gondolatok a szerverrel kapcsolatban

Szükséges a caddy elindítása: `sudo caddy start --config /etc/caddy/Caddyfile`

Aztán a docker: `docker compose miserend up -d`

Ha teljes mysqldump másolásra van szükség: 

```
 set -o pipefail
 docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' < [local sql file]
 gunzip -c [mentés].sql.gz | docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend'
```

A `pipefail` nélkül egy csonka `.gz` visszatöltése is 0-val lép ki: a gunzip hibáját a
mariadb kódja elfedi. Root kell, mert a deploy mentése (`/home/github_action/backups/`)
`--all-databases`-szel készül, és a `user` fiók a `mysql` adatbázisnál `Access denied`-del
félbehagyja. Ez a mentés a `mysql` adatbázist, vele a fiókok jelszavát is a mentéskorira
állítja vissza.

A `user` fiók neve/jelszava a `MYSQL_USER` / `MYSQL_PASSWORD` env-változóból jön
(alapértelmezés: `user` / `pw`), a rootté a `MYSQL_ROOT_PASSWORD`-ből. Ha az `.env`-ben
egyedit állítasz be, azt az adatbázisban is át kell vezetni — részletek az
`.env.example`-ben (#668).

