<?php
/**
 * Tests of the parts that need no WordPress: paths, the store (uploads,
 * operations, the journal) and the handler's answers.
 *
 *   php tests/run.php
 */

define( 'OPENSHEAF_TESTING', true );
require __DIR__ . '/../includes/class-paths.php';
require __DIR__ . '/../includes/class-store.php';
require __DIR__ . '/../includes/class-handler.php';

$GLOBALS['failed'] = 0;
$GLOBALS['passed'] = 0;

function test( $name, $fn ) {
	try {
		$fn();
		$GLOBALS['passed']++;
	} catch ( Throwable $e ) {
		$GLOBALS['failed']++;
		fwrite( STDERR, "FAIL $name: " . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	}
}

function same( $want, $got, $what = '' ) {
	if ( $want !== $got ) {
		throw new Exception( "$what: wanted " . var_export( $want, true ) . ', got ' . var_export( $got, true ) );
	}
}

function fails( $fn, $status = null, $code = null ) {
	try {
		$fn();
	} catch ( Opensheaf_Error $e ) {
		if ( null !== $status && $e->status !== $status ) {
			throw new Exception( "wanted status $status, got {$e->status}: " . $e->getMessage() );
		}
		if ( null !== $code && $e->error_code !== $code ) {
			throw new Exception( "wanted $code, got {$e->error_code}: " . $e->getMessage() );
		}
		return $e;
	}
	throw new Exception( 'no error' );
}

function tmpdir() {
	$base = getenv( 'OPENSHEAF_TEST_TMP' ) ?: sys_get_temp_dir();
	$dir  = $base . '/opensheaf-wp-' . bin2hex( random_bytes( 6 ) );
	mkdir( $dir, 0755, true );
	return $dir;
}

function store() {
	$s = new Opensheaf_Store( tmpdir(), 1 );
	same( null, $s->ensure(), 'ensure' );
	return $s;
}

/** Upload files and apply them, as WordPressStorage does. */
function put( $s, $files, $remove = array(), $headers = array(), $order = null ) {
	$op     = 'op' . bin2hex( random_bytes( 6 ) );
	$pieces = array();
	$write  = array();
	foreach ( $files as $path => $bytes ) {
		$path     = (string) $path;
		$pieces[] = array( 'path' => $path, 'offset' => 0, 'data' => base64_encode( $bytes ) );
		$write[]  = array( 'path' => $path, 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ) );
	}
	$s->upload( $op, $pieces );
	return $s->apply(
		array(
			'id'      => $op,
			'base'    => $s->revision(),
			'write'   => $write,
			'order'   => null === $order ? array_map( 'strval', array_keys( $files ) ) : $order,
			'remove'  => $remove,
			'headers' => $headers,
		)
	);
}

/** Whether the file system of a folder folds case (macOS, Windows). */
function folds( $dir ) {
	$probe = $dir . '/Case-' . bin2hex( random_bytes( 4 ) );
	file_put_contents( $probe, '' );
	clearstatcache();
	$folds = file_exists( dirname( $probe ) . '/' . strtolower( basename( $probe ) ) );
	unlink( $probe );
	return $folds;
}

/** The staged files of an operation set aside, as apply() does, and its plan. */
function plan_of( $s, $op ) {
	$plan = new ReflectionMethod( 'Opensheaf_Store', 'plan' );
	if ( PHP_VERSION_ID < 80100 ) {
		$plan->setAccessible( true );
	}
	@mkdir( $s->root . '/applying' );
	if ( is_dir( $s->root . '/staging/' . $op['id'] ) ) {
		rename( $s->root . '/staging/' . $op['id'], $s->root . '/applying/' . $op['id'] );
	}
	return $plan->invoke( $s, $op, $s->root . '/applying/' . $op['id'] );
}

function contents( $s ) {
	$out = array();
	foreach ( $s->listing() as $f ) {
		$out[ $f['path'] ] = file_get_contents( $s->archive_dir() . '/' . Opensheaf_Paths::disk( $f['path'] ) );
	}
	return $out;
}

// ----------------------------------------------------------------------
// Paths.

test(
	'paths',
	function () {
		foreach ( array( 'a', 'ocfl/0=ocfl_1.1', 'ocfl/sheaf%3aabc/v1/content/x.tex', '.htaccess', 'run.php', "caf\u{e9}" ) as $p ) {
			same( $p, Opensheaf_Paths::check( $p ), $p );
		}
		same( '', Opensheaf_Paths::check( '', true ) );
		foreach ( array( '', '/a', 'a//b', 'a/./b', 'a/../b', '..', 'a\\b', "a\nb", "a\x7f", "\xff", 'a/' ) as $p ) {
			fails( function () use ( $p ) { Opensheaf_Paths::check( $p ); }, 400 );
		}
		if ( class_exists( 'Normalizer' ) ) {
			fails( function () { Opensheaf_Paths::check( "cafe\u{301}" ); }, 400 );
		}
		fails( function () { Opensheaf_Paths::check( 3 ); }, 400 );
		same( true, Opensheaf_Paths::below( 'ocfl/x', 'ocfl' ) );
		same( true, Opensheaf_Paths::below( 'ocfl', 'ocfl' ) );
		same( false, Opensheaf_Paths::below( 'ocflx/y', 'ocfl' ) );
		same( 'a/b', Opensheaf_Paths::parent( 'a/b/c' ) );
		same( '', Opensheaf_Paths::parent( 'a' ) );
	}
);

// ----------------------------------------------------------------------
// The store.

