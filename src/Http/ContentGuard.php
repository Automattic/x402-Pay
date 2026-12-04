<?php
/**
 * Withholds paywalled post content outside the paywalled permalink.
 *
 * @package X402Pay
 */

declare(strict_types=1);

namespace X402Pay\Http;

use X402Pay\Services\PaywallTeaser;
use X402Pay\Settings\SettingsRepository;

/**
 * Replaces the content of paywalled posts with their teaser wherever WordPress renders it outside an unlocked permalink.
 */
final class ContentGuard {

	public function __construct(
		private readonly PaywallController $controller,
		private readonly SettingsRepository $settings,
	) {}

	/**
	 * Hook the content and block filters.
	 */
	public function register(): void {
		add_filter( 'the_content', array( $this, 'filter_content' ), PHP_INT_MAX );
		add_filter( 'render_block_data', array( $this, 'filter_block_data' ) );
	}

	/**
	 * Return the teaser in place of the current post's content when this request must not see it.
	 *
	 * @param mixed $content Rendered post content.
	 * @return mixed
	 */
	public function filter_content( $content ) {
		$post = get_post();
		if ( ! is_object( $post ) || ! isset( $post->ID ) ) {
			return $content;
		}
		$post_id = (int) $post->ID;
		$this->controller->mark_uncacheable_if_content_varies( $post_id );
		if ( ! $this->controller->is_locked( $post_id ) ) {
			return $content;
		}
		return $this->locked_markup( $post_id );
	}

	/**
	 * Switch Latest Posts blocks from full content to excerpts while the paywall is on, since that block skips the_content.
	 *
	 * @param array<string,mixed> $parsed_block Parsed block.
	 * @return array<string,mixed>
	 */
	public function filter_block_data( array $parsed_block ): array {
		if ( 'core/latest-posts' !== ( $parsed_block['blockName'] ?? '' )
			|| 'full_post' !== ( $parsed_block['attrs']['displayPostContentRadio'] ?? '' )
			|| SettingsRepository::PAYWALL_MODE_NONE === $this->settings->paywall_mode()
		) {
			return $parsed_block;
		}
		$parsed_block['attrs']['displayPostContentRadio'] = 'excerpt';
		return $parsed_block;
	}

	/**
	 * Build the teaser markup with a link to the paywalled permalink.
	 */
	private function locked_markup( int $post_id ): string {
		$teaser = PaywallTeaser::for_post( $post_id );
		$html   = '' !== $teaser ? '<p>' . esc_html( $teaser ) . '</p>' : '';
		return $html
			. '<p class="x402-pay-locked"><a href="' . esc_url( (string) get_permalink( $post_id ) ) . '">'
			. esc_html__( 'Continue reading (payment required)', 'x402-pay' )
			. '</a></p>';
	}
}
