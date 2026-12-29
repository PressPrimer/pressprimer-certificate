<?php
/**
 * Keeps readme.txt inside the section limits WordPress.org enforces.
 *
 * @package PressPrimer_Certificate
 */

/**
 * WordPress.org cuts off a section that is too long. Sections it does not
 * know, such as Privacy and External Services, count toward the Description.
 */
class Test_Readme_Limits extends \PHPUnit\Framework\TestCase {

	/**
	 * Words kept free in every section, so the test fails before the live page does.
	 */
	const HEADROOM = 100;

	/**
	 * Splits the readme the way the WordPress.org parser does.
	 *
	 * @return array Section text keyed by section name.
	 */
	private function sections(): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$readme   = file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
		$known    = [ 'description', 'installation', 'faq', 'screenshots', 'changelog', 'upgrade_notice' ];
		$aliases  = [
			'frequently_asked_questions' => 'faq',
			'change_log'                 => 'changelog',
			'screenshot'                 => 'screenshots',
		];
		$sections = [];
		$current  = '';

		foreach ( explode( "\n", $readme ) as $line ) {
			if ( preg_match( '/^(?:==(?!=)|##(?!#))/', trim( $line ) ) ) {
				$title   = trim( $line, "#= \t\r" );
				$name    = strtolower( str_replace( ' ', '_', $title ) );
				$name    = $aliases[ $name ] ?? $name;
				$current = in_array( $name, $known, true ) ? $name : 'description';

				$sections[ $current ] = ( $sections[ $current ] ?? '' ) . ( $name === $current ? '' : $title . "\n" );
				continue;
			}

			if ( '' !== $current ) {
				$sections[ $current ] .= $line . "\n";
			}
		}

		return $sections;
	}

	/**
	 * No section may come within the headroom of its limit.
	 */
	public function test_sections_fit_the_wordpress_org_limits() {
		$sections = $this->sections();

		$this->assertArrayHasKey( 'description', $sections );
		$this->assertStringContainsString( 'Third-Party Libraries', $sections['description'] );

		foreach ( $sections as $name => $text ) {
			$limit = in_array( $name, [ 'faq', 'changelog' ], true ) ? 5000 : 2500;
			$words = count( preg_split( '/\s+/u', trim( $text ) ) );

			$this->assertLessThanOrEqual( $limit - self::HEADROOM, $words, "The readme's {$name} section has {$words} words; WordPress.org cuts it off at {$limit}." );
		}
	}
}