test(
	'an operation writes, replaces and removes',
	function () {
		$s = store();
		same( 0, $s->revision() );
		$r = put( $s, array( 'opensheaf.json' => '{"storageRoot":"ocfl/"}', 'ocfl/0=ocfl_1.1' => "ocfl_1.1\n", 'old.txt' => 'x' ) );
		same( 1, $r['revision'] );
		same( 1, $s->revision() );
		same( 'ocfl', $s->storage_root() );
		put( $s, array( 'opensheaf.json' => '{"storageRoot":"ocfl/","v":2}' ), array( 'old.txt' ) );
		same(
			array( 'ocfl/0=ocfl_1.1' => "ocfl_1.1\n", 'opensheaf.json' => '{"storageRoot":"ocfl/","v":2}' ),
			contents( $s )
		);
		$list = $s->listing();
		same( hash( 'sha256', "ocfl_1.1\n" ), $list[0]['sha256'] );
		same( 9, $list[0]['size'] );
		same( false, is_dir( $s->root . '/journal.json' ) || file_exists( $s->root . '/journal.json' ), 'no journal left' );
		same( array( '.', '..' ), scandir( $s->root . '/staging' ), 'staging emptied' );
	}
);

test(
	'removing the last file of a folder removes the folder',
	function () {
		$s = store();
		put( $s, array( 'a/b/c.txt' => '1', 'a/d.txt' => '2' ) );
		put( $s, array( 'e.txt' => '3' ), array( 'a/b/c.txt' ) );
		same( false, is_dir( $s->archive_dir() . '/a/b' ) );
		same( true, is_dir( $s->archive_dir() . '/a' ) );
	}
);

test(
	'names the tools use, kept as they are',
	function () {
		$s     = store();
		$names = array( 'ocfl/0=ocfl_1.1', 'ocfl/ab/sheaf%3aabc/0=ocfl_object_1.1', 'x/.htaccess', 'x/run.php', 'x/Index.html', "x/caf\u{e9}" );
		if ( ! class_exists( 'Normalizer' ) ) {
			// Without intl, NFC cannot be checked: only ASCII names are written.
			fails( function () use ( $s ) { put( $s, array( "x/caf\u{e9}" => '1' ) ); }, 400, 'opensheaf_bad_path' );
			array_pop( $names );
		}
		$files = array();
		foreach ( $names as $k => $n ) {
			$files[ $n ] = "file $k";
		}
		put( $s, $files );
		$got = contents( $s );
		ksort( $files, SORT_STRING );
		same( $files, $got );
		// Names differing only in case: kept apart, or refused where the
		// file system folds case.
		if ( folds( $s->root ) ) {
			fails( function () use ( $s ) { put( $s, array( 'x/index.html' => 'other' ) ); }, 409, 'opensheaf_case' );
			fails( function () use ( $s ) { put( $s, array( 'X/a' => '1' ) ); }, 409, 'opensheaf_case' );
			fails( function () use ( $s ) { put( $s, array( 'y/a' => '1', 'y/A' => '2' ) ); }, 409 );
			same( $files, contents( $s ) );
		} else {
			put( $s, array( 'x/index.html' => 'other' ) );
			same( 'other', contents( $s )['x/index.html'] );
			same( 'file 4', contents( $s )['x/Index.html'] );
		}
	}
);

test(
	'a stale revision is refused, and nothing changes',
	function () {
		$s = store();
		put( $s, array( 'a' => '1' ) );
		$s->upload( 'opstale0001', array( array( 'path' => 'a', 'offset' => 0, 'data' => base64_encode( '2' ) ) ) );
		fails(
			function () use ( $s ) {
				$s->apply( array( 'id' => 'opstale0001', 'base' => 0, 'write' => array( array( 'path' => 'a', 'size' => 1, 'sha256' => hash( 'sha256', '2' ) ) ), 'order' => array( 'a' ) ) );
			},
			409,
			'opensheaf_conflict'
		);
		same( array( 'a' => '1' ), contents( $s ) );
	}
);

test(
	'staged bytes are checked against the operation',
	function () {
		$s = store();
		$s->upload( 'opcheck0001', array( array( 'path' => 'a', 'offset' => 0, 'data' => base64_encode( 'abc' ) ) ) );
		$op = array( 'id' => 'opcheck0001', 'base' => 0, 'order' => array( 'a' ) );
		fails( function () use ( $s, $op ) { $s->apply( $op + array( 'write' => array( array( 'path' => 'a', 'size' => 4, 'sha256' => hash( 'sha256', 'abc' ) ) ) ) ); }, 409, 'opensheaf_not_staged' );
		fails( function () use ( $s, $op ) { $s->apply( $op + array( 'write' => array( array( 'path' => 'a', 'size' => 3, 'sha256' => hash( 'sha256', 'abd' ) ) ) ) ); }, 409, 'opensheaf_not_staged' );
		fails( function () use ( $s, $op ) { $s->apply( array( 'order' => array() ) + $op + array( 'write' => array( array( 'path' => 'a', 'size' => 3, 'sha256' => hash( 'sha256', 'abc' ) ) ) ) ); }, 400 );
		same( array(), contents( $s ) );
	}
);

