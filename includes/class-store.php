<?php
/**
 * The archive on the disk: listing, uploads into a staging folder, and
 * operations applied whole (drafts/wordpress.md, sections 6.2 and 6.3).
 *
 * The data folder holds:
 *
 *   archive/        the archive, served by the handler
 *   staging/<op>/   the files uploaded for an operation, at their paths
 *   staging/<op>.json  how much is staged for it
 *   applying/<op>/  the staged files of the operation being applied, set
 *                   aside under the lock, where no upload reaches them
 *   journal.json    the moves of the operation being applied
 *   applied/<op>    operations applied (kept a day), refused if uploaded again
 *   revision        a counter, raised by every operation applied
 *   digests.json    SHA-256 of the files, by path, with size and time
 *   headers.json    headers given by the writer for some files
 *   lock            the lock taken while an operation is applied
 *
 * The staging folder is on the same file system as the archive, so that
 * each move is one rename(), which is atomic. Every change (uploads,
 * discards, operations) is made under the lock, after any operation left
 * half applied is finished. No WordPress function is used here, so that
 * the tests run without it.
 */

defined( 'OPENSHEAF_TESTING' ) || defined( 'ABSPATH' ) || exit;

class Opensheaf_Store {

	const OP_ID = '/^[A-Za-z0-9_-]{8,64}$/';

	const SHA256 = '/^[0-9a-f]{64}$/';

	/** The headers a writer may give for a file. */
	const MAX_LINK = 8192;

	/** Staging folders of operations never applied are removed after a day. */
	const STALE = 86400;

	/** Limits on what may be staged; see the constructor. */
	const LIMITS = array(
		'max_piece'      => 16777216,   // bytes of one piece, after base64
		'max_pieces'     => 1000,       // pieces in one request
		'max_op_bytes'   => 2147483648, // bytes staged for one operation
		'max_op_files'   => 50000,      // files staged for one operation
		'max_staged_ops' => 16,         // operations staged at once
		'min_free'       => 67108864,   // bytes the disk keeps free
		'max_depth'      => 32,         // folders in a path
		'max_path'       => 1024,       // bytes of a path
	);

	/** An operation staged and untouched this long may make way for a new one. */
	const IDLE = 900;

	/** After an operation could not be finished, readers wait this long to try again. */
	const BACKOFF = 60;

	/** @var int|null The revision the last listing was taken at. */
	public $listed_revision = null;

	/** @var string */
	public $root;

	/** @var array */
	private $limits;

	/** @var array Folder listings, kept while one check runs. */
	private $listed = array();

	/** @var resource|null */
	private $lock = null;

	/** @var int */
	private $lock_wait;

	/** @var bool|null */
	private $folds = null;

	/**
	 * @param string $root      The data folder.
	 * @param int    $lock_wait Seconds to wait for the lock.
	 * @param array  $limits    Some of LIMITS, to change.
	 */
	public function __construct( $root, $lock_wait = 20, $limits = array() ) {
		$this->root      = rtrim( $root, '/' );
		$this->lock_wait = $lock_wait;
		$this->limits    = array_merge( self::LIMITS, array_intersect_key( (array) $limits, self::LIMITS ) );
	}

	public function limit( $name ) {
		return $this->limits[ $name ];
	}

	public function archive_dir() {
		return $this->root . '/archive';
	}

	private function staging_dir( $op = null ) {
		return $this->root . '/staging' . ( null === $op ? '' : '/' . $op );
	}

	private function applying_dir( $op = null ) {
		return $this->root . '/applying' . ( null === $op ? '' : '/' . $op );
	}

	/** How much is staged for an operation: { bytes, files }. */
	private function tally_file( $op ) {
		return $this->staging_dir() . '/' . $op . '.json';
	}

	private function journal_file() {
		return $this->root . '/journal.json';
	}

