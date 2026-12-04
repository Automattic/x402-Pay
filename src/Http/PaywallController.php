<?php
/**
 * Orchestrates the paywall flow on template_redirect.
 *
 * @package X402Pay
 */

declare(strict_types=1);

namespace X402Pay\Http;

use X402Pay\Facilitator\Facilitator;
use X402Pay\Facilitator\FacilitatorResolver;
use X402Pay\Payment\PaymentProviderRegistry;
use X402Pay\Services\DefaultPaywallRule;
use X402Pay\Services\GrantStore;
use X402Pay\Services\PaywallClientProfile;
use X402Pay\Services\PaymentRequirementsBuilder;
use X402Pay\Services\PaymentSettlementNotifier;
use X402Pay\Services\PaywallTeaser;
use X402Pay\Services\RuleResolver;
use X402Pay\Services\X402HeaderCodec;
use X402Pay\Settings\SettingsRepository;

/**
 * Decides whether to serve, verify-then-serve, or reject with 402.
 *
 * The controller does not `echo` or `exit`; it only mutates a response
 * structure on $GLOBALS['x402_pay_response']. The Plugin bootstrap is
 * responsible for echoing the body and exiting when `exited` is true.
 * This split keeps the controller unit-testable.
 */
final class PaywallController {

	public const BYPASS_HOOK = 'x402_pay_bypass_paywall';

	/**
	 * Fires after the paywall builds a {@see PaywallClientProfile} for this request
	 * (non-bypassed path with a resolved facilitator). Filter must return a
	 * PaywallClientProfile instance; other return types are ignored.
	 */
	public const CLIENT_PROFILE_FILTER = 'x402_pay_paywall_client_profile';

	/**
	 * Filters the plain-text excerpt fragment embedded in HTML 402 responses.
	 *
	 * @param string $excerpt  Fragment after built-in trimming (may be empty).
	 * @param int    $post_id  Queried post ID from the paywall request.
	 * @param array  $request  Full paywall request array.
	 */
	public const EXCERPT_TEXT_FILTER = 'x402_pay_paywall_excerpt_text';

	/**
	 * Filters the full HTML document returned for HTML 402 responses.
	 *
	 * @param string $html          Complete HTML document.
	 * @param array  $request       Full paywall request array.
	 * @param array  $requirements  Encoded x402 requirements (same as JSON path).
	 * @param string $price         Human-readable price.
	 * @param array  $body          Error payload merged into JSON path; same keys available here.
	 */
	public const HTML_402_BODY_FILTER = 'x402_pay_paywall_html_402_body';

	/** Nonce action for {@see self::PROBE_HEADER} — settings probe drops admin bypass when valid. */
	public const PROBE_NONCE_ACTION = 'x402_pay_paywall_probe';

	/** Request header carrying {@see self::PROBE_NONCE_ACTION} from the settings screen self-check. */
	public const PROBE_HEADER = 'X-Simple-X402-Probe';

	/** Response/request header carrying the opaque grant token after a successful payment. */
	public const GRANT_HEADER = 'X-Payment-Grant';

	/** Cookie name used to redeem the grant on subsequent requests from a browser. */
	public const GRANT_COOKIE = 'x402_pay_grant';

	private const PUBLIC_STYLE_HANDLE    = 'x402-pay-402';
	private const PUBLIC_HOST_HANDLE     = 'x402-pay-402-host';
	private const PROVIDER_HANDLE_PREFIX = 'x402-pay-402-provider-';

	/**
	 * Lazily-resolved facilitator client + the builder that wraps its profile.
	 * Deferred so requests that never reach the paywall path don't pay for
	 * filter firing or option reads.
	 */
	private ?Facilitator $facilitator_svc        = null;
	private ?PaymentRequirementsBuilder $builder = null;

	private ?PaymentSettlementNotifier $settlement_notifier;

	private PaymentProviderRegistry $providers;

	/** Set on the paywall enforcement path for Phase B; unused in Phase A beyond {@see self::CLIENT_PROFILE_FILTER}. */
	private ?PaywallClientProfile $client_profile = null;

	private int $unlocked_post_id = 0;

	public function __construct(
		private readonly RuleResolver $rules,
		private readonly GrantStore $grants,
		private readonly SettingsRepository $settings,
		private readonly FacilitatorResolver $resolver,
		?PaymentSettlementNotifier $settlement_notifier = null,
		?PaymentProviderRegistry $providers = null,
	) {
		$this->settlement_notifier = $settlement_notifier;
		$this->providers           = $providers ?? new PaymentProviderRegistry();
	}

	private function settlement_notifier(): PaymentSettlementNotifier {
		return $this->settlement_notifier ??= new PaymentSettlementNotifier();
	}

	/**
	 * Resolve the active Facilitator from the selected connector, or null if
	 * none selected / resolution failed. The paywall is inert when there is
	 * no facilitator — pick one in Settings → x402 Pay to activate it.
	 */
	private function facilitator(): ?Facilitator {
		if ( null !== $this->facilitator_svc ) {
			return $this->facilitator_svc;
		}
		$id = $this->settings->selected_facilitator_id();
		if ( '' === $id ) {
			return null;
		}
		$resolved = $this->resolver->resolve( $id );
		if ( null === $resolved ) {
			return null;
		}
		$this->facilitator_svc = $resolved;
		return $this->facilitator_svc;
	}