test(
	'uploads in pieces',
	function () {
		$s     = store();
		$bytes = random_bytes( 1000 );
		$s->upload( 'oppieces01', array( array( 'path' => 'big.pdf', 'offset' => 0, 'data' => base64_encode( substr( $bytes, 0, 400 ) ) ) ) );
		fails( function () use ( $s, $bytes ) { $s->upload( 'oppieces01', array( array( 'path' => 'big.pdf', 'offset' => 300, 'data' => base64_encode( 'x' ) ) ) ); }, 409, 'opensheaf_offset' );
		$sizes = $s->upload( 'oppieces01', array( array( 'path' => 'big.pdf', 'offset' => 400, 'data' => base64_encode( substr( $bytes, 400 ) ) ) ) );
		same( 1000, $sizes['big.pdf'] );
		$s->apply( array( 'id' => 'oppieces01', 'base' => 0, 'write' => array( array( 'path' => 'big.pdf', 'size' => 1000, 'sha256' => hash( 'sha256', $bytes ) ) ), 'order' => array( 'big.pdf' ) ) );
		same( $bytes, file_get_contents( $s->archive_dir() . '/big~2epdf' ) );
		fails( function () use ( $s ) { $s->upload( 'oppieces01', array( array( 'path' => 'x', 'offset' => 0, 'data' => '' ) ) ); }, 409, 'opensheaf_applied' );
	}
);

test(
	'unsafe uploads and operations are refused',
	function () {
		$s = store();
		foreach ( array( '../x', '/etc/passwd', 'a/../../x', "a\0b" ) as $p ) {
			fails( function () use ( $s, $p ) { $s->upload( 'opunsafe01', array( array( 'path' => $p, 'offset' => 0, 'data' => '' ) ) ); }, 400 );
		}
		fails( function () use ( $s ) { $s->upload( '../../x', array() ); }, 400 );
		fails( function () use ( $s ) { $s->upload( 'opunsafe01', array( array( 'path' => 'a', 'offset' => 0, 'data' => '!!' ) ) ); }, 400 );
		put( $s, array( 'f' => '1' ) );
		// A file where a folder is needed, and a folder where a file is.
		fails( function () use ( $s ) { put( $s, array( 'f/g' => '2' ) ); }, 409 );
		put( $s, array( 'd/e' => '3' ) );
		fails( function () use ( $s ) { put( $s, array( 'd' => '4' ) ); }, 409 );
		fails( function () use ( $s ) { put( $s, array( 'x' => '1', 'x/y' => '2' ) ); } );
		fails( function () use ( $s ) { put( $s, array( 'z' => '1' ), array( 'd' ) ); }, 400 );
		fails( function () use ( $s ) { put( $s, array( 'z' => '1' ), array(), array( 'z' => array( 'content-security-policy' => 'none' ) ) ); }, 400 );
		fails( function () use ( $s ) { put( $s, array( 'z' => '1' ), array(), array( 'z' => array( 'link' => "a\r\nSet-Cookie: x" ) ) ); }, 400 );
		same( array( 'd/e' => '3', 'f' => '1' ), contents( $s ) );
	}
);

test(
	'symbolic links are never followed',
	function () {
		$s       = store();
		$outside = tmpdir();
		file_put_contents( $outside . '/secret', 'secret' );
		symlink( $outside, $s->archive_dir() . '/l' );
		same( null, $s->file( 'l/secret' ) );
		same( array(), $s->listing() );
		fails( function () use ( $s ) { put( $s, array( 'l/x' => '1' ) ); }, 404, 'opensheaf_link' );
		same( false, file_exists( $outside . '/x' ) );
	}
);

test(
	'a new folder comes in one rename; files of existing folders one by one',
	function () {
		$s = store();
		put( $s, array( 'ocfl/o/inventory.json' => 'i1', 'ocfl/o/v1/content/a' => 'a' ) );
		$op = 'opmoves001';
		$files = array(
			'ocfl/o/v2/content/b'                         => 'b',
			'ocfl/o/v2/inventory.json'                    => 'i2',
			'ocfl/o/extensions/opensheaf-witnesses/v2.sig' => 's',
			'ocfl/o/inventory.json'                       => 'i2',
			'opensheaf.json'                              => '{}',
		);
		$pieces = array();
		$write  = array();
		foreach ( $files as $p => $b ) {
			$pieces[] = array( 'path' => $p, 'offset' => 0, 'data' => base64_encode( $b ) );
			$write[]  = array( 'path' => $p, 'size' => strlen( $b ), 'sha256' => hash( 'sha256', $b ) );
		}
		$s->upload( $op, $pieces );
		$p = plan_of( $s, array( 'id' => $op, 'base' => 1, 'write' => $write, 'order' => array_keys( $files ) ) );
		same( array( 'ocfl/o/v2', 'ocfl/o/extensions', 'ocfl/o/inventory.json', 'opensheaf.json' ), $p['moves'] );
		// Not next to one another in the order: one by one.
		$order = array( 'ocfl/o/v2/content/b', 'opensheaf.json', 'ocfl/o/v2/inventory.json', 'ocfl/o/extensions/opensheaf-witnesses/v2.sig', 'ocfl/o/inventory.json' );
		$p     = plan_of( $s, array( 'id' => $op, 'base' => 1, 'write' => $write, 'order' => $order ) );
		same( 'ocfl/o/v2/content/b', $p['moves'][0] );
		same( 5, count( $p['moves'] ) );
	}
);

