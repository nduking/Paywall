<?php
/**
 * Atomic analytics counters.
 *
 * Stats used to live in single options that were read, incremented in PHP and written back on every
 * page view. Concurrent requests overwrote each other (lost counts) and every view rewrote an autoloaded
 * option. Counters now live in their own table and are incremented with one atomic SQL statement.
 *
 * The legacy option names are still readable: a pre_option filter rebuilds the old array shape from the
 * table, so existing dashboard code keeps working unchanged.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PressPaywall_Counters {

	const DB_VERSION     = '1';
	const VERSION_OPTION = 'aeropaywall_counters_db_version';
	const DAILY_KEEP     = 30; // days of daily traffic stats to keep

	/**
	 * Legacy option name => counter group.
	 */
	private static $groups = array(
		'aeropaywall_stats'          => 'daily',
		'aeropaywall_promo_stats'    => 'promo',
		'aeropaywall_discount_stats' => 'discount',
	);

	/**
	 * Metrics every bucket of a group is expected to have (readers rely on these keys).
	 */
	private static $metrics = array(
		'daily'    => array( 'views', 'blocked', 'members', 'guests' ),
		'promo'    => array( 'impressions', 'clicks' ),
		'discount' => array( 'clicks', 'registrations', 'subscriptions' ),
	);

	/**
	 * Per-request read cache.
	 */
	private static $cache = array();

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 1 );

		foreach ( self::$groups as $option => $group ) {
			add_filter( 'pre_option_' . $option, function ( $pre ) use ( $group ) {
				return PressPaywall_Counters::is_installed() ? PressPaywall_Counters::read_group( $group ) : $pre;
			} );
		}

		// Resetting stats from the dashboard (delete_option) clears the matching counters.
		add_action( 'delete_option', array( __CLASS__, 'on_delete_option' ) );

		add_action( 'presspaywall_daily_cron', array( __CLASS__, 'prune_daily' ) );
		add_action( 'aeropaywall_daily_cron', array( __CLASS__, 'prune_daily' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'aeropaywall_counters';
	}

	public static function is_installed() {
		return self::DB_VERSION === get_option( self::VERSION_OPTION );
	}

	/**
	 * Create the table and move existing option data into it (once).
	 */
	public static function maybe_install() {
		if ( self::is_installed() ) {
			return;
		}

		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE $table (
			grp varchar(20) NOT NULL,
			bucket varchar(64) NOT NULL,
			metric varchar(20) NOT NULL,
			value bigint(20) NOT NULL DEFAULT 0,
			PRIMARY KEY  (grp,bucket,metric)
		) $charset;" );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return; // Could not create the table; keep using the legacy options for now.
		}

		// Import legacy data. Not yet "installed", so these reads return the raw options.
		foreach ( self::$groups as $option => $group ) {
			$data = get_option( $option, array() );
			if ( ! is_array( $data ) ) {
				continue;
			}
			foreach ( $data as $bucket => $values ) {
				if ( ! is_array( $values ) ) {
					continue;
				}
				foreach ( self::$metrics[ $group ] as $metric ) {
					if ( ! empty( $values[ $metric ] ) ) {
						$wpdb->query( $wpdb->prepare(
							"INSERT INTO $table (grp, bucket, metric, value) VALUES (%s, %s, %s, %d) ON DUPLICATE KEY UPDATE value = VALUES(value)",
							$group,
							substr( (string) $bucket, 0, 64 ),
							$metric,
							(int) $values[ $metric ]
						) );
					}
				}
			}
			// Remove the old autoloaded option (on_delete_option ignores this while not installed).
			delete_option( $option );
		}

		update_option( self::VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Atomically add $by to a counter.
	 */
	public static function increment( $group, $bucket, $metric, $by = 1 ) {
		if ( ! self::is_installed() || ! isset( self::$metrics[ $group ] ) || ! in_array( $metric, self::$metrics[ $group ], true ) ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO $table (grp, bucket, metric, value) VALUES (%s, %s, %s, %d) ON DUPLICATE KEY UPDATE value = value + VALUES(value)",
			$group,
			substr( (string) $bucket, 0, 64 ),
			$metric,
			(int) $by
		) );
		unset( self::$cache[ $group ] );
	}

	/**
	 * Read a group in the legacy option shape: array( bucket => array( metric => value ) ).
	 */
	public static function read_group( $group ) {
		if ( isset( self::$cache[ $group ] ) ) {
			return self::$cache[ $group ];
		}
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT bucket, metric, value FROM $table WHERE grp = %s", $group ), ARRAY_A );

		$defaults = array_fill_keys( self::$metrics[ $group ], 0 );
		$out      = array();
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $out[ $row['bucket'] ] ) ) {
				$out[ $row['bucket'] ] = $defaults;
			}
			$out[ $row['bucket'] ][ $row['metric'] ] = (int) $row['value'];
		}

		if ( 'daily' === $group ) {
			ksort( $out );
			$out = array_slice( $out, -self::DAILY_KEEP, null, true );
		}

		self::$cache[ $group ] = $out;
		return $out;
	}

	/**
	 * delete_option() on a legacy stats option resets that counter group.
	 */
	public static function on_delete_option( $option ) {
		if ( ! isset( self::$groups[ $option ] ) || ! self::is_installed() ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( self::table(), array( 'grp' => self::$groups[ $option ] ), array( '%s' ) );
		unset( self::$cache[ self::$groups[ $option ] ] );
	}

	/**
	 * Drop daily traffic buckets older than the retention window.
	 */
	public static function prune_daily() {
		if ( ! self::is_installed() ) {
			return;
		}
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d', time() - ( self::DAILY_KEEP * DAY_IN_SECONDS ) );
		$table  = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE grp = 'daily' AND bucket < %s", $cutoff ) );
	}
}