	private function builder( Facilitator $facilitator ): PaymentRequirementsBuilder {
		return $this->builder ??= new PaymentRequirementsBuilder( $facilitator->describe() );
	}

	/**
	 * @param array{
	 *   path:string,
	 *   resource_url?:string,
	 *   method:string,
	 *   post_id:int,
	 *   singular?:bool,
	 *   headers:array<string,string>
	 * } $request Request details. `headers` always includes `Accept`, `Sec-Fetch-Mode`, and
	 *              `Sec-Fetch-Dest` when built by {@see \X402Pay\Plugin::boot()} (empty string if absent).
	 */
	public function handle( array $request ): void {
		$this->client_profile   = null;
		$this->unlocked_post_id = 0;
		$paywall_probe          = $this->valid_paywall_probe_header( $request );
		$ctx                    = $this->rule_context( $request, $paywall_probe );
		$rule                   = $this->rules->resolve( $ctx );
		if ( null !== $rule || $this->in_scope( $ctx ) ) {
			self::prevent_caching();
		}
		if ( null === $rule ) {
			return;
		}

		$post_id = (int) $request['post_id'];
		if ( $this->bypassed( $request, $rule, $paywall_probe ) ) {
			$this->unlocked_post_id = $post_id;
			return;
		}
		if ( ! $this->is_enforceable() ) {
			return;
		}
		$facilitator = $this->facilitator();
		$pay_to      = $this->settings->resolved_pay_to_address();

		$grant_token = $this->extract_grant_token( $request );
		$grant_scope = $this->grant_scope( $request );
		if ( '' !== $grant_token && $this->grants->redeem( $grant_token, $grant_scope, $post_id ) ) {
			$this->unlocked_post_id = $post_id;
			return;
		}

		// After grant short-circuit: classifier + filter only on paths that may 402 or verify/settle.
		$this->client_profile = $this->filtered_client_profile( $request );

		$requirements = $this->builder( $facilitator )->build(
			$pay_to,
			$rule['price'],
			$this->resource_url( $request ),
			$rule['description']
		);

		$signature_header = (string) ( $request['headers']['X-Payment'] ?? '' );
		if ( '' === $signature_header ) {
			$this->respond_402( $request, $requirements, $rule, array( 'error' => 'payment_required' ) );
			return;
		}

		$payload = X402HeaderCodec::decode( $signature_header );
		if ( null === $payload ) {
			$this->respond_402( $request, $requirements, $rule, array( 'error' => 'invalid_signature_header' ) );
			return;
		}

		$verify = $facilitator->verify( $requirements, $payload );
		if ( ! $verify['isValid'] ) {
			$this->respond_402(
				$request,
				$requirements,
				$rule,
				array(
					'error'  => 'verify_failed',
					'reason' => $verify['error'],
				)
			);
			return;
		}

		$settle = $facilitator->settle( $requirements, $payload );
		if ( ! $settle['success'] ) {
			$this->respond_402(
				$request,
				$requirements,
				$rule,
				array(
					'error'  => 'settle_failed',
					'reason' => $settle['error'],
				)
			);
			return;
		}

		$wallet = $this->extract_wallet( $payload );
		$token  = $this->grants->issue(
			$grant_scope,
			$post_id,
			$rule['ttl'],
			array(
				'transaction' => $settle['transaction'] ?? null,
				'wallet'      => $wallet,
			)
		);
		if ( '' !== $token ) {
			$this->emit_grant_response_headers( $token, $request['path'], $rule['ttl'] );
		}
		$this->unlocked_post_id = $post_id;

		$receipt = X402HeaderCodec::encode(
			array(
				'success'     => true,
				'transaction' => (string) ( $settle['transaction'] ?? '' ),
				'network'     => (string) ( $settle['network'] ?? $requirements['network'] ?? '' ),
				'payer'       => $wallet,
			)
		);
		if ( '' !== $receipt ) {
			$GLOBALS['x402_pay_response']['success_headers'][] = 'X-Payment-Response: ' . $receipt;
		}

		$this->settlement_notifier()->notify(
			array(
				'connector_id' => $this->settings->selected_facilitator_id(),
				'post_id'      => $request['post_id'],
				'path'         => $request['path'],
				'transaction'  => (string) ( $settle['transaction'] ?? '' ),
				'network'      => (string) ( $settle['network'] ?? '' ),
				'amount'       => $rule['price'],
				'resource_url' => home_url( $request['path'] ),
				'pay_to'       => (string) ( $requirements['payTo'] ?? '' ),
				'payer_wallet' => $wallet,
			)
		);
	}

	/**
	 * Whether this request must not see the post's content, judged as if the client had requested the post's permalink.
	 */
	public function is_locked( int $post_id ): bool {
		if ( $post_id <= 0 || $post_id === $this->unlocked_post_id ) {
			return false;
		}
		$request = $this->permalink_request( $post_id );
		$rule    = $this->rules->resolve( $this->rule_context( $request, false ) );
		if ( null === $rule ) {
			return false;
		}
		return ! $this->bypassed( $request, $rule, false ) && $this->is_enforceable();
	}

	/**
	 * Mark the current response as not cacheable when other visitors could see this post's content differently.
	 */
	public function mark_uncacheable_if_content_varies( int $post_id ): void {
		if ( $post_id <= 0 || ! $this->in_scope( $this->rule_context( $this->permalink_request( $post_id ), false ) ) ) {
			return;
		}
		if ( SettingsRepository::AUDIENCE_BOTS === $this->settings->paywall_audience() || ! $this->is_locked( $post_id ) ) {
			self::prevent_caching();
		}
	}