test(
	'an operation stopped half way is finished by the next request',
	function () {
		$s = store();
		put( $s, array( 'ocfl/o/inventory.json' => 'i1', 'opensheaf.json' => 'd1', 'gone.txt' => 'g' ) );
		$files = array( 'ocfl/o/v2/content/b' => 'b', 'ocfl/o/inventory.json' => 'i2', 'opensheaf.json' => 'd2' );
		$op    = 'ophalfway1';
		$pieces = array();
		$write  = array();
		foreach ( $files as $p => $b ) {
			$pieces[] = array( 'path' => $p, 'offset' => 0, 'data' => base64_encode( $b ) );
			$write[]  = array( 'path' => $p, 'size' => strlen( $b ), 'sha256' => hash( 'sha256', $b ) );
		}
		$s->upload( $op, $pieces );
		$p = plan_of( $s, array( 'id' => $op, 'base' => 1, 'write' => $write, 'order' => array_keys( $files ), 'remove' => array( 'gone.txt' ) ) );
		file_put_contents( $s->root . '/journal.json', json_encode( $p ) );
		// The first move made, then PHP stopped.
		rename( $s->root . '/applying/' . $op . '/ocfl/o/v2', $s->archive_dir() . '/ocfl/o/v2' );
		same( 'd1', file_get_contents( $s->archive_dir() . '/opensheaf~2ejson' ) );
		same( true, $s->recover() );
		same( array( 'ocfl/o/inventory.json' => 'i2', 'ocfl/o/v2/content/b' => 'b', 'opensheaf.json' => 'd2' ), contents( $s ) );
		same( 2, $s->revision() );
		same( false, $s->recover() );
		// A late upload for the operation is refused.
		fails( function () use ( $s, $op ) { $s->upload( $op, array() ); }, 409, 'opensheaf_applied' );
	}
);

test(
	'two operations on one revision: the second is refused',
	function () {
		$s = store();
		foreach ( array( 'opfirst001', 'opsecond01' ) as $k => $op ) {
			$s->upload( $op, array( array( 'path' => 'a', 'offset' => 0, 'data' => base64_encode( "v$k" ) ) ) );
		}
		$w = function ( $k ) { return array( array( 'path' => 'a', 'size' => 2, 'sha256' => hash( 'sha256', "v$k" ) ) ); };
		$s->apply( array( 'id' => 'opfirst001', 'base' => 0, 'write' => $w( 0 ), 'order' => array( 'a' ) ) );
		fails( function () use ( $s, $w ) { $s->apply( array( 'id' => 'opsecond01', 'base' => 0, 'write' => $w( 1 ), 'order' => array( 'a' ) ) ); }, 409, 'opensheaf_conflict' );
		same( array( 'a' => 'v0' ), contents( $s ) );
	}
);

test(
	'the lock keeps a second writer out',
	function () {
		$s = store();
		$h = fopen( $s->root . '/lock', 'c' );
		flock( $h, LOCK_EX );
		$other = new Opensheaf_Store( $s->root, 0 );
		fails( function () use ( $other ) { $other->apply( array( 'id' => 'oplocked01' ) ); }, 503, 'opensheaf_busy' );
		fails( function () use ( $other ) { $other->upload( 'oplocked01', array() ); }, 503, 'opensheaf_busy' );
		fails( function () use ( $other ) { $other->discard( 'oplocked01' ); }, 503, 'opensheaf_busy' );
		flock( $h, LOCK_UN );
	}
);

// ----------------------------------------------------------------------
// The handler.

function handler() {
	$s = store();
	put(
		$s,
		array(
			'opensheaf.json'           => '{"storageRoot":"ocfl/"}',
			'ocfl/o/v1/content/x.html' => '<script>alert(1)</script>',
			'ocfl/o/v1/content/run.php' => '<?php echo 1;',
			'ocfl/o/sheaf%3aab/f.pdf'  => '%PDF-1.7 0123456789',
			'papers/p/index.html'      => '<h1>p</h1>',
			'papers/p/x.bin'           => 'bytes',
		),
		array(),
		array( 'papers/p/index.html' => array( 'link' => '<https://e.org/a>; rel="cite-as"' ), 'ocfl/o/v1/content/x.html' => array( 'immutable' => true ) )
	);
	return array( $s, new Opensheaf_Handler( $s, '/blog/archive' ) );
}

test(
	'the handler serves bytes with its own headers',
	function () {
		list( $s, $h ) = handler();
		same( null, $h->respond( 'GET', '/blog/other' ) );
		same( null, $h->respond( 'GET', '/blog/archiveX/opensheaf.json' ) );

		$a = $h->respond( 'GET', '/blog/archive/opensheaf.json' );
		same( 200, $a['status'] );
		same( 'application/json', $a['headers']['Content-Type'] );
		same( 'sandbox allow-scripts', $a['headers']['Content-Security-Policy'] );
		same( '*', $a['headers']['Access-Control-Allow-Origin'] );
		same( 'nosniff', $a['headers']['X-Content-Type-Options'] );
		same( 'public, max-age=60', $a['headers']['Cache-Control'] );

		$a = $h->respond( 'GET', '/blog/archive/ocfl/o/v1/content/x.html' );
		same( 'sandbox', $a['headers']['Content-Security-Policy'] );
		same( 'text/html; charset=utf-8', $a['headers']['Content-Type'] );
		same( 'public, max-age=31536000, immutable', $a['headers']['Cache-Control'] );

		$a = $h->respond( 'GET', '/blog/archive/ocfl/o/v1/content/run.php' );
		same( 'application/octet-stream', $a['headers']['Content-Type'] );
		same( '<?php echo 1;', file_get_contents( $a['file'] ) );

		// A name with % is asked for with %25.
		$a = $h->respond( 'GET', '/blog/archive/ocfl/o/sheaf%253aab/f.pdf' );
		same( 200, $a['status'] );
		same( 'application/pdf', $a['headers']['Content-Type'] );
		same( 404, $h->respond( 'GET', '/blog/archive/ocfl/o/sheaf%3aab/f.pdf' )['status'] );

		$a = $h->respond( 'GET', '/blog/archive/papers/p/' );
		same( 200, $a['status'] );
		same( 'sandbox allow-scripts', $a['headers']['Content-Security-Policy'] );
		same( '<https://e.org/a>; rel="cite-as"', $a['headers']['Link'] );

		same( 301, $h->respond( 'GET', '/blog/archive/papers/p?x=1' )['status'] );
		same( '/blog/archive/papers/p/?x=1', $h->respond( 'GET', '/blog/archive/papers/p?x=1' )['headers']['Location'] );
		same( '/blog/archive/', $h->respond( 'GET', '/blog/archive' )['headers']['Location'] );
		same( 404, $h->respond( 'GET', '/blog/archive/' )['status'] );
		same( 404, $h->respond( 'GET', '/blog/archive/papers/p/x.bin/' )['status'] );
		same( 'application/octet-stream', $h->respond( 'GET', '/blog/archive/papers/p/x.bin' )['headers']['Content-Type'] );
	}
);

