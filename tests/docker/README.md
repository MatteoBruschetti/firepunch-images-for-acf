# Test con MySQL, Apache e nginx

Avvia Docker prima di usare Compose. Su questo Mac il motore Docker gira in Colima e si avvia con `colima start`.

Dalla radice del repository avvia il laboratorio con PHP 8.4 e l'immagine corrente di WordPress.

```sh
docker compose -f tests/docker/compose.yaml up -d --build --wait
tests/docker/smoke.sh wp-cron
tests/docker/smoke.sh action-scheduler
tests/docker/server-smoke.sh
```

Il primo test installa WordPress e popola la demo. Ogni esecuzione importa poi una foto di prova e attende che la coda persistente registri le varianti. Il servizio `cron` richiama `wp-cron.php` in background. Con Action Scheduler il test controlla anche che dopo l’importazione risulti completata una nuova esecuzione del worker. Entrambi i test verificano le risposte HTTP e il `Content-Type` delle varianti generate.

WordPress gira su Apache all'indirizzo `http://127.0.0.1:8890`. nginx serve direttamente i file AVIF e WebP su `http://127.0.0.1:8891` e inoltra le altre richieste ad Apache. MySQL resta nella rete interna. Lo script attiva il plugin dal working tree, montato in sola lettura.

Il test della modalità server usa un allegato temporaneo. Verifica il blocco Apache e il ripristino di `.htaccess`, installa lo snippet nginx generato dal plugin con il PHP-FPM del laboratorio e passa dalla cache nginx su `http://127.0.0.1:8894`. Alterna gli header Accept sulla stessa URL, inclusi i valori `q=0`. Controlla tagli esclusi, varianti mancanti e sostituzione del sorgente alla stessa URL. Un secondo proxy interno ignora deliberatamente `Cache-Control` e `Vary`. La prova deve lasciare la modalità disattivata e ripristinare il servizio statico. Al termine lo script spegne la modalità, rimuove lo snippet temporaneo e ripristina le impostazioni.

Per una seconda installazione indipendente con WordPress 6.4 e PHP 8.1, usa porte e volumi separati.

```sh
export COMPOSE_PROJECT_NAME=firepunch-wp64
export FIREPUNCH_WP_IMAGE=wordpress:6.4-php8.1-apache
export FIREPUNCH_FPM_IMAGE=wordpress:6.4-php8.1-fpm
export FIREPUNCH_APACHE_PORT=8892 FIREPUNCH_NGINX_PORT=8893 FIREPUNCH_CACHE_PORT=8898
docker compose -f tests/docker/compose.yaml up -d --build --wait
tests/docker/smoke.sh wp-cron
tests/docker/smoke.sh action-scheduler
docker compose -f tests/docker/compose.yaml down
unset COMPOSE_PROJECT_NAME FIREPUNCH_WP_IMAGE FIREPUNCH_FPM_IMAGE FIREPUNCH_APACHE_PORT FIREPUNCH_NGINX_PORT FIREPUNCH_CACHE_PORT
```

Il test usa Action Scheduler 3.8.2 su WordPress 6.4 e 3.9.3 sulle versioni più recenti. `down` ferma i servizi e conserva database e media. Quando torni alla versione precedente di WordPress, usa un progetto Compose separato per evitare di riutilizzare il database aggiornato.

## Staging con media reali

Per uno staging locale usa una copia già anonimizzata del database e di `wp-content`, inclusi il tema e i plugin necessari a riprodurre ACF, i ritagli e il page builder. Conserva l'archivio fuori dal repository pubblico e importalo in un progetto Compose dedicato. Prima di aprire il sito, verifica che email, webhook e integrazioni di produzione siano disattivati nella copia.

Per uno staging su hosting condiviso servono l'URL e un accesso dedicato alla copia. SSH e WP-CLI consentono di confrontare le code, il PHP dell'hosting e i log prima e dopo l'upload. Con una foto JPEG CMYK, un PNG grande e una pagina che usa ritagli ACF, verifica le varianti nella Media Library e le risposte del server per gli URL nel markup. I test automatizzati qui sopra sono destinati al laboratorio con dati di prova.