	/**
	 * Make the folders of the data folder. Returns an error message, or null.
	 */
	public function ensure() {
		foreach ( array( $this->archive_dir(), $this->staging_dir() ) as $dir ) {
			if ( is_link( $dir ) ) {
				return "the folder $dir is a symbolic link";
			}
		}
		foreach ( array( $this->root, $this->archive_dir(), $this->staging_dir() ) as $dir ) {
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return "cannot make the folder $dir";
			}
		}
		if ( ! is_writable( $this->archive_dir() ) ) {
			return 'the folder ' . $this->archive_dir() . ' cannot be written';
		}
		// One file system, so that every move is a rename (PHP copies
		// across file systems, file by file, and cannot move a folder).
		$dev = @stat( $this->root );
		foreach ( array( $this->archive_dir(), $this->staging_dir() ) as $dir ) {
			$d = @stat( $dir );
			if ( false === $dev || false === $d || $d['dev'] !== $dev['dev'] ) {
				return "the folder $dir is on another file system than " . $this->root;
			}
		}
		// Should a web server ever serve the data folder, it refuses to.
		foreach ( array(
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		) as $name => $bytes ) {
			if ( ! file_exists( $this->root . '/' . $name ) ) {
				@file_put_contents( $this->root . '/' . $name, $bytes );
			}
		}
		return null;
	}

	public function ready() {
		return is_dir( $this->archive_dir() ) && is_dir( $this->staging_dir() )
			&& ! is_link( $this->archive_dir() ) && ! is_link( $this->staging_dir() );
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
			$full .= '/' . Opensheaf_Paths::encode( $segment );
			if ( is_link( $full ) ) {
				throw new Opensheaf_Error( 'a symbolic link on the way: ' . Opensheaf_Paths::shown( $path ), 404, 'opensheaf_link' );
			}
		}
		return $full;
	}

	/**
	 * Whether a path is on the disk under its own name, each segment as
	 * its folder lists it. A file system that folds case or Unicode
	 * normalisation (macOS, Windows) opens `OCFL/x` for `ocfl/x`, and
	 * Windows `ocfl./x` too; under another name than its own, a file is
	 * neither served nor replaced.
	 */
	public function exact( $path, $base = null ) {
		$dir = null === $base ? $this->archive_dir() : $base;
		if ( '' === $path ) {
			return is_dir( $dir );
		}
		foreach ( explode( '/', $path ) as $segment ) {
			$segment = Opensheaf_Paths::encode( $segment );
			if ( ! in_array( $segment, $this->names( $dir ), true ) ) {
				return false;
			}
			$dir .= '/' . $segment;
		}
		return true;
	}

	/** The names in a folder, kept while one check runs. */
	private function names( $dir ) {
		if ( ! isset( $this->listed[ $dir ] ) ) {
			$names                = @scandir( $dir );
			$this->listed[ $dir ] = false === $names ? array() : $names;
		}
		return $this->listed[ $dir ];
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
		// An operation applied while the archive is walked would give files
		// of two states: walked again, or refused as busy.
		for ( $try = 0; $try < 3; $try++ ) {
			clearstatcache();
			$revision = $this->revision();
			if ( file_exists( $this->journal_file() ) ) {
				break;
			}
			$out = $this->list_once( $revision );
			clearstatcache();
			if ( $this->revision() === $revision && ! file_exists( $this->journal_file() ) ) {
				$this->listed_revision = $revision;
				return $out;
			}
		}
		throw new Opensheaf_Error( 'an operation is being applied', 503, 'opensheaf_busy' );
	}

	private function list_once( $revision ) {
		$digests  = $this->read_json( 'digests.json' );
		$changed  = false;
		$files    = array();
		$this->walk( $this->archive_dir(), '', $files );
		$out = array();
		foreach ( $files as $path => $full ) {
			$path = (string) $path; // PHP makes a key such as "2024" a number
			clearstatcache( true, $full );
			$st    = @stat( $full );
			if ( false === $st ) {
				continue;
			}
			$known = isset( $digests[ $path ] ) ? $digests[ $path ] : null;
			// A digest is reused only for the same file (its inode: every
			// file moved into place is a new one), unchanged since.
			$stamp = array( $st['size'], $st['mtime'], $st['ino'] );
			if ( is_array( $known ) && 4 === count( $known ) && array( $known[0], $known[1], $known[3] ) === $stamp ) {
				$sha  = $known[2];
				$size = $st['size'];
			} else {
				$sha = @hash_file( 'sha256', $full );
				$st2 = @stat( $full );
				if ( false === $sha || false === $st2 || array( $st2['size'], $st2['mtime'], $st2['ino'] ) !== $stamp ) {
					// Replaced while read: an operation is being applied.
					throw new Opensheaf_Error( 'the archive changed while it was listed', 503, 'opensheaf_busy' );
				}
				$size             = $st['size'];
				$digests[ $path ] = array( $st['size'], $st['mtime'], $sha, $st['ino'] );
				$changed          = true;
			}
			$out[] = array(
				'path'   => (string) $path,
				'size'   => $size,
				'sha256' => $sha,
			);
		}
		foreach ( array_keys( $digests ) as $path ) {
			$path = (string) $path;
			if ( ! isset( $files[ $path ] ) ) {
				unset( $digests[ $path ] );
				$changed = true;
			}
		}
		// Written back only if no operation came in between, whose digests
		// these would undo.
		if ( $changed && $this->try_lock() ) {
			try {
				clearstatcache();
				if ( $this->revision() === $revision && ! file_exists( $this->journal_file() ) ) {
					$this->write_json( 'digests.json', $digests );
				}
			} finally {
				$this->release_lock();
			}
		}
		// In byte order of the paths (code point order of UTF-8), as the
		// tools sort them; the walk goes folder by folder.
		usort( $out, function ( $a, $b ) { return strcmp( $a['path'], $b['path'] ); } );
		return $out;
	}

	private function walk( $dir, $prefix, &$files, $strict = false ) {
		$names = @scandir( $dir );
		if ( false === $names ) {
			return;
		}
		sort( $names, SORT_STRING );
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$full    = $dir . '/' . $name;
			$segment = Opensheaf_Paths::decode( $name );
			if ( null === $segment ) {
				// Not written by the plugin: not part of the archive.
				if ( $strict ) {
					throw new Opensheaf_Error( 'a name the plugin does not write: ' . Opensheaf_Paths::shown( $name ), 409, 'opensheaf_not_staged' );
				}
				continue;
			}
			$path = '' === $prefix ? $segment : $prefix . '/' . $segment;
			if ( is_link( $full ) ) {
				if ( $strict ) {
					throw new Opensheaf_Error( 'a symbolic link: ' . Opensheaf_Paths::shown( $path ), 404, 'opensheaf_link' );
				}
				continue;
			}
			if ( is_dir( $full ) ) {
				$this->walk( $full, $path, $files, $strict );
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
	 * The SHA-256 of a file of the archive, from the digests recorded, if
	 * it is still the file they were recorded for (same size, time and
	 * inode, from its stat $st); else null.
	 */
	public function digest( $path, $st ) {
		if ( null === $this->digests ) {
			$this->digests = $this->read_json( 'digests.json' );
		}
		$known = isset( $this->digests[ $path ] ) ? $this->digests[ $path ] : null;
		if ( is_array( $known ) && 4 === count( $known )
			&& array( $known[0], $known[1], $known[3] ) === array( $st['size'], $st['mtime'], $st['ino'] ) ) {
			return (string) $known[2];
		}
		return null;
	}

	/** @var array|null The digests recorded, read once by digest(). */
	private $digests = null;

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
	 * the file again, any other must follow the bytes already there. A
	 * piece sent again whose bytes are already there is taken as done, so
	 * that a request can be repeated.
	 *
	 * @return array The size of each file touched, by path.
	 * @throws Opensheaf_Error
	 */
	public function upload( $op, $pieces ) {
		$this->check_op( $op );
		if ( ! is_array( $pieces ) ) {
			throw new Opensheaf_Error( 'no pieces given', 400, 'opensheaf_bad_upload' );
		}
		if ( count( $pieces ) > $this->limits['max_pieces'] ) {
			throw new Opensheaf_Error( 'too many pieces in one request', 413, 'opensheaf_too_large' );
		}
		$this->take_lock();
		try {
			$this->recover_locked();
			$this->check_not_applied( $op );
			$base = $this->staging_dir( $op );
			if ( ! is_dir( $base ) ) {
				$this->clean_stale();
				$this->make_room();
				if ( ! @mkdir( $base, 0755, true ) && ! is_dir( $base ) ) {
					throw new Opensheaf_Error( 'cannot make the staging folder', 500, 'opensheaf_disk' );
				}
			}
			$tally = $this->read_json( 'staging/' . $op . '.json' ) + array( 'bytes' => 0, 'files' => 0 );
			$sizes = array();
			try {
				foreach ( $pieces as $piece ) {
					$sizes[ $this->piece( $base, $piece, $tally ) ] = null;
				}
			} finally {
				$this->write_json( 'staging/' . $op . '.json', $tally );
				@touch( $base );
			}
			foreach ( array_keys( $sizes ) as $path ) {
				$path = (string) $path;
				$full = $base . '/' . Opensheaf_Paths::disk( $path );
				clearstatcache( true, $full );
				$sizes[ $path ] = filesize( $full );
			}
			return $sizes;
		} finally {
			$this->release_lock();
		}
	}

	/** One piece written; its path returned. */
	private function piece( $base, $piece, &$tally ) {
		if ( ! is_array( $piece ) || ! isset( $piece['path'], $piece['offset'], $piece['data'] )
			|| ! is_int( $piece['offset'] ) || $piece['offset'] < 0 || ! is_string( $piece['data'] ) ) {
			throw new Opensheaf_Error( 'a piece needs a path, an offset and data', 400, 'opensheaf_bad_upload' );
		}
		$path = Opensheaf_Paths::check( $piece['path'] );
		if ( strlen( $path ) > $this->limits['max_path'] || substr_count( $path, '/' ) >= $this->limits['max_depth'] ) {
			throw new Opensheaf_Error( 'a path too long or too deep: ' . Opensheaf_Paths::shown( substr( $path, 0, 200 ) ), 400, 'opensheaf_bad_path' );
		}
		Opensheaf_Paths::check_written( $path );
		foreach ( explode( '/', $path ) as $segment ) {
			if ( strlen( Opensheaf_Paths::encode( $segment ) ) > 255 ) {
				throw new Opensheaf_Error( 'a name too long for the disk: ' . Opensheaf_Paths::shown( substr( $segment, 0, 200 ) ), 400, 'opensheaf_bad_path' );
			}
		}
		if ( strlen( $piece['data'] ) > 4 * ceil( $this->limits['max_piece'] / 3 ) ) {
			throw new Opensheaf_Error( 'a piece larger than ' . $this->limits['max_piece'] . ' bytes: ' . Opensheaf_Paths::shown( $path ), 413, 'opensheaf_too_large' );
		}
		$bytes = base64_decode( $piece['data'], true );
		if ( false === $bytes ) {
			throw new Opensheaf_Error( 'not base64: ' . Opensheaf_Paths::shown( $path ), 400, 'opensheaf_bad_upload' );
		}
		$full = $this->locate( $path, $base );
		$dir  = dirname( $full );
		if ( ! is_dir( $dir ) ) {
			for ( $p = Opensheaf_Paths::parent( $path ); '' !== $p; $p = Opensheaf_Paths::parent( $p ) ) {
				if ( is_file( $base . '/' . Opensheaf_Paths::disk( $p ) ) ) {
					throw new Opensheaf_Error( 'cannot stage ' . Opensheaf_Paths::shown( $path ) . ': a file is in the way', 409, 'opensheaf_bad_upload' );
				}
			}
			// Folders made count as files, against the quota.
			$made = 0;
			for ( $d = $dir; ! is_dir( $d ) && strlen( $d ) > strlen( $base ); $d = dirname( $d ) ) {
				$made++;
			}
			if ( $tally['files'] + $made > $this->limits['max_op_files'] ) {
				throw new Opensheaf_Error( 'too many files staged for one operation', 507, 'opensheaf_quota' );
			}
			if ( ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				throw new Opensheaf_Error( 'cannot stage ' . Opensheaf_Paths::shown( $path ), 500, 'opensheaf_disk' );
			}
			$tally['files'] += $made;
		}
		if ( is_dir( $full ) ) {
			throw new Opensheaf_Error( 'cannot stage ' . Opensheaf_Paths::shown( $path ) . ': a folder is in the way', 409, 'opensheaf_bad_upload' );
		}
		clearstatcache( true, $full );
		$exists = is_file( $full );
		$have   = $exists ? filesize( $full ) : 0;
		$len    = strlen( $bytes );
		$offset = $piece['offset'];
		// A piece sent again whose bytes are there already: nothing to do,
		// whatever came after it (a request repeated whole).
		if ( $len > 0 && $offset + $len <= $have
			&& file_get_contents( $full, false, null, $offset, $len ) === $bytes ) {
			return $path;
		}
		if ( 0 !== $offset && $have !== $offset ) {
			throw new Opensheaf_Error(
				'a piece of ' . Opensheaf_Paths::shown( $path ) . " at $offset, but $have bytes are staged",
				409,
				'opensheaf_offset'
			);
		}
		$after = 0 === $offset ? $len : $have + $len;
		$grow  = $after - $have;
		if ( ! $exists && $tally['files'] + 1 > $this->limits['max_op_files'] ) {
			throw new Opensheaf_Error( 'too many files staged for one operation', 507, 'opensheaf_quota' );
		}
		if ( $tally['bytes'] + $grow > $this->limits['max_op_bytes'] ) {
			throw new Opensheaf_Error( 'too many bytes staged for one operation', 507, 'opensheaf_quota' );
		}
		$free = @disk_free_space( $base );
		if ( false !== $free && $free - $grow < $this->limits['min_free'] ) {
			throw new Opensheaf_Error( 'the disk is nearly full', 507, 'opensheaf_disk' );
		}
		$h = @fopen( $full, 0 === $offset ? 'wb' : 'ab' );
		if ( false === $h ) {
			throw new Opensheaf_Error( 'cannot stage ' . Opensheaf_Paths::shown( $path ), 500, 'opensheaf_disk' );
		}
		$written = fwrite( $h, $bytes );
		fclose( $h );
		$tally['bytes'] += $grow;
		$tally['files'] += $exists ? 0 : 1;
		if ( $len !== $written ) {
			throw new Opensheaf_Error( 'the disk is full?', 507, 'opensheaf_disk' );
		}
		return $path;
	}

	/**
	 * Refuse an operation applied already, saying at which revision: a
	 * client that lost the answer to its apply learns it was applied.
	 */
	private function check_not_applied( $op ) {
		$marker = $this->root . '/applied/' . $op;
		if ( file_exists( $marker ) ) {
			$revision = (int) trim( (string) @file_get_contents( $marker ) );
			throw new Opensheaf_Error( "the operation $op has been applied already", 409, 'opensheaf_applied', array( 'revision' => $revision ) );
		}
	}

	/**
	 * Room for one more staged operation: the oldest left idle (a client
	 * that stopped half way, and never discarded it) makes way.
	 */
	private function make_room() {
		$ops = $this->staged_ops();
		if ( count( $ops ) < $this->limits['max_staged_ops'] ) {
			return;
		}
		$oldest = null;
		foreach ( $ops as $op ) {
			$t = (int) @filemtime( $this->staging_dir( $op ) );
			if ( null === $oldest || $t < $oldest[1] ) {
				$oldest = array( $op, $t );
			}
		}
		if ( null === $oldest || time() - $oldest[1] < self::IDLE ) {
			throw new Opensheaf_Error( 'too many operations are being staged; try again later', 507, 'opensheaf_quota' );
		}
		$this->remove_tree( $this->staging_dir( $oldest[0] ) );
		@unlink( $this->tally_file( $oldest[0] ) );
	}

	/** The operations with a staging folder. */
	private function staged_ops() {
		$out = array();
		foreach ( (array) @scandir( $this->staging_dir() ) as $name ) {
			if ( is_string( $name ) && preg_match( self::OP_ID, $name ) && is_dir( $this->staging_dir( $name ) ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Remove the staging folder of an operation not applied. An operation
	 * left half applied is finished first: its files are no longer staged.
	 */
	public function discard( $op ) {
		$this->check_op( $op );
		$this->take_lock();
		try {
			$this->recover_locked();
			$this->remove_tree( $this->staging_dir( $op ) );
			@unlink( $this->tally_file( $op ) );
		} finally {
			$this->release_lock();
		}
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
	 * The staged files are first set aside (applying/<op>), where no
	 * upload or discard reaches them, then checked whole; refused, they
	 * go back to staging.
	 *
	 * @return array { revision, written, removed }
	 * @throws Opensheaf_Error
	 */
	public function apply( $op ) {
		@set_time_limit( 0 );
		@ignore_user_abort( true );
		if ( ! is_array( $op ) || ! isset( $op['id'] ) ) {
			throw new Opensheaf_Error( 'an operation needs id, base, write and order', 400, 'opensheaf_bad_operation' );
		}
		$id = $op['id'];
		$this->check_op( $id );
		$this->take_lock();
		try {
			$this->recover_locked();
			$this->check_not_applied( $id );
			$aside = $this->applying_dir( $id );
			if ( ! is_dir( $this->applying_dir() ) && ! @mkdir( $this->applying_dir(), 0755 ) && ! is_dir( $this->applying_dir() ) ) {
				throw new Opensheaf_Error( 'cannot make the folder applying', 500, 'opensheaf_disk' );
			}
			if ( is_dir( $this->staging_dir( $id ) ) ) {
				if ( ! @rename( $this->staging_dir( $id ), $aside ) ) {
					throw new Opensheaf_Error( 'cannot set the staged files aside', 500, 'opensheaf_disk' );
				}
				@unlink( $this->tally_file( $id ) );
			} elseif ( ! @mkdir( $aside, 0755 ) ) {
				throw new Opensheaf_Error( 'cannot set the staged files aside', 500, 'opensheaf_disk' );
			}
			try {
				$plan = $this->plan( $op, $aside );
			} catch ( Opensheaf_Error $e ) {
				$this->put_back( $id );
				throw $e;
			}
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

	/** The files of an operation refused, back in staging. */
	private function put_back( $id ) {
		$aside = $this->applying_dir( $id );
		if ( is_dir( $this->staging_dir( $id ) ) || ! @rename( $aside, $this->staging_dir( $id ) ) ) {
			$this->remove_tree( $aside );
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
		// One that could not be finished is tried again after a while, not
		// by every reader: each try may hash what was moved already.
		$failed = $this->read_json( 'journal-failed.json' );
		if ( isset( $failed['at'], $failed['error'] ) && time() - (int) $failed['at'] < self::BACKOFF ) {
			throw new Opensheaf_Error( (string) $failed['error'], 500, 'opensheaf_journal' );
		}
		$this->take_lock();
		try {
			return $this->recover_locked();
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Under the lock: the operation of the journal finished, or the files
	 * of one stopped before its journal was written put back in staging.
	 */
	private function recover_locked() {
		clearstatcache();
		if ( ! file_exists( $this->journal_file() ) ) {
			foreach ( (array) @scandir( $this->applying_dir() ) as $name ) {
				if ( is_string( $name ) && preg_match( self::OP_ID, $name ) ) {
					$this->put_back( $name );
				}
			}
			return false;
		}
		$plan = json_decode( (string) file_get_contents( $this->journal_file() ), true );
		try {
			if ( ! is_array( $plan ) || ! isset( $plan['id'], $plan['moves'], $plan['write'], $plan['remove'], $plan['revision'] ) ) {
				throw new Opensheaf_Error( 'the journal of the data folder cannot be read', 500, 'opensheaf_journal' );
			}
			$this->finish( $plan );
		} catch ( Opensheaf_Error $e ) {
			$this->write_json( 'journal-failed.json', array( 'at' => time(), 'error' => $e->getMessage() ) );
			throw $e;
		}
		@unlink( $this->root . '/journal-failed.json' );
		return true;
	}

	/**
	 * The journal's operation, if one is left that cannot be finished:
	 * { id, error }, or null.
	 */
	public function stuck() {
		if ( ! file_exists( $this->journal_file() ) ) {
			return null;
		}
		try {
			$this->recover();
			return null;
		} catch ( Opensheaf_Error $e ) {
			$plan = json_decode( (string) @file_get_contents( $this->journal_file() ), true );
			return array(
				'id'    => is_array( $plan ) && isset( $plan['id'] ) ? (string) $plan['id'] : '?',
				'error' => $e->getMessage(),
			);
		}
	}

	/**
	 * Check an operation against its staged files, in $staged, and the
	 * archive, and compute its moves. Nothing is changed.
	 */
	private function plan( $op, $staged ) {
		if ( ! is_array( $op ) || ! isset( $op['id'], $op['base'], $op['write'], $op['order'] ) ) {
			throw new Opensheaf_Error( 'an operation needs id, base, write and order', 400, 'opensheaf_bad_operation' );
		}
		$id = $op['id'];
		$this->check_op( $id );
		clearstatcache();
		$this->listed = array();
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
		// Every file staged, each under its own name.
		$files = array();
		$this->walk( $staged, '', $files, true );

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
			if ( ! isset( $files[ $path ] ) && is_file( $full ) ) {
				// Staged under another name, which this file system holds as
				// the same: two names of the operation differing only in case
				// or in Unicode normalisation.
				throw new Opensheaf_Error( 'names this file system cannot keep apart: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_case' );
			}
			if ( ! isset( $files[ $path ] ) || filesize( $full ) !== $w['size'] ) {
				throw new Opensheaf_Error( 'not staged whole: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_not_staged' );
			}
			$sha = @hash_file( 'sha256', $full );
			if ( false === $sha || ! hash_equals( $w['sha256'], $sha ) ) {
				throw new Opensheaf_Error( 'staged with other bytes: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_not_staged' );
			}
			$write[ $path ] = array(
				'path'   => $path,
				'size'   => $w['size'],
				'sha256' => $w['sha256'],
			);
		}

		foreach ( array_keys( $files ) as $path ) {
			$path = (string) $path;
			if ( ! isset( $write[ $path ] ) ) {
				// It would come in with its folder, unchecked.
				throw new Opensheaf_Error( 'staged but not written by the operation: ' . Opensheaf_Paths::shown( (string) $path ), 409, 'opensheaf_not_staged' );
			}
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
			$path = (string) $path;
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
			$this->check_name( $path );
			$removed[ $path ] = true;
		}
		foreach ( $write as $path => $w ) {
			$path = (string) $path;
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

		foreach ( array_keys( $write ) as $path ) {
			$path = (string) $path;
			$this->check_name( $path );
		}

		$given = array();
		foreach ( $headers as $path => $h ) {
			$path = (string) $path;
			if ( ! isset( $write[ $path ] ) || ! is_array( $h ) ) {
				throw new Opensheaf_Error( 'headers only for files written: ' . Opensheaf_Paths::shown( $path ), 400, 'opensheaf_bad_operation' );
			}
			$given[ $path ] = self::check_headers( $h );
		}

		$this->listed = array();
		return array(
			'id'       => $id,
			'revision' => $op['base'] + 1,
			'write'    => array_values( $write ),
			'moves'    => $this->moves( $order ),
			'remove'   => array_map( 'strval', array_keys( $removed ) ),
			'headers'  => (object) $given,
		);
	}

	/**
	 * Refuse a path whose part on the disk has another name, which this
	 * file system takes for it (`X/a` where `x/` is, on a file system
	 * folding case): the archive would keep the old name.
	 */
	private function check_name( $path ) {
		$dir = $this->archive_dir();
		foreach ( explode( '/', $path ) as $segment ) {
			$segment = Opensheaf_Paths::encode( $segment );
			if ( in_array( $segment, $this->names( $dir ), true ) ) {
				$dir .= '/' . $segment;
				continue;
			}
			if ( file_exists( $dir . '/' . $segment ) ) {
				throw new Opensheaf_Error( 'names this file system cannot keep apart: ' . Opensheaf_Paths::shown( $path ), 409, 'opensheaf_case' );
			}
			return;
		}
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
	 * Each move is a path, of a file or a folder, below the operation's
	 * folder in applying/ and below the archive.
	 */
	private function moves( $order ) {
		$top = array();
		foreach ( $order as $path => $k ) {
			$path = (string) $path;
			$top[ $path ] = $this->highest_missing( $path );
		}
		$groups = array();
		foreach ( $order as $path => $k ) {
			$path = (string) $path;
			if ( null !== $top[ $path ] ) {
				$groups[ $top[ $path ] ][] = $k;
			}
		}
		$whole = array();
		foreach ( $groups as $folder => $ks ) {
			$folder = (string) $folder;
			$whole[ $folder ] = max( $ks ) - min( $ks ) + 1 === count( $ks );
		}
		$moves = array();
		$done  = array();
		foreach ( $order as $path => $k ) {
			$path = (string) $path;
			$folder = $top[ $path ];
			if ( null !== $folder && $whole[ $folder ] ) {
				if ( ! isset( $done[ $folder ] ) ) {
					$moves[]         = (string) $folder;
					$done[ $folder ] = true;
				}
			} else {
				$moves[] = (string) $path;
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
	 * whose source is gone has been made, which is checked (its files in
	 * place, with their digests). A stop at any point leaves a journal
	 * that the next request finishes.
	 */
	private function finish( $plan ) {
		@set_time_limit( 0 );
		@ignore_user_abort( true );
		$op    = $plan['id'];
		$aside = $this->applying_dir( $op );
		foreach ( $plan['moves'] as $rel ) {
			$from = $aside . '/' . Opensheaf_Paths::disk( $rel );
			$to   = $this->archive_dir() . '/' . Opensheaf_Paths::disk( $rel );
			clearstatcache();
			if ( ! file_exists( $from ) && ! is_link( $from ) ) {
				$this->check_moved( $plan, $rel );
				continue;
			}
			$dir = dirname( $to );
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				throw new Opensheaf_Error( "cannot make the folder of $rel", 500, 'opensheaf_disk' );
			}
			if ( is_dir( $from ) && file_exists( $to ) ) {
				throw new Opensheaf_Error( "$rel exists already; the journal is left for a person to look at", 500, 'opensheaf_journal' );
			}
			if ( ! @rename( $from, $to ) ) {
				throw new Opensheaf_Error( "cannot move $rel into place", 500, 'opensheaf_disk' );
			}
		}
		foreach ( $plan['remove'] as $path ) {
			$full = $this->archive_dir() . '/' . Opensheaf_Paths::disk( $path );
			if ( is_link( $full ) || is_file( $full ) ) {
				@unlink( $full );
			}
			for ( $p = Opensheaf_Paths::parent( $path ); '' !== $p; $p = Opensheaf_Paths::parent( $p ) ) {
				if ( ! @rmdir( $this->archive_dir() . '/' . Opensheaf_Paths::disk( $p ) ) ) {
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
			$full = $this->archive_dir() . '/' . Opensheaf_Paths::disk( $w['path'] );
			clearstatcache( true, $full );
			$st = @stat( $full );
			if ( false === $st ) {
				unset( $digests[ $w['path'] ] );
			} else {
				$digests[ $w['path'] ] = array( $w['size'], $st['mtime'], $w['sha256'], $st['ino'] );
			}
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
		// it is refused, and its folder goes.
		@mkdir( $this->root . '/applied', 0755 );
		@file_put_contents( $this->root . '/applied/' . $op, $plan['revision'] . "\n" );
		$this->remove_tree( $aside );
		@unlink( $this->journal_file() );
	}

	/**
	 * A move found made: the files it brings are in the archive, with the
	 * bytes the operation gave. Otherwise they were lost, and the journal
	 * is left for a person to look at.
	 */
	private function check_moved( $plan, $rel ) {
		foreach ( $plan['write'] as $w ) {
			if ( ! Opensheaf_Paths::below( $w['path'], $rel ) ) {
				continue;
			}
			$full = $this->archive_dir() . '/' . Opensheaf_Paths::disk( $w['path'] );
			clearstatcache( true, $full );
			$sha = is_file( $full ) && filesize( $full ) === $w['size'] ? @hash_file( 'sha256', $full ) : false;
			if ( false === $sha || ! hash_equals( $w['sha256'], $sha ) ) {
				throw new Opensheaf_Error( "the staged files of $rel are gone; the journal is left for a person to look at", 500, 'opensheaf_journal' );
			}
		}
	}

	private function clean_stale() {
		$now = time();
		foreach ( array( 'staging', 'applied' ) as $where ) {
			// staging/<op>/ with staging/<op>.json, and applied/<op>.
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

	/** The lock if it is free now, without waiting. */
	private function try_lock() {
		$h = @fopen( $this->root . '/lock', 'c' );
		if ( false === $h ) {
			return false;
		}
		if ( ! flock( $h, LOCK_EX | LOCK_NB ) ) {
			fclose( $h );
			return false;
		}
		$this->lock = $h;
		return true;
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
