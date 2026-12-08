<?php
/**
 * Plugin Name: FirePunch | Instant AVIF & WebP images for Advanced Custom Fields developers
 * Description: Automatic and asynchronous AVIF & WebP image optimization for ACF custom themes.
 * Version:     2.2.6
 * Author:      Matteo Bruschetti
 * Author URI:  https://matteobruschetti.it
 * License:     GPLv2 or later
 * Text Domain: firepunch-images-for-acf
 * Requires at least: 6.2
 * Requires PHP: 8.1
 *
 * === System Requirements & Dependencies ===
 * To ensure correct functionality, the server and the theme must meet the following requirements:
 *
 * 1. SERVER & PHP:
 * - PHP version 8.1 or higher (required for native AVIF support in the GD library).
 * - GD Extension (v2.3.0+) or ImageMagick with both AVIF and WebP support enabled in the graphics module.
 *
 * 2. THEME DEVELOPMENT (ACF / Custom Theme):
 * - The theme must retrieve images using the Attachment ID.
 * - If used with ACF (Advanced Custom Fields), use the "Image ID" return format, or "Image Array" and read its 'ID' key.
 * - Template images must be rendered using either the global plugin function `firepunch_img($id)` or the native `wp_get_attachment_image($id)`.
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MB_AVIF_WebP_Optimizer
 *
 * Handles backend image generation, frontend HTML rewriting, metadata manipulation,
 * and attachment deletion cleanup for AVIF and WebP variants.
 */
class MB_AVIF_WebP_Optimizer {

	/**
	 * Cron hook that re-queues conversions killed by a PHP timeout.
	 */
	const RECOVERY_HOOK = 'firepunch_recover_stalled_variants';

	/**
	 * Postmeta holding the UNIX timestamp at which a conversion run started.
	 *
	 * Presente = quel run non è arrivato alla fine. Viene rimosso al completamento.
	 */
	const PENDING_META = '_firepunch_pending';

	/**
	 * Postmeta counting how many incomplete runs an attachment has accumulated.
	 */
	const ATTEMPTS_META = '_firepunch_attempts';

	/**
	 * How many incomplete runs to tolerate before giving up on an attachment.
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Seconds before an unfinished run is considered stalled rather than in progress.
	 *
	 * 15 minuti: abbondantemente più del tempo che serve a un singolo allegato, così
	 * non rimettiamo in coda un job che sta ancora legittimamente lavorando.
	 */
	const STALL_GRACE_SECONDS = 900;

	/**
	 * Instance of this class.
	 *
	 * @var MB_AVIF_WebP_Optimizer|null
	 */
	private static $instance = null;

	/**
	 * Re-entrancy guard raised while persisting variant keys.
	 *
	 * @var bool
	 */
	private $persisting = false;

	/**
	 * Variant keys queued for persistence at shutdown, keyed by attachment ID.
	 *
	 * @var array
	 */
	private $pending_variant_writes = array();