	/**
	 * Tell browsers, shared caches and page-cache plugins not to store the response.
	 */
	public static function prevent_caching(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Build the rule-filter context for a paywall request.
	 *
	 * @param array<string,mixed> $request
	 * @return array<string,mixed>
	 */
	private function rule_context( array $request, bool $paywall_probe ): array {
		return array(
			'path'          => $request['path'],
			'method'        => $request['method'],
			'post_id'       => $request['post_id'],
			'singular'      => ! empty( $request['singular'] ),
			'paywall_probe' => $paywall_probe,
		);
	}

	/**
	 * Whether a rule applies to the context when the audience setting is ignored.
	 *
	 * @param array<string,mixed> $ctx
	 */
	private function in_scope( array $ctx ): bool {
		return null !== $this->rules->resolve( array( DefaultPaywallRule::CTX_KEY_ADMIN_BAR_SCOPE => true ) + $ctx );
	}

	/**
	 * Build a paywall request equivalent to a GET of the post's permalink.
	 *
	 * @return array<string,mixed>
	 */
	private function permalink_request( int $post_id ): array {
		$url = (string) get_permalink( $post_id );
		return array(
			'path'         => (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '/' ),
			'resource_url' => $url,
			'method'       => 'GET',
			'post_id'      => $post_id,
			'singular'     => true,
			'headers'      => array(),
		);
	}

	/**
	 * Whether the current user skips the paywall, via the default admin capability or the bypass filter.
	 *
	 * @param array<string,mixed> $request
	 * @param array<string,mixed> $rule
	 */
	private function bypassed( array $request, array $rule, bool $paywall_probe ): bool {
		$default_bypass = ! $paywall_probe && current_user_can( 'manage_options' );
		return (bool) apply_filters( self::BYPASS_HOOK, $default_bypass, $request, $rule );
	}

	/**
	 * Whether a facilitator and a valid receiving wallet are configured, so the paywall can take payments.
	 */
	private function is_enforceable(): bool {
		return null !== $this->facilitator()
			&& SettingsRepository::is_valid_evm_address( $this->settings->resolved_pay_to_address() );
	}

	/**
	 * Emit a 402 response via the response buffer (JSON or HTML body per client profile).
	 *
	 * Body shape matches the x402 spec: `{ x402Version: 1, error, accepts: [<PaymentRequirements>] }`.
	 * No `payment-required` response header is emitted — the spec carries everything in the body.
	 *
	 * @param array $request      Paywall request (uses post_id for HTML excerpt).
	 * @param array $requirements Encoded x402 PaymentRequirements.
	 * @param array $rule         Resolved rule with at least `price` (decimal USDC) and `ttl` (grant lifetime, seconds).
	 * @param array $body         Extra keys (e.g. error, reason); must not use reserved keys `x402Version` or `accepts`.
	 */
	private function respond_402( array $request, array $requirements, array $rule, array $body ): void {
		nocache_headers();
		status_header( 402 );

		if ( $this->should_serve_html_402_body() ) {
			$GLOBALS['x402_pay_response']['headers']['Content-Type'] = 'text/html; charset=UTF-8';
			$GLOBALS['x402_pay_response']['body']                    = $this->build_html_402_body( $request, $requirements, $rule, $body );
		} else {
			$GLOBALS['x402_pay_response']['headers']['Content-Type'] = 'application/json';
			// Array union (+): callers' keys can't override the spec-required envelope.
			$GLOBALS['x402_pay_response']['body'] = wp_json_encode(
				array(
					'x402Version' => 1,
					'accepts'     => array( $requirements ),
				) + $body
			);
		}
		$GLOBALS['x402_pay_response']['exited'] = true;
	}

	/**
	 * HTML vs JSON for blocked responses (see docs/paywall-ux-simplification.md).
	 *
	 * {@see PaywallClientProfile::$document_navigation_intent} (`Sec-Fetch-Mode: navigate` and
	 * `Sec-Fetch-Dest: document`) selects HTML; all other paywalled clients receive JSON
	 * (including JSON/`Accept`+json, `X-Requested-With: XMLHttpRequest`, and ambiguous signals).
	 */
	private function should_serve_html_402_body(): bool {
		$p = $this->client_profile;
		return null !== $p && $p->document_navigation_intent;
	}

	/**
	 * @param array<string,mixed> $rule Resolved rule (price + ttl).
	 * @param array<string,mixed> $body
	 */
	private function build_html_402_body( array $request, array $requirements, array $rule, array $body ): string {
		$price   = (string) ( $rule['price'] ?? '' );
		$ttl     = (int) ( $rule['ttl'] ?? 0 );
		$post_id = (int) ( $request['post_id'] ?? 0 );
		$excerpt = (string) apply_filters(
			self::EXCERPT_TEXT_FILTER,
			PaywallTeaser::for_post( $post_id ),
			$post_id,
			$request
		);

		$site_name     = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
		$site_icon_url = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 96 ) : '';
		$site_block    = $this->build_site_block( $site_name, $site_icon_url );

		$post_title    = $this->paywall_post_title( $post_id );
		$title_block   = '' !== $post_title
			? '<h2 class="x402-pay-title">' . esc_html( $post_title ) . '</h2>'
			: '';
		$excerpt_block = '' !== $excerpt
			? '<p class="x402-pay-excerpt">' . esc_html( $excerpt ) . '</p>'
			: '';

		$error_code    = isset( $body['error'] ) ? (string) $body['error'] : '';
		$error_message = $this->error_message_for_visitor( $error_code );
		$error_line    = '' !== $error_message
			? '<p class="x402-pay-error" data-x402-pay-error="' . esc_attr( $error_code ) . '">'
				. esc_html( $error_message )
				. '</p>'
			: '';

		$providers_block = $this->payment_providers_block( $request, $requirements );
		$fund_hint       = '' !== $providers_block
			? $this->build_fund_hint( $requirements )
			: '';
		$hint_line       = '' !== $providers_block
			? '' // The CTA replaces the developer-facing hint.
			: '<p class="x402-pay-hint">'
				. esc_html__( 'x402 payment instructions are in the JSON response body (the spec-standard 402 envelope).', 'x402-pay' )
				. '</p>';

		$price_block = '<div class="x402-pay-price-card">'
			. '<span class="x402-pay-price-label">'
			. esc_html( $this->access_duration_label( $ttl ) )
			. '</span>'
			. '<span class="x402-pay-price-amount">'
			. esc_html(
				/* translators: %s: USDC price (decimal string). */
				sprintf( __( '%s USDC', 'x402-pay' ), $price )
			)
			. '</span>'
			. '</div>';

		$html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex">'
			. '<title>'
			. esc_html__( 'Payment required', 'x402-pay' )
			. '</title>'
			. $this->html_402_head_assets()
			. '</head><body><main class="x402-pay-card">'
			. $site_block
			. '<div class="x402-pay-headline">'
			. '<p class="x402-pay-eyebrow">'
			. esc_html__( 'Payment required', 'x402-pay' )
			. '</p>'
			. $title_block
			. $excerpt_block
			. '</div>'
			. $price_block
			. $providers_block
			. $fund_hint
			. $hint_line
			. $error_line
			. '</main></body></html>';

		return (string) apply_filters( self::HTML_402_BODY_FILTER, $html, $request, $requirements, $price, $body );
	}