test(
	'the handler refuses what is not a file of the archive',
	function () {
		list( $s, $h ) = handler();
		foreach ( array( '/blog/archive/../wp-config.php', '/blog/archive/%2e%2e/x', '/blog/archive/a%2fb', '/blog/archive/a%5cb', '/blog/archive/missing', '/blog/archive/ocfl//o' ) as $uri ) {
			same( 404, $h->respond( 'GET', $uri )['status'], $uri );
		}
		same( 405, $h->respond( 'POST', '/blog/archive/opensheaf.json' )['status'] );
		same( 204, $h->respond( 'OPTIONS', '/blog/archive/opensheaf.json' )['status'] );
	}
);

test(
	'HEAD, ranges and conditional requests',
	function () {
		list( $s, $h ) = handler();
		$u = '/blog/archive/ocfl/o/sheaf%253aab/f.pdf';
		$a = $h->respond( 'HEAD', $u );
		same( null, $a['file'] );
		same( '19', $a['headers']['Content-Length'] );

		$a = $h->respond( 'GET', $u, array( 'range' => 'bytes=2-5' ) );
		same( 206, $a['status'] );
		same( 'bytes 2-5/19', $a['headers']['Content-Range'] );
		same( array( 2, 4 ), array( $a['from'], $a['length'] ) );

		same( array( 14, 18 ), Opensheaf_Handler::range( 'bytes=-5', 19 ) );
		same( array( 10, 18 ), Opensheaf_Handler::range( 'bytes=10-', 19 ) );
		same( array( 10, 18 ), Opensheaf_Handler::range( 'bytes=10-99', 19 ) );
		same( false, Opensheaf_Handler::range( 'bytes=19-', 19 ) );
		same( false, Opensheaf_Handler::range( 'bytes=5-2', 19 ) );
		same( null, Opensheaf_Handler::range( 'bytes=0-1,4-5', 19 ) );
		same( null, Opensheaf_Handler::range( 'items=0-1', 19 ) );
		same( 416, $h->respond( 'GET', $u, array( 'range' => 'bytes=50-' ) )['status'] );

		$etag = $h->respond( 'GET', $u )['headers']['ETag'];
		same( 304, $h->respond( 'GET', $u, array( 'if-none-match' => 'W/' . $etag ) )['status'] );
		same( 200, $h->respond( 'GET', $u, array( 'if-none-match' => '"other"' ) )['status'] );
		same( 200, $h->respond( 'GET', $u, array( 'range' => 'bytes=0-1', 'if-range' => '"other"' ) )['status'] );
		same( 206, $h->respond( 'GET', $u, array( 'range' => 'bytes=0-1', 'if-range' => $etag ) )['status'] );
	}
);

test(
	'without a discovery document, every file is sandboxed whole',
	function () {
		$s = store();
		put( $s, array( 'p/index.html' => 'x' ) );
		$h = new Opensheaf_Handler( $s, '/' );
		same( 'sandbox', $h->respond( 'GET', '/p/' )['headers']['Content-Security-Policy'] );
		same( null, $h->respond( 'GET', 'p/' ) );
	}
);

test(
	'content types',
	function () {
		same( 'text/plain; charset=utf-8', Opensheaf_Handler::type( 'ocfl/o/inventory.json.sha512' ) );
		same( 'application/octet-stream', Opensheaf_Handler::type( 'ocfl/0=ocfl_1.1' ) );
		same( 'application/octet-stream', Opensheaf_Handler::type( '.htaccess' ) );
		same( 'application/octet-stream', Opensheaf_Handler::type( 'x/.json' ) );
		same( 'application/json', Opensheaf_Handler::type( 'x/a.JSON' ) );
		same( 'image/svg+xml', Opensheaf_Handler::type( 'fig.svg' ) );
	}
);

// ----------------------------------------------------------------------
// Found by the audit of 2026-12-11.

/** Stage files for an operation; its `write` list returned. */
function stage( $s, $op, $files ) {
	$pieces = array();
	$write  = array();
	foreach ( $files as $path => $bytes ) {
		$pieces[] = array( 'path' => (string) $path, 'offset' => 0, 'data' => base64_encode( $bytes ) );
		$write[]  = array( 'path' => (string) $path, 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ) );
	}
	$s->upload( $op, $pieces );
	return $write;
}

