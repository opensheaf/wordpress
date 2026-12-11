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

	/** @var array More for the client, sent with the error. */
	public $data;

	public function __construct( $message, $status = 400, $error_code = 'opensheaf_error', $data = array() ) {
		parent::__construct( $message );
		$this->status     = $status;
		$this->error_code = $error_code;
		$this->data       = $data;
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
	 * The name on the disk of a segment of a path: its dots written `~2e`
	 * and its tildes `~7e`. A name with no dot has no extension, so no web
	 * server runs it (`run.php` is `run~2ephp`), nor reads it as its own
	 * (`.htaccess` is `~2ehtaccess`), even in a folder it serves.
	 */
	public static function encode( $segment ) {
		return strtr( (string) $segment, array( '~' => '~7e', '.' => '~2e' ) );
	}

	/**
	 * The segment a name on the disk stands for, or null for a name the
	 * plugin never writes (one with a dot, or another escape).
	 */
	public static function decode( $name ) {
		$name = (string) $name;
		if ( false !== strpos( $name, '.' ) || preg_match( '/~(?!7e|2e)/', $name ) ) {
			return null;
		}
		return strtr( $name, array( '~7e' => '~', '~2e' => '.' ) );
	}

	/** The relative name on the disk of a path: each segment encoded. */
	public static function disk( $path ) {
		return implode( '/', array_map( array( __CLASS__, 'encode' ), explode( '/', (string) $path ) ) );
	}

	/**
	 * A path to be written: checked, and in NFC even where PHP lacks the
	 * intl extension, which check() needs to see it. Without it only ASCII
	 * names, NFC by construction, are written; the settings say why.
	 *
	 * @throws Opensheaf_Error
	 */
	public static function check_written( $path ) {
		self::check( $path );
		if ( ! class_exists( 'Normalizer' ) && preg_match( '/[^\x20-\x7e]/', $path ) ) {
			throw new Opensheaf_Error( 'names other than ASCII need the intl extension of PHP on this site, to be checked to be in NFC: ' . self::shown( $path ), 400, 'opensheaf_bad_path' );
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
