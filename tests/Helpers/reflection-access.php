<?php
/**
 * Reflection access that works on every PHP version the suite runs on.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

/**
 * Make a reflected private or protected member usable.
 *
 * PHP 7.4 and 8.0 need setAccessible( true ) for it; the call is a no-op since 8.1 and deprecated in 8.5.
 *
 * @param \ReflectionProperty|\ReflectionMethod $reflector The reflected member.
 * @return \ReflectionProperty|\ReflectionMethod The same reflector.
 */
function wcpos_tests_reflection_access( $reflector ) {
	if ( PHP_VERSION_ID < 80100 ) {
		$reflector->setAccessible( true );
	}
	return $reflector;
}
