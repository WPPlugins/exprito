<?php
/**
 * Rebuild the ICANN suffix table from the bundled Public Suffix List snapshot.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Exprito\Build;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

function generate_icann_table(): int {
	if ( ! function_exists( 'idn_to_ascii' ) ) {
		fwrite( STDERR, "The PHP intl extension is required.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI diagnostic, no WordPress filesystem.
		return 1;
	}

	$source = file( __DIR__ . '/public_suffix_list.dat', FILE_IGNORE_NEW_LINES );
	if ( ! is_array( $source ) ) {
		return 1;
	}

	echo "<?php\n/**\n * Public Suffix List ICANN rules, converted to ASCII for Exprito.\n * Source: https://publicsuffix.org/list/public_suffix_list.dat\n";
	foreach ( $source as $line ) {
		if ( preg_match( '/^\/\/ ((?:VERSION|COMMIT): [A-Za-z0-9_:-]+)$/D', $line, $metadata ) ) {
			echo ' * ' . $metadata[1] . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI emits a PHP comment with allowlisted metadata.
		}
	}
	echo " * Distributed under MPL-2.0. See the accompanying MPL-2.0.txt.\n */\n\ndefined( 'ABSPATH' ) || exit;\n\nreturn array(\n";

	$found = false;
	foreach ( $source as $line ) {
		if ( '// ===BEGIN ICANN DOMAINS===' === $line ) {
			$found = true;
			continue;
		}
		if ( '// ===END ICANN DOMAINS===' === $line ) {
			echo ");\n";
			return $found ? 0 : 1;
		}
		if ( ! $found || '' === trim( $line ) || str_starts_with( $line, '//' ) ) {
			continue;
		}

		if ( ! preg_match( '/^(!|\*\.)?(.+)$/uD', trim( $line ), $match ) ) {
			return 1;
		}
		$rule = idn_to_ascii( $match[2], IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );
		if ( false === $rule || ! preg_match( '/^[a-z0-9.-]+$/D', $rule ) ) {
			fwrite( STDERR, 'Invalid PSL rule.' . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI diagnostic, no WordPress filesystem.
			return 1;
		}

		echo "\t'" . $match[1] . $rule . "' => true,\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI emits PHP from an allowlisted prefix and ASCII suffix.
	}
	return 1;
}

if ( 0 !== generate_icann_table() ) {
	exit( 1 );
}