test(
	'an operation that fails half way is never left half applied by a discard',
	function () {
		$s = store();
		put( $s, array( 'o/inventory.json' => 'inv-v1', 'p/x' => 'x1' ) );
		$op    = 'opfailing01';
		$files = array( 'o/v2/a' => 'a2', 'o/inventory.json' => 'inv-v2', 'p/x' => 'x2' );
		$write = stage( $s, $op, $files );
		chmod( $s->archive_dir() . '/p', 0555 );
		fails( function () use ( $s, $op, $write, $files ) { $s->apply( array( 'id' => $op, 'base' => 1, 'write' => $write, 'order' => array_keys( $files ) ) ); }, 500 );
		same( true, file_exists( $s->root . '/journal.json' ), 'journal left' );
		// The Manager discards after a failed apply: the operation is
		// finished first, or the discard fails; it is never cut short.
		fails( function () use ( $s, $op ) { $s->discard( $op ); }, 500 );
		fails( function () use ( $s, $op ) { $s->upload( $op, array( array( 'path' => 'p/x', 'offset' => 0, 'data' => base64_encode( 'BAD!' ) ) ) ); }, 500 );
		chmod( $s->archive_dir() . '/p', 0755 );
		$s->discard( $op );
		same( false, file_exists( $s->root . '/journal.json' ), 'journal gone' );
		same( array( 'o/inventory.json' => 'inv-v2', 'o/v2/a' => 'a2', 'p/x' => 'x2' ), contents( $s ) );
		same( 2, $s->revision() );
		foreach ( $s->listing() as $f ) {
			same( hash( 'sha256', $files[ $f['path'] ] ), $f['sha256'], $f['path'] );
		}
	}
);

test(
	'a move found made is checked; files lost leave the journal',
	function () {
		$s     = store();
		$op    = 'oplost0001';
		$files = array( 'n/a' => 'a', 'n/b' => 'b' );
		$write = stage( $s, $op, $files );
		$p     = plan_of( $s, array( 'id' => $op, 'base' => 0, 'write' => $write, 'order' => array_keys( $files ) ) );
		file_put_contents( $s->root . '/journal.json', json_encode( $p ) );
		// The staged files gone, and nothing in the archive.
		rename( $s->root . '/applying/' . $op, $s->root . '/lost' );
		fails( function () use ( $s ) { $s->recover(); }, 500, 'opensheaf_journal' );
		same( 0, $s->revision() );
		same( $op, $s->stuck()['id'] );
	}
);

test(
	'files staged but not in the operation are refused',
	function () {
		$s     = store();
		$op    = 'opunlisted1';
		$write = stage( $s, $op, array( 'o/v2/b' => 'b', 'o/v2/unlisted.html' => '<script>x</script>' ) );
		$one   = array( $write[0] );
		fails( function () use ( $s, $op, $one ) { $s->apply( array( 'id' => $op, 'base' => 0, 'write' => $one, 'order' => array( 'o/v2/b' ) ) ); }, 409, 'opensheaf_not_staged' );
		same( array(), contents( $s ) );
		// Refused, the files are staged again, and the whole operation goes.
		$s->apply( array( 'id' => $op, 'base' => 0, 'write' => $write, 'order' => array( 'o/v2/b', 'o/v2/unlisted.html' ) ) );
		same( 2, count( contents( $s ) ) );
	}
);

test(
	'names one operation gives that the file system holds as one are refused',
	function () {
		$s = store();
		if ( ! folds( $s->root ) ) {
			put( $s, array( 'y/a' => '1', 'Y/b' => '2' ) );
			same( array( 'Y/b' => '2', 'y/a' => '1' ), contents( $s ) );
			return;
		}
		put( $s, array( 'z0' => '0' ) );
		foreach ( array(
			array( 'x/a' => '1', 'X/b' => '2' ),
			array( 'y/a' => '1', 'z1' => '1', 'y/c' => '1', 'Y/b' => '2' ),
		) as $files ) {
			fails( function () use ( $s, $files ) { put( $s, $files ); }, 409, 'opensheaf_case' );
			same( false, file_exists( $s->root . '/journal.json' ), 'no journal' );
		}
		same( array( 'z0' => '0' ), contents( $s ) );
		same( 1, $s->revision() );
	}
);

test(
	'a late upload cannot change bytes once checked',
	function () {
		$s     = store();
		$op    = 'oplateup01';
		$write = stage( $s, $op, array( 'a.txt' => 'new1' ) );
		$p     = plan_of( $s, array( 'id' => $op, 'base' => 0, 'write' => $write, 'order' => array( 'a.txt' ) ) );
		file_put_contents( $s->root . '/journal.json', json_encode( $p ) );
		// The upload finishes the operation before it looks at its staging.
		fails( function () use ( $s, $op ) { $s->upload( $op, array( array( 'path' => 'a.txt', 'offset' => 0, 'data' => base64_encode( 'BAD!' ) ) ) ); }, 409, 'opensheaf_applied' );
		same( array( 'a.txt' => 'new1' ), contents( $s ) );
	}
);

test(
	'a path holding staging/OP is written where it says',
	function () {
		$s = store();
		put( $s, array( 'd/staging/OP/y.txt' => 'y' ) );
		// The folder exists: the file is moved alone.
		put( $s, array( 'd/staging/OP/x.txt' => 'x' ) );
		same( array( 'd/staging/OP/x.txt' => 'x', 'd/staging/OP/y.txt' => 'y' ), contents( $s ) );
	}
);

