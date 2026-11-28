<?php
/**
 * Umwandlung eines einzelnen Anhangs.
 *
 * @package Akuma\WebpUmwandler
 */

namespace Akuma\WebpUmwandler;

defined( 'ABSPATH' ) || exit;

/**
 * Wandelt einen JPG- oder PNG-Anhang in WebP um, mit derselben Attachment-ID (Briefing §4.3).
 *
 * Ablauf:
 * 1. Quelle: Original vor dem Verkleinern, sonst die angehängte Datei.
 * 2. WebP erzeugen (Encoder), Dateiname eindeutig im Ordner (wp_unique_filename).
 * 3. Mindestersparnis prüfen, sonst überspringen.
 * 4. Zustand sichern (Log), erst dann den Anhang ändern.
 * 5. Datei-Pointer, MIME-Typ und Metadaten umstellen, alle Größen neu als WebP.
 * 6. Zuordnung alte → neue Dateien über die Größennamen.
 *
 * Alte Dateien bleiben liegen, bis die Originale bewusst gelöscht werden. Die guid bleibt unverändert.
 */
final class Converter {

	/**
	 * Wandelt den Anhang einer Log-Zeile um.
	 *
	 * @param array $row      Log-Zeile mit Status pending.
	 * @param array $settings Einstellungen des Laufs.
	 * @return array Log-Zeile nach der Umwandlung (Status converted, skipped oder error).
	 */
	public static function convert( array $row, array $settings ) {
		$attachment_id = (int) $row['attachment_id'];
		$mime          = (string) get_post_mime_type( $attachment_id );
		$attached      = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$kind          = Inventory::real( $mime, Attachment_Files::relative( $attached ) );

		if ( null === $kind ) {
			return self::finish(
				$row,
				'skipped',
				isset( Inventory::CONTAINERS[ $mime ] )
					? __( 'HEIC-Eintrag ohne JPG- oder PNG-Datei. Echte HEIC-Dateien werden nicht umgewandelt.', 'akuma-webp-umwandler' )
					: __( 'Kein JPG oder PNG mehr, nichts zu tun.', 'akuma-webp-umwandler' )
			);
		}

		$meta = wp_get_attachment_metadata( $attachment_id, true );

		// Ohne Metadaten gäbe es keinen Zustand, auf den Rückgängig zurückstellen könnte.
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return self::finish( $row, 'error', __( 'Für dieses Bild fehlen die Metadaten. Bitte zuerst die Vorschaubilder neu erzeugen lassen, dann erneut scannen.', 'akuma-webp-umwandler' ) );
		}

		$old_files = Attachment_Files::of( $attachment_id, $meta );

		if ( null === $old_files ) {
			return self::finish( $row, 'error', __( 'Keine Datei angehängt oder Datei außerhalb des Upload-Ordners.', 'akuma-webp-umwandler' ) );
		}

		$source = Attachment_Files::path( Attachment_Files::source( $old_files ) );
		if ( ! is_file( $source ) ) {
			return self::finish( $row, 'error', __( 'Die Originaldatei fehlt auf dem Server.', 'akuma-webp-umwandler' ) );
		}

		// Hinter einem HEIC-Eintrag zählt nur, was die Datei wirklich ist. Eine echte HEIC wird nie als JPG gelesen.
		if ( isset( Inventory::CONTAINERS[ $mime ] ) && ! in_array( Attachment_Files::real_kind( $source ), array( 'jpg', 'png' ), true ) ) {
			return self::finish( $row, 'skipped', __( 'HEIC-Eintrag ohne JPG- oder PNG-Datei. Echte HEIC-Dateien werden nicht umgewandelt.', 'akuma-webp-umwandler' ) );
		}

		// Weitere Einträge mit derselben Datei (WPML-Duplikate) gehen nur gemeinsam mit, sonst wird nichts geschrieben.
		$plan = Aliases::plan( $attachment_id, $attached, $old_files, $kind );
		if ( '' !== $plan['reason'] ) {
			return self::finish( $row, 'skipped', $plan['reason'] );
		}

		// Die Pixelmaße der Hauptdatei bleiben, auch wenn die Website inzwischen eine andere Obergrenze für große Bilder hat.
		// Aus dem Original entsteht wieder eine verkleinerte Fassung in den alten Maßen. War die Hauptdatei selbst die Quelle
		// (kein Original oder ein HEIC-Master), wird gar nicht verkleinert.
		$from_original = isset( $old_files['original_image'] ) && Attachment_Files::path( $old_files['original_image'] ) === $source;
		$threshold     = false;
		if ( $from_original ) {
			$threshold = max( isset( $meta['width'] ) ? (int) $meta['width'] : 0, isset( $meta['height'] ) ? (int) $meta['height'] : 0 );
			$threshold = $threshold > 0 ? $threshold : null;
		}

