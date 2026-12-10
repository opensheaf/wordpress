<?php
/**
 * Paths of an archive, checked as sections 4.1 and 15.2 of the
 * specification ask of untrusted input.
 *
 * No WordPress function is used here, so that the tests run without it.
 */

defined( 'OPENSHEAF_TESTING' ) || defined( 'ABSPATH' ) || exit;

/**
 * An error with the HTTP status it is reported with.
 */
class Opensheaf_Error extends Exception {
	/** @var int */
	public $status;

	/** @var string */
	public $error_code;

	public function __construct( $message, $status = 400, $error_code = 'opensheaf_error' ) {
		parent::__construct( $message );
		$this->status     = $status;
		$this->error_code = $error_code;
	}
}

class Opensheaf_Paths {

	/**
	 * Check a path relative to the archive: written with `/`, not empty
	 * (unless a folder is meant, where the empty path is the archive
	 * itself), no empty, `.` or `..` segment, no backslash, no control
	 * character, valid UTF-8 in NFC.
	 *
	 * @param mixed $path
	 * @param bool  $folder
	 * @return string The path.
	 * @throws Opensheaf_Error
	 */
	public static function check( $path, $folder = false ) {
		if ( ! is_string( $path ) ) {
			throw new Opensheaf_Error( 'not a path', 400, 'opensheaf_bad_path' );
		}
		if ( '' === $path && $folder ) {
			return $path;
		}
		$shown = self::shown( $path );
		if ( '' === $path || '/' === $path[0] ) {
			throw new Opensheaf_Error( "not a relative path: $shown", 400, 'opensheaf_bad_path' );
		}
		if ( ! preg_match( '//u', $path ) ) {
			throw new Opensheaf_Error( "not UTF-8: $shown", 400, 'opensheaf_bad_path' );
		}
		if ( class_exists( 'Normalizer' ) && ! Normalizer::isNormalized( $path, Normalizer::FORM_C ) ) {
			throw new Opensheaf_Error( "not in NFC: $shown", 400, 'opensheaf_bad_path' );
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment
				|| preg_match( '/[\x00-\x1f\x7f\\\\]/', $segment ) ) {
				throw new Opensheaf_Error( "an unsafe path: $shown", 400, 'opensheaf_bad_path' );
			}
		}
		return $path;
	}

	/**
	 * The parent of a path ('' for a path at the top).
	 */
	public static function parent( $path ) {
		$k = strrpos( $path, '/' );
		return false === $k ? '' : substr( $path, 0, $k );
	}

	/**
	 * Whether $path is $folder or below it.
	 */
	public static function below( $path, $folder ) {
		return '' === $folder || $path === $folder || 0 === strncmp( $path, $folder . '/', strlen( $folder ) + 1 );
	}

	/**
	 * A path shown in a message: JSON, so that control characters are seen.
	 */
	public static function shown( $path ) {
		$s = json_encode( $path, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		return false === $s ? '"?"' : $s;
	}
}