	/**
	 * Site identity block at the top of the 402 page — the favicon (if the
	 * admin set a Site Icon in Customizer → Site Identity) plus the site
	 * name, both linking back to the home page so a paywalled visitor has
	 * an obvious way out.
	 */
	private function build_site_block( string $name, string $icon_url ): string {
		if ( '' === $name && '' === $icon_url ) {
			return '';
		}
		$home      = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		$icon      = '' !== $icon_url
			? '<img class="x402-pay-site-icon" src="' . esc_url( $icon_url ) . '" alt="" width="20" height="20">'
			: '';
		$name_html = '' !== $name
			? '<span class="x402-pay-site-name">' . esc_html( $name ) . '</span>'
			: '';
		$inner     = $icon . $name_html;
		if ( '' !== $home ) {
			return '<a class="x402-pay-site" href="' . esc_url( $home ) . '">' . $inner . '</a>';
		}
		return '<div class="x402-pay-site">' . $inner . '</div>';
	}

	/**
	 * Human-readable copy for each 402 error_code, or '' to render no error
	 * line at all. The bare initial 402 (`payment_required`) deliberately
	 * returns an empty string — the eyebrow + price card already convey
	 * the state, and rendering "payment_required" looks like an error to
	 * a visitor who hasn't tried to pay yet.
	 *
	 * The raw `error_code` is still exposed via a `data-x402-pay-error`
	 * attribute on the rendered element so devtools / extensions can read
	 * it without us cluttering the visible UI.
	 */
	private function error_message_for_visitor( string $error_code ): string {
		switch ( $error_code ) {
			case '':
			case 'payment_required':
				// Initial 402 — not an error from the visitor's perspective.
				return '';
			case 'invalid_signature_header':
				return __(
					'The payment data sent by your wallet was invalid. Try again.',
					'x402-pay'
				);
			case 'verify_failed':
				return __(
					'Your payment couldn’t be verified. Check your wallet and try again.',
					'x402-pay'
				);
			case 'settle_failed':
				return __(
					'Your payment couldn’t be settled on-chain. Try again in a moment.',
					'x402-pay'
				);
			default:
				return __( 'Something went wrong with the payment. Try again.', 'x402-pay' );
		}
	}

