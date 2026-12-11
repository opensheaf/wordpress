<?php
/**
 * The archive on the disk: listing, uploads into a staging folder, and
 * operations applied whole (drafts/wordpress.md, sections 6.2 and 6.3).
 *
 * The data folder holds:
 *
 *   archive/        the archive, served by the handler
 *   staging/<op>/   the files uploaded for an operation, at their paths
 *   journal.json    the moves of the operation being applied
 *   revision        a counter, raised by every operation applied
 *   digests.json    SHA-256 of the files, by path, with size and time
 *   headers.json    headers given by the writer for some files
 *   lock            the lock taken while an operation is applied
 *
 * The staging folder is on the same file system as the archive, so that
 * each move is one rename(), which is atomic. No WordPress function is
 * used here, so that the tests run without it.
 */

defined( 'OPENSHEAF_TESTING' ) || defined( 'ABSPATH' ) || exit;

class Opensheaf_Store {

	const OP_ID = '/^[A-Za-z0-9_-]{8,64}$/';

	const SHA256 = '/^[0-9a-f]{64}$/';

	/** The headers a writer may give for a file. */
	const MAX_LINK = 8192;

	/** Staging folders of operations never applied are removed after a day. */
	const STALE = 86400;

	/** @var string */
	public $root;

	/** @var resource|null */
	private $lock = null;

	/** @var int */
	private $lock_wait;

	/** @var bool|null */
	private $folds = null;

	public function __construct( $root, $lock_wait = 20 ) {
		$this->root      = rtrim( $root, '/' );
		$this->lock_wait = $lock_wait;
	}

	public function archive_dir() {
		return $this->root . '/archive';
	}

	private function staging_dir( $op = null ) {
		return $this->root . '/staging' . ( null === $op ? '' : '/' . $op );
	}

	private function journal_file() {
		return $this->root . '/journal.json';
	}