test(
	'limits on uploads; a piece sent again is taken as done',
	function () {
		$s  = new Opensheaf_Store( tmpdir(), 1, array( 'max_piece' => 6, 'max_op_bytes' => 10, 'max_op_files' => 2, 'max_staged_ops' => 2, 'min_free' => 0 ) );
		$s->ensure();
		$pc = function ( $path, $offset, $bytes ) { return array( 'path' => $path, 'offset' => $offset, 'data' => base64_encode( $bytes ) ); };
		fails( function () use ( $s, $pc ) { $s->upload( 'oplimits01', array( $pc( 'a', 0, '1234567' ) ) ); }, 413 );
		$s->upload( 'oplimits01', array( $pc( 'a', 0, '123456' ) ) );
		$s->upload( 'oplimits01', array( $pc( 'a', 6, '78' ) ) );
		same( array( 'a' => 8 ), $s->upload( 'oplimits01', array( $pc( 'a', 6, '78' ) ) ), 'again' );
		fails( function () use ( $s, $pc ) { $s->upload( 'oplimits01', array( $pc( 'a', 6, '79' ) ) ); }, 409, 'opensheaf_offset' );
		fails( function () use ( $s, $pc ) { $s->upload( 'oplimits01', array( $pc( 'b', 0, '123' ) ) ); }, 507, 'opensheaf_quota' );
		$s->upload( 'oplimits01', array( $pc( 'b', 0, '12' ) ) );
		fails( function () use ( $s, $pc ) { $s->upload( 'oplimits01', array( $pc( 'c', 0, '' ) ) ); }, 507, 'opensheaf_quota' );
		$s->upload( 'oplimits02', array( $pc( 'a', 0, '1' ) ) );
		fails( function () use ( $s, $pc ) { $s->upload( 'oplimits03', array( $pc( 'a', 0, '1' ) ) ); }, 507, 'opensheaf_quota' );
		$s->discard( 'oplimits02' );
		$s->upload( 'oplimits03', array( $pc( 'a', 0, '1' ) ) );
	}
);

test(
	'a digest is not reused for a file put in place of another of the same size and time',
	function () {
		$s = store();
		put( $s, array( 'a' => 'xx' ) );
		$s->listing();
		$full = $s->archive_dir() . '/a';
		$t    = filemtime( $full );
		file_put_contents( $full . '.new', 'yy' );
		touch( $full . '.new', $t );
		rename( $full . '.new', $full );
		same( hash( 'sha256', 'yy' ), $s->listing()[0]['sha256'] );
	}
);

test(
	'served under its own name only',
	function () {
		list( $s, $h ) = handler();
		same( 200, $h->respond( 'GET', '/blog/archive/ocfl/o/v1/content/x.html' )['status'] );
		same( 404, $h->respond( 'GET', '/blog/archive/OCFL/o/v1/content/x.html' )['status'] );
		same( 404, $h->respond( 'GET', '/blog/archive/papers/P/index.html' )['status'] );
	}
);

// ----------------------------------------------------------------------
// Found by the second audit of 2026-12-11.

test(
	'a name of digits only, at the top',
	function () {
		$s = store();
		put( $s, array( '2024' => 'y', '0' => 'z', 'a/7' => 'x' ) );
		same( array( '0' => 'z', '2024' => 'y', 'a/7' => 'x' ), contents( $s ) );
		put( $s, array( '2025' => 'w' ), array( '2024' ) );
		same( array( '0', '2025', 'a/7' ), array_map( function ( $f ) { return $f['path']; }, $s->listing() ) );
	}
);

test(
	'the listing in byte order of the paths, with the revision it was taken at',
	function () {
		$s = store();
		put( $s, array( 'a/b' => '1', 'a.txt' => '2', 'a-c' => '3' ) );
		same( array( 'a-c', 'a.txt', 'a/b' ), array_map( function ( $f ) { return $f['path']; }, $s->listing() ) );
		same( 1, $s->listed_revision );
		// During an operation (its journal written), a listing is refused.
		file_put_contents( $s->root . '/journal.json', '{}' );
		fails( function () use ( $s ) { $s->listing(); }, 503, 'opensheaf_busy' );
		unlink( $s->root . '/journal.json' );
	}
);

test(
	'two versions of a file written in one second have two ETags',
	function () {
		$s = store();
		put( $s, array( 'p/index.html' => 'AAAA' ) );
		$h  = new Opensheaf_Handler( $s, '/' );
		$e1 = $h->respond( 'GET', '/p/index.html' )['headers']['ETag'];
		put( $s, array( 'p/index.html' => 'BBBB' ) );
		$e2 = $h->respond( 'GET', '/p/index.html' )['headers']['ETag'];
		same( true, $e1 !== $e2, 'ETags differ' );
		same( 200, $h->respond( 'GET', '/p/index.html', array( 'if-none-match' => $e1 ) )['status'] );
		same( 200, $h->respond( 'GET', '/p/index.html', array( 'range' => 'bytes=2-', 'if-range' => $e1 ) )['status'] );
		$a = $h->respond( 'GET', '/p/index.html' );
		same( 'BBBB', stream_get_contents( $a['handle'] ) );
	}
);

test(
	'an applied operation says at which revision; a request sent again whole is taken as done',
	function () {
		$s      = store();
		$pieces = array(
			array( 'path' => 'a', 'offset' => 0, 'data' => base64_encode( '1234' ) ),
			array( 'path' => 'a', 'offset' => 4, 'data' => base64_encode( '5678' ) ),
		);
		$s->upload( 'opagain001', $pieces );
		same( array( 'a' => 8 ), $s->upload( 'opagain001', $pieces ), 'again' );
		$op = array( 'id' => 'opagain001', 'base' => 0, 'write' => array( array( 'path' => 'a', 'size' => 8, 'sha256' => hash( 'sha256', '12345678' ) ) ), 'order' => array( 'a' ) );
		$s->apply( $op );
		$e = fails( function () use ( $s, $op ) { $s->apply( $op ); }, 409, 'opensheaf_applied' );
		same( array( 'revision' => 1 ), $e->data );
	}
);