	/**
	 * Human-readable description of how long a successful payment grants
	 * access to the same path. Honest about the fact that the grant is a
	 * time-bound transient — not "one-time access" — and rounds to whatever
	 * unit reads naturally for the rule's TTL.
	 *
	 * Falls back to the generic "Access" label if the rule didn't carry a
	 * positive TTL (which would mean the grant won't actually be issued —
	 * see {@see GrantStore::issue()}).
	 */
	private function access_duration_label( int $ttl_seconds ): string {
		if ( $ttl_seconds <= 0 ) {
			return __( 'Access', 'x402-pay' );
		}
		if ( $ttl_seconds < HOUR_IN_SECONDS ) {
			$minutes = max( 1, (int) round( $ttl_seconds / MINUTE_IN_SECONDS ) );
			return sprintf(
				/* translators: %d: number of minutes the grant is valid for. */
				_n( 'Access for %d minute', 'Access for %d minutes', $minutes, 'x402-pay' ),
				$minutes
			);
		}
		if ( $ttl_seconds < DAY_IN_SECONDS ) {
			$hours = max( 1, (int) round( $ttl_seconds / HOUR_IN_SECONDS ) );
			return sprintf(
				/* translators: %d: number of hours the grant is valid for. */
				_n( 'Access for %d hour', 'Access for %d hours', $hours, 'x402-pay' ),
				$hours
			);
		}
		$days = max( 1, (int) round( $ttl_seconds / DAY_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: number of days the grant is valid for. */
			_n( 'Access for %d day', 'Access for %d days', $days, 'x402-pay' ),
			$days
		);
	}

	/**
	 * Render the funding hint that sits under the pay buttons. Asset and
	 * network labels are read from the live PaymentRequirements so the copy
	 * adapts to whichever facilitator is selected.
	 *
	 * @param array<string,mixed> $requirements
	 */
	private function build_fund_hint( array $requirements ): string {
		$asset_label   = trim( (string) ( $requirements['extra']['name'] ?? '' ) );
		$network_slug  = trim( (string) ( $requirements['network'] ?? '' ) );
		$network_label = '' !== $network_slug
			? ucwords( str_replace( '-', ' ', $network_slug ) )
			: '';

		if ( '' === $asset_label || '' === $network_label ) {
			return '';
		}

		return '<p class="x402-pay-hint" data-x402-pay-fund-hint>'
			. esc_html(
				sprintf(
					/* translators: 1: token name (e.g. USDC). 2: network name (e.g. Base, Base Sepolia). */
					__( "You'll need %1\$s on %2\$s to pay. Most wallets let you buy it in-app, or you can transfer it in from an exchange.", 'x402-pay' ),
					$asset_label,
					$network_label
				)
			)
			. '</p>';
	}

	/**
	 * Fetch the post title for the paywall request, or '' when no post is
	 * matched (e.g. archive pages or routes without a queried object).
	 */
	private function paywall_post_title( int $post_id ): string {
		if ( $post_id <= 0 || ! function_exists( 'get_post' ) ) {
			return '';
		}
		$post = get_post( $post_id );
		if ( ! is_object( $post ) || ! isset( $post->post_title ) ) {
			return '';
		}
		return trim( (string) $post->post_title );
	}

	/**
	 * Render the payment-provider buttons block. Each eligible provider gets a
	 * slot, then the host loader walks the slots once registrations are in.
	 * Returns an empty string if no providers are eligible, so the controller
	 * falls back to the developer-facing JSON-body hint.
	 *
	 * @param array<string,mixed> $request
	 * @param array<string,mixed> $requirements
	 */
	private function payment_providers_block( array $request, array $requirements ): string {
		// `add_query_arg( array() )` returns the current request URI (path + query
		// string), so the retry hits the exact URL that 402'd — critical when the
		// site uses Plain permalinks and posts are addressed via `?p=<id>`.
		$resource_url = $this->resource_url( $request );

		$providers = $this->providers->eligible(
			array(
				'requirements' => $requirements,
				'resource_url' => $resource_url,
				'request'      => $request,
			)
		);
		if ( empty( $providers ) ) {
			return '';
		}

		$context          = array(
			'requirements' => $requirements,
			'resourceUrl'  => $resource_url,
			'providers'    => array(),
		);
		$slots            = '';
		$provider_scripts = array();
		$seen_providers   = array();
		foreach ( $providers as $provider ) {
			$id = $this->sanitize_provider_id( (string) ( $provider['id'] ?? '' ) );
			if ( '' === $id ) {
				continue;
			}
			if ( isset( $seen_providers[ $id ] ) ) {
				continue;
			}
			$script_url = esc_url_raw( (string) ( $provider['script_url'] ?? '' ) );
			if ( '' === $script_url ) {
				continue;
			}
			$seen_providers[ $id ] = true;

			$context['providers'][ $id ] = array(
				'config' => $provider['config'],
			);
			$slots                      .= '<div data-x402-pay-provider="' . esc_attr( $id ) . '"></div>';
			$provider_scripts[ $id ]     = $script_url;
		}

		$context_json = wp_json_encode(
			$context,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( false === $context_json || '' === $slots || empty( $provider_scripts ) ) {
			return '';
		}

		$flow_block = '<div class="x402-pay-flow" data-x402-pay-flow hidden>'
			. '<span class="x402-pay-spinner" aria-hidden="true"></span>'
			. '<p class="x402-pay-status" id="x402-pay-status" role="status" aria-live="polite"></p>'
			. '</div>';

		$modal_title_id = 'x402-pay-modal-title';
		$modal_block    = '<div class="x402-pay-modal" data-x402-pay-modal hidden'
			. ' role="dialog" aria-modal="true" aria-labelledby="' . esc_attr( $modal_title_id ) . '">'
			. '<div class="x402-pay-modal__backdrop" data-x402-pay-modal-close></div>'
			. '<div class="x402-pay-modal__panel" role="document">'
			. '<h2 id="' . esc_attr( $modal_title_id ) . '" class="x402-pay-modal__title">'
			. esc_html__( 'Payment failed', 'x402-pay' )
			. '</h2>'
			. '<p class="x402-pay-modal__message" data-x402-pay-modal-message></p>'
			. '<button type="button" class="x402-pay-modal__close" data-x402-pay-modal-close>'
			. esc_html__( 'Close', 'x402-pay' )
			. '</button>'
			. '</div>'
			. '</div>';

		return '<div class="x402-pay-checkout">'
			. '<div class="x402-pay-providers" data-x402-pay-providers>' . $slots . '</div>'
			. $flow_block
			. $modal_block
			. $this->html_402_footer_assets( $context_json, $provider_scripts )
			. '</div>';
	}

	private function sanitize_provider_id( string $id ): string {
		$id = strtolower( trim( $id ) );
		return 1 === preg_match( '/^[a-z0-9_-]+$/', $id ) ? $id : '';
	}

	private function html_402_head_assets(): string {
		wp_register_style( self::PUBLIC_STYLE_HANDLE, false, array(), X402_PAY_VERSION );
		wp_enqueue_style( self::PUBLIC_STYLE_HANDLE );
		wp_add_inline_style( self::PUBLIC_STYLE_HANDLE, $this->html_402_css() );

		ob_start();
		wp_print_styles( array( self::PUBLIC_STYLE_HANDLE ) );
		return (string) ob_get_clean();
	}

	/**
	 * @param array<string,string> $provider_scripts Map of provider ID to script URL.
	 */
	private function html_402_footer_assets( string $context_json, array $provider_scripts ): string {
		$handles     = array( self::PUBLIC_HOST_HANDLE );
		$script_args = array(
			'strategy'  => 'defer',
			'in_footer' => false,
		);

		wp_register_script(
			self::PUBLIC_HOST_HANDLE,
			plugins_url( 'src/Payment/loader.js', X402_PAY_FILE ),
			array(),
			X402_PAY_VERSION,
			$script_args
		);
		wp_add_inline_script(
			self::PUBLIC_HOST_HANDLE,
			'window.x402PayPaymentContext = ' . $context_json . ';',
			'before'
		);
		wp_enqueue_script( self::PUBLIC_HOST_HANDLE );

		foreach ( $provider_scripts as $id => $url ) {
			$handle    = self::PROVIDER_HANDLE_PREFIX . $id;
			$handles[] = $handle;
			wp_register_script(
				$handle,
				$url,
				array( self::PUBLIC_HOST_HANDLE ),
				X402_PAY_VERSION,
				$script_args
			);
			wp_enqueue_script( $handle );
		}

		ob_start();
		wp_print_scripts( $handles );
		return (string) ob_get_clean();
	}

	private function html_402_css(): string {
		// Muted, deliberately quiet palette. Greyscale only — site-icon
		// colour is the one visual focal point so the paywall page never
		// fights with the host site's branding.
		return <<<'CSS'
	:root {
		--x402-pay-bg: #f5f5f4;
		--x402-pay-surface: #ffffff;
		--x402-pay-border: #e7e5e4;
		--x402-pay-text: #1c1917;
		--x402-pay-text-muted: #57534e;
		--x402-pay-text-faint: #a8a29e;
		--x402-pay-primary: #1c1917;
		--x402-pay-primary-text: #fafaf9;
	}
	* { box-sizing: border-box; }
	html, body { margin: 0; padding: 0; }
	body {
		font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", system-ui, sans-serif;
		font-size: 15px;
		line-height: 1.55;
		color: var(--x402-pay-text);
		background: var(--x402-pay-bg);
		min-height: 100vh;
		display: flex;
		justify-content: center;
		padding: 48px 16px;
	}
	.x402-pay-card {
		width: 100%;
		max-width: 440px;
		background: var(--x402-pay-surface);
		border: 1px solid var(--x402-pay-border);
		border-radius: 12px;
		padding: 28px 28px 24px;
		box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
	}
	.x402-pay-site {
		display: inline-flex;
		align-items: center;
		gap: 8px;
		font-size: 13px;
		font-weight: 500;
		color: var(--x402-pay-text-muted);
		text-decoration: none;
		margin-bottom: 24px;
	}
	a.x402-pay-site:hover { color: var(--x402-pay-text); }
	.x402-pay-site-icon {
		width: 20px;
		height: 20px;
		border-radius: 4px;
		display: block;
	}
	.x402-pay-headline { margin: 0 0 20px; }
	.x402-pay-eyebrow {
		font-size: 11px;
		font-weight: 600;
		letter-spacing: 0.06em;
		text-transform: uppercase;
		color: var(--x402-pay-text-faint);
		margin: 0 0 8px;
	}
	.x402-pay-title {
		font-size: 22px;
		line-height: 1.3;
		font-weight: 600;
		margin: 0 0 12px;
		color: var(--x402-pay-text);
	}
	.x402-pay-excerpt {
		color: var(--x402-pay-text-muted);
		margin: 0;
		display: -webkit-box;
		-webkit-line-clamp: 3;
		-webkit-box-orient: vertical;
		overflow: hidden;
	}
	.x402-pay-price-card {
		display: flex;
		align-items: baseline;
		justify-content: space-between;
		padding: 14px 16px;
		border: 1px solid var(--x402-pay-border);
		border-radius: 8px;
		margin-bottom: 16px;
		background: var(--x402-pay-bg);
	}
	.x402-pay-price-label {
		font-size: 13px;
		color: var(--x402-pay-text-muted);
	}
	.x402-pay-price-amount {
		font-size: 16px;
		font-weight: 600;
		color: var(--x402-pay-text);
		font-variant-numeric: tabular-nums;
	}
	.x402-pay-checkout { margin: 0; }
	.x402-pay-providers {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
	/* Each provider slot can render multiple children (e.g. the EVM-wallet
	   slot stacks detected wallets + a "or get a wallet" divider + install
	   links). Reproduce the parent gap so spacing stays consistent
	   regardless of slot child count. */
	.x402-pay-providers > div {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
	/* Social-login-style list row: each wallet/provider is one button with
	   its icon at the left and its name to the right. Equal weight across
	   providers — no "primary" CTA so detected EIP-6963 wallets and the
	   built-in providers all read the same. */
	.x402-pay-button {
		display: flex;
		align-items: center;
		gap: 12px;
		width: 100%;
		font: inherit;
		font-size: 14px;
		font-weight: 500;
		padding: 12px 14px;
		border: 1px solid var(--x402-pay-border);
		border-radius: 8px;
		background: var(--x402-pay-surface);
		color: var(--x402-pay-text);
		text-align: left;
		cursor: pointer;
		transition: border-color 0.15s ease, background 0.15s ease;
	}
	.x402-pay-button:hover {
		border-color: var(--x402-pay-text-faint);
		background: var(--x402-pay-bg);
	}
	.x402-pay-button:active { background: var(--x402-pay-border); }
	.x402-pay-button:disabled { opacity: 0.5; cursor: not-allowed; }
	.x402-pay-icon {
		display: inline-flex;
		flex-shrink: 0;
		width: 24px;
		height: 24px;
	}
	.x402-pay-icon svg, .x402-pay-icon img {
		width: 100%;
		height: 100%;
		display: block;
		border-radius: 6px;
	}
	.x402-pay-label { flex: 1; }
	/* Trailing meta slot — currently only used by the install-link variant
	   to render an "external link" arrow, but free for any provider that
	   wants a small trailing affordance (e.g. "scan QR" badge). */
	.x402-pay-meta {
		flex-shrink: 0;
		color: var(--x402-pay-text-faint);
		font-size: 13px;
	}
	/* Install-link variant — outbound link, not a payment action. Visually
	   secondary: tighter padding, smaller font, muted label colour. Icon
	   is the wallet's real official SVG (bundled with the plugin), not a
	   placeholder. text-decoration reset keeps anchor styles from leaking
	   through. */
	.x402-pay-button--install {
		padding: 10px 14px;
		font-size: 13px;
		text-decoration: none;
	}
	.x402-pay-button--install .x402-pay-label {
		color: var(--x402-pay-text-muted);
	}
	.x402-pay-button--install .x402-pay-icon {
		width: 20px;
		height: 20px;
	}
	/* Section divider rendered above the install links — only appears when
	   the EvmWallet provider has at least one suggested wallet that wasn't
	   announced via EIP-6963. The flanking lines are pseudo-elements so
	   the label sits centred. */
	.x402-pay-section-divider {
		display: flex;
		align-items: center;
		gap: 12px;
		color: var(--x402-pay-text-faint);
		font-size: 12px;
		text-transform: uppercase;
		letter-spacing: 0.06em;
		margin: 4px 0;
	}
	.x402-pay-section-divider::before,
	.x402-pay-section-divider::after {
		content: '';
		flex: 1;
		height: 1px;
		background: var(--x402-pay-border);
	}
	[hidden] { display: none !important; }
	.x402-pay-flow {
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: 12px;
		padding: 28px 16px;
		border: 1px solid var(--x402-pay-border);
		border-radius: 8px;
		background: var(--x402-pay-bg);
		text-align: center;
	}
	.x402-pay-spinner {
		width: 22px;
		height: 22px;
		border-radius: 50%;
		border: 2px solid var(--x402-pay-border);
		border-top-color: var(--x402-pay-primary);
		animation: x402-pay-spin 0.9s linear infinite;
	}
	@keyframes x402-pay-spin {
		to { transform: rotate(360deg); }
	}
	@media (prefers-reduced-motion: reduce) {
		.x402-pay-spinner { animation-duration: 3s; }
	}
	.x402-pay-status {
		color: var(--x402-pay-text);
		font-size: 14px;
		margin: 0;
	}
	.x402-pay-modal {
		position: fixed;
		inset: 0;
		display: flex;
		align-items: center;
		justify-content: center;
		padding: 16px;
		z-index: 2147483000;
	}
	.x402-pay-modal__backdrop {
		position: absolute;
		inset: 0;
		background: rgba(28, 25, 23, 0.55);
	}
	.x402-pay-modal__panel {
		position: relative;
		width: 100%;
		max-width: 380px;
		background: var(--x402-pay-surface);
		border: 1px solid var(--x402-pay-border);
		border-radius: 12px;
		padding: 24px;
		box-shadow: 0 12px 40px rgba(0, 0, 0, 0.18);
	}
	.x402-pay-modal__title {
		font-size: 16px;
		font-weight: 600;
		margin: 0 0 8px;
		color: var(--x402-pay-text);
	}
	.x402-pay-modal__message {
		color: var(--x402-pay-text-muted);
		font-size: 14px;
		margin: 0 0 20px;
		word-break: break-word;
	}
	.x402-pay-modal__close {
		font: inherit;
		font-size: 14px;
		font-weight: 500;
		padding: 10px 16px;
		border: 1px solid var(--x402-pay-primary);
		border-radius: 8px;
		background: var(--x402-pay-primary);
		color: var(--x402-pay-primary-text);
		cursor: pointer;
		min-width: 96px;
	}
	.x402-pay-modal__close:hover { opacity: 0.92; }
	.x402-pay-modal__close:focus-visible {
		outline: 2px solid var(--x402-pay-primary);
		outline-offset: 2px;
	}
	.x402-pay-hint {
		color: var(--x402-pay-text-muted);
		font-size: 12px;
		margin: 16px 0 0;
	}
	.x402-pay-error {
		color: var(--x402-pay-text);
		font-size: 13px;
		margin: 16px 0 0;
		padding: 12px 14px;
		border: 1px solid var(--x402-pay-border);
		border-radius: 8px;
		background: var(--x402-pay-bg);
	}
CSS;
	}

	/**
	 * Extract the opaque grant token from either the request header (CLI /
	 * scripts that capture the response header explicitly) or the
	 * `x402_pay_grant` cookie (browsers, sent automatically once issued).
	 *
	 * @param array{headers:array<string,string>} $request
	 */
	private function extract_grant_token( array $request ): string {
		$header = $this->sanitize_grant_token( $request['headers'][ self::GRANT_HEADER ] ?? '' );
		if ( '' !== $header ) {
			return $header;
		}
		// $_COOKIE is the only authoritative source — Plugin::collect_headers
		// doesn't fold cookies into the request shape (and shouldn't: cookies
		// have their own semantics).
		if ( ! isset( $_COOKIE[ self::GRANT_COOKIE ] ) || ! is_string( $_COOKIE[ self::GRANT_COOKIE ] ) ) {
			return '';
		}
		return $this->sanitize_grant_token( (string) wp_unslash( $_COOKIE[ self::GRANT_COOKIE ] ) );
	}

	/**
	 * Sanitize grant bearer tokens. Issued tokens are lowercase 64-char hex.
	 */
	private function sanitize_grant_token( mixed $token ): string {
		$token = sanitize_text_field( (string) $token );
		return preg_match( '/\A[a-f0-9]{64}\z/', $token ) ? $token : '';
	}

	/**
	 * The exact URL being paid for. WordPress bootstrap passes this as path +
	 * query; tests and older callers fall back to the historical path-only
	 * behavior.
	 *
	 * @param array<string,mixed> $request
	 */
	private function resource_url( array $request ): string {
		$resource = isset( $request['resource_url'] ) ? (string) $request['resource_url'] : '';
		return '' !== $resource ? $resource : home_url( (string) ( $request['path'] ?? '/' ) );
	}

	/**
	 * Scope grants to the exact paid resource when available so `/?p=1` does
	 * not unlock `/?p=2` on plain-permalink sites.
	 *
	 * @param array<string,mixed> $request
	 */
	private function grant_scope( array $request ): string {
		return isset( $request['resource_url'] ) && '' !== (string) $request['resource_url']
			? (string) $request['resource_url']
			: (string) ( $request['path'] ?? '' );
	}

	/**
	 * Stage the response header + Set-Cookie for a freshly-issued grant on
	 * the success-path response struct so {@see \X402Pay\Plugin} can
	 * emit them before WordPress renders the page.
	 *
	 * The cookie is `Secure; HttpOnly; SameSite=Strict` and `Max-Age` matches
	 * the rule TTL so the bypass disappears together with the server-side
	 * transient. `Path` is scoped to the paid URL so an unrelated path on
	 * the same site can't accidentally redeem it.
	 */
	private function emit_grant_response_headers( string $token, string $path, int $ttl ): void {
		$cookie_path = $this->sanitize_cookie_path( '' !== $path ? $path : '/' );
		$cookie      = sprintf(
			'%s=%s; Max-Age=%d; Path=%s; Secure; HttpOnly; SameSite=Strict',
			self::GRANT_COOKIE,
			rawurlencode( $token ),
			max( $ttl, 0 ),
			$cookie_path
		);
		$GLOBALS['x402_pay_response']['success_headers'][] = self::GRANT_HEADER . ': ' . $token;
		$GLOBALS['x402_pay_response']['success_headers'][] = 'Set-Cookie: ' . $cookie;
	}

	private function sanitize_cookie_path( string $path ): string {
		$path = '' !== $path && str_starts_with( $path, '/' ) ? $path : '/';
		return (string) preg_replace_callback(
			'/[\x00-\x20\x7f;]/',
			static fn ( array $cookie_path_char ): string => rawurlencode( $cookie_path_char[0] ),
			$path
		);
	}

	/**
	 * Pull the paying wallet from a decoded X-PAYMENT payload.
	 */
	private function extract_wallet( array $payload ): string {
		return (string) (
			$payload['payload']['authorization']['from']
			?? $payload['payload']['from']
			?? ''
		);
	}

	/**
	 * @param array{headers:array<string,string>} $request
	 */
	private function valid_paywall_probe_header( array $request ): bool {
		$token = (string) ( $request['headers'][ self::PROBE_HEADER ] ?? '' );
		if ( '' === $token ) {
			return false;
		}
		return (bool) wp_verify_nonce( $token, self::PROBE_NONCE_ACTION );
	}

	/**
	 * @param array{headers:array<string,string>} $request
	 */
	private function filtered_client_profile( array $request ): PaywallClientProfile {
		$h        = $request['headers'];
		$base     = PaywallClientProfile::classify(
			(string) ( $h['User-Agent'] ?? '' ),
			(string) ( $h['Accept'] ?? '' ),
			(string) ( $h['Sec-Fetch-Mode'] ?? '' ),
			(string) ( $h['Sec-Fetch-Dest'] ?? '' ),
			array_key_exists( 'X-Requested-With', $h ) ? (string) $h['X-Requested-With'] : null,
		);
		$filtered = apply_filters( self::CLIENT_PROFILE_FILTER, $base, $request );
		return $filtered instanceof PaywallClientProfile ? $filtered : $base;
	}
}
