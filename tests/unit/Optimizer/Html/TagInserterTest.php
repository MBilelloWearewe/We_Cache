<?php
/**
 * Insertion helper used by the optimizers that have to add markup (G7.2, G7.4).
 *
 * `WP_HTML_Tag_Processor` rewrites attributes but cannot create elements, so the
 * helper marks the anchor tag, finds the parser-confirmed position of that marker
 * and splices the new markup there. `{tag}` in the inserted markup is replaced by
 * the anchor tag, byte for byte, which is what a `<noscript>` copy needs.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources -- Every <script> and <link> here is HTML fixture data the optimizer rewrites, not markup this code enqueues: the sniff cannot tell a string from an echo.

namespace WeCache\Tests\Unit\Optimizer\Html;

use WeCache\Optimizer\Html\TagInserter;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class TagInserterTest extends OptimizerTestCase {

	private function processor( string $html ): \WP_HTML_Tag_Processor {
		return new \WP_HTML_Tag_Processor( $html );
	}

	public function test_it_inserts_markup_after_a_tag_and_removes_the_marker(): void {
		$html      = '<head><link rel="stylesheet" href="a.css"></head>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'link' ) ) );
		$inserter->insert_after( $inserter->mark( $processor ), '<noscript>{tag}</noscript>' );

		$result = $inserter->finish( $processor );

		self::assertSame(
			'<head><link rel="stylesheet" href="a.css"><noscript><link rel="stylesheet" href="a.css"></noscript></head>',
			$result
		);
		self::assertStringNotContainsString( 'data-we-cache-insert', $result );
	}

	public function test_it_inserts_markup_before_a_tag(): void {
		$html      = '<body><script src="a.js"></script></body>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'script' ) ) );
		$inserter->insert_before( $inserter->mark( $processor ), '<script src="loader.js" defer></script>' );

		self::assertSame(
			'<body><script src="loader.js" defer></script><script src="a.js"></script></body>',
			$inserter->finish( $processor )
		);
	}

	public function test_it_inserts_before_and_after_the_same_tag(): void {
		$html      = '<head><link rel="stylesheet" href="a.css"></head>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'link' ) ) );
		$token = $inserter->mark( $processor );
		$inserter->insert_before( $token, '<style>a{color:red}</style>' );
		$inserter->insert_after( $token, '<noscript>{tag}</noscript>' );

		self::assertSame(
			'<head><style>a{color:red}</style><link rel="stylesheet" href="a.css"><noscript><link rel="stylesheet" href="a.css"></noscript></head>',
			$inserter->finish( $processor )
		);
	}

	public function test_it_keeps_the_original_quoting_of_the_copied_tag(): void {
		$html      = "<head><link rel='stylesheet' id='x' href='a.css' media='all' /></head>";
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'link' ) ) );
		$inserter->insert_after( $inserter->mark( $processor ), '<noscript>{tag}</noscript>' );

		self::assertStringContainsString(
			"<noscript><link rel='stylesheet' id='x' href='a.css' media='all' /></noscript>",
			$inserter->finish( $processor )
		);
	}

	public function test_it_inserts_after_a_tag_whose_attribute_contains_a_greater_than_sign(): void {
		$html      = '<body><img src="a.png" alt="1 > 0"></body>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'img' ) ) );
		$inserter->insert_after( $inserter->mark( $processor ), '<!-- after -->' );

		self::assertSame(
			'<body><img src="a.png" alt="1 > 0"><!-- after --></body>',
			$inserter->finish( $processor )
		);
	}

	public function test_it_inserts_after_a_tag_whose_attribute_contains_a_less_than_sign(): void {
		$html      = '<body><img src="a.png" alt="a < b"></body>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'img' ) ) );
		$inserter->insert_after( $inserter->mark( $processor ), '<!-- after -->' );

		self::assertSame(
			'<body><img src="a.png" alt="a < b"><!-- after --></body>',
			$inserter->finish( $processor )
		);
	}

	/**
	 * A tag whose end cannot be found within the scan window is left alone, but the
	 * marker never reaches the page.
	 */
	public function test_it_skips_the_insertion_and_still_removes_the_marker(): void {
		$html      = '<body><img src="a.png" alt="' . str_repeat( 'x', 9000 ) . '"></body>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'img' ) ) );
		$inserter->insert_after( $inserter->mark( $processor ), '<!-- after -->' );

		$result = $inserter->finish( $processor );

		self::assertStringNotContainsString( '<!-- after -->', $result );
		self::assertStringNotContainsString( 'data-we-cache-insert', $result );
		self::assertStringContainsString( '<img src="a.png"', $result );
	}

	public function test_it_applies_insertions_and_attribute_changes_together(): void {
		$html      = '<head><link rel="stylesheet" href="a.css"><link rel="stylesheet" href="b.css"></head>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		while ( $processor->next_tag( array( 'tag_name' => 'link' ) ) ) {
			$processor->set_attribute( 'data-we-cache', 'defer-css' );
			$inserter->insert_after( $inserter->mark( $processor ), '<noscript>{tag}</noscript>' );
		}

		$result = $inserter->finish( $processor );

		// Core prepends the attributes it adds, right after the tag name.
		self::assertSame(
			'<head><link data-we-cache="defer-css" rel="stylesheet" href="a.css"><noscript><link data-we-cache="defer-css" rel="stylesheet" href="a.css"></noscript>'
			. '<link data-we-cache="defer-css" rel="stylesheet" href="b.css"><noscript><link data-we-cache="defer-css" rel="stylesheet" href="b.css"></noscript></head>',
			$result
		);
	}

	public function test_it_returns_the_processor_output_when_nothing_is_scheduled(): void {
		$html      = '<a href="x">x</a>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'a' ) ) );
		$processor->set_attribute( 'rel', 'noopener' );

		self::assertFalse( $inserter->has_insertions() );
		self::assertSame( '<a rel="noopener" href="x">x</a>', $inserter->finish( $processor ) );
	}

	public function test_a_scheduled_tag_without_markup_only_loses_the_marker(): void {
		$html      = '<head><link rel="stylesheet" href="a.css"></head>';
		$processor = $this->processor( $html );
		$inserter  = new TagInserter();

		self::assertTrue( $processor->next_tag( array( 'tag_name' => 'link' ) ) );
		$inserter->mark( $processor );

		self::assertFalse( $inserter->has_insertions() );
		self::assertSame( '<head><link rel="stylesheet" href="a.css"></head>', $inserter->finish( $processor ) );
	}
}
