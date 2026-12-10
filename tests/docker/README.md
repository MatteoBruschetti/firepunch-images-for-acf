# Test di FirePunch

## PHPUnit e demo in Codex Cloud

Esegui i comandi dalla radice del branch da provare. Servono PHP 8.4 con GD (AVIF e WebP), PDO SQLite e le estensioni richieste da PHPUnit, oltre a `curl`, `unzip` e PHPUnit 12. Il job `latest` di GitHub usa anche Imagick.

```sh
git rev-parse HEAD
php -v
phpunit --version
export WP_TEST_DIR="$PWD/.wp-test"
tests/bin/install-wp.sh latest
php -r 'require $argv[1] . "/wordpress/wp-includes/version.php"; echo "$wp_version\n";' "$WP_TEST_DIR"
phpunit --display-skipped
```

Avvia la demo con `tests/bin/serve-demo.sh`. In un altro terminale Cloud, copia il percorso stampato come `Pagina demo` (per esempio `/?page_id=8`) e verifica la risposta sulla porta `8889`.

```sh
curl --fail --silent --show-error 'http://localhost:8889/?page_id=8' -o /tmp/firepunch-demo.html
grep -oE '<(picture|source|img)([[:space:]][^>]*)?>' /tmp/firepunch-demo.html
```

In ogni `<picture>` verifica le sorgenti AVIF e WebP disponibili e il fallback `<img>` con il percorso JPEG o PNG originale. Per ciascun URL preso da `srcset` o `src`, esegui `curl --fail --silent --show-error -o /dev/null -w '%{http_code} %{content_type}\n' "$URL"`. Attendi `200` e il tipo corrispondente al file, per esempio `image/avif`, `image/webp` o `image/jpeg`. Il server della demo è in ascolto su `localhost:8889` nella macchina Cloud. In Codex Desktop puoi usare l'inoltro SSH della porta `8889` e aggiungere il percorso della pagina all'URL locale.

## Docker con MySQL, Apache e nginx

Avvia Docker prima di usare Compose. Su questo Mac il motore Docker gira in Colima e si avvia con `colima start`.

Dalla radice del repository avvia il laboratorio con PHP 8.4 e l'immagine corrente di WordPress.

```sh
docker compose -f tests/docker/compose.yaml up -d --build --wait
tests/docker/smoke.sh wp-cron
tests/docker/smoke.sh action-scheduler
tests/docker/server-smoke.sh
docker compose -f tests/docker/compose.yaml down
```

Il workflow **Docker integration smoke** esegue i tre script sulle PR e può essere avviato da **Actions → Docker integration smoke → Run workflow**. In caso di errore raccoglie `docker compose logs` nell'artifact `firepunch-compose-logs`. La pulizia del laboratorio GitHub rimuove anche i volumi temporanei. In locale, esegui `docker compose -f tests/docker/compose.yaml logs --no-color` prima di fermare i container se una prova fallisce.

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

## Deploy sul WordPress di staging

Dopo il merge di `staging.yml` in `main`, crea l'environment `staging` in **Settings → Environments**. Nelle regole di deploy seleziona il solo branch `main`. Puoi aggiungere revisori obbligatori se vuoi approvare ogni deploy. Configura questi valori nell'environment GitHub.

| Tipo | Nome | Valore |
| --- | --- | --- |
| Secret | `STAGING_SSH_KEY` | Chiave privata del solo utente di deploy, utilizzabile da SSH senza prompt. |
| Secret | `STAGING_SSH_KNOWN_HOSTS` | Riga `known_hosts` con la chiave pubblica dell'host, verificata con l'hosting. Con una porta diversa da 22, usa `[host]:porta` come nome host nella riga. |
| Variabile | `STAGING_HOST` | Nome DNS o indirizzo dell'host SSH. |
| Variabile | `STAGING_PORT` | Porta SSH, ad esempio `22`. |
| Variabile | `STAGING_SSH_USER` | Utente SSH con permessi per installare il plugin sul sito di prova. |
| Variabile | `STAGING_WP_PATH` | Percorso assoluto della directory WordPress sul server. |
| Variabile | `STAGING_URL` | URL HTTP(S) della home di staging, raggiungibile dal runner GitHub. |