test(
	'paths too long or too deep; folders count against the quota',
	function () {
		$s  = new Opensheaf_Store( tmpdir(), 1, array( 'max_op_files' => 5, 'min_free' => 0 ) );
		$s->ensure();
		$pc = function ( $path ) { return array( 'path' => $path, 'offset' => 0, 'data' => base64_encode( 'x' ) ); };
		fails( function () use ( $s, $pc ) { $s->upload( 'opdeep0001', array( $pc( str_repeat( 'd/', 32 ) . 'f' ) ) ); }, 400, 'opensheaf_bad_path' );
		fails( function () use ( $s, $pc ) { $s->upload( 'opdeep0001', array( $pc( str_repeat( 'n', 1025 ) ) ) ); }, 400, 'opensheaf_bad_path' );
		$s->upload( 'opdeep0001', array( $pc( 'a/b/f' ) ) );
		fails( function () use ( $s, $pc ) { $s->upload( 'opdeep0001', array( $pc( 'c/d/e/f' ) ) ); }, 507, 'opensheaf_quota' );
	}
);

test(
	'an idle staged operation makes way for a new one',
	function () {
		$s  = new Opensheaf_Store( tmpdir(), 1, array( 'max_staged_ops' => 2, 'min_free' => 0 ) );
		$s->ensure();
		$pc = array( array( 'path' => 'a', 'offset' => 0, 'data' => base64_encode( 'x' ) ) );
		$s->upload( 'opidle0001', $pc );
		$s->upload( 'opidle0002', $pc );
		fails( function () use ( $s, $pc ) { $s->upload( 'opidle0003', $pc ); }, 507, 'opensheaf_quota' );
		touch( $s->root . '/staging/opidle0001', time() - Opensheaf_Store::IDLE - 1 );
		$s->upload( 'opidle0003', $pc );
		same( false, is_dir( $s->root . '/staging/opidle0001' ), 'the idle one went' );
		same( true, is_dir( $s->root . '/staging/opidle0002' ) );
	}
);

test(
	'an operation that cannot be finished is not tried again by every reader',
	function () {
		$s = store();
		file_put_contents( $s->root . '/journal.json', 'not json' );
		fails( function () use ( $s ) { $s->recover(); }, 500, 'opensheaf_journal' );
		same( true, file_exists( $s->root . '/journal-failed.json' ) );
		// Within the back-off, a reader is answered at once, without the lock.
		$h = fopen( $s->root . '/lock', 'c' );
		flock( $h, LOCK_EX );
		$t = microtime( true );
		fails( function () use ( $s ) { $s->recover(); }, 500, 'opensheaf_journal' );
		same( true, microtime( true ) - $t < 0.5, 'no wait for the lock' );
		flock( $h, LOCK_UN );
		unlink( $s->root . '/journal.json' );
		same( false, $s->recover() );
	}
);

// ----------------------------------------------------------------------
// Decided in opensheaf.github.io#83: names on the disk that never run.

test(
	'names on the disk have no dot, so that no server runs them',
	function () {
		$s = store();
		put( $s, array( 'x/run.php' => '<?php echo 1;', 'x/.htaccess' => 'SetHandler php', 'a~b.c/d..e' => '1', 'ocfl/0=ocfl_1.1' => 'ocfl' ) );
		$disk = array();
		$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $s->archive_dir(), FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $f ) {
			$disk[] = substr( $f->getPathname(), strlen( $s->archive_dir() ) + 1 );
			same( false, strpos( $f->getFilename(), '.' ), 'no dot in ' . $f->getFilename() );
		}
		sort( $disk );
		same( array( 'a~7eb~2ec', 'a~7eb~2ec/d~2e~2ee', 'ocfl', 'ocfl/0=ocfl_1~2e1', 'x', 'x/run~2ephp', 'x/~2ehtaccess' ), $disk );
		same( array( 'a~b.c/d..e', 'ocfl/0=ocfl_1.1', 'x/.htaccess', 'x/run.php' ), array_map( function ( $f ) { return $f['path']; }, $s->listing() ) );
		// A file the plugin did not write, with a dot in its name, is not
		// part of the archive, and is not served.
		file_put_contents( $s->archive_dir() . '/x/evil.php', 'x' );
		file_put_contents( $s->archive_dir() . '/x/run~2ephp~zz', 'x' );
		same( 4, count( $s->listing() ) );
		$h = new Opensheaf_Handler( $s, '/' );
		same( 404, $h->respond( 'GET', '/x/evil.php' )['status'] );
		same( 404, $h->respond( 'GET', '/x/run~2ephp' )['status'] );
		same( 200, $h->respond( 'GET', '/x/run.php' )['status'] );
		foreach ( array( 'a', '.', '~', '~2e', 'a.b~c', '...' ) as $n ) {
			same( $n, Opensheaf_Paths::decode( Opensheaf_Paths::encode( $n ) ) );
		}
		// A segment too long once encoded is refused before it is staged.
		fails( function () use ( $s ) { $s->upload( 'oplong0001', array( array( 'path' => str_repeat( '.a', 100 ), 'offset' => 0, 'data' => '' ) ) ); }, 400, 'opensheaf_bad_path' );
	}
);

echo "{$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit( $GLOBALS['failed'] ? 1 : 0 );
