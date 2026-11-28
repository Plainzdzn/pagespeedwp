<?php
/**
 * Integrationstest: Schutz für fast leere Overlays und Ersparnis nur über vorhandene Größen (1.2.2).
 *
 * Aufruf auf einer Testinstallation:
 *   wp eval-file tests/integration/size-guards.php
 *
 * Legt eigene Testbilder an (Meta `_akwu_size_test`) und räumt sie am Ende wieder ab:
 * - overlay: 1920 × 1518 PNG, fast alles durchsichtig, nur ein Muster schwach weißer Pixel (wie Wieser Raum).
 *   Erwartung: übersprungen, Datei unverändert.
 * - foto: 1600 × 1200 JPG. Vor der Umwandlung wird die Datei einer Größe gelöscht, die Metadaten bleiben
 *   (wie Schlingrippe). Erwartung: umgewandelt, Ersparnis nur über die vorhandenen Dateien, die neu erzeugte
 *   Größe steht in der Meldung.
 *
 * @package Akuma\WebpUmwandler
 */

namespace Akuma\WebpUmwandler\Tests\Integration\SizeGuards;

use Akuma\WebpUmwandler\Attachment_Files;
use Akuma\WebpUmwandler\Conversion;
use Akuma\WebpUmwandler\Job;
use Akuma\WebpUmwandler\Log_Table;
use Akuma\WebpUmwandler\Scan_Result;
use Akuma\WebpUmwandler\Scanner;
use WP_CLI;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Abbruch: nur auf Testinstallationen.' );
}

const META_KEY = '_akwu_size_test';

/**
 * Prüft eine Bedingung und zählt Fehler.
 *
 * @param bool   $condition Erwartung.
 * @param string $message   Beschreibung.
 * @return void
 */
function check( $condition, $message ) {
	global $akwu_failures;

	if ( $condition ) {
		WP_CLI::log( '  ok    ' . $message );
	} else {
		++$akwu_failures;
		WP_CLI::warning( 'FEHLER ' . $message );
	}
}

/**
 * Fast leeres Overlay: durchsichtig, regelmäßiges Muster schwach weißer Pixel.
 *
 * @param string $path Ziel.
 * @return void
 */
function write_overlay( $path ) {
	$image = imagecreatetruecolor( 1920, 1518 );
	imagealphablending( $image, false );
	imagesavealpha( $image, true );
	imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 255, 255, 255, 127 ) );
	$white = imagecolorallocatealpha( $image, 255, 255, 255, 110 );
	for ( $y = 0; $y < 1518; $y += 23 ) {
		for ( $x = ( $y * 7 ) % 37; $x < 1920; $x += 37 ) {
			imagesetpixel( $image, $x, $y, $white );
		}
	}
	imagepng( $image, $path, 9 );
	imagedestroy( $image );
}

/**
 * Fotoähnliches JPG: weiche Farbflächen ohne Pixelrauschen.
 *
 * Pixelrauschen spart als WebP je nach libwebp-Version mal 5 %, mal 30 %. Weiche Flächen sparen
 * auf allen Encodern deutlich mehr als die Mindestersparnis, so prüft der Test nur die Größenlogik.
 *
 * @param string $path Ziel.
 * @return void
 */
function write_photo( $path ) {
	$image = imagecreatetruecolor( 1600, 1200 );
	mt_srand( 42 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Feste Testdaten, gleiches Bild bei jedem Lauf.
	for ( $i = 0; $i < 60; $i++ ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.rand_mt_rand -- Feste Testdaten.
		$color = imagecolorallocate( $image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) );
		imagefilledellipse( $image, mt_rand( 0, 1600 ), mt_rand( 0, 1200 ), mt_rand( 80, 600 ), mt_rand( 80, 600 ), $color );
		// phpcs:enable WordPress.WP.AlternativeFunctions.rand_mt_rand
	}
	for ( $i = 0; $i < 3; $i++ ) {
		imagefilter( $image, IMG_FILTER_GAUSSIAN_BLUR );
	}
	imagejpeg( $image, $path, 92 );
	imagedestroy( $image );
}

/**
 * Hängt ein Bild an.
 *
 * @param string $path  Datei.
 * @param string $mime  MIME-Typ.
 * @param string $title Titel.
 * @return int
 */
function attach( $path, $mime, $title ) {
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$attachment_id = wp_insert_attachment(
		array(
			'post_title'     => $title,
			'post_mime_type' => $mime,
			'post_status'    => 'inherit',
		),
		$path
	);
	update_post_meta( $attachment_id, META_KEY, 1 );
	wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $path ) );

	return (int) $attachment_id;
}

/**
 * Scan und Umwandlung aller offenen Bilder.
 *
 * @return void
 */
function scan_and_convert() {
	Scanner::start();
	do {
		$state = Scanner::step( 30 );
	} while ( 'done' !== $state['phase'] );
	Scan_Result::load();

	$run = Conversion::start( 'all' );
	if ( is_wp_error( $run ) ) {
		WP_CLI::error( $run->get_error_message() );
	}
	do {
		$run      = Conversion::step( 30 );
		$progress = Conversion::progress( $run );
	} while ( ! $progress['finished'] );
}

/**
 * Letzte Protokollzeile eines Anhangs.
 *
 * @param int $attachment_id Anhang.
 * @return array|null
 */
