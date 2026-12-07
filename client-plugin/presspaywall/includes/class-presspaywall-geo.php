<?php
/**
 * Geo-pricing: visitors in the home country (Nigeria) see and pay in the home currency (NGN);
 * everyone else sees and pays in US dollars.
 *
 * Switched on per install with define( 'PRESSPAYWALL_GEO_PRICING', true ) (this site's presspaywall.php).
 * The visitor's country comes from Cloudflare's CF-IPCountry header (trusted only when the request really
 * came through Cloudflare), or from a GeoIP module on the server (GEOIP_COUNTRY_CODE / MM_COUNTRY_CODE),
 * or from the aeropaywall_visitor_country filter. If the country is unknown, the home currency is used.
 *
 * @package presspaywall
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Geo {

	const HOME_COUNTRY     = 'NG';
	const HOME_CURRENCY    = 'NGN';
	const FOREIGN_CURRENCY = 'USD';

	/** @var string|null Per-request cache of the visitor's country. */
	private static $country = null;

	public static function init() {
		if ( self::enabled() ) {
			add_action( 'template_redirect', array( __CLASS__, 'prevent_caching_pricing_pages' ), 1 );
		}
	}

	public static function enabled() {
		return defined( 'PRESSPAYWALL_GEO_PRICING' ) && PRESSPAYWALL_GEO_PRICING;
	}

	/**
	 * Visitor's two-letter country code, or '' if unknown.
	 */
	public static function visitor_country() {
		if ( null !== self::$country ) {
			return self::$country;
		}

		$country = '';
		if ( ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) && class_exists( 'PressPaywall_Paywall' ) && PressPaywall_Paywall::request_is_from_cloudflare() ) {
			$country = (string) $_SERVER['HTTP_CF_IPCOUNTRY'];
		} elseif ( ! empty( $_SERVER['GEOIP_COUNTRY_CODE'] ) ) { // Apache mod_geoip (set by the server, not the client)
			$country = (string) $_SERVER['GEOIP_COUNTRY_CODE'];
		} elseif ( ! empty( $_SERVER['MM_COUNTRY_CODE'] ) ) {    // Apache mod_maxminddb convention
			$country = (string) $_SERVER['MM_COUNTRY_CODE'];
		}

		$country = strtoupper( trim( (string) apply_filters( 'aeropaywall_visitor_country', $country ) ) );

		// XX = unknown, T1 = Tor (Cloudflare codes): treat as unknown.
		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) || in_array( $country, array( 'XX', 'T1' ), true ) ) {
			$country = '';
		}
		return self::$country = $country;
	}

	/** For tests: forget the cached country. */
	public static function reset() {
		self::$country = null;
	}

	/** True when the visitor is known to be outside the home country. */
	public static function is_foreign_visitor() {
		$country = self::visitor_country();
		return '' !== $country && self::HOME_COUNTRY !== $country;
	}

	/**
	 * Currency this visitor sees and pays in. With geo-pricing off, the site's default (b2c_currency).
	 */
	public static function currency( $settings = null ) {
		if ( ! self::enabled() ) {
			$settings = is_array( $settings ) ? $settings : get_option( 'aeropaywall_settings', array() );
			return isset( $settings['b2c_currency'] ) ? strtoupper( $settings['b2c_currency'] ) : 'USD';
		}
		return self::is_foreign_visitor() ? self::FOREIGN_CURRENCY : self::HOME_CURRENCY;
	}

	/** Whether the visitor may choose a different currency (only when geo-pricing is off). */
	public static function currency_locked() {
		return self::enabled();
	}

	/**
	 * Whether a payment collected in $currency is acceptable from this visitor.
	 * Visitors outside the home country must pay in the foreign currency (USD): paying in the
	 * cheaper home currency from abroad is refused.
	 *
	 * @param string      $currency Currency collected.
	 * @param string|null $country  Country the reader paid from; null = this visitor.
	 */
	public static function payment_currency_allowed( $currency, $country = null ) {
		if ( ! self::enabled() ) {
			return true;
		}
		// $country: where the reader paid from, when the check runs outside their visit (webhooks).
		$country = null === $country ? self::visitor_country() : strtoupper( (string) $country );
		$foreign = '' !== $country && self::HOME_COUNTRY !== $country;
		return ! ( $foreign && strtoupper( (string) $currency ) !== self::FOREIGN_CURRENCY );
	}

	public static function symbol( $currency ) {
		$symbols = array( 'NGN' => '₦', 'USD' => '$', 'EUR' => '€', 'GBP' => '£' );
		$currency = strtoupper( (string) $currency );
		return isset( $symbols[ $currency ] ) ? $symbols[ $currency ] : '$';
	}

	/**
	 * Prices differ by visitor, so pages showing prices or checkout must never be served from a
	 * page cache (one visitor's currency would be shown to the next).
	 */
	public static function prevent_caching_pricing_pages() {
		if ( ! is_singular() ) {
			return;
		}
		$content = (string) get_post_field( 'post_content', get_queried_object_id() );
		if ( preg_match( '/\[(presspaywall|aeropaywall)_(pricing|signup|profile)/', $content ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}
	}
}

if ( ! class_exists( 'AeroPaywall_Geo' ) ) {
	class_alias( 'PressPaywall_Geo', 'AeroPaywall_Geo' );
}