	/**
	 * Get the singleton instance.
	 *
	 * @return MB_AVIF_WebP_Optimizer
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Registers hooks.
	 */
	private function __construct() {
		// Backend hook for variant generation when attachment metadata is generated
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'generate_variants_on_upload' ), 10, 2 );

		// Asynchronous background generation hook
		add_action( 'mb_avif_webp_generate_variants', array( $this, 'process_attachment_variants' ) );

		// Frontend hooks for rewriting <img> to <picture>
		add_filter( 'wp_get_attachment_image', array( $this, 'filter_attachment_image_html' ), 10, 5 );

		// Metadata hook for dynamic "ghost file" inclusion
		add_filter( 'wp_get_attachment_metadata', array( $this, 'filter_attachment_metadata' ), 10, 2 );

		// Image edits (crop, rotate, restore) replace files without regenerating metadata
		add_filter( 'wp_update_attachment_metadata', array( $this, 'handle_metadata_update' ), 10, 2 );

		// Cleanup hook when attachment is deleted
		add_action( 'delete_attachment', array( $this, 'cleanup_variants_on_delete' ) );

		// Recovery sweeper for runs killed mid-way by a PHP timeout
		add_action( 'init', array( $this, 'maybe_schedule_recovery' ) );
		add_action( self::RECOVERY_HOOK, array( $this, 'recover_stalled_variants' ) );

		// Diagnostic page hook
		add_action( 'admin_menu', array( $this, 'add_diagnostic_page' ) );

		// Quick link to settings on the plugins page
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_plugin_action_links' ) );
	}

	/**
	 * Adds the "Settings" link to the WordPress plugins page.
	 *
	 * @param array $links Array of existing action links.
	 * @return array Updated array of links.
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=firepunch-images-for-acf' ) ) . '">' . esc_html__( 'Settings', 'firepunch-images-for-acf' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Backend Hook: Generates AVIF and WebP files when image metadata is generated.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function generate_variants_on_upload( $metadata, $attachment_id ) {
		// Verify this is an image attachment by checking file presence.
		if ( empty( $metadata['file'] ) ) {
			return $metadata;
		}

		// Le GIF non vengono convertite: evitiamo di accodare un job che scarterebbe
		// comunque il file a fine pipeline. Il motivo è spiegato in
		// generate_variants_for_file(), che resta il controllo autoritativo.
		if ( 'image/gif' === get_post_mime_type( $attachment_id ) ) {
			return $metadata;
		}

		// Gli allegati non-immagine non producono varianti: senza questo controllo ogni
		// upload di quel tipo accodava un job che scartava il file solo a fine pipeline,
		// gonfiando la coda e la catena di offset di WP-Cron. Le anteprime dei PDF non
		// arrivano qui: i loro metadati non hanno la chiave 'file' e il return sopra le
		// esclude già.
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return $metadata;
		}

		// Questo hook scatta anche a ogni rigenerazione dei ritagli: se le dimensioni
		// registrate sono cambiate, i vecchi file non esistono più ma le loro varianti
		// resterebbero su disco per sempre, invisibili sia al frontend che alla
		// cancellazione dell'allegato.
		$this->cleanup_orphaned_variants( $attachment_id, $metadata );

		$this->enqueue_variant_job( $attachment_id );

		return $metadata;
	}

	/**
	 * Re-queues the conversion when a metadata save replaces the source files.
	 *
	 * L'editor immagini di WordPress (ritaglio, rotazione, scala, ripristino
	 * dell'originale) scrive file nuovi e salva i metadati con
	 * wp_update_attachment_metadata(), senza passare da wp_generate_attachment_metadata:
	 * generate_variants_on_upload() non scatta, le nuove immagini non ricevevano mai
	 * varianti e le chiavi del file precedente restavano nei metadati.
	 *
	 * @param array $data          Attachment metadata about to be saved.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function handle_metadata_update( $data, $attachment_id ) {
		if ( ! is_array( $data ) || empty( $data['file'] ) ) {
			return $data;
		}

		$stored = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );

		// Primo salvataggio dell'upload: se ne occupa generate_variants_on_upload().
		if ( ! is_array( $stored ) || empty( $stored['file'] ) ) {
			return $data;
		}

		if ( ! $this->source_files_changed( $stored, $data ) ) {
			return $data;
		}

		$this->cleanup_orphaned_variants( $attachment_id, $data );
		$this->enqueue_variant_job( $attachment_id );

		return $this->strip_stale_variant_keys( $data );
	}

	/**
	 * Whether a metadata save points the original or an existing size to a different file.
	 *
	 * Un taglio che compare o sparisce non conta: durante l'upload e la rigenerazione il
	 * core salva i metadati un taglio alla volta, e quei flussi passano già da
	 * generate_variants_on_upload().
	 *
	 * @param array $stored Metadata currently in the database.
	 * @param array $data   Metadata about to be saved.
	 * @return bool
	 */
	private function source_files_changed( $stored, $data ) {
		if ( $stored['file'] !== $data['file'] ) {
			return true;
		}

		if ( empty( $stored['sizes'] ) || empty( $data['sizes'] ) || ! is_array( $data['sizes'] ) ) {
			return false;
		}

		foreach ( $data['sizes'] as $size_key => $size ) {
			if ( isset( $size['file'], $stored['sizes'][ $size_key ]['file'] ) && $stored['sizes'][ $size_key ]['file'] !== $size['file'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Removes variant keys that name a file other than the one they sit next to.
	 *
	 * Senza le chiavi has_complete_variant_keys() torna falsa e il frontend riscansiona
	 * il disco finché il job appena accodato non scrive i valori reali.
	 *
	 * @param array $metadata Attachment metadata.
	 * @return array
	 */
	private function strip_stale_variant_keys( $metadata ) {
		foreach ( array( 'webp', 'avif' ) as $format ) {
			$key = $format . '_file';

			if ( isset( $metadata[ $key ] ) && $metadata[ $key ] !== $metadata['file'] . '.' . $format ) {
				unset( $metadata[ $key ] );
			}

			if ( empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
				continue;
			}

			foreach ( $metadata['sizes'] as $size_key => $size ) {
				if ( isset( $size[ $key ] ) && ( empty( $size['file'] ) || $size[ $key ] !== $size['file'] . '.' . $format ) ) {
					unset( $metadata['sizes'][ $size_key ][ $key ] );
				}
			}
		}

		return $metadata;
	}

	/**
	 * Queues the background conversion for one attachment.
	 *
	 * Estratta da generate_variants_on_upload() perché il recupero dei run interrotti
	 * deve riaccodare esattamente allo stesso modo.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function enqueue_variant_job( $attachment_id ) {
		// Scheduliamo l'elaborazione in background
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			// Action Scheduler (WooCommerce e altri) gestisce le code in background in modo sequenziale
			as_enqueue_async_action( 'mb_avif_webp_generate_variants', array( (int) $attachment_id ) );
		} else {
			// WP-Cron fallback con distanziamento degli eventi (offset) per evitare congestioni/DoS
			$now = time();

			// get_transient() torna false se assente: il cast a int lo rende 0, quindi
			// minore di $now, ed è già il caso "riparti da adesso".
			$last_scheduled = (int) get_transient( 'mb_avif_webp_last_scheduled' );

			if ( $last_scheduled < $now ) {
				$schedule_time = $now;
			} else {
				$schedule_time = $last_scheduled + 10; // Spazia gli eventi di 10 secondi l'uno dall'altro
			}

			// Tetto all'orizzonte di pianificazione. Senza di esso un import massiccio
			// spinge la testa della catena a giorni di distanza e le ultime immagini non
			// verrebbero convertite per giorni. Raggiunto il tetto gli eventi si
			// accumulano sullo stesso istante: recover_stalled_variants() è la rete di
			// sicurezza per i run che finiscono in timeout.
			$schedule_time = min( $schedule_time, $now + ( 6 * HOUR_IN_SECONDS ) );

			// Il TTL deve coprire l'orizzonte pianificato. Con il vecchio HOUR_IN_SECONDS
			// fisso, una coda più lunga di un'ora faceva scadere il transient prima di
			// raggiungere la sua stessa testa: get_transient() tornava false, la catena
			// ripartiva da $now e da quel momento ogni nuovo evento si ammassava sugli
			// altri, esattamente la raffica che l'offset esiste per evitare.
			$ttl = ( $schedule_time - $now ) + HOUR_IN_SECONDS;

			set_transient( 'mb_avif_webp_last_scheduled', $schedule_time, $ttl );
			wp_schedule_single_event( $schedule_time, 'mb_avif_webp_generate_variants', array( (int) $attachment_id ) );
		}
	}

	/**
	 * Registers the recurring recovery sweep if it is not scheduled yet.
	 *
	 * @return void
	 */
	public function maybe_schedule_recovery() {
		if ( ! wp_next_scheduled( self::RECOVERY_HOOK ) ) {
			wp_schedule_event( time() + self::STALL_GRACE_SECONDS, 'hourly', self::RECOVERY_HOOK );
		}
	}

	/**
	 * Clears the scheduled recovery sweep. Runs on plugin deactivation.
	 *
	 * @return void
	 */
	public static function on_deactivate() {
		wp_clear_scheduled_hook( self::RECOVERY_HOOK );
	}

	/**
	 * Re-queues conversions whose run never reached the end.
	 *
	 * Un timeout PHP a metà di process_attachment_variants() uccide la richiesta senza
	 * lasciare traccia: i tagli non ancora elaborati non ricevono varianti e nulla li
	 * rimette in coda. "Variante mancante" non è un segnale utilizzabile, perché
	 * keep_only_if_smaller() cancella di proposito le varianti controproducenti; serve
	 * quindi un marcatore esplicito di lavoro iniziato e non concluso.
	 *
	 * Il riaccodamento è economico: generate_variants_for_file() esce subito sui file
	 * già convertiti, quindi ogni tentativo riprende da dove si era fermato.
	 *
	 * @return void
	 */
	public function recover_stalled_variants() {
		$stalled = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'numberposts'            => 20,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'             => array(
					array(
						'key'     => self::PENDING_META,
						'value'   => time() - self::STALL_GRACE_SECONDS,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		if ( empty( $stalled ) ) {
			return;
		}

		foreach ( $stalled as $attachment_id ) {
			$attempts = (int) get_post_meta( $attachment_id, self::ATTEMPTS_META, true );

			if ( $attempts >= self::MAX_ATTEMPTS ) {
				// Rinunciamo. Senza questo tetto un allegato che non riesce mai a
				// completare (immagine enorme, encoder lento, time limit basso)
				// verrebbe riaccodato in eterno a ogni passaggio del recupero.
				$this->clear_pending_marker( $attachment_id );

				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log(
						sprintf(
							'FirePunch: giving up on attachment %d after %d incomplete conversion runs',
							$attachment_id,
							$attempts
						)
					);
				}

				continue;
			}

			update_post_meta( $attachment_id, self::ATTEMPTS_META, $attempts + 1 );

			// Rinnoviamo il timestamp: senza questo il passaggio successivo del recupero
			// riaccoderebbe lo stesso allegato mentre il job appena messo in coda sta
			// ancora girando, bruciando tentativi a vuoto.
			update_post_meta( $attachment_id, self::PENDING_META, time() );

			$this->enqueue_variant_job( $attachment_id );
		}
	}

	/**
	 * Removes the in-progress markers for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function clear_pending_marker( $attachment_id ) {
		delete_post_meta( $attachment_id, self::PENDING_META );
		delete_post_meta( $attachment_id, self::ATTEMPTS_META );
	}

	/**
	 * Background task: elabora in modo asincrono l'allegato per generare le varianti.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function process_attachment_variants( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return;
		}

		// Rimuoviamo temporaneamente il nostro filtro sui metadati per evitare letture
		// anticipate o interferenze. Il try/finally garantisce che venga riagganciato
		// anche se una conversione solleva un errore: senza di esso, con Action Scheduler
		// che elabora un intero batch in una sola richiesta PHP, un singolo errore
		// lascerebbe il filtro staccato per tutte le immagini successive del batch.
		remove_filter( 'wp_get_attachment_metadata', array( $this, 'filter_attachment_metadata' ), 10 );

		try {
			$metadata = wp_get_attachment_metadata( $attachment_id );

			if ( empty( $metadata ) || empty( $metadata['file'] ) ) {
				// Non c'è nulla da convertire: se un tentativo precedente aveva lasciato
				// un marcatore, togliamolo per non far inseguire al recupero un allegato
				// che non ha lavoro da fare.
				$this->clear_pending_marker( $attachment_id );
				return;
			}

			// Marcatore di lavoro iniziato. Se la richiesta muore per timeout PHP a metà
			// conversione questo resta nel database, ed è l'unico segnale non ambiguo di
			// lavoro incompleto: recover_stalled_variants() lo cerca per riaccodare.
			update_post_meta( $attachment_id, self::PENDING_META, time() );

			$uploads = wp_upload_dir();
			if ( ! empty( $uploads['error'] ) ) {
				// Errore potenzialmente transitorio: lasciamo il marcatore, così il
				// recupero riprova invece di abbandonare l'allegato per sempre.
				return;
			}

			$base_dir = $uploads['basedir'] . '/' . dirname( $metadata['file'] );
			$base_dir = rtrim( $base_dir, '/\\' ) . '/';

			// 1. Process original file
			$this->generate_variants_for_file( $uploads['basedir'] . '/' . $metadata['file'] );

			// 2. Process all generated sizes (thumbnails, custom sizes, etc.)
			if ( ! empty( $metadata['sizes'] ) ) {
				/**
				 * Filters which registered image sizes receive next-gen variants.
				 *
				 * Un'installazione tipica registra 12-18 tagli, quindi fino a ~38 encoding per
				 * upload: su hosting condiviso con WP-Cron è la causa più comune di timeout a
				 * metà lavoro. Buona parte è comunque sprecata, perché transform_img_to_picture()
				 * usa solo i candidati presenti nello srcset dell'<img>, e il core esclude dallo
				 * srcset i tagli con proporzioni diverse (es. thumbnail ritagliata 150x150).
				 *
				 * Default: tutti i tagli, per non alterare il comportamento esistente.
				 *
				 * @param string[] $size_keys     Size keys to convert.
				 * @param int      $attachment_id Attachment ID.
				 * @param array    $metadata      Attachment metadata.
				 */
				$target_sizes = (array) apply_filters(
					'firepunch_variant_image_sizes',
					array_keys( $metadata['sizes'] ),
					$attachment_id,
					$metadata
				);

				// Per i tagli esclusi dal filtro non generiamo nulla, ma with_variant_keys()
				// registra comunque le varianti già presenti su disco: le chiavi devono
				// restare complete, altrimenti has_complete_variant_keys() resterebbe falsa
				// e il frontend riscansionerebbe a ogni richiesta.
				foreach ( $metadata['sizes'] as $size_key => $size ) {
					if ( ! empty( $size['file'] ) && in_array( $size_key, $target_sizes, true ) ) {
						$this->generate_variants_for_file( $base_dir . $size['file'] );
					}
				}
			}

			// Le conversioni possono durare minuti: rileggiamo i metadati grezzi invece di
			// riscrivere lo snapshot preso all'inizio, che cancellerebbe le modifiche fatte
			// nel frattempo da altri (editor immagini, plugin di offload, rigenerazioni).
			wp_cache_delete( $attachment_id, 'post_meta' );
			$stored = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );

			if ( ! is_array( $stored ) || empty( $stored['file'] ) || $stored['file'] !== $metadata['file'] ) {
				// L'immagine è stata sostituita durante la conversione: handle_metadata_update()
				// ha già accodato un job per i file nuovi, questo non ha più nulla da salvare.
				$this->clear_pending_marker( $attachment_id );
				return;
			}

			$updated = $this->with_variant_keys( $stored, $uploads['basedir'] );

			if ( $updated !== $stored ) {
				wp_update_attachment_metadata( $attachment_id, $updated );
			}

			// Il ciclo è arrivato in fondo: nessun recupero necessario per questo allegato.
			$this->clear_pending_marker( $attachment_id );
		} finally {
			// Ripristiniamo il filtro in ogni caso, anche in caso di errore.
			add_filter( 'wp_get_attachment_metadata', array( $this, 'filter_attachment_metadata' ), 10, 2 );
		}
	}

	/**
	 * Generates WebP and AVIF variants for a specific filepath.
	 *
	 * @param string $filepath Absolute file path to the source image.
	 * @return void
	 */
	private function generate_variants_for_file( $filepath ) {
		if ( ! file_exists( $filepath ) ) {
			return;
		}

		// I path arrivano dai metadati salvati nel database: prima di scriverci accanto
		// verifichiamo che ricadano davvero dentro la cartella uploads, con la stessa
		// protezione già applicata in fase di cancellazione.
		if ( ! $this->is_inside_uploads( $filepath ) ) {
			return;
		}

		$mime_type = wp_get_image_mime( $filepath );
		if ( ! $mime_type ) {
			return;
		}

		// Le GIF non producono varianti next-gen. Imagick e GD scrivono in WebP/AVIF il
		// solo primo frame: dentro il <picture> il browser preferirebbe quella variante
		// statica all'originale animato, perdendo l'animazione. Il controllo vale anche
		// per i ritagli, che WordPress genera in GIF a loro volta.
		if ( 'image/gif' === $mime_type ) {
			return;
		}

		// Early Exit: Se le varianti esistono già, non inizializziamo alcun editor per risparmiare CPU/RAM
		$webp_path = $filepath . '.webp';
		$avif_path = $filepath . '.avif';

		$needs_webp = ( 'image/webp' !== $mime_type && ! $this->has_fresh_variant( $filepath, $webp_path ) );
		$needs_avif = ( 'image/avif' !== $mime_type && ! $this->has_fresh_variant( $filepath, $avif_path ) );

		if ( ! $needs_webp && ! $needs_avif ) {
			return;
		}

		// Una variante più vecchia della sorgente appartiene a un'altra immagine (file
		// sostituito con lo stesso nome, es. Enable Media Replace): la togliamo subito, così
		// se la nuova conversione fallisce non resta online la foto precedente.
		foreach ( array( $needs_webp ? $webp_path : '', $needs_avif ? $avif_path : '' ) as $stale_path ) {
			if ( $stale_path && file_exists( $stale_path ) ) {
				wp_delete_file( $stale_path );
			}
		}

		// Alziamo il limite di memoria PRIMA di caricare l'immagine, non solo nel ramo GD:
		// è l'editor primario a leggere per primo il file, ed è lì che una PNG molto grande
		// può esaurire la memoria. wp_raise_memory_limit() è idempotente.
		wp_raise_memory_limit( 'image' );

		// Editor primario (WordPress sceglierà Imagick se disponibile, ottimo per WebP/PNG)
		$editor = wp_get_image_editor( $filepath );

		if ( is_wp_error( $editor ) ) {
			return;
		}

		$supports_webp = $editor->supports_mime_type( 'image/webp' );
		$supports_avif = $editor->supports_mime_type( 'image/avif' );

		$webp_missing_after_save = false;
		// WebP generation con Editor Primario (es. Imagick)
		if ( $needs_webp && $supports_webp ) {
			$webp_missing_after_save = $this->save_variant( $editor, $filepath, $webp_path, 'image/webp', 'WebP' );
		}

		// AVIF generation con Editor Primario (se lo supporta nativamente)
		if ( $needs_avif && $supports_avif ) {
			// Dopo save() l'editor può riferirsi al WebP. Se è stato scartato, GD
			// tenterebbe di leggerlo mentre imposta la qualità per l'AVIF.
			if ( $webp_missing_after_save ) {
				unset( $editor );
				$editor = wp_get_image_editor( $filepath );
				if ( is_wp_error( $editor ) ) {
					return;
				}
			}

			$this->save_variant( $editor, $filepath, $avif_path, 'image/avif', 'AVIF' );
		}

		// MOTORE IBRIDO: Se l'editor primario (es. Imagick) NON supporta AVIF, passiamo la palla a GD
		if ( $needs_avif && ! $supports_avif ) {
			if ( ! class_exists( 'WP_Image_Editor_GD' ) ) {
				require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
				require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
			}

			// Se GD è disponibile sul server e ha il modulo AVIF abilitato
			if ( WP_Image_Editor_GD::test() && WP_Image_Editor_GD::supports_mime_type( 'image/avif' ) ) {

				// Il limite di memoria è già stato alzato prima di istanziare l'editor primario.
				$gd_editor = new WP_Image_Editor_GD( $filepath );

				if ( ! is_wp_error( $gd_editor->load() ) ) {
					// GD salverà l'AVIF per JPG e PNG normali.
					// Se è una PNG indicizzata e GD fallisce, restituirà un WP_Error senza
					// mandare in crash il sito, e il WebP (già salvato da Imagick) funzionerà.
					$this->save_variant( $gd_editor, $filepath, $avif_path, 'image/avif', 'AVIF (GD)' );
				}
			}
		}
	}

	/**
	 * Saves one variant with the plugin's own compression quality.
	 *
	 * Chiamare $editor->set_quality() prima di save() non basta: quando il formato di
	 * uscita è diverso da quello sorgente, WP_Image_Editor::get_output_format() richiama
	 * set_quality() senza argomenti, che riporta la qualità al default del core (82 per
	 * AVIF, 86 per WebP) passando per wp_editor_set_quality. Quel filtro è quindi l'unico
	 * punto che il core rispetta: lo agganciamo per la sola durata del salvataggio, alla
	 * priorità più alta e solo per il mime di destinazione, così i filtri di altri plugin
	 * sulla qualità JPEG del sito restano intatti.
	 *
	 * @param WP_Image_Editor $editor       Loaded image editor.
	 * @param string          $source_path  Absolute path to the source image.
	 * @param string          $variant_path Absolute path of the variant to write.
	 * @param string          $mime_type    Target mime type.
	 * @param string          $label        Format label, used in the debug log.
	 * @return bool Whether a successful save left no variant file on disk.
	 */
	private function save_variant( $editor, $source_path, $variant_path, $mime_type, $label ) {
		$quality = $this->get_variant_quality( $mime_type, $source_path );

		$force_quality = static function ( $value, $requested_mime ) use ( $mime_type, $quality ) {
			return $requested_mime === $mime_type ? $quality : $value;
		};

		add_filter( 'wp_editor_set_quality', $force_quality, PHP_INT_MAX, 2 );

		try {
			$saved = $editor->save( $variant_path, $mime_type );
		} finally {
			remove_filter( 'wp_editor_set_quality', $force_quality, PHP_INT_MAX );
		}

		return $this->handle_saved_variant( $saved, $variant_path, $source_path, $label );
	}

	/**
	 * Whether a usable variant exists and was generated from the current source file.
	 *
	 * Il solo controllo di esistenza non basta: se il file sorgente viene sostituito
	 * mantenendo lo stesso nome, la variante su disco mostra ancora l'immagine precedente.
	 *
	 * @param string $source_path  Absolute path to the source image.
	 * @param string $variant_path Absolute path to the variant.
	 * @return bool
	 */
	private function has_fresh_variant( $source_path, $variant_path ) {
		if ( ! file_exists( $variant_path ) || ! filesize( $variant_path ) ) {
			return false;
		}

		$source_mtime = file_exists( $source_path ) ? filemtime( $source_path ) : false;

		return false === $source_mtime || filemtime( $variant_path ) >= $source_mtime;
	}

	/**
	 * Returns the metadata with variant keys set from the files on disk.
	 *
	 * Ogni chiave nomina la variante del file accanto a cui si trova, o è vuota se la
	 * variante manca o è più vecchia della sorgente.
	 *
	 * @param array  $metadata Attachment metadata.
	 * @param string $basedir  Uploads base directory.
	 * @return array
	 */
	private function with_variant_keys( $metadata, $basedir ) {
		$original = $basedir . '/' . $metadata['file'];
		$base_dir = trailingslashit( dirname( $original ) );

		foreach ( array( 'webp', 'avif' ) as $format ) {
			$metadata[ $format . '_file' ] = $this->has_fresh_variant( $original, $original . '.' . $format ) ? $metadata['file'] . '.' . $format : '';

			if ( empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
				continue;
			}

			foreach ( $metadata['sizes'] as $size_key => $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}

				$size_path = $base_dir . $size['file'];

				$metadata['sizes'][ $size_key ][ $format . '_file' ] = $this->has_fresh_variant( $size_path, $size_path . '.' . $format ) ? $size['file'] . '.' . $format : '';
			}
		}

		return $metadata;
	}

	/**
	 * Compression quality to use for a generated variant.
	 *
	 * @param string $mime_type Target mime type.
	 * @param string $filepath  Absolute path to the source image.
	 * @return int Quality between 1 and 100.
	 */
	private function get_variant_quality( $mime_type, $filepath ) {
		// AVIF e WebP hanno curve qualità/peso diverse e la scala non è comparabile: 82 è
		// un buon compromesso per WebP, mentre per AVIF è ben oltre il ginocchio della
		// curva e produce spesso file più pesanti dell'originale, che
		// keep_only_if_smaller() finirebbe per scartare.
		$default = ( 'image/avif' === $mime_type ) ? 60 : 82;

		/**
		 * Filters the compression quality used for a generated next-gen variant.
		 *
		 * Filtro dedicato al plugin: wp_editor_set_quality appartiene al core ed è già
		 * usato da molti plugin per regolare la qualità JPEG del sito, quindi non è la
		 * sede giusta per decidere la qualità di WebP e AVIF. Passandogli un valore
		 * esplicito, inoltre, quei callback venivano invocati con un mime che non si
		 * aspettavano e potevano essere applicati due volte per un solo salvataggio.
		 *
		 * @param int    $quality   Quality between 1 and 100.
		 * @param string $mime_type Target mime type.
		 * @param string $filepath  Absolute path to the source image.
		 */
		$quality = (int) apply_filters( 'firepunch_variant_quality', $default, $mime_type, $filepath );

		// Difesa dai filtri di terze parti: un valore fuori range farebbe fallire l'encoder.
		return max( 1, min( 100, $quality ) );
	}

	/**
	 * Validates the outcome of a variant save.
	 *
	 * @param array|WP_Error $saved       Return value of WP_Image_Editor::save().
	 * @param string         $fallback    Intended variant path.
	 * @param string         $source_path Absolute path to the source image.
	 * @param string         $label       Format label, used in the debug log.
	 * @return bool Whether a successful save left no variant file on disk.
	 */
	private function handle_saved_variant( $saved, $fallback, $source_path, $label ) {
		if ( is_wp_error( $saved ) ) {
			// Un errore dell'encoder non deve interrompere nulla, ma senza tracciarlo
			// "formato non supportato" e "conversione fallita" restano indistinguibili,
			// anche nella pagina di diagnostica il cui scopo è proprio distinguerli.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log(
					sprintf(
						'FirePunch: %s conversion failed for %s — %s',
						$label,
						$source_path,
						$saved->get_error_message()
					)
				);
			}

			return false;
		}

		// save() restituisce il path effettivamente scritto dal core, che un filtro
		// image_editor_output_format può aver cambiato: non diamo per scontato il nostro.
		$variant_path = ( is_array( $saved ) && ! empty( $saved['path'] ) ) ? $saved['path'] : $fallback;

		$this->keep_only_if_smaller( $variant_path, $source_path );
		return ! file_exists( $variant_path );
	}

	/**
	 * Keeps a freshly generated variant only when it is genuinely lighter than its source.
	 *
	 * Sostituisce i vecchi controlli sul file a 0 byte, coprendo lo stesso fallimento
	 * silenzioso dell'encoder e in più scartando le varianti inutili: su PNG piccole,
	 * loghi, icone e ritagli minuscoli AVIF e WebP possono superare il peso
	 * dell'originale, e in quel caso il browser sceglierebbe comunque il <source>
	 * next-gen scaricando più byte del file di partenza.
	 *
	 * @param string $variant_path Absolute path to the generated variant.
	 * @param string $source_path  Absolute path to the source image.
	 * @return void
	 */
	private function keep_only_if_smaller( $variant_path, $source_path ) {
		// Imagick e GD scrivono tramite le rispettive librerie C, non attraverso gli
		// stream di PHP: azzeriamo la stat cache per non rileggere l'esito del
		// file_exists() eseguito su questo stesso path prima della conversione.
		clearstatcache( true, $variant_path );

		if ( ! file_exists( $variant_path ) ) {
			return;
		}

		$variant_size = filesize( $variant_path );
		$source_size  = filesize( $source_path );

		// 0 byte = encoder fallito in silenzio. >= sorgente = variante controproducente.
		// Se il peso dell'originale non è leggibile non abbiamo un termine di confronto:
		// teniamo la variante, limitandoci a scartare i file vuoti.
		if ( ! $variant_size || ( $source_size && $variant_size >= $source_size ) ) {
			wp_delete_file( $variant_path );
		}
	}

	/**
	 * Metadata Hook: Dynamically enrich metadata with ghost files info on-the-fly.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function filter_attachment_metadata( $metadata, $attachment_id ) {
		if ( empty( $metadata ) || empty( $metadata['file'] ) ) {
			return $metadata;
		}

		// Se le chiavi sono già impostate (anche se stringhe vuote), evitiamo qualsiasi controllo sul File System.
		// Il controllo copre anche i tagli intermedi: se il tema registra una nuova
		// add_image_size() dopo la prima scansione, i ritagli aggiunti in seguito devono
		// poter essere rilevati invece di restare esclusi per sempre dal <picture>.
		if ( $this->has_complete_variant_keys( $metadata ) ) {
			return $metadata;
		}

		// Guard di rientranza. Sostituisce la vecchia coppia remove_filter()/add_filter():
		// modificare la lista degli hook mentre apply_filters() la sta iterando è fragile,
		// e se il salvataggio andava in errore il filtro restava staccato per il resto
		// del processo (con Action Scheduler, per tutto il batch).
		if ( $this->persisting ) {
			return $metadata;
		}

		$attachment_id = (int) $attachment_id;
		if ( ! $attachment_id ) {
			return $metadata;
		}

		// Memo di richiesta: wp_get_attachment_metadata() viene invocata più volte per la
		// stessa immagine (image_downsize, wp_calculate_image_srcset, il nostro <picture>).
		// Scansioniamo il disco una sola volta per allegato, per richiesta.
		static $scanned = array();
		if ( isset( $scanned[ $attachment_id ] ) ) {
			return $this->merge_variant_keys( $metadata, $scanned[ $attachment_id ] );
		}

		// Altrimenti, si tratta di una vecchia immagine o non ancora migrata. Eseguiamo il controllo sul disco UNA SOLA VOLTA.
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return $metadata;
		}

		// Metadati con le chiavi lette dal disco: merge_variant_keys() ne prende solo quelle
		// mancanti, quindi i valori già presenti restano intatti.
		$variants = $this->with_variant_keys( $metadata, $uploads['basedir'] );

		// Tetto al memo. In un processo lungo (wp media regenerate da WP-CLI, un batch di
		// Action Scheduler) le voci si accumulerebbero senza limite, e ognuna contiene un
		// sottoarray per ogni taglio registrato. Superata la soglia svuotiamo: è solo una
		// cache di richiesta, perderla costa una riscansione, non un errore.
		if ( count( $scanned ) >= 512 ) {
			$scanned = array();
		}

		$scanned[ $attachment_id ] = $variants;

		$metadata = $this->merge_variant_keys( $metadata, $variants );

		// Accodiamo la scrittura senza eseguirla adesso: su una richiesta anonima questo
		// filtro gira in mezzo al rendering, e una pagina con 30 immagini non ancora
		// migrate produceva 30 UPDATE sincroni dentro il TTFB del visitatore. Il flush a
		// shutdown persiste le stesse chiavi una sola volta per allegato, ma dopo che la
		// risposta è stata inviata, e mantiene la GET idempotente lato utente.
		if ( $this->can_persist_variant_keys( $attachment_id ) ) {
			if ( empty( $this->pending_variant_writes ) ) {
				add_action( 'shutdown', array( $this, 'flush_variant_writes' ), 100 );
			}

			$this->pending_variant_writes[ $attachment_id ] = $variants;
		}

		return $metadata;
	}

	/**
	 * Persists the queued variant keys once the response has been sent.
	 *
	 * @return void
	 */
	public function flush_variant_writes() {
		$pending                      = $this->pending_variant_writes;
		$this->pending_variant_writes = array();

		foreach ( $pending as $attachment_id => $variants ) {
			// Il job asincrono può aver scritto le chiavi reali DOPO che questa richiesta
			// ha già primato la meta cache del post: wp_get_attachment_metadata() passa da
			// get_post_meta(), quindi a questo punto la cache è certamente calda e
			// restituirebbe uno snapshot precedente alla conversione. Senza invalidarla
			// riscriveremmo le stringhe vuote appena scansionate sopra varianti realmente
			// presenti su disco, e has_complete_variant_keys() renderebbe l'errore
			// permanente: quell'immagine non riceverebbe più il <picture>.
			wp_cache_delete( $attachment_id, 'post_meta' );

			// Scriviamo i metadati RAW letti dal database più le nostre chiavi, non l'array
			// filtrato: altri plugin agganciati a questo stesso hook a priorità più bassa
			// possono aver alterato i valori solo a runtime (es. riscrittura URL su CDN),
			// e quelle modifiche non vanno rese permanenti al posto nostro.
			$stored = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );

			if ( ! is_array( $stored ) || empty( $stored['file'] ) ) {
				continue;
			}

			// merge_variant_keys() non sovrascrive le chiavi già presenti: se il job
			// asincrono ha vinto la corsa, i suoi valori restano intatti.
			$merged = $this->merge_variant_keys( $stored, $variants );

			// Se il merge non ha aggiunto nulla, le chiavi erano già a posto nel database:
			// evitiamo una UPDATE che update_post_meta() rifiuterebbe comunque.
			if ( $merged === $stored ) {
				continue;
			}

			$this->persisting = true;
			try {
				wp_update_attachment_metadata( $attachment_id, $merged );
			} finally {
				$this->persisting = false;
			}
		}
	}

	/**
	 * Whether the metadata already carries the variant keys for the original and every size.
	 *
	 * @param array $metadata Attachment metadata.
	 * @return bool
	 */
	private function has_complete_variant_keys( $metadata ) {
		if ( ! isset( $metadata['webp_file'] ) || ! isset( $metadata['avif_file'] ) ) {
			return false;
		}

		if ( empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
			return true;
		}

		foreach ( $metadata['sizes'] as $size_data ) {
			// Consideriamo solo i tagli che la scansione è in grado di popolare: un'entry
			// senza 'file' non riceverà mai le chiavi e non deve tenere i metadati
			// eternamente "incompleti", innescando una riscansione a ogni richiesta.
			if ( ! is_array( $size_data ) || empty( $size_data['file'] ) ) {
				continue;
			}

			if ( ! isset( $size_data['webp_file'] ) || ! isset( $size_data['avif_file'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Merges scanned variant keys into a metadata array without overwriting existing keys.
	 *
	 * Le chiavi vengono copiate solo se nominano lo stesso file: se tra la scansione e il
	 * salvataggio l'immagine è stata modificata, le chiavi scansionate appartengono ai
	 * file precedenti e non vanno attaccate a quelli nuovi.
	 *
	 * @param array $metadata Attachment metadata to enrich.
	 * @param array $variants Metadata carrying the scanned keys, as built by with_variant_keys().
	 * @return array
	 */
	private function merge_variant_keys( $metadata, $variants ) {
		$keys = array( 'webp_file', 'avif_file' );

		if ( isset( $metadata['file'], $variants['file'] ) && $metadata['file'] === $variants['file'] ) {
			foreach ( $keys as $key ) {
				if ( ! isset( $metadata[ $key ] ) && isset( $variants[ $key ] ) ) {
					$metadata[ $key ] = $variants[ $key ];
				}
			}
		}

		if ( empty( $metadata['sizes'] ) || empty( $variants['sizes'] ) ) {
			return $metadata;
		}

		foreach ( $variants['sizes'] as $size_key => $size_variants ) {
			if ( ! isset( $metadata['sizes'][ $size_key ]['file'], $size_variants['file'] )
				|| $metadata['sizes'][ $size_key ]['file'] !== $size_variants['file']
			) {
				continue;
			}

			foreach ( $keys as $key ) {
				if ( ! isset( $metadata['sizes'][ $size_key ][ $key ] ) && isset( $size_variants[ $key ] ) ) {
					$metadata['sizes'][ $size_key ][ $key ] = $size_variants[ $key ];
				}
			}
		}

		return $metadata;
	}

	/**
	 * Whether the current request is allowed to persist the scanned variant keys.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function can_persist_variant_keys( $attachment_id ) {
		if ( wp_installing() ) {
			return false;
		}

		// Con un object cache persistente (Redis/Memcached) wp_cache_add() è atomico e non
		// tocca il database: impedisce a più visitatori simultanei sulla stessa immagine
		// "fredda" di scrivere in parallelo la medesima riga (thundering herd).
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( 'persist_' . $attachment_id, 1, 'mb_avif_locks', 5 * MINUTE_IN_SECONDS );
		}

		// Senza object cache persistente non esiste un lock atomico a costo zero. La
		// scrittura resta comunque una sola per allegato: subito dopo, le chiavi sono
		// presenti nei metadati e il filtro esce al controllo iniziale.
		return true;
	}

	/**
	 * Frontend Hook: Filter attachment <img> tag and wrap with <picture>.
	 *
	 * @param string       $html          The image HTML.
	 * @param int          $attachment_id Image attachment ID.
	 * @param string|array $size          Requested image size.
	 * @param bool         $icon          Whether the attachment is an icon.
	 * @param array        $attr          Image attributes.
	 * @return string
	 */
	public function filter_attachment_image_html( $html, $attachment_id, $size, $icon, $attr ) {
		// Il wrapper <picture> serve al rendering del tema. Altrove è inutile o dannoso:
		// in wp-admin (libreria media, meta box) e nelle risposte REST del block editor
		// molti consumatori si aspettano un singolo <img> e ne fanno il parsing come
		// stringa, mentre i feed RSS e i client di posta ignorano <picture> del tutto.
		// is_feed() è protetta da did_action( 'wp' ): interrogare i conditional tag prima
		// che la query sia stata eseguita emette un avviso _doing_it_wrong().
		// Le richieste admin-ajax.php restano incluse: "carica altri", filtri e infinite
		// scroll del tema passano da lì e renderizzano markup del frontend.
		if ( ( is_admin() && ! wp_doing_ajax() ) || wp_is_json_request() || ( did_action( 'wp' ) && is_feed() ) ) {
			return $html;
		}

		return $this->transform_img_to_picture( $html, $attachment_id );
	}

	/**
	 * Helper function to transform <img> string to <picture> string with <source> elements.
	 *
	 * Un <source> che punta a un file inesistente rompe l'immagine: il browser sceglie il
	 * <source> in base al type e, se quel file va in 404, non torna all'<img>. Per questo
	 * ogni URL emesso deve corrispondere a una variante registrata per QUEL file, e un
	 * formato viene offerto solo se copre tutti i candidati dell'<img>.
	 *
	 * @param string $html          Original HTML.
	 * @param int    $attachment_id Optional attachment ID.
	 * @return string
	 */
	public function transform_img_to_picture( $html, $attachment_id = null ) {
		// Avoid double wrapping if already a picture
		if ( empty( $html ) || false !== strpos( $html, '<picture' ) ) {
			return $html;
		}

		// WP_HTML_Tag_Processor fa parte del core da WP 6.2, la versione minima dichiarata
		// dal plugin. Se la classe manca restituiamo l'HTML originale: niente <picture>,
		// ma nessun errore fatale.
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag( 'img' ) ) {
			return $html;
		}

		$src    = $processor->get_attribute( 'src' );
		$srcset = $processor->get_attribute( 'srcset' );
		$sizes  = $processor->get_attribute( 'sizes' );

		if ( ! is_string( $src ) || '' === $src ) {
			return $html;
		}

		// If no attachment ID was passed, try to look it up
		if ( ! $attachment_id ) {
			$attachment_id = attachment_url_to_postid( $src );
		}

		if ( ! $attachment_id ) {
			return $html;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( empty( $metadata ) || empty( $metadata['file'] ) ) {
			return $html;
		}

		$dir_url = $this->get_attachment_dir_url( $metadata['file'] );
		if ( '' === $dir_url ) {
			return $html;
		}

		$index = $this->get_variant_index( $metadata );

		// Senza srcset l'unico candidato è il src, che può essere un taglio e non
		// l'originale: va verificato con lo stesso indice, non con le chiavi dell'originale.
		$candidates = ( is_string( $srcset ) && '' !== $srcset )
			? $this->parse_srcset( $srcset )
			: array(
				array(
					'url'        => $src,
					'descriptor' => '',
				),
			);

		if ( empty( $candidates ) ) {
			return $html;
		}

		// Tutto o niente per formato: un <source> con solo alcune larghezze costringe il
		// browser a scegliere tra quelle, scaricando un taglio piccolo e sgranato su
		// desktop o uno enorme su mobile. null = formato escluso per questa immagine.
		$sources = array(
			'avif' => array(),
			'webp' => array(),
		);

		foreach ( $candidates as $candidate ) {
			$basename = $this->get_local_basename( $candidate['url'], $dir_url, $attachment_id );

			foreach ( $sources as $format => $urls ) {
				if ( null === $urls ) {
					continue;
				}

				if ( null === $basename || empty( $index[ $basename ][ $format ] ) ) {
					$sources[ $format ] = null;
					continue;
				}

				$descriptor = '' !== $candidate['descriptor'] ? ' ' . $candidate['descriptor'] : '';

				$sources[ $format ][] = $candidate['url'] . '.' . $format . $descriptor;
			}
		}

		$sizes_attr  = ( is_string( $sizes ) && '' !== $sizes ) ? ' sizes="' . esc_attr( $sizes ) . '"' : '';
		$source_tags = '';

		foreach ( $sources as $format => $urls ) {
			if ( ! empty( $urls ) ) {
				$source_tags .= '<source srcset="' . esc_attr( implode( ', ', $urls ) ) . '"' . $sizes_attr . ' type="image/' . $format . '">';
			}
		}

		if ( '' === $source_tags ) {
			return $html;
		}

		// Markup compatto: spazi e a capo dentro un elemento inline possono creare
		// spaziature visibili nei layout in linea.
		return '<picture>' . $source_tags . $html . '</picture>';
	}

	/**
	 * Indexes the attachment files by basename with the variants registered for each.
	 *
	 * Una chiave conta solo se nomina la variante del file accanto a cui si trova: dopo
	 * una modifica dall'editor immagini il file cambia nome, e le chiavi rimaste del file
	 * precedente vengono ignorate invece di generare URL in 404.
	 *
	 * @param array $metadata Attachment metadata.
	 * @return array Basename => array( 'avif' => bool, 'webp' => bool ). First occurrence wins.
	 */
	private function get_variant_index( $metadata ) {
		$entries = array( array( $metadata['file'], $metadata ) );

		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size_data ) {
				if ( is_array( $size_data ) && ! empty( $size_data['file'] ) ) {
					$entries[] = array( $size_data['file'], $size_data );
				}
			}
		}

		$index = array();

		foreach ( $entries as $entry ) {
			list( $file, $data ) = $entry;

			$basename = wp_basename( $file );
			if ( isset( $index[ $basename ] ) ) {
				continue;
			}

			$index[ $basename ] = array(
				'avif' => isset( $data['avif_file'] ) && $data['avif_file'] === $file . '.avif',
				'webp' => isset( $data['webp_file'] ) && $data['webp_file'] === $file . '.webp',
			);
		}

		return $index;
	}

	/**
	 * Scheme-less URL of the uploads directory holding the attachment files.
	 *
	 * @param string $file Attachment file path relative to the uploads directory.
	 * @return string Empty string when the uploads directory is not available.
	 */
	private function get_attachment_dir_url( $file ) {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}

		$dir = dirname( $file );
		$url = trailingslashit( $uploads['baseurl'] ) . ( ( '.' === $dir || '' === $dir ) ? '' : trailingslashit( $dir ) );

		return $this->strip_url_scheme( $url );
	}

	/**
	 * Basename of a candidate URL that is safe to extend with a variant extension.
	 *
	 * Solo gli URL della cartella uploads locale: un plugin di offload (S3) o una CDN
	 * servono i file da un host dove le varianti non sono mai state caricate. Gli URL con
	 * query string non si possono estendere ("img.jpg?w=300.avif"), quindi sono esclusi
	 * anche se il filtro li autorizza.
	 *
	 * @param string $url           Candidate URL from src or srcset.
	 * @param string $dir_url       Scheme-less URL of the attachment directory.
	 * @param int    $attachment_id Attachment ID.
	 * @return string|null Decoded basename, or null when no variant URL can be built.
	 */
	private function get_local_basename( $url, $dir_url, $attachment_id ) {
		if ( false !== strpbrk( $url, '?#' ) ) {
			return null;
		}

		$url_no_scheme = $this->strip_url_scheme( $url );

		// URL relativi alla root ("/wp-content/uploads/..."): confrontiamo solo il path.
		$prefix = $dir_url;
		if ( '/' === substr( $url_no_scheme, 0, 1 ) && '//' !== substr( $url_no_scheme, 0, 2 ) ) {
			$prefix = (string) wp_parse_url( 'http:' . $dir_url, PHP_URL_PATH );
		}

		$remainder = ( '' !== $prefix && 0 === strpos( $url_no_scheme, $prefix ) ) ? substr( $url_no_scheme, strlen( $prefix ) ) : '';
		$is_local  = '' !== $remainder && false === strpos( $remainder, '/' );

		/**
		 * Filters whether a variant URL may be built from an image URL.
		 *
		 * Di default solo gli URL della cartella uploads locale. Una CDN "pull" che
		 * rispecchia l'intera cartella uploads, varianti comprese, può autorizzare il
		 * proprio host restituendo true.
		 *
		 * @param bool   $is_local      Whether the URL points to the local uploads directory.
		 * @param string $url           Image URL taken from src or srcset.
		 * @param int    $attachment_id Attachment ID.
		 */
		if ( ! apply_filters( 'firepunch_variant_url_allowed', $is_local, $url, (int) $attachment_id ) ) {
			return null;
		}

		return rawurldecode( wp_basename( $url ) );
	}

	/**
	 * Removes the http(s) scheme so that http and https URLs compare equal.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function strip_url_scheme( $url ) {
		return (string) preg_replace( '#^https?:#i', '', $url );
	}

	/**
	 * Parse srcset attribute string into structured array.
	 *
	 * @param string $srcset_str The raw srcset value.
	 * @return array
	 */
	private function parse_srcset( $srcset_str ) {
		$candidates = array();
		$parts      = explode( ',', $srcset_str );
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( empty( $part ) ) {
				continue;
			}
			$subparts = preg_split( '/\s+/', $part );
			if ( ! empty( $subparts[0] ) ) {
				$candidates[] = array(
					'url'        => $subparts[0],
					'descriptor' => isset( $subparts[1] ) ? $subparts[1] : '',
				);
			}
		}
		return $candidates;
	}



	/**
	 * Backend Hook: Cleanup generated variants when attachment is deleted.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function cleanup_variants_on_delete( $attachment_id ) {
		// Use original attachment metadata (to get sizes) and path
		$metadata      = wp_get_attachment_metadata( $attachment_id );
		$original_file = get_attached_file( $attachment_id );

		if ( ! $original_file ) {
			return;
		}

		$this->delete_file_variants( $original_file );

		$base_dir = dirname( $original_file );
		$base_dir = rtrim( $base_dir, '/\\' ) . '/';

		if ( ! empty( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$size_file = $base_dir . $size['file'];
					$this->delete_file_variants( $size_file );
				}
			}
		}

		// I ritagli sostituiti dall'editor immagini di WordPress (crop, rotazione) vivono
		// qui, non in $metadata['sizes']: senza questo passaggio le loro varianti
		// restavano su disco anche dopo la cancellazione dell'allegato.
		$backup_sizes = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );

		if ( is_array( $backup_sizes ) ) {
			foreach ( $backup_sizes as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$this->delete_file_variants( $base_dir . $size['file'] );
				}
			}
		}
	}

	/**
	 * Removes variants whose source file no longer exists.
	 *
	 * Chiamata prima di riaccodare la generazione, quando wp_generate_attachment_metadata
	 * scatta su un allegato già esistente: rigenerando i ritagli con dimensioni diverse, o
	 * modificando l'immagine dall'editor di WordPress, i vecchi file vengono sostituiti e
	 * le loro varianti diventano invisibili sia al frontend che a cleanup_variants_on_delete().
	 *
	 * Il file sorgente mancante è l'unico segnale non ambiguo di orfano: una variante
	 * accanto a un originale che non esiste più è spazzatura per definizione.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $new_metadata  The freshly generated metadata.
	 * @return void
	 */
	private function cleanup_orphaned_variants( $attachment_id, $new_metadata ) {
		$stored = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );

		// Nessun metadato precedente: è un primo upload, non c'è nulla da ripulire.
		if ( ! is_array( $stored ) || empty( $stored['file'] ) ) {
			return;
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return;
		}

		$basedir = rtrim( $uploads['basedir'], '/\\' ) . '/';

		// Percorsi ancora in uso secondo i nuovi metadati: non vanno mai toccati.
		$current = array();
		if ( ! empty( $new_metadata['file'] ) ) {
			$current[ $basedir . $new_metadata['file'] ] = true;
		}
		if ( ! empty( $new_metadata['sizes'] ) ) {
			$new_base = $basedir . dirname( $new_metadata['file'] ) . '/';
			foreach ( $new_metadata['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$current[ $new_base . $size['file'] ] = true;
				}
			}
		}

		// Percorsi registrati nei metadati precedenti.
		$previous   = array();
		$previous[] = $basedir . $stored['file'];

		if ( ! empty( $stored['sizes'] ) ) {
			$old_base = $basedir . dirname( $stored['file'] ) . '/';
			foreach ( $stored['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$previous[] = $old_base . $size['file'];
				}
			}
		}

		foreach ( $previous as $old_file ) {
			// Ancora referenziato: lo lasciamo stare anche se il file fosse assente.
			if ( isset( $current[ $old_file ] ) ) {
				continue;
			}

			// Il sorgente esiste ancora: qualcosa potrebbe ancora puntarci, non tocchiamo
			// le sue varianti. Cancelliamo solo quando l'originale è davvero sparito.
			if ( file_exists( $old_file ) ) {
				continue;
			}

			// delete_file_variants() applica già la protezione contro il path traversal.
			$this->delete_file_variants( $old_file );
		}
	}

	/**
	 * Whether an absolute filepath resolves inside the WordPress uploads directory.
	 *
	 * Used as a path traversal guard on both the write and the delete paths, since the
	 * filenames they operate on originate from attachment metadata stored in the database.
	 *
	 * @param string $filepath The absolute filepath.
	 * @return bool
	 */
	private function is_inside_uploads( $filepath ) {
		$uploads = wp_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return false;
		}

		$base_real = realpath( $uploads['basedir'] );
		$file_real = realpath( dirname( $filepath ) );

		if ( false === $base_real || false === $file_real ) {
			return false;
		}

		// Normalizziamo i separatori (Windows) e forziamo lo slash finale su entrambi i
		// path: senza di esso il confronto per prefisso è ingannevole, perché
		// "/uploads" combacia anche con directory sorelle come "/uploads-backup".
		$base_dir = trailingslashit( wp_normalize_path( $base_real ) );
		$file_dir = trailingslashit( wp_normalize_path( $file_real ) );

		// Su Windows i path non sono case sensitive e realpath() può restituire un case
		// diverso da quello di wp_upload_dir() (es. "C:/Users" contro "c:/users"), facendo
		// fallire il confronto e disattivando in silenzio l'intero plugin su quegli host.
		// Ignoriamo il case solo su quelle piattaforme, per non allentare il controllo su
		// Linux, dove due path che differiscono per maiuscole sono due file distinti.
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			return 0 === stripos( $file_dir, $base_dir );
		}

		return 0 === strpos( $file_dir, $base_dir );
	}

	/**
	 * Unlinks WebP and AVIF variants for a single filepath.
	 *
	 * @param string $filepath The absolute filepath.
	 * @return void
	 */
	private function delete_file_variants( $filepath ) {
		// Protezione contro Path Traversal: verifichiamo rigorosamente che il file da
		// eliminare si trovi nella directory di upload di WordPress.
		if ( ! $this->is_inside_uploads( $filepath ) ) {
			return;
		}

		$webp_file = $filepath . '.webp';
		$avif_file = $filepath . '.avif';

		if ( file_exists( $webp_file ) ) {
			wp_delete_file( $webp_file );
		}
		if ( file_exists( $avif_file ) ) {
			wp_delete_file( $avif_file );
		}
	}

	/**
	 * Add a diagnostic page under the Settings menu.
	 */
	public function add_diagnostic_page() {
		add_options_page(
			__( 'FirePunch Diagnostics', 'firepunch-images-for-acf' ),
			__( 'FirePunch', 'firepunch-images-for-acf' ),
			'manage_options',
			'firepunch-images-for-acf',
			array( $this, 'render_diagnostic_page' )
		);
	}

	/**
	 * Render the diagnostic page content.
	 */
	public function render_diagnostic_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 1. PHP Version
		$php_version = phpversion();
		$php_ok      = version_compare( $php_version, '8.1', '>=' );
		$icon_php    = $php_ok ? '✅' : '❌';

		// 2. ImageMagick
		$imagick_active = extension_loaded( 'imagick' ) && class_exists( 'Imagick' );
		$icon_imagick   = $imagick_active ? '✅' : '❌';

		$imagick_webp = false;
		$imagick_avif = false;

		if ( $imagick_active ) {
			try {
				$formats      = Imagick::queryFormats();
				$imagick_webp = in_array( 'WEBP', $formats, true );
				$imagick_avif = in_array( 'AVIF', $formats, true );
			} catch ( Exception $e ) {
				// Silently fail if queryFormats throws an error
			}
		}

		$icon_im_webp = $imagick_active ? ( $imagick_webp ? '✅' : '❌' ) : '-';
		$icon_im_avif = $imagick_active ? ( $imagick_avif ? '✅' : '❌' ) : '-';

		// 3. GD Library
		$gd_active = extension_loaded( 'gd' ) && function_exists( 'gd_info' );
		$icon_gd   = $gd_active ? '✅' : '❌';

		$gd_webp = false;
		$gd_avif = false;

		if ( $gd_active ) {
			$gd_info = gd_info();
			$gd_webp = isset( $gd_info['WebP Support'] ) && $gd_info['WebP Support'];
			$gd_avif = isset( $gd_info['AVIF Support'] ) && $gd_info['AVIF Support'];
		}

		$icon_gd_webp = $gd_active ? ( $gd_webp ? '✅' : '❌' ) : '-';
		$icon_gd_avif = $gd_active ? ( $gd_avif ? '✅' : '❌' ) : '-';

		// 4. Hosting Provider Detection (Pure Static & WP-Compliant)
		$server_provider = __( 'Unknown / Custom', 'firepunch-images-for-acf' );
		$doc_root        = isset( $_SERVER['DOCUMENT_ROOT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) : '';
		$server_name     = isset( $_SERVER['SERVER_NAME'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_NAME'] ) ) ) : '';
		$server_admin    = isset( $_SERVER['SERVER_ADMIN'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADMIN'] ) ) ) : '';
		$host_name       = function_exists( 'gethostname' ) ? strtolower( (string) gethostname() ) : '';

		// 1. Managed WordPress Specialized Platforms
		if ( isset( $_SERVER['IS_WPE'] ) || isset( $_SERVER['WPE_APIKEY'] ) ) {
			$server_provider = 'WP Engine';
		} elseif ( isset( $_SERVER['KINSTA_DEFAULT_HOST'] ) || strpos( $doc_root, 'kinsta' ) !== false ) {
			$server_provider = 'Kinsta';
		} elseif ( isset( $_SERVER['FLYWHEEL_APP_ID'] ) ) {
			$server_provider = 'Flywheel';
		} elseif ( strpos( $doc_root, 'sg-host.com' ) !== false || strpos( $doc_root, '/home/customer/www/' ) !== false ) {
			$server_provider = 'SiteGround';
		}

		// 2. Specific Signature Checks for Aruba, Serverplan, and Netsons
		elseif ( strpos( $doc_root, '/web/htdocs/' ) !== false || strpos( $host_name, 'aruba' ) !== false ) {
			// Aruba Shared Linux hosting strictly enforces the unique directory structure: /web/htdocs/www.domain.com/home
			$server_provider = 'Aruba';
		} elseif ( strpos( $doc_root, 'serverplan' ) !== false || strpos( $server_name, 'serverplan' ) !== false || strpos( $host_name, 'serverplan' ) !== false || strpos( $server_admin, 'serverplan' ) !== false ) {
			$server_provider = 'Serverplan';
		} elseif ( strpos( $doc_root, 'netsons' ) !== false || strpos( $host_name, 'netsons' ) !== false || strpos( $server_admin, 'netsons' ) !== false ) {
			$server_provider = 'Netsons';
		} elseif ( strpos( $doc_root, 'hostinger' ) !== false || strpos( $server_name, 'hostinger' ) !== false || strpos( $host_name, 'hostinger' ) !== false || strpos( $server_admin, 'hostinger' ) !== false ) {
			$server_provider = 'Hostinger';
		} elseif ( isset( $_SERVER['CLOUDWAYS'] ) || strpos( $doc_root, 'cloudways' ) !== false ) {
			$server_provider = 'Cloudways';
		}

		// 3. Generic Architecture Fallbacks (Plesk / cPanel Environments)
		elseif ( strpos( $doc_root, '/vhosts/' ) !== false || isset( $_SERVER['PP_USER'] ) ) {
			// Plesk environments universally map custom domains inside the '/var/www/vhosts/' system root
			$server_provider = 'Plesk Control Panel (Custom VPS / Dedicated)';
		} elseif ( strpos( $doc_root, '/public_html' ) !== false && strpos( $doc_root, '/home/' ) !== false ) {
			$server_provider = 'cPanel (Custom VPS / Dedicated)';
		}

		// Final Synthesis Status
		// Stessa logica di generate_variants_for_file(): con Imagick attivo è lui l'editor
		// primario e produce il WebP, mentre l'AVIF può arrivare anche da GD (motore
		// ibrido). Solo senza Imagick GD fa entrambi i formati.
		$supports_webp = $imagick_active ? $imagick_webp : $gd_webp;
		$supports_avif = $imagick_active ? ( $imagick_avif || $gd_avif ) : $gd_avif;

		if ( $supports_webp && $supports_avif ) {
			$summary_title = __( 'Advanced Optimization (Full)', 'firepunch-images-for-acf' );
			$summary_desc  = __( 'The server supports the generation of both next-gen formats WebP and AVIF from both JPG and PNG images.', 'firepunch-images-for-acf' );
			$summary_class = 'notice-success';
		} elseif ( $supports_webp || $supports_avif ) {
			$summary_title = __( 'Partial Optimization', 'firepunch-images-for-acf' );
			$summary_desc  = $supports_webp
				? __( 'The server only supports the generation of the WebP format from JPG and PNG images. AVIF variants will not be generated.', 'firepunch-images-for-acf' )
				: __( 'The server only supports the generation of the AVIF format from JPG and PNG images. WebP variants will not be generated.', 'firepunch-images-for-acf' );
			$summary_class = 'notice-warning';
		} else {
			$summary_title = __( 'No Optimization (Fallback)', 'firepunch-images-for-acf' );
			$summary_desc  = __( 'The server does not support WebP or AVIF generation. The plugin will perform a safe fallback, returning the original JPG and PNG files without optimizations.', 'firepunch-images-for-acf' );
			$summary_class = 'notice-error';
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( '🔥 FirePunch Diagnostics', 'firepunch-images-for-acf' ); ?></h1>
			
			<div class="card" style="max-width: 1080px; margin-top: 24px; border-radius: 16px;">
				<h2 class="title" style="margin-top: 8px;"><?php esc_html_e( 'ℹ️ System Requirements', 'firepunch-images-for-acf' ); ?></h2>
            <p style="margin-top: 0px; margin-bottom: 16px; color: #646970;">
               <?php esc_html_e( 'These are your server details.', 'firepunch-images-for-acf' ); ?>
            </p>
				<table class="widefat striped" style="margin-top: 16px; margin-bottom: 8px; border-radius: 8px;">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Requirement', 'firepunch-images-for-acf' ); ?></th>
							<th><?php esc_html_e( 'Status', 'firepunch-images-for-acf' ); ?></th>
							<th><?php esc_html_e( 'Details', 'firepunch-images-for-acf' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td><strong><?php esc_html_e( 'Hosting Provider', 'firepunch-images-for-acf' ); ?></strong></td>
							<td>ℹ️</td>
							<td>
								<?php echo esc_html( $server_provider ); ?>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'PHP Version', 'firepunch-images-for-acf' ); ?></strong></td>
							<td><?php echo esc_html( $icon_php ); ?></td>
							<td>
								<?php
								/* translators: %s is the current PHP version */
								echo esc_html( sprintf( __( 'Current version: %s. Required: 8.1+', 'firepunch-images-for-acf' ), $php_version ) );
								?>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'ImageMagick (Imagick)', 'firepunch-images-for-acf' ); ?></strong></td>
							<td><?php echo esc_html( $icon_imagick ); ?></td>
							<td>
								<?php if ( $imagick_active ) : ?>
									<?php esc_html_e( 'Active. See compatibility matrix below for formats.', 'firepunch-images-for-acf' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'Extension not active or not installed.', 'firepunch-images-for-acf' ); ?>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'GD Library', 'firepunch-images-for-acf' ); ?></strong></td>
							<td><?php echo esc_html( $icon_gd ); ?></td>
							<td>
								<?php if ( $gd_active ) : ?>
									<?php esc_html_e( 'Active. See compatibility matrix below for formats.', 'firepunch-images-for-acf' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'Extension not active or not installed.', 'firepunch-images-for-acf' ); ?>
								<?php endif; ?>
							</td>
						</tr>
					</tbody>
				</table>
         </div>

         <div class="card" style="max-width: 1080px; margin-top: 24px; border-radius: 16px;">
				<h2 class="title" style="margin-top: 6px; margin-bottom: 8px;"><?php esc_html_e( '🖼️ Compatible Conversions', 'firepunch-images-for-acf' ); ?></h2>
            <p style="margin-top: 0px; margin-bottom: 16px; color: #646970;">
               <?php esc_html_e( 'These are the active image processing libraries available on your server, enabling native and completely free image conversions.', 'firepunch-images-for-acf' ); ?>
            </p>
				<table class="widefat striped" style="margin-top: 16px; margin-bottom: 8px; border-radius: 8px; text-align: center;">
					<thead>
						<tr>
							<th style="text-align: left;"><?php esc_html_e( 'Image Library', 'firepunch-images-for-acf' ); ?></th>
							<th style="text-align: center;"><?php esc_html_e( 'JPG to WebP', 'firepunch-images-for-acf' ); ?></th>
							<th style="text-align: center;"><?php esc_html_e( 'JPG to AVIF', 'firepunch-images-for-acf' ); ?></th>
							<th style="text-align: center;"><?php esc_html_e( 'PNG to WebP', 'firepunch-images-for-acf' ); ?></th>
							<th style="text-align: center;"><?php esc_html_e( 'PNG to AVIF', 'firepunch-images-for-acf' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td style="text-align: left;"><strong><?php esc_html_e( 'GD Library', 'firepunch-images-for-acf' ); ?></strong></td>
							<td><?php echo esc_html( $icon_gd_webp ); ?></td>
							<td><?php echo esc_html( $icon_gd_avif ); ?></td>
							<td><?php echo esc_html( $icon_gd_webp ); ?></td>
							<td>
								<?php echo esc_html( $icon_gd_avif ); ?>
							</td>
						</tr>
						<tr>
							<td style="text-align: left;"><strong><?php esc_html_e( 'ImageMagick', 'firepunch-images-for-acf' ); ?></strong></td>
							<td><?php echo esc_html( $icon_im_webp ); ?></td>
							<td><?php echo esc_html( $icon_im_avif ); ?></td>
							<td><?php echo esc_html( $icon_im_webp ); ?></td>
							<td><?php echo esc_html( $icon_im_avif ); ?></td>
						</tr>
					</tbody>
				</table>
         </div>

         <?php
         if ( $supports_webp || $supports_avif ) {
            ?>
            <div class="card" style="max-width: 1080px; margin-top: 24px; border-radius: 16px;">
               <h2 class="title" style="margin-top: 6px; margin-bottom: 8px;"><?php esc_html_e( '👀 How to manually verify generated files', 'firepunch-images-for-acf' ); ?></h2>
               <?php // Un <ol> non può stare dentro un <p>: il browser chiuderebbe il paragrafo prima della lista, che perderebbe il colore, lasciando un </p> orfano. ?>
               <div style="margin-top: 0px; margin-bottom: 16px; color: #646970;">
                  <ol>
                     <li>
                        <?php esc_html_e( 'Upload an image in the media library.', 'firepunch-images-for-acf' ); ?>
                     </li>
                     <li>
                        <?php esc_html_e( 'To see the image, paste its URL into a new browser tab. For example:', 'firepunch-images-for-acf' ); ?>
                        <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #72aee6; overflow-x: auto; font-family: monospace; direction: ltr;"><code><?php
                           echo "https://example.com/wp-content/uploads/immagine.jpg";
                        ?></code></pre>
                     </li>
                     <li>
                        <?php esc_html_e( 'To see the converted image in next-gen formats, add .webp or .avif to the end of the URL. For example:', 'firepunch-images-for-acf' ); ?>
                        <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #72aee6; overflow-x: auto; font-family: monospace; direction: ltr;"><code><?php
                           if ( $supports_avif ) {
                              echo "https://example.com/wp-content/uploads/immagine.jpg.avif\n";
                           }
                           if ( $supports_webp ) {
                              echo "https://example.com/wp-content/uploads/immagine.jpg.webp";
                           }
                        ?></code></pre>
                     </li>
                  </ol>
               </div>
			   </div>


            <div class="card" style="max-width: 1080px; margin-top: 24px; border-radius: 16px;">
               <h2 class="title" style="margin-top: 6px; margin-bottom: 8px;"><?php esc_html_e( '🧑‍💻 How to use in ACF based WP custom theme development', 'firepunch-images-for-acf' ); ?></h2>
               <p style="margin-top: 0px; margin-bottom: 16px; color: #646970;">
                  <?php echo wp_kses_post( __( 'The plugin provides a global function <code>firepunch_img()</code> designed to integrate, inside a <code>&lt;picture&gt;</code> HTML tag, the next-gen format images (with fallbacks to standard formats) from an ACF image field.', 'firepunch-images-for-acf' ) ); ?>
               </p>

               <?php
               // youtube-nocookie.com evita i cookie di tracciamento di Google prima che
               // l'utente avvii il video, loading="lazy" rimanda la richiesta al momento in
               // cui il riquadro entra nel viewport e referrerpolicy limita i dati inviati.
               ?>
               <div class="video-container" style="position: relative; padding-bottom: 56.25%; height: 0; overflow: hidden; max-width: 100%; border-radius: 8px;">
                  <iframe
                        src="https://www.youtube-nocookie.com/embed/oEg8D7W3K1U"
                        title="FirePunch Tutorial"
                        loading="lazy"
                        referrerpolicy="strict-origin-when-cross-origin"
                        style="position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: 0;"
                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                        allowfullscreen>
                  </iframe>
               </div>
               
               <hr style="border: 0; border-top: 1px solid #f0f0f1; margin: 15px 0;">

               <h3 style="font-size: 1.1em; margin-bottom: 5px;">1. <?php esc_html_e( 'ACF Standard example', 'firepunch-images-for-acf' ); ?></h3>
               <p style="margin-top: 0; color: #646970;"><?php esc_html_e( 'Use this approach to retrieve a specific ACF image field, while maintaining a fallback in case the plugin is uninstalled.', 'firepunch-images-for-acf' ); ?></p>
               <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #3582c4; overflow-x: auto; font-family: monospace; direction: ltr;"><code>&lt;figure&gt;
   &lt;?php if($acf_img_field): ?&gt;
      &lt;?php if ( function_exists('firepunch_img') ) {
         $img_id = $acf_img_field['ID']; 
         echo firepunch_img($img_id);
      } else { ?&gt;
         &lt;img src="&lt;?php echo esc_url($acf_img_field['url']); ?&gt;" alt="&lt;?php echo esc_attr( $acf_img_field['alt'] ); ?&gt;" /&gt;
      &lt;?php } ?&gt;
   &lt;?php endif; ?&gt;
&lt;/figure&gt;</code></pre>

               <hr style="border: 0; border-top: 1px solid #f0f0f1; margin: 15px 0;">

               <h3 style="font-size: 1.1em; margin-top: 20px; margin-bottom: 5px;">2. <?php esc_html_e( 'ACF example with Specific Size and Lazy Loading', 'firepunch-images-for-acf' ); ?></h3>
               <p style="margin-top: 0; color: #646970;"><?php esc_html_e( 'Use this approach to request a specific image size (e.g., large) while also enabling native lazy loading.', 'firepunch-images-for-acf' ); ?></p>
               <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #3582c4; overflow-x: auto; font-family: monospace; direction: ltr;"><code>&lt;figure&gt;
   &lt;?php if($acf_img_field): ?&gt;
      &lt;?php if ( function_exists('firepunch_img') ) {
         $img_id = $acf_img_field['ID']; 
         echo firepunch_img($img_id, 'large', 'lazy');
      } else { ?&gt;
         &lt;img loading="lazy" src="&lt;?php echo esc_url($acf_img_field['url']); ?&gt;" alt="&lt;?php echo esc_attr( $acf_img_field['alt'] ); ?&gt;" /&gt;
      &lt;?php } ?&gt;
   &lt;?php endif; ?&gt;
&lt;/figure&gt;</code></pre>

               <hr style="border: 0; border-top: 1px solid #f0f0f1; margin: 15px 0;">

               <h3 style="font-size: 1.1em; margin-top: 20px; margin-bottom: 5px;">3. <?php esc_html_e( 'WordPress Native Example (Automatic Integration)', 'firepunch-images-for-acf' ); ?></h3>
               <p style="margin-top: 0; color: #646970;"><?php esc_html_e( 'Use this approach if you prefer core WordPress functions. The plugin automatically intercepts and rewrites the output into a picture tag with no extra checks needed.', 'firepunch-images-for-acf' ); ?></p>
               <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #3582c4; overflow-x: auto; font-family: monospace; direction: ltr;"><code>&lt;figure&gt;
   &lt;?php if ( ! empty( $attachment_id ) ) {
      echo wp_get_attachment_image( $attachment_id, 'large', false, array( 'loading' => 'lazy' ) );
   } ?&gt;
&lt;/figure&gt;</code></pre>
            </div>
            <?php
         }
         ?>

			<div class="notice <?php echo esc_attr( $summary_class ); ?>" style="max-width: 1080px; margin-top: 20px;">
				<p><strong><?php echo esc_html( $summary_title ); ?></strong><br>
				<?php echo esc_html( $summary_desc ); ?></p>
			</div>

			
		</div>
		<?php
	}
}

// Instantiate singleton.
MB_AVIF_WebP_Optimizer::get_instance();

// Alla disattivazione togliamo la sweep ricorrente: lasciare eventi cron orfani nel
// database è un rilievo classico della review di WordPress.org.
register_deactivation_hook( __FILE__, array( 'MB_AVIF_WebP_Optimizer', 'on_deactivate' ) );

/**
 * Global helper function for templates.
 *
 * Renders the HTML with picture tags (benefitting from filter rewrite).
 *
 * Nome canonico, correttamente prefissato: il prefisso wp_ è riservato al core di
 * WordPress e le linee guida di WordPress.org ne vietano l'uso ai plugin, perché una
 * futura funzione wp_avif_img() nel core entrerebbe in collisione con la nostra.
 * wp_avif_img() resta disponibile come alias retrocompatibile.
 *
 * @param int          $attachment_id The attachment ID.
 * @param string|array $size          The image size. Default 'full'.
 * @param mixed        $attr          Image attributes array, or 'lazy' / 'eager'.
 * @return string Image HTML wrapped in <picture>.
 */
if ( ! function_exists( 'firepunch_img' ) ) {
	function firepunch_img( $attachment_id, $size = 'full', $attr = '' ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return '';
		}

		// Shortcut se viene passato 'lazy' o 'eager' direttamente come size
		if ( $size === 'lazy' || $size === 'eager' ) {
			$attr = $size;
			$size = 'full';
		}

		// Convertiamo sempre in array per una gestione unificata
		if ( ! is_array( $attr ) ) {
			$attr_val = $attr;
			$attr = array();
			if ( $attr_val === true || $attr_val === 'lazy' ) {
				$attr['loading'] = 'lazy';
			} elseif ( $attr_val === false || $attr_val === 'eager' ) {
				$attr['loading'] = 'eager';
			}
		}

		// Verifichiamo se l'utente ha passato una sua classe custom
		$has_custom_class = isset( $attr['class'] );

		// Se non c'è una classe custom, impostiamo un placeholder per sovrascrivere 
		// le classi fastidiose generate di default da WP (es. attachment-full)
		if ( ! $has_custom_class ) {
			$attr['class'] = 'mb-remove-class-placeholder';
		}

		$html = wp_get_attachment_image( $attachment_id, $size, false, $attr );

		// Rimuoviamo completamente l'attributo usando il placeholder
		if ( ! $has_custom_class ) {
			$html = str_replace( ' class="mb-remove-class-placeholder"', '', $html );
		}

		return $html;
	}
}

/**
 * Backwards-compatible alias of firepunch_img().
 *
 * Mantenuto per non rompere i temi che lo usano già: la documentazione pubblica del
 * plugin lo indica da sempre. Il nome canonico è firepunch_img().
 *
 * @param int          $attachment_id The attachment ID.
 * @param string|array $size          The image size. Default 'full'.
 * @param mixed        $attr          Image attributes array, or 'lazy' / 'eager'.
 * @return string Image HTML wrapped in <picture>.
 */
if ( ! function_exists( 'wp_avif_img' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
	function wp_avif_img( $attachment_id, $size = 'full', $attr = '' ) {
		return firepunch_img( $attachment_id, $size, $attr );
	}
}
