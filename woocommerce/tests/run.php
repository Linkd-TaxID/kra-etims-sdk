<?php
/**
 * Plugin tests without WordPress: php woocommerce/tests/run.php [filter]
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/../../php/tests/Assert.php';

$filter   = $argv[1] ?? '';
$passed   = 0;
$failures = array();
foreach ( glob( __DIR__ . '/*Test.php' ) as $file ) {
	$tests = require $file;
	$suite = basename( $file, '.php' );
	foreach ( $tests as $name => $test ) {
		if ( '' !== $filter && false === stripos( "{$suite} {$name}", $filter ) ) {
			continue;
		}
		WPStub::reset();
		wp_stub_settings();
		try {
			$test();
			$passed++;
		} catch ( Throwable $e ) {
			$failures[] = "{$suite} > {$name}\n    " . get_class( $e ) . ': ' . $e->getMessage() . "\n    at " . $e->getFile() . ':' . $e->getLine();
		}
	}
}
foreach ( $failures as $failure ) {
	fwrite( STDERR, "FAIL {$failure}\n" );
}
printf( "%d passed, %d failed (PHP %s)\n", $passed, count( $failures ), PHP_VERSION );
exit( array() === $failures ? 0 : 1 );
