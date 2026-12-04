<?php
/**
 * Plain-text teaser shown in place of paywalled content.
 *
 * @package X402Pay
 */

declare(strict_types=1);

namespace X402Pay\Services;

/**
 * Builds the teaser the plugin is willing to expose for a paywalled post.
 */
final class PaywallTeaser {

	private const WORDS = 55;

	/**
	 * Return the post's manual excerpt or its first words as plain text, or '' when there is nothing safe to show.
	 */
	public static function for_post( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		$post = get_post( $post_id );
		if ( ! is_object( $post ) || ! isset( $post->ID ) ) {
			return '';
		}
		if ( post_password_required( $post ) ) {
			return '';
		}
		$manual = isset( $post->post_excerpt ) ? trim( (string) $post->post_excerpt ) : '';
		if ( '' !== $manual ) {
			return $manual;
		}
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';
		if ( '' === $content ) {
			return '';
		}
		$content = excerpt_remove_footnotes( excerpt_remove_blocks( strip_shortcodes( $content ) ) );
		return (string) wp_trim_words( wp_strip_all_tags( $content ), self::WORDS, '…' );
	}
}
