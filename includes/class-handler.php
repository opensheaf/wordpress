<?php
/**
 * Serving the archive (drafts/wordpress.md, sections 4.4 and 4.5): the
 * stored bytes, never interpreted, with the plugin's own headers.
 *
 * `respond()` computes the answer to a request (status, headers, and the
 * file and range to send) without sending anything, so that the tests run
 * without WordPress; `send()` sends it.
 */

defined( 'OPENSHEAF_TESTING' ) || defined( 'ABSPATH' ) || exit;

class Opensheaf_Handler {

	/** Content types by extension, never sniffed. */
	const TYPES = array(
		'json'   => 'application/json',
		'jsonld' => 'application/ld+json',
		'sha512' => 'text/plain; charset=utf-8',
		'sha256' => 'text/plain; charset=utf-8',
		'md5'    => 'text/plain; charset=utf-8',
		'txt'    => 'text/plain; charset=utf-8',
		'md'     => 'text/plain; charset=utf-8',
		'tex'    => 'text/plain; charset=utf-8',
		'bib'    => 'text/plain; charset=utf-8',
		'yaml'   => 'text/plain; charset=utf-8',
		'yml'    => 'text/plain; charset=utf-8',
		'html'   => 'text/html; charset=utf-8',
		'htm'    => 'text/html; charset=utf-8',
		'css'    => 'text/css; charset=utf-8',
		'js'     => 'text/javascript; charset=utf-8',
		'mjs'    => 'text/javascript; charset=utf-8',
		'xml'    => 'application/xml',
		'atom'   => 'application/atom+xml',
		'svg'    => 'image/svg+xml',
		'png'    => 'image/png',
		'jpg'    => 'image/jpeg',
		'jpeg'   => 'image/jpeg',
		'gif'    => 'image/gif',
		'webp'   => 'image/webp',
		'ico'    => 'image/vnd.microsoft.icon',
		'pdf'    => 'application/pdf',
		'zip'    => 'application/zip',
		'gz'     => 'application/gzip',
		'tar'    => 'application/x-tar',
		'woff'   => 'font/woff',
		'woff2'  => 'font/woff2',
	);

	/** @var Opensheaf_Store */
	private $store;

	/** @var string The path of the archive's URL, with a slash at both ends. */
	private $prefix;

	public function __construct( Opensheaf_Store $store, $prefix ) {
		$this->store  = $store;
		$this->prefix = '/' . trim( $prefix, '/' ) . '/';
		if ( '//' === $this->prefix ) {
			$this->prefix = '/';
		}
	}

	public function prefix() {
		return $this->prefix;
	}

	/**
	 * The answer to a request, or null if the URL is not in the archive.
	 *
	 * @param string $method
	 * @param string $uri     The request URI, as sent (still encoded).
	 * @param array  $request Headers: range, if-none-match, if-range.
	 * @return array|null { status, headers, file, from, length }
	 */
	public function respond( $method, $uri, $request = array() ) {
		$q        = strpos( $uri, '?' );
		$raw      = false === $q ? $uri : substr( $uri, 0, $q );
		$query    = false === $q ? '' : substr( $uri, $q );
		$top      = rtrim( $this->prefix, '/' );
		if ( '' !== $top && $raw === $top ) {
			return $this->redirect( $this->prefix . $query );
		}
		if ( 0 !== strncmp( $raw, $this->prefix, strlen( $this->prefix ) ) ) {
			return null;
		}
		$rest = substr( $raw, strlen( $this->prefix ) );

		try {
			$this->store->recover();
		} catch ( Opensheaf_Error $e ) {
			return $this->error( 503, array( 'Retry-After' => '10' ) );
		}

		if ( 'OPTIONS' === $method ) {
			return array(
				'status'  => 204,
				'headers' => $this->cors() + array(
					'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
					'Access-Control-Allow-Headers' => 'Range, If-None-Match, If-Range',
					'Access-Control-Max-Age'       => '86400',
				),
			);
		}
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return $this->error( 405, array( 'Allow' => 'GET, HEAD, OPTIONS' ) );
		}