	/**
	 * Make the folders of the data folder. Returns an error message, or null.
	 */
	public function ensure() {
		foreach ( array( $this->root, $this->archive_dir(), $this->staging_dir() ) as $dir ) {
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return "cannot make the folder $dir";
			}
		}
		if ( ! is_writable( $this->archive_dir() ) ) {
			return 'the folder ' . $this->archive_dir() . ' cannot be written';
		}
		return null;
	}

	/**
	 * Whether the file system folds case (macOS and Windows by default),
	 * where two names of an archive differing only in case would be one
	 * file (drafts/wordpress.md, section 4.6). Tested once, in staging.
	 */
	public function folds_case() {
		if ( null === $this->folds ) {
			$probe = $this->staging_dir() . '/Case-' . bin2hex( random_bytes( 4 ) );
			if ( false === @file_put_contents( $probe, '' ) ) {
				return false;
			}
			clearstatcache();
			$this->folds = file_exists( dirname( $probe ) . '/' . strtolower( basename( $probe ) ) );
			@unlink( $probe );
		}
		return $this->folds;
	}

	public function ready() {
		return is_dir( $this->archive_dir() ) && is_dir( $this->staging_dir() );
	}

	// ------------------------------------------------------------------
	// Reading.

	public function revision() {
		$s = @file_get_contents( $this->root . '/revision' );
		return false === $s ? 0 : (int) trim( $s );
	}

	/**
	 * The full name of a path of the archive, after checking that no part
	 * of it on the disk is a symbolic link. The file itself may be missing.
	 *
	 * @throws Opensheaf_Error
	 */
	public function locate( $path, $base = null ) {
		Opensheaf_Paths::check( $path, true );
		$full = null === $base ? $this->archive_dir() : $base;
		if ( '' === $path ) {
			return $full;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			$full .= '/' . $segment;
			if ( is_link( $full ) ) {
				throw new Opensheaf_Error( 'a symbolic link on the way: ' . Opensheaf_Paths::shown( $path ), 404, 'opensheaf_link' );
			}
		}
		return $full;
	}

	/**
	 * The full name of a regular file of the archive, or null.
	 */
	public function file( $path ) {
		try {
			$full = $this->locate( $path );
		} catch ( Opensheaf_Error $e ) {
			return null;
		}
		clearstatcache( true, $full );
		return is_file( $full ) && ! is_link( $full ) ? $full : null;
	}

	/**
	 * What is at a path: 'file', 'dir', or null (nothing, or a link).
	 */
	public function kind( $path ) {
		try {
			$full = $this->locate( $path );
		} catch ( Opensheaf_Error $e ) {
			return null;
		}
		if ( is_link( $full ) ) {
			return null;
		}
		return is_dir( $full ) ? 'dir' : ( is_file( $full ) ? 'file' : null );
	}

	/**
	 * Every file of the archive: path, size and SHA-256, sorted by path as
	 * Python sorts strings (byte order of UTF-8 is code point order).
	 * Symbolic links are left out, as the tools leave them out.
	 */
	public function listing() {
		$digests = $this->read_json( 'digests.json' );
		$changed = false;
		$files   = array();
		$this->walk( $this->archive_dir(), '', $files );
		$out = array();
		foreach ( $files as $path => $full ) {
			$size  = filesize( $full );
			$mtime = filemtime( $full );
			$known = isset( $digests[ $path ] ) ? $digests[ $path ] : null;
			if ( is_array( $known ) && $known[0] === $size && $known[1] === $mtime ) {
				$sha = $known[2];
			} else {
				$sha                = hash_file( 'sha256', $full );
				$digests[ $path ]   = array( $size, $mtime, $sha );
				$changed            = true;
			}
			$out[] = array(
				'path'   => (string) $path,
				'size'   => $size,
				'sha256' => $sha,
			);
		}
		foreach ( array_keys( $digests ) as $path ) {
			if ( ! isset( $files[ $path ] ) ) {
				unset( $digests[ $path ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			$this->write_json( 'digests.json', $digests );
		}
		return $out;
	}

	private function walk( $dir, $prefix, &$files ) {
		$names = @scandir( $dir );
		if ( false === $names ) {
			return;
		}
		sort( $names, SORT_STRING );
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$full = $dir . '/' . $name;
			$path = '' === $prefix ? $name : $prefix . '/' . $name;
			if ( is_link( $full ) ) {
				continue;
			}
			if ( is_dir( $full ) ) {
				$this->walk( $full, $path, $files );
			} elseif ( is_file( $full ) ) {
				$files[ $path ] = $full;
			}
		}
	}

	/**
	 * The storage root declared by the discovery document (section 3.1),
	 * without the final slash the schema gives it (`ocfl/` is `ocfl`), or
	 * null if there is none to be read.
	 */
	public function storage_root() {
		$full = $this->file( 'opensheaf.json' );
		if ( null === $full ) {
			return null;
		}
		$doc = json_decode( (string) @file_get_contents( $full ), true );
		if ( ! is_array( $doc ) || ! isset( $doc['storageRoot'] ) ) {
			return null;
		}
		try {
			return Opensheaf_Paths::check( is_string( $doc['storageRoot'] ) ? rtrim( $doc['storageRoot'], '/' ) : $doc['storageRoot'] );
		} catch ( Opensheaf_Error $e ) {
			return null;
		}
	}

	/**
	 * The headers the writer gave for a file: `link` and `immutable`.
	 */
	public function headers_for( $path ) {
		$all = $this->read_json( 'headers.json' );
		return isset( $all[ $path ] ) && is_array( $all[ $path ] ) ? $all[ $path ] : array();
	}

	// ------------------------------------------------------------------
	// Uploads.

	/**
	 * Write pieces of files into the staging folder of an operation. Each
	 * piece is { path, offset, data (base64) }; a piece at offset 0 starts
	 * the file again, any other must follow the bytes already there.
	 *
	 * @return array The size of each file touched, by path.
	 * @throws Opensheaf_Error
	 */
	public function upload( $op, $pieces ) {
		$this->check_op( $op );
		if ( ! is_array( $pieces ) ) {
			throw new Opensheaf_Error( 'no pieces given', 400, 'opensheaf_bad_upload' );
		}
		$base = $this->staging_dir( $op );
		if ( file_exists( $this->root . '/applied/' . $op ) ) {
			throw new Opensheaf_Error( "the operation $op has been applied already", 409, 'opensheaf_applied' );
		}
		if ( ! is_dir( $base ) && ! @mkdir( $base, 0755, true ) && ! is_dir( $base ) ) {
			throw new Opensheaf_Error( 'cannot make the staging folder', 500, 'opensheaf_disk' );
		}
		$sizes = array();
		foreach ( $pieces as $piece ) {
			if ( ! is_array( $piece ) || ! isset( $piece['path'], $piece['offset'], $piece['data'] )
				|| ! is_int( $piece['offset'] ) || $piece['offset'] < 0 || ! is_string( $piece['data'] ) ) {
				throw new Opensheaf_Error( 'a piece needs a path, an offset and data', 400, 'opensheaf_bad_upload' );
			}
			$path  = Opensheaf_Paths::check( $piece['path'] );
			$bytes = base64_decode( $piece['data'], true );
			if ( false === $bytes ) {
				throw new Opensheaf_Error( 'not base64: ' . Opensheaf_Paths::shown( $path ), 400, 'opensheaf_bad_upload' );
			}
			$full = $this->locate( $path, $base );
			$dir  = dirname( $full );
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				throw new Opensheaf_Error( 'cannot stage ' . Opensheaf_Paths::shown( $path ) . ': a file is in the way', 409, 'opensheaf_bad_upload' );
			}
			if ( is_dir( $full ) ) {
				throw new Opensheaf_Error( 'cannot stage ' . Opensheaf_Paths::shown( $path ) . ': a folder is in the way', 409, 'opensheaf_bad_upload' );
			}
			clearstatcache( true, $full );
			$have = is_file( $full ) ? filesize( $full ) : 0;
			if ( 0 !== $piece['offset'] && $have !== $piece['offset'] ) {
				throw new Opensheaf_Error(
					'a piece of ' . Opensheaf_Paths::shown( $path ) . " at {$piece['offset']}, but $have bytes are staged",
					409,
					'opensheaf_offset'
				);
			}
			$h = @fopen( $full, 0 === $piece['offset'] ? 'wb' : 'ab' );
			if ( false === $h ) {
				throw new Opensheaf_Error( 'cannot stage ' . Opensheaf_Paths::shown( $path ), 500, 'opensheaf_disk' );
			}
			$written = fwrite( $h, $bytes );
			fclose( $h );
			if ( strlen( $bytes ) !== $written ) {
				throw new Opensheaf_Error( 'the disk is full?', 507, 'opensheaf_disk' );
			}
			clearstatcache( true, $full );
			$sizes[ $path ] = filesize( $full );
		}
		@touch( $base );
		return $sizes;
	}

	/**
	 * Remove the staging folder of an operation not applied.
	 */
	public function discard( $op ) {
		$this->check_op( $op );
		$this->remove_tree( $this->staging_dir( $op ) );
	}

	// ------------------------------------------------------------------
	// Applying an operation.

	/**
	 * Apply an operation whole:
	 *
	 *   id       the operation, whose files are staged
	 *   base     the revision it was computed on
	 *   write    [{ path, size, sha256 }]: files to add or replace
	 *   order    the paths of `write`, in the order they are to appear
	 *   remove   paths of files to remove, once every file is written
	 *   headers  { path: { link, immutable } } for files written
	 *
	 * @return array { revision, written, removed }
	 * @throws Opensheaf_Error
	 */
	public function apply( $op ) {
		$this->take_lock();
		try {
			$this->recover_locked();
			$plan = $this->plan( $op );
			$this->write_json( 'journal.json', $plan, $this->journal_file() );
			$this->finish( $plan );
			$this->clean_stale();
			return array(
				'revision' => $plan['revision'],
				'written'  => count( $plan['write'] ),
				'removed'  => count( $plan['remove'] ),
			);
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Finish an operation that a stopped request left half applied. Cheap
	 * when there is none: one file_exists().
	 */
	public function recover() {
		if ( ! file_exists( $this->journal_file() ) ) {
			return false;
		}
		$this->take_lock();
		try {
			return $this->recover_locked();
		} finally {
			$this->release_lock();
		}
	}

	private function recover_locked() {
		if ( ! file_exists( $this->journal_file() ) ) {
			return false;
		}
		$plan = json_decode( (string) file_get_contents( $this->journal_file() ), true );
		if ( ! is_array( $plan ) || ! isset( $plan['moves'], $plan['remove'], $plan['revision'] ) ) {
			throw new Opensheaf_Error( 'the journal cannot be read: ' . $this->journal_file(), 500, 'opensheaf_journal' );
		}
		$this->finish( $plan );
		return true;
	}

	/**
	 * Check an operation against the staged files and the archive, and
	 * compute its moves. Nothing is changed.
	 */
	private function plan( $op ) {
		if ( ! is_array( $op ) || ! isset( $op['id'], $op['base'], $op['write'], $op['order'] ) ) {
			throw new Opensheaf_Error( 'an operation needs id, base, write and order', 400, 'opensheaf_bad_operation' );
		}
		$id = $op['id'];
		$this->check_op( $id );
		clearstatcache();
		if ( ! is_int( $op['base'] ) || $op['base'] !== $this->revision() ) {
			throw new Opensheaf_Error(
				'the archive has changed since revision ' . json_encode( $op['base'] ) . ' (now ' . $this->revision() . ')',
				409,
				'opensheaf_conflict'
			);
		}
		$remove  = isset( $op['remove'] ) ? $op['remove'] : array();
		$headers = isset( $op['headers'] ) ? $op['headers'] : array();
		if ( ! is_array( $op['write'] ) || ! is_array( $op['order'] ) || ! is_array( $remove ) || ! is_array( $headers ) ) {
			throw new Opensheaf_Error( 'write, order and remove are lists, headers an object', 400, 'opensheaf_bad_operation' );
		}
		$staged = $this->staging_dir( $id );

		$write = array();
		foreach ( $op['write'] as $w ) {
			if ( ! is_array( $w ) || ! isset( $w['path'], $w['size'], $w['sha256'] )
				|| ! is_int( $w['size'] ) || ! is_string( $w['sha256'] ) || ! preg_match( self::SHA256, $w['sha256'] ) ) {
				throw new Opensheaf_Error( 'each file written needs path, size and sha256', 400, 'opensheaf_bad_operation' );
			}
			$path = Opensheaf_Paths::check( $w['path'] );
			if ( isset( $write[ $path ] ) ) {
				throw new Opensheaf_Error( 'written twice: ' . Opensheaf_Paths::shown( $path ), 400, 'opensheaf_bad_operation' );
			}
			$full = $this->locate( $path, $staged );
			clearstatcache( true, $full );
			if ( ! is_file( $full ) || filesize( $full ) !== $w['size'] ) {
				throw new Opensheaf_Error( 'not staged whole: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_not_staged' );
			}
			if ( ! hash_equals( $w['sha256'], hash_file( 'sha256', $full ) ) ) {
				throw new Opensheaf_Error( 'staged with other bytes: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_not_staged' );
			}
			$write[ $path ] = array(
				'path'   => $path,
				'size'   => $w['size'],
				'sha256' => $w['sha256'],
			);
		}

		$order = array();
		foreach ( $op['order'] as $path ) {
			if ( ! is_string( $path ) || ! isset( $write[ $path ] ) || isset( $order[ $path ] ) ) {
				throw new Opensheaf_Error( 'order must give each file written once', 400, 'opensheaf_bad_operation' );
			}
			$order[ $path ] = count( $order );
		}
		if ( count( $order ) !== count( $write ) ) {
			throw new Opensheaf_Error( 'order must give each file written once', 400, 'opensheaf_bad_operation' );
		}

		// The archive after the operation must be a tree: no file where a
		// folder is needed, nor the other way round.
		foreach ( $write as $path => $w ) {
			for ( $p = Opensheaf_Paths::parent( $path ); '' !== $p; $p = Opensheaf_Paths::parent( $p ) ) {
				if ( isset( $write[ $p ] ) ) {
					throw new Opensheaf_Error( 'both a file and a folder: ' . Opensheaf_Paths::shown( $p ), 400, 'opensheaf_bad_operation' );
				}
			}
		}
		$removed = array();
		foreach ( $remove as $path ) {
			$path = Opensheaf_Paths::check( $path );
			if ( isset( $write[ $path ] ) ) {
				throw new Opensheaf_Error( 'both written and removed: ' . Opensheaf_Paths::shown( $path ), 400, 'opensheaf_bad_operation' );
			}
			$kind = $this->kind( $path );
			if ( 'dir' === $kind ) {
				throw new Opensheaf_Error( 'a folder, not a file, to remove: ' . Opensheaf_Paths::shown( $path ), 400, 'opensheaf_bad_operation' );
			}
			$this->locate( $path );
			$removed[ $path ] = true;
		}
		foreach ( $write as $path => $w ) {
			$this->locate( $path );
			if ( 'dir' === $this->kind( $path ) ) {
				throw new Opensheaf_Error( 'a folder is in the way: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_bad_operation' );
			}
			for ( $p = Opensheaf_Paths::parent( $path ); '' !== $p; $p = Opensheaf_Paths::parent( $p ) ) {
				if ( 'file' === $this->kind( $p ) && ! isset( $removed[ $p ] ) ) {
					throw new Opensheaf_Error( 'a file is in the way: ' . Opensheaf_Paths::shown( $p ), 409, 'opensheaf_bad_operation' );
				}
				if ( isset( $removed[ $p ] ) ) {
					// Removals come last, so a file to remove cannot make way.
					throw new Opensheaf_Error( 'a file removed is in the way: ' . Opensheaf_Paths::shown( $p ), 400, 'opensheaf_bad_operation' );
				}
			}
		}

		if ( $this->folds_case() ) {
			$this->check_case( array_keys( $write ) );
		}

		$given = array();
		foreach ( $headers as $path => $h ) {
			$path = (string) $path;
			if ( ! isset( $write[ $path ] ) || ! is_array( $h ) ) {
				throw new Opensheaf_Error( 'headers only for files written: ' . Opensheaf_Paths::shown( $path ), 400, 'opensheaf_bad_operation' );
			}
			$given[ $path ] = self::check_headers( $h );
		}

		return array(
			'id'       => $id,
			'revision' => $op['base'] + 1,
			'write'    => array_values( $write ),
			'moves'    => $this->moves( $order ),
			'remove'   => array_keys( $removed ),
			'headers'  => (object) $given,
		);
	}

	/**
	 * On a file system that folds case, refuse names that would fall on
	 * one file: two files written, or a file written and one in the
	 * archive, whose names differ only in case.
	 */
	private function check_case( $paths ) {
		$seen = array();
		foreach ( $paths as $path ) {
			$key = self::fold( $path );
			if ( isset( $seen[ $key ] ) ) {
				throw new Opensheaf_Error( 'names differing only in case, which this file system cannot keep apart: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_case' );
			}
			$seen[ $key ] = true;
			// Each folder on the way is listed: a name there that differs from
			// the segment only in case would take its place.
			$dir = $this->archive_dir();
			foreach ( explode( '/', $path ) as $segment ) {
				$names = @scandir( $dir );
				if ( false === $names || in_array( $segment, $names, true ) ) {
					$dir .= '/' . $segment;
					continue;
				}
				$folded = self::fold( $segment );
				foreach ( $names as $name ) {
					if ( self::fold( $name ) === $folded ) {
						throw new Opensheaf_Error( 'names differing only in case, which this file system cannot keep apart: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_case' );
					}
				}
				break;
			}
		}
	}

	private static function fold( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/**
	 * The headers a writer may set: a `Link` header (Signposting, appendix
	 * A.3), and whether the file may be cached for ever. Nothing else: the
	 * security headers are the plugin's.
	 */
	public static function check_headers( $h ) {
		$out = array();
		foreach ( $h as $name => $value ) {
			if ( 'link' === $name && is_string( $value ) && strlen( $value ) <= self::MAX_LINK
				&& ! preg_match( '/[\x00-\x1f\x7f]/', $value ) ) {
				$out['link'] = $value;
			} elseif ( 'immutable' === $name && is_bool( $value ) ) {
				$out['immutable'] = $value;
			} else {
				throw new Opensheaf_Error( 'a header that cannot be set: ' . Opensheaf_Paths::shown( (string) $name ), 400, 'opensheaf_bad_operation' );
			}
		}
		return $out;
	}

	/**
	 * The moves of an operation, in its order. A file in a folder that
	 * exists is moved alone, replacing what is there. The files below a
	 * folder that does not exist yet (a new version, a new object) come in
	 * one rename of that folder, when they are next to one another in the
	 * order; otherwise each is moved alone.
	 *
	 * Each move is [from, to], relative to the data folder.
	 */
	private function moves( $order ) {
		$top = array();
		foreach ( $order as $path => $k ) {
			$top[ $path ] = $this->highest_missing( $path );
		}
		$groups = array();
		foreach ( $order as $path => $k ) {
			if ( null !== $top[ $path ] ) {
				$groups[ $top[ $path ] ][] = $k;
			}
		}
		$whole = array();
		foreach ( $groups as $folder => $ks ) {
			$whole[ $folder ] = max( $ks ) - min( $ks ) + 1 === count( $ks );
		}
		$moves = array();
		$done  = array();
		foreach ( $order as $path => $k ) {
			$folder = $top[ $path ];
			if ( null !== $folder && $whole[ $folder ] ) {
				if ( ! isset( $done[ $folder ] ) ) {
					$moves[]          = array( 'staging/OP/' . $folder, 'archive/' . $folder );
					$done[ $folder ] = true;
				}
			} else {
				$moves[] = array( 'staging/OP/' . $path, 'archive/' . $path );
			}
		}
		return $moves;
	}

	/**
	 * The highest folder above a path that is not in the archive, or null
	 * if the path's folder exists.
	 */
	private function highest_missing( $path ) {
		$parts = explode( '/', $path );
		array_pop( $parts );
		$p = '';
		foreach ( $parts as $segment ) {
			$p = '' === $p ? $segment : $p . '/' . $segment;
			if ( 'dir' !== $this->kind( $p ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Carry out the moves of a plan, then the removals, then record the
	 * digests, headers and revision. Each step can be done again: a move
	 * whose source is gone has been made. A stop at any point leaves a
	 * journal that the next request finishes.
	 */
	private function finish( $plan ) {
		@set_time_limit( 0 );
		@ignore_user_abort( true );
		$op = $plan['id'];
		foreach ( $plan['moves'] as $move ) {
			$from = $this->root . '/' . str_replace( 'staging/OP/', 'staging/' . $op . '/', $move[0] );
			$to   = $this->root . '/' . $move[1];
			clearstatcache();
			if ( ! file_exists( $from ) && ! is_link( $from ) ) {
				continue;
			}
			$dir = dirname( $to );
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				throw new Opensheaf_Error( "cannot make the folder of {$move[1]}", 500, 'opensheaf_disk' );
			}
			if ( is_dir( $from ) && file_exists( $to ) ) {
				throw new Opensheaf_Error( "{$move[1]} exists already; the journal is left for a person to look at", 500, 'opensheaf_journal' );
			}
			if ( ! @rename( $from, $to ) ) {
				throw new Opensheaf_Error( "cannot move {$move[1]} into place", 500, 'opensheaf_disk' );
			}
		}
		foreach ( $plan['remove'] as $path ) {
			$full = $this->archive_dir() . '/' . $path;
			if ( is_link( $full ) || is_file( $full ) ) {
				@unlink( $full );
			}
			for ( $p = Opensheaf_Paths::parent( $path ); '' !== $p; $p = Opensheaf_Paths::parent( $p ) ) {
				if ( ! @rmdir( $this->archive_dir() . '/' . $p ) ) {
					break;
				}
			}
		}

		$digests = $this->read_json( 'digests.json' );
		$headers = $this->read_json( 'headers.json' );
		foreach ( $plan['remove'] as $path ) {
			unset( $digests[ $path ], $headers[ $path ] );
		}
		$given = (array) $plan['headers'];
		foreach ( $plan['write'] as $w ) {
			$full = $this->archive_dir() . '/' . $w['path'];
			clearstatcache( true, $full );
			$digests[ $w['path'] ] = array( $w['size'], (int) @filemtime( $full ), $w['sha256'] );
			if ( isset( $given[ $w['path'] ] ) && array() !== (array) $given[ $w['path'] ] ) {
				$headers[ $w['path'] ] = (array) $given[ $w['path'] ];
			} else {
				unset( $headers[ $w['path'] ] );
			}
		}
		$this->write_json( 'digests.json', $digests );
		$this->write_json( 'headers.json', $headers );
		$this->write_atomic( $this->root . '/revision', (string) $plan['revision'] . "\n" );

		// The operation is remembered as applied, so that a late upload for
		// it is refused, and its staging folder goes.
		@mkdir( $this->root . '/applied', 0755 );
		@touch( $this->root . '/applied/' . $op );
		$this->remove_tree( $this->staging_dir( $op ) );
		@unlink( $this->journal_file() );
	}

	private function clean_stale() {
		$now = time();
		foreach ( array( 'staging', 'applied' ) as $where ) {
			foreach ( (array) @scandir( $this->root . '/' . $where ) as $name ) {
				if ( '.' === $name || '..' === $name || ! is_string( $name ) ) {
					continue;
				}
				$full = $this->root . '/' . $where . '/' . $name;
				if ( $now - (int) @filemtime( $full ) > self::STALE ) {
					$this->remove_tree( $full );
				}
			}
		}
	}

	// ------------------------------------------------------------------
	// The lock, and small files.

	private function take_lock() {
		$h = @fopen( $this->root . '/lock', 'c' );
		if ( false === $h ) {
			throw new Opensheaf_Error( 'cannot open the lock', 500, 'opensheaf_disk' );
		}
		$until = microtime( true ) + $this->lock_wait;
		while ( ! flock( $h, LOCK_EX | LOCK_NB ) ) {
			if ( microtime( true ) > $until ) {
				fclose( $h );
				throw new Opensheaf_Error( 'another operation is being applied', 503, 'opensheaf_busy' );
			}
			usleep( 100000 );
		}
		$this->lock = $h;
	}

	private function release_lock() {
		if ( $this->lock ) {
			flock( $this->lock, LOCK_UN );
			fclose( $this->lock );
			$this->lock = null;
		}
	}

	private function check_op( $op ) {
		if ( ! is_string( $op ) || ! preg_match( self::OP_ID, $op ) ) {
			throw new Opensheaf_Error( 'not an operation id', 400, 'opensheaf_bad_operation' );
		}
	}

	private function read_json( $name ) {
		$s = @file_get_contents( $this->root . '/' . $name );
		$v = false === $s ? null : json_decode( $s, true );
		return is_array( $v ) ? $v : array();
	}

	private function write_json( $name, $value, $full = null ) {
		$json = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		if ( false === $json ) {
			throw new Opensheaf_Error( "cannot write $name", 500, 'opensheaf_disk' );
		}
		$this->write_atomic( null === $full ? $this->root . '/' . $name : $full, $json . "\n" );
	}

	private function write_atomic( $full, $bytes ) {
		$tmp = $full . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		if ( false === @file_put_contents( $tmp, $bytes ) || ! @rename( $tmp, $full ) ) {
			@unlink( $tmp );
			throw new Opensheaf_Error( 'cannot write ' . basename( $full ), 500, 'opensheaf_disk' );
		}
	}

	private function remove_tree( $full ) {
		if ( is_link( $full ) || is_file( $full ) ) {
			@unlink( $full );
			return;
		}
		if ( ! is_dir( $full ) ) {
			return;
		}
		foreach ( (array) @scandir( $full ) as $name ) {
			if ( '.' !== $name && '..' !== $name && is_string( $name ) ) {
				$this->remove_tree( $full . '/' . $name );
			}
		}
		@rmdir( $full );
	}
}
