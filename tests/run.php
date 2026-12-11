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
		$pieces[] = array( 'path' => $path, 'offset' => 0, 'data' => base64_encode( $bytes ) );
		$write[]  = array( 'path' => $path, 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ) );
	}
	$s->upload( $op, $pieces );
	return $s->apply(
		array(
			'id'      => $op,
			'base'    => $s->revision(),
			'write'   => $write,
			'order'   => null === $order ? array_keys( $files ) : $order,
			'remove'  => $remove,
			'headers' => $headers,
		)
	);
}

function contents( $s ) {
	$out = array();
	foreach ( $s->listing() as $f ) {
		$out[ $f['path'] ] = file_get_contents( $s->archive_dir() . '/' . $f['path'] );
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
		if ( $s->folds_case() ) {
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
		same( $bytes, file_get_contents( $s->archive_dir() . '/big.pdf' ) );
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
		$moves = null;
		$plan  = new ReflectionMethod( 'Opensheaf_Store', 'plan' );
		if ( PHP_VERSION_ID < 80100 ) {
			$plan->setAccessible( true );
		}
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
		$p = $plan->invoke( $s, array( 'id' => $op, 'base' => 1, 'write' => $write, 'order' => array_keys( $files ) ) );
		same(
			array(
				array( 'staging/OP/ocfl/o/v2', 'archive/ocfl/o/v2' ),
				array( 'staging/OP/ocfl/o/extensions', 'archive/ocfl/o/extensions' ),
				array( 'staging/OP/ocfl/o/inventory.json', 'archive/ocfl/o/inventory.json' ),
				array( 'staging/OP/opensheaf.json', 'archive/opensheaf.json' ),
			),
			$p['moves']
		);
		// Not next to one another in the order: one by one.
		$order = array( 'ocfl/o/v2/content/b', 'opensheaf.json', 'ocfl/o/v2/inventory.json', 'ocfl/o/extensions/opensheaf-witnesses/v2.sig', 'ocfl/o/inventory.json' );
		$p     = $plan->invoke( $s, array( 'id' => $op, 'base' => 1, 'write' => $write, 'order' => $order ) );
		same( array( 'staging/OP/ocfl/o/v2/content/b', 'archive/ocfl/o/v2/content/b' ), $p['moves'][0] );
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
		$plan = new ReflectionMethod( 'Opensheaf_Store', 'plan' );
		if ( PHP_VERSION_ID < 80100 ) {
			$plan->setAccessible( true );
		}
		$p = $plan->invoke( $s, array( 'id' => $op, 'base' => 1, 'write' => $write, 'order' => array_keys( $files ), 'remove' => array( 'gone.txt' ) ) );
		file_put_contents( $s->root . '/journal.json', json_encode( $p ) );
		// The first move made, then PHP stopped.
		rename( $s->root . '/staging/' . $op . '/ocfl/o/v2', $s->archive_dir() . '/ocfl/o/v2' );
		same( 'd1', file_get_contents( $s->archive_dir() . '/opensheaf.json' ) );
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
		fails( function () use ( $other ) { $other->apply( array() ); }, 503, 'opensheaf_busy' );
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

echo "{$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit( $GLOBALS['failed'] ? 1 : 0 );