		// Each segment is decoded on its own: `%2F` is a character of a
		// name, which no name of an archive holds, not a separator.
		$folder   = '' === $rest || '/' === substr( $rest, -1 );
		$segments = array();
		foreach ( explode( '/', $folder ? rtrim( $rest, '/' ) : $rest ) as $s ) {
			$d = rawurldecode( $s );
			if ( false !== strpos( $d, '/' ) ) {
				return $this->error( 404 );
			}
			$segments[] = $d;
		}
		$path = implode( '/', $segments );
		try {
			Opensheaf_Paths::check( $path, true );
		} catch ( Opensheaf_Error $e ) {
			return $this->error( 404 );
		}
		$kind = $this->store->kind( $path );
		if ( ! $folder && 'dir' === $kind ) {
			return $this->redirect( $raw . '/' . $query );
		}
		if ( $folder ) {
			if ( '' !== $path && 'dir' !== $kind ) {
				return $this->error( 404 );
			}
			$path = '' === $path ? 'index.html' : $path . '/index.html';
		}
		$full = $this->store->file( $path );
		// Under its own name only: where the file system folds case,
		// `OCFL/x` opens `ocfl/x`, which is in the storage root by its own
		// name and not by that one.
		if ( null === $full || ! $this->store->exact( $path ) ) {
			return $this->error( 404 );
		}
		return $this->file( $method, $path, $full, $request );
	}

	private function file( $method, $path, $full, $request ) {
		// The file opened once: its size, time and identity, and the bytes
		// sent, are those of one file, even if an operation replaces it
		// meanwhile.
		$h  = @fopen( $full, 'rb' );
		$st = false === $h ? false : fstat( $h );
		if ( false === $st ) {
			return $this->error( 404 );
		}
		$size  = $st['size'];
		$mtime = $st['mtime'];
		// Its digest when known; else its inode with its size and time: two
		// versions written in one second are two files, never one tag.
		$sha   = $this->store->digest( $path, $st );
		$etag  = '"' . substr( null !== $sha ? $sha : hash( 'sha256', $path . "\0" . $size . "\0" . $mtime . "\0" . $st['ino'] . "\0" . $st['dev'] ), 0, 32 ) . '"';
		$given  = $this->store->headers_for( $path );
		$headers = $this->security( $path ) + $this->cors() + array(
			'Content-Type'  => self::type( $path ),
			'Accept-Ranges' => 'bytes',
			'ETag'          => $etag,
			'Last-Modified' => gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT',
			'Cache-Control' => ! empty( $given['immutable'] ) ? 'public, max-age=31536000, immutable' : 'public, max-age=60',
		);
		if ( isset( $given['link'] ) ) {
			$headers['Link'] = $given['link'];
		}

		if ( isset( $request['if-none-match'] ) && self::etag_matches( $request['if-none-match'], $etag ) ) {
			fclose( $h );
			return array( 'status' => 304, 'headers' => $headers );
		}

		$from   = 0;
		$length = $size;
		$status = 200;
		$range  = isset( $request['range'] ) ? $request['range'] : null;
		if ( null !== $range && isset( $request['if-range'] ) && trim( $request['if-range'] ) !== $etag ) {
			$range = null;
		}
		if ( null !== $range ) {
			$r = self::range( $range, $size );
			if ( false === $r ) {
				fclose( $h );
				return array(
					'status'  => 416,
					'headers' => $headers + array( 'Content-Range' => "bytes */$size", 'Content-Length' => '0' ),
				);
			}
			if ( null !== $r ) {
				list( $from, $last ) = $r;
				$length                     = $last - $from + 1;
				$status                     = 206;
				$headers['Content-Range']   = "bytes $from-$last/$size";
			}
		}
		$headers['Content-Length'] = (string) $length;
		return array(
			'status'  => $status,
			'headers' => $headers,
			'file'    => 'HEAD' === $method ? null : $full,
			'handle'  => 'HEAD' === $method ? self::closed( $h ) : $h,
			'from'    => $from,
			'length'  => $length,
		);
	}

	/**
	 * The storage root runs no scripts at all; the presentation files
	 * (everything else) run theirs in an origin of their own, cut off from
	 * the site's cookies and storage (section 15.3).
	 */
	private function security( $path ) {
		$root    = $this->store->storage_root();
		$sandbox = null === $root || Opensheaf_Paths::below( $path, $root ) ? 'sandbox' : 'sandbox allow-scripts';
		return array(
			'Content-Security-Policy' => $sandbox,
			'X-Content-Type-Options'  => 'nosniff',
		);
	}

	private function cors() {
		return array(
			'Access-Control-Allow-Origin'   => '*',
			'Access-Control-Expose-Headers' => 'Content-Length, Content-Range, ETag, Last-Modified, Link',
			'Cross-Origin-Resource-Policy'  => 'cross-origin',
		);
	}

	private function error( $status, $more = array() ) {
		return array(
			'status'  => $status,
			'headers' => array(
				'Content-Type'            => 'text/plain; charset=utf-8',
				'Content-Security-Policy' => 'sandbox',
				'X-Content-Type-Options'  => 'nosniff',
				'Cache-Control'           => 'no-store',
			) + $this->cors() + $more,
			'body'    => 404 === $status ? "not found\n" : ( 405 === $status ? "not allowed\n" : "busy; try again\n" ),
		);
	}

	private function redirect( $to ) {
		return array(
			'status'  => 301,
			'headers' => array( 'Location' => $to, 'Cache-Control' => 'public, max-age=60' ) + $this->cors(),
		);
	}

	public static function type( $path ) {
		$name = substr( $path, strrpos( '/' . $path, '/' ) );
		$dot  = strrpos( $name, '.' );
		$ext  = false === $dot || 0 === $dot ? '' : strtolower( substr( $name, $dot + 1 ) );
		return isset( self::TYPES[ $ext ] ) ? self::TYPES[ $ext ] : 'application/octet-stream';
	}

	/**
	 * One range of bytes: [first, last], null to send the whole file (a
	 * header not understood, or several ranges), false if unsatisfiable.
	 */
	public static function range( $header, $size ) {
		if ( ! preg_match( '/^\s*bytes\s*=\s*(\d*)\s*-\s*(\d*)\s*$/i', $header, $m ) ) {
			return null;
		}
		if ( '' === $m[1] && '' === $m[2] ) {
			return null;
		}
		if ( '' === $m[1] ) {
			$n = (int) $m[2];
			if ( 0 === $n || 0 === $size ) {
				return false;
			}
			return array( max( 0, $size - $n ), $size - 1 );
		}
		$first = (int) $m[1];
		$last  = '' === $m[2] ? $size - 1 : min( (int) $m[2], $size - 1 );
		if ( $first >= $size || $last < $first ) {
			return false;
		}
		return array( $first, $last );
	}

	private static function etag_matches( $header, $etag ) {
		if ( '*' === trim( $header ) ) {
			return true;
		}
		foreach ( explode( ',', $header ) as $tag ) {
			$tag = trim( $tag );
			if ( 0 === strncmp( $tag, 'W/', 2 ) ) {
				$tag = substr( $tag, 2 );
			}
			if ( $tag === $etag ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send an answer and stop. Every output buffer opened before (by
	 * WordPress, a theme, a caching or optimising plugin) is discarded, so
	 * that nothing rewrites the bytes.
	 */
	private static function closed( $h ) {
		fclose( $h );
		return null;
	}

	public static function send( $answer ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		@ini_set( 'zlib.output_compression', '0' );
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		if ( function_exists( 'header_remove' ) ) {
			header_remove();
		}
		http_response_code( $answer['status'] );
		foreach ( $answer['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( isset( $answer['body'] ) ) {
			echo $answer['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text, no HTML.
		}
		if ( ! empty( $answer['file'] ) ) {
			@set_time_limit( 0 );
			$h = ! empty( $answer['handle'] ) ? $answer['handle'] : false;
			if ( false !== $h ) {
				fseek( $h, $answer['from'] );
				$left = $answer['length'];
				while ( $left > 0 && ! feof( $h ) ) {
					$chunk = fread( $h, min( 1 << 20, $left ) );
					if ( false === $chunk || '' === $chunk ) {
						break;
					}
					echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput -- the stored bytes, served as they are.
					$left -= strlen( $chunk );
					flush();
				}
				fclose( $h );
			}
		}
		exit;
	}
}