Il server deve essere raggiungibile via SSH dal runner e avere una shell POSIX, `base64` e WP-CLI disponibili nelle sessioni SSH senza TTY. Tieni i tag `v*` e le credenziali SVN per le release WordPress.org.

Pubblica il commit candidato su un branch di questo repository. In **Actions → Deploy FirePunch to staging → Run workflow** seleziona `main` e inserisci lo SHA completo. Da terminale, dalla radice del repository puoi usare il commit corrente se è già pubblicato.

```sh
git rev-parse HEAD
gh workflow run staging.yml --ref main -f commit_sha="$(git rev-parse HEAD)"
gh run list --workflow staging.yml --limit 5
```

Il primo job prepara lo ZIP con i file del plugin del commit candidato. Il job `deploy` usa il workflow da `main`, attende il suo turno, verifica la chiave host e installa lo ZIP con WP-CLI. Il riepilogo riporta SHA, versione, stato di attivazione, URL ed esito HTTP. Se manca un valore, il job elenca i nomi prima di connettersi. Per ripristinare una versione, ripeti il dispatch con lo SHA del commit già verificato, mantenendolo raggiungibile da un branch del repository.

### Verifica con media reali

Per il collaudo automatico, avvia **Actions → FirePunch staging smoke test → Run workflow** da `main` e indica la versione FirePunch già attiva. Il job usa lo stesso environment `staging` del deploy e attende che eventuali deploy finiscano. Puoi lanciarlo anche da terminale.

```sh
gh workflow run staging-smoke.yml --ref main -f expected_version=2.4.1
```

Il test importa un JPEG e un PNG con WP-CLI, pubblica una pagina Gutenberg temporanea e attende fino a cinque minuti che la coda configurata elabori gli allegati. Dal runner GitHub controlla le sorgenti AVIF e WebP, il `Content-Type` e il fallback identico al file originale. Elimina la pagina e gli allegati contrassegnati con il token di collaudo anche se una verifica fallisce. In caso di interruzione della connessione durante la pulizia, il riepilogo riporta il token e il log riporta gli ID da recuperare.

Se il tema attivo non mostra il contenuto Gutenberg, avvia lo stesso workflow con `preview_block_theme=true`. Usa Twenty Twenty-Five per la sola richiesta di anteprima della pagina di prova. Il run verifica il blocco **Contenuto del post** sia nel template sia nell'HTML restituito. Durante la pulizia rimuove l'anteprima e, se installata per il test, la copia temporanea del tema. Il riepilogo conferma il tema attivo dello staging dopo la pulizia.

Per uno staging locale usa una copia già anonimizzata del database e di `wp-content`, inclusi il tema e i plugin necessari a riprodurre ACF, i ritagli e il page builder. Conserva l'archivio fuori dal repository pubblico e importalo in un progetto Compose dedicato. Prima di aprire il sito, verifica che email, webhook e integrazioni di produzione siano disattivati nella copia.

Dopo il deploy, carica una foto JPEG (anche CMYK se rappresentativa) e un PNG con trasparenza dalla Libreria media. Puoi usare anche `wp --path="$STAGING_WP_PATH" --url="$STAGING_URL" media import foto.jpg trasparenza.png --porcelain` sul server. Attendi il worker di FirePunch e verifica lo stato e le varianti dei due allegati nella Libreria media. Se la coda resta in attesa, registra l'esito prima di provare la conversione diretta tramite `wp --path="$STAGING_WP_PATH" --url="$STAGING_URL" firepunch convert --ids=42,43` sostituendo gli ID di esempio.

Inserisci le immagini in una pagina di prova con blocchi Immagine Gutenberg o con campi ACF usando gli ID degli allegati. Apri la pagina e controlla il rendering e gli URL delle varianti. In modalità markup controlla `<picture>`, i `Content-Type` delle sorgenti e il fallback. In modalità server invia `Accept: image/avif,image/webp` all'URL originale e ripeti con `Accept: image/jpeg,image/png` per verificare la risposta di fallback. Registra gli ID dei due allegati, l'URL della pagina, lo stato della coda e gli esiti HTTP. Elimina la pagina e gli allegati di prova a verifica conclusa.