		$dir    = dirname( $source );
		$target = trailingslashit( $dir ) . wp_unique_filename( $dir, pathinfo( $source, PATHINFO_FILENAME ) . '.webp' );

		// Zustand sichern, bevor irgendetwas geschrieben wird.
		$state = array(
			'status'       => 'working',
			'attempts'     => (int) $row['attempts'] + 1,
			'old_file'     => $attached,
			'old_mime'     => $mime,
			'old_meta'     => $meta,
			'old_files'    => $old_files,
			'new_file'     => Attachment_Files::relative( $target ),
			'bytes_before' => Attachment_Files::measure( $old_files )['bytes'],
			'message'      => '',
		);
		Log_Table::update( $row['id'], $state );
		$row       = array_merge( $row, $state );
		$followers = Aliases::begin( $row, $plan['states'] );

		$encoded = Encoder::encode( $source, $target, $settings );

		if ( is_wp_error( $encoded ) ) {
			self::delete_new_file( $target, $old_files );
			Aliases::abort( $followers, 'error', $encoded->get_error_message(), false );
			return self::finish( $row, 'error', $encoded->get_error_message() );
		}

		$source_bytes = (int) filesize( $source );
		$source_size  = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $source ) : false;

		// Fast leere Bilder (Overlays) nicht so klein machen, dass Chrome sie nicht mehr als größtes Element wertet.
		if ( is_array( $source_size ) && Estimator::loses_lcp( $source_bytes, (int) $encoded['bytes'], (int) $source_size[0], (int) $source_size[1] ) ) {
			self::delete_new_file( $encoded['path'], $old_files );
			$reason = __( 'Fast leeres Bild (z. B. Overlay). Als WebP würde Chrome es nicht mehr als größtes Element werten, der Wert der Seite könnte sinken. Bild bleibt unverändert.', 'akuma-webp-umwandler' );
			Aliases::abort( $followers, 'skipped', $reason, false );
			return self::finish( $row, 'skipped', $reason );
		}

		$ratio = $encoded['bytes'] / max( 1, $source_bytes );
		if ( Estimator::would_skip( $ratio, (int) $settings['min_savings'] ) ) {
			self::delete_new_file( $encoded['path'], $old_files );
			$saving = (int) round( ( 1 - $ratio ) * 100 );
			$reason = $saving > 0
				/* translators: 1: Ersparnis in Prozent, 2: Mindestersparnis in Prozent. */
				? sprintf( __( 'Nur %1$s %% kleiner, Mindestersparnis %2$s %%. Bild bleibt unverändert.', 'akuma-webp-umwandler' ), $saving, (int) $settings['min_savings'] )
				: __( 'Als WebP nicht kleiner. Bild bleibt unverändert.', 'akuma-webp-umwandler' );
			Aliases::abort( $followers, 'skipped', $reason, false );
			return self::finish( $row, 'skipped', $reason );
		}

		try {
			$result = self::switch_attachment( $attachment_id, $encoded['path'], $meta, $threshold );
		} catch ( \Throwable $error ) {
			$result = new \WP_Error( 'akwu_switch', $error->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			Rollback::restore_attachment( $row );
			Aliases::abort( $followers, 'error', $result->get_error_message(), true );
			return self::finish( $row, 'error', $result->get_error_message() );
		}

		$new_files = Attachment_Files::of( $attachment_id );
		$mapping   = Url_Map::build( $old_files, $new_files );

		// Ein HEIC-Master wird nicht umgewandelt und nicht gelöscht. Verweise auf ihn bleiben, wie sie sind.
		if ( isset( $old_files['original_image'] ) && ! $from_original && Attachment_Files::is_foreign_master( $old_files['original_image'] ) ) {
			unset( $mapping['map'][ $old_files['original_image'] ] );
		}

		// Jede alte Größe braucht ihre eigene neue Datei, sonst ließe sich Rückgängig nicht genau umkehren.
		if ( $mapping['missing'] ) {
			Rollback::restore_attachment( array_merge( $row, array( 'new_files' => $new_files ) ) );
			/* translators: %s: Liste von Größennamen. */
			$reason = sprintf( __( 'Diese Größen ließen sich nicht als WebP erzeugen: %s. Bild bleibt im Original.', 'akuma-webp-umwandler' ), implode( ', ', $mapping['missing'] ) );
			Aliases::abort( $followers, 'error', $reason, true );
			return self::finish( $row, 'error', $reason );
		}

		// Ersparnis nur über Größen, die vorher als Datei da waren. Neu erzeugte Größen zählen nicht mit.
		$sizes = Estimator::compare_sizes( self::sizes_of( $old_files ), $mapping['map'], self::sizes_of( $new_files ) );
		if ( $sizes['before'] > 0 && Estimator::would_skip( $sizes['after'] / $sizes['before'], (int) $settings['min_savings'] ) ) {
			Rollback::restore_attachment( array_merge( $row, array( 'new_files' => $new_files ) ) );
			$saving = (int) round( 100 * ( 1 - $sizes['after'] / $sizes['before'] ) );
			$reason = $saving > 0
				/* translators: 1: Ersparnis in Prozent, 2: Mindestersparnis in Prozent. */
				? sprintf( __( 'Über alle vorhandenen Größen nur %1$s %% kleiner, Mindestersparnis %2$s %%. Bild bleibt unverändert.', 'akuma-webp-umwandler' ), $saving, (int) $settings['min_savings'] )
				: __( 'Über alle vorhandenen Größen als WebP nicht kleiner. Bild bleibt unverändert.', 'akuma-webp-umwandler' );
			Aliases::abort( $followers, 'skipped', $reason, true );
			return self::finish( $row, 'skipped', $reason );
		}

		$message = self::encoding_message( $encoded );

		if ( $sizes['extra_count'] > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: 1: Anzahl, 2: Größe. */
				_n( '%1$s Größe neu erzeugt (%2$s), vorher fehlte die Datei. Zählt nicht zur Ersparnis.', '%1$s Größen neu erzeugt (%2$s), vorher fehlten die Dateien. Zählen nicht zur Ersparnis.', $sizes['extra_count'], 'akuma-webp-umwandler' ),
				Format::number( $sizes['extra_count'] ),
				Format::bytes( $sizes['extra_bytes'] )
			);
		}

		$full_bytes = isset( $old_files['full'] ) && is_file( Attachment_Files::path( $old_files['full'] ) ) ? (int) filesize( Attachment_Files::path( $old_files['full'] ) ) : 0;
		$full_w     = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
		$full_h     = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
		if ( Estimator::oversized( $full_bytes, $full_w, $full_h ) ) {
			$message .= ' ' . sprintf(
				/* translators: 1: Dateigröße, 2: Breite, 3: Höhe. */
				__( 'Hinweis: sehr großes Bild (%1$s, %2$s × %3$s px). Eine kleinere Bildgröße auf der Seite bringt hier mehr als das Format.', 'akuma-webp-umwandler' ),
				Format::bytes( $full_bytes ),
				Format::number( $full_w ),
				Format::number( $full_h )
			);
		}

		$update = array(
			'status'       => 'converted',
			'new_file'     => (string) get_post_meta( $attachment_id, '_wp_attached_file', true ),
			'new_files'    => $new_files,
			'new_hashes'   => Attachment_Files::fingerprints( $new_files ),
			'url_map'      => $mapping['map'],
			'bytes_before' => $sizes['before'],
			'bytes_after'  => $sizes['after'],
			'message'      => $message,
		);
		Log_Table::update( $row['id'], $update );
		$row = array_merge( $row, $update );

		Aliases::follow( $row, $followers );

		return $row;
	}

	/**
	 * Größe je vorhandener Datei. Doppelte Pfade zählen einmal, fehlende Dateien fehlen.
	 *
	 * @param array<string, string> $files Größenname => relativer Pfad.
	 * @return array<string, int> Relativer Pfad => Bytes.
	 */
	private static function sizes_of( array $files ) {
		$sizes = array();

		foreach ( array_unique( array_values( $files ) ) as $relative ) {
			$path = Attachment_Files::path( $relative );
			if ( is_file( $path ) ) {
				clearstatcache( true, $path );
				$sizes[ $relative ] = (int) filesize( $path );
			}
		}

		return $sizes;
	}

	/**
	 * Meldung zur Kodierung für Protokoll und Bericht.
	 *
	 * @param array $encoded Ergebnis von Encoder::encode().
	 * @return string
	 */
	public static function encoding_message( array $encoded ) {
		$modes = array(
			'lossless'    => __( 'verlustfrei', 'akuma-webp-umwandler' ),
			'lossy-alpha' => __( 'verlustbehaftet mit verlustfreiem Alphakanal', 'akuma-webp-umwandler' ),
			'lossy'       => __( 'verlustbehaftet', 'akuma-webp-umwandler' ),
		);
		$mode  = isset( $encoded['mode'], $modes[ $encoded['mode'] ] ) ? $modes[ $encoded['mode'] ] : $modes['lossy'];

		$message = sprintf(
			/* translators: 1: verlustfrei oder verlustbehaftet, 2: Qualität, 3: Imagick oder GD. */
			__( 'WebP %1$s, Qualität %2$d, %3$s.', 'akuma-webp-umwandler' ),
			$mode,
			(int) $encoded['quality'],
			isset( $encoded['editor'] ) && 'imagick' === $encoded['editor'] ? 'Imagick' : 'GD'
		);

		if ( ! empty( $encoded['opaque'] ) ) {
			$message .= ' ' . __( 'PNG mit Alphakanal, aber ohne durchsichtige Pixel.', 'akuma-webp-umwandler' );
		}

		if ( ! empty( $encoded['lossless_bytes'] ) && 'lossy-alpha' !== $encoded['mode'] ) {
			$message .= ' ' . __( 'Verlustbehaftet wäre nicht mindestens halb so groß gewesen.', 'akuma-webp-umwandler' );
		}

		return $message;
	}

	/**
	 * Stellt den Anhang auf die WebP-Datei um. Die ID bleibt.
	 *
	 * @param int            $attachment_id Anhang.
	 * @param string         $file          Neue Datei (absoluter Pfad).
	 * @param array          $old_meta      Metadaten vorher.
	 * @param int|false|null $threshold Obergrenze für große Bilder während der Umstellung: Kantenlänge, false für keine, null für die der Website.
	 * @return true|\WP_Error
	 */
	private static function switch_attachment( $attachment_id, $file, array $old_meta, $threshold = null ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$keep_size = static function () use ( $threshold ) {
			return $threshold;
		};
		if ( null !== $threshold ) {
			add_filter( 'big_image_size_threshold', $keep_size, PHP_INT_MAX );
		}

		if ( ! update_attached_file( $attachment_id, $file ) && get_attached_file( $attachment_id, true ) !== $file ) {
			return new \WP_Error( 'akwu_attached_file', __( 'Der Datei-Pointer konnte nicht umgestellt werden.', 'akuma-webp-umwandler' ) );
		}

		self::set_mime( $attachment_id, 'image/webp' );

		try {
			$meta = wp_generate_attachment_metadata( $attachment_id, $file );
		} finally {
			remove_filter( 'big_image_size_threshold', $keep_size, PHP_INT_MAX );
		}

		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return new \WP_Error( 'akwu_metadata', __( 'Die Metadaten des WebP-Bildes konnten nicht erzeugt werden.', 'akuma-webp-umwandler' ) );
		}

		// Bildinformationen (Copyright, Kamera, Bildunterschrift) aus dem Original behalten, WebP hat keine.
		if ( ! empty( $old_meta['image_meta'] ) && is_array( $old_meta['image_meta'] ) ) {
			$meta['image_meta'] = $old_meta['image_meta'];
		}

		$meta = self::add_old_sizes( $file, $meta, $old_meta );
		$meta = self::keep_master( $file, $meta, $old_meta );

		wp_update_attachment_metadata( $attachment_id, $meta );

		return true;
	}

	/**
	 * Behält einen HEIC-Master als Original des Anhangs, wenn er nicht die Quelle der Umwandlung war.
	 *
	 * WordPress führt ihn in original_image. Ohne den Eintrag wäre die Datei nach der Umwandlung verwaist
	 * und würde beim Löschen der alten Dateien mit entfernt.
	 *
	 * @param string $file     Absoluter Pfad der WebP-Datei.
	 * @param array  $meta     Neue Metadaten.
	 * @param array  $old_meta Metadaten vor der Umwandlung.
	 * @return array
	 */
	private static function keep_master( $file, array $meta, array $old_meta ) {
		if ( ! empty( $meta['original_image'] ) || empty( $old_meta['original_image'] ) || ! is_string( $old_meta['original_image'] ) ) {
			return $meta;
		}

		$relative = (string) Attachment_Files::relative( $file );
		$dir      = dirname( $relative );
		$master   = ( '.' === $dir || '' === $dir ? '' : $dir . '/' ) . wp_basename( $old_meta['original_image'] );

		if ( Attachment_Files::is_foreign_master( $master ) ) {
			$meta['original_image'] = wp_basename( $old_meta['original_image'] );
		}

		return $meta;
	}

	/**
	 * Erzeugt Größen, die das Bild vorher hatte, WordPress aber nicht mehr registriert
	 * (z. B. nach einem Theme-Wechsel), in denselben Maßen als WebP.
	 *
	 * So bekommt jede alte Datei genau eine neue, und Verweise wie `bild-640x480.jpg`
	 * zeigen danach auf `bild-640x480.webp` statt auf das ganze Bild.
	 * Was sich nicht erzeugen lässt, fehlt in den Metadaten und bricht die Umwandlung ab.
	 *
	 * @param string $file     Neue Datei (absoluter Pfad).
	 * @param array  $meta     Neue Metadaten.
	 * @param array  $old_meta Metadaten vorher.
	 * @return array Neue Metadaten, ergänzt.
	 */
	private static function add_old_sizes( $file, array $meta, array $old_meta ) {
		if ( empty( $old_meta['sizes'] ) || ! is_array( $old_meta['sizes'] ) ) {
			return $meta;
		}

		foreach ( $old_meta['sizes'] as $name => $size ) {
			if ( isset( $meta['sizes'][ $name ] ) || ! is_array( $size ) || empty( $size['width'] ) || empty( $size['height'] ) ) {
				continue;
			}

			$editor = wp_get_image_editor( $file );
			if ( is_wp_error( $editor ) ) {
				continue;
			}

			// Gleiche Maße wie das ganze Bild: WordPress verkleinert nicht, dann wird es eine Kopie.
			$current = $editor->get_size();
			$same    = (int) $current['width'] === (int) $size['width'] && (int) $current['height'] === (int) $size['height'];
			if ( ! $same && is_wp_error( $editor->resize( (int) $size['width'], (int) $size['height'], true ) ) ) {
				continue;
			}

			$saved = $editor->save( $editor->generate_filename(), 'image/webp' );
			if ( is_wp_error( $saved ) || empty( $saved['file'] ) ) {
				continue;
			}

			$meta['sizes'][ $name ] = array(
				'file'      => wp_basename( $saved['file'] ),
				'width'     => (int) $saved['width'],
				'height'    => (int) $saved['height'],
				'mime-type' => 'image/webp',
				'filesize'  => isset( $saved['filesize'] ) ? (int) $saved['filesize'] : (int) filesize( $saved['path'] ),
			);
		}

		return $meta;
	}

	/**
	 * Setzt den MIME-Typ direkt in der Datenbank.
	 *
	 * Direkt statt über wp_update_post(): So laufen keine Speicher-Hooks anderer Plugins
	 * (z. B. Bildoptimierer, die bei jeder Aktualisierung neu komprimieren), und kein
	 * anderes Feld des Anhangs wird angefasst, auch nicht die guid.
	 *
	 * @param int    $attachment_id Anhang.
	 * @param string $mime          MIME-Typ.
	 * @return void
	 */
	public static function set_mime( $attachment_id, $mime ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Gezielte Änderung eines Felds, Cache wird danach geleert.
		$wpdb->update( $wpdb->posts, array( 'post_mime_type' => $mime ), array( 'ID' => (int) $attachment_id ) );
		clean_post_cache( (int) $attachment_id );
	}

	/**
	 * Löscht eine neu erzeugte Datei, sofern sie nicht zu den alten Dateien gehört.
	 *
	 * @param string                $path      Absoluter Pfad.
	 * @param array<string, string> $old_files Alte Dateien relativ zum Upload-Ordner.
	 * @return void
	 */
	private static function delete_new_file( $path, array $old_files ) {
		$relative = Attachment_Files::relative( $path );

		if ( null !== $relative && ! in_array( $relative, $old_files, true ) && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Schließt eine Zeile mit Status und Nachricht ab.
	 *
	 * @param array  $row     Log-Zeile.
	 * @param string $status  Status.
	 * @param string $message Nachricht.
	 * @return array
	 */
	private static function finish( array $row, $status, $message ) {
		$update = array(
			'status'  => $status,
			'message' => $message,
		);
		Log_Table::update( $row['id'], $update );

		return array_merge( $row, $update );
	}
}
