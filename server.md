# Gondolatok a szerverrel kapcsolatban

Szükséges a caddy elindítása: `sudo caddy start --config /etc/caddy/Caddyfile`

Aztán a docker: `docker compose miserend up -d`

Ha teljes mysqldump másolásra van szükség: 

```
 docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' < [local sql file]
 gunzip -c [mentés].sql.gz | docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend'
```

A `user` fiók neve/jelszava a `MYSQL_USER` / `MYSQL_PASSWORD` env-változóból jön
(alapértelmezés: `user` / `pw`), a rootté a `MYSQL_ROOT_PASSWORD`-ből. Ha az `.env`-ben
egyedit állítasz be, azt az adatbázisban is át kell vezetni — részletek az
`.env.example`-ben (#668).