function latest( $attachment_id ) {
	$rows = Log_Table::latest_by_attachment( array( (int) $attachment_id ) );
	return isset( $rows[ (int) $attachment_id ] ) ? $rows[ (int) $attachment_id ] : null;
}

/**
 * Räumt Testdaten ab.
 *
 * @param string $dir Ordner.
 * @return void
 */
function cleanup( $dir ) {
	foreach ( get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'meta_key'       => META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Nur Testdaten.
			'fields'         => 'ids',
		)
	) as $post_id ) {
		wp_delete_attachment( $post_id, true );
	}
	foreach ( (array) glob( $dir . '/akwu-size-*' ) as $file ) {
		wp_delete_file( $file );
	}
	global $wpdb;
	$wpdb->query( 'DELETE FROM ' . Log_Table::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Testinstallation.
	delete_option( 'akwu_scan' );
	delete_option( 'akwu_run' );
	delete_option( 'akwu_job' );
}

/**
 * Ablauf.
 *
 * @return void
 */
function main() {
	global $akwu_failures;
	$akwu_failures = 0;

	$uploads = wp_upload_dir();
	$dir     = $uploads['path'];
	cleanup( $dir );

	// Vorhandene Testdaten anderer Tests nicht mit umwandeln.
	foreach ( get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	) as $post_id ) {
		wp_delete_attachment( $post_id, true );
	}

	WP_CLI::log( 'Testbilder anlegen' );
	write_overlay( $dir . '/akwu-size-overlay.png' );
	write_photo( $dir . '/akwu-size-foto.jpg' );
	$overlay_hash = hash_file( 'sha256', $dir . '/akwu-size-overlay.png' );
	$overlay      = attach( $dir . '/akwu-size-overlay.png', 'image/png', 'Overlay' );
	$photo        = attach( $dir . '/akwu-size-foto.jpg', 'image/jpeg', 'Foto' );
	WP_CLI::log( sprintf( '        Overlay %d Byte', filesize( $dir . '/akwu-size-overlay.png' ) ) );

	// Eine Größe des Fotos verschwindet, die Metadaten bleiben.
	$meta  = wp_get_attachment_metadata( $photo );
	$gone  = isset( $meta['sizes']['medium'] ) ? $dir . '/' . $meta['sizes']['medium']['file'] : '';
	$files = Attachment_Files::of( $photo );
	check( '' !== $gone && is_file( $gone ), 'Foto hat eine Größe medium' );
	wp_delete_file( $gone );
	$existing = 0;
	foreach ( array_unique( array_values( $files ) ) as $relative ) {
		$path = Attachment_Files::path( $relative );
		if ( is_file( $path ) ) {
			$existing += (int) filesize( $path );
		}
	}

	scan_and_convert();

	WP_CLI::log( 'Overlay' );
	$row = latest( $overlay );
	check( 'image/png' === get_post_mime_type( $overlay ), 'Overlay ist weiter PNG' );
	check( $row && 'skipped' === $row['status'], 'Overlay übersprungen (Status ' . ( $row ? $row['status'] : '-' ) . ')' );
	check( $row && false !== strpos( (string) $row['message'], 'Fast leeres Bild' ), 'Meldung nennt den Grund: ' . ( $row ? $row['message'] : '' ) );
	check( hash_file( 'sha256', $dir . '/akwu-size-overlay.png' ) === $overlay_hash, 'Overlay-Datei unverändert' );
	check( array() === (array) glob( $dir . '/akwu-size-overlay*.webp' ), 'Kein WebP vom Overlay übrig' );

	WP_CLI::log( 'Foto mit fehlender Größe' );
	$row = latest( $photo );
	check( 'image/webp' === get_post_mime_type( $photo ), 'Foto ist jetzt WebP' );
	check( $row && 'done' === $row['status'], 'Foto umgewandelt (Status ' . ( $row ? $row['status'] : '-' ) . ')' );
	check( $row && (int) $row['bytes_before'] === $existing, sprintf( 'Bytes vorher nur vorhandene Dateien (%d = %d)', $row ? $row['bytes_before'] : 0, $existing ) );
	check( $row && (int) $row['bytes_after'] > 0 && (int) $row['bytes_after'] < (int) $row['bytes_before'], sprintf( 'Bytes nachher kleiner (%d < %d)', $row ? $row['bytes_after'] : 0, $row ? $row['bytes_before'] : 0 ) );
	check( $row && false !== strpos( (string) $row['message'], 'neu erzeugt' ), 'Meldung nennt die neu erzeugte Größe: ' . ( $row ? $row['message'] : '' ) );

	$job = Job::start( 'rollback', Job::targets( 'rollback' ) );
	if ( ! is_wp_error( $job ) ) {
		do {
			$job = Job::step( 30 );
		} while ( 'done' !== $job['status'] );
		check( 0 === (int) $job['failed'], 'Rückgängig ohne Fehler' );
	}
	check( 'image/jpeg' === get_post_mime_type( $photo ), 'Foto nach Rückgängig wieder JPG' );

	cleanup( $dir );

	if ( $akwu_failures > 0 ) {
		WP_CLI::error( sprintf( '%d Prüfungen fehlgeschlagen.', $akwu_failures ) );
	}
	WP_CLI::success( 'Schutz für Overlays und Größenvergleich bestanden.' );
}

main();
