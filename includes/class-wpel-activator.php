<?php
/**
 * Fired during plugin activation / deactivation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPEL_Activator {

	/**
	 * dbDelta() is safe to re-run: it diffs the given schema against what
	 * exists and ALTERs in any missing columns/keys without touching data.
	 * Both activate() and the plugins_loaded version-check upgrade path
	 * (see maybe_upgrade()) share this so existing installs pick up schema
	 * changes without needing to deactivate/reactivate.
	 */
	public static function create_or_upgrade_table() {
		global $wpdb;
		$table   = WPEL_Mailgun_Monitor::table();
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				from_address VARCHAR(255) NULL,
				recipient TEXT NULL,
				subject TEXT NULL,
				headers LONGTEXT NULL,
				body LONGTEXT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				mailgun_message_id VARCHAR(255) NULL,
				error_message TEXT NULL,
				event_log LONGTEXT NULL,
				open_count INT UNSIGNED NOT NULL DEFAULT 0,
				first_opened_at DATETIME NULL,
				last_opened_at DATETIME NULL,
				unopened_alerted TINYINT UNSIGNED NOT NULL DEFAULT 0,
				source VARCHAR(191) NULL,
				source_page BIGINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				KEY status (status),
				KEY created_at (created_at),
				KEY mailgun_message_id (mailgun_message_id),
				KEY unopened_check (status, unopened_alerted, created_at),
				KEY source (source)
			) {$charset};"
		);
	}

	/**
	 * Runs on every plugins_loaded, before wpel_boot(). Cheap no-op after the
	 * first request following an update (single option read + string compare).
	 */
	public static function maybe_upgrade() {
		$previous = get_option( 'wpel_db_version' );
		if ( $previous === WPEL_VERSION ) {
			return;
		}
		self::create_or_upgrade_table();
		update_option( 'wpel_db_version', WPEL_VERSION, false );
		self::ensure_cron_scheduled();
		self::drop_alert_unopened();
		self::drop_unopened_channel();
		self::decouple_submission_texts( $previous );
		// Emails logged before this version had no due check booked.
		WPEL_Mailgun_Monitor::instance()->book_next_due_check();
	}

	/**
	 * Submission texts needed SMS alerts on in 2.2.19; they're now their own
	 * switch. A site that had them ticked with SMS alerts off wasn't getting
	 * them, so untick them there instead of starting to text on update.
	 * Runs once, on the update from 2.2.19 or earlier (the setting is new in
	 * 2.2.19, so there's nothing to do before it).
	 *
	 * @param string|false $previous wpel_db_version before this update.
	 */
	private static function decouple_submission_texts( $previous ) {
		if ( ! $previous || version_compare( $previous, '2.2.20', '>=' ) ) {
			return;
		}
		$o = get_option( WPEL_OPTION, array() );
		if ( ! is_array( $o ) || empty( $o['submission_texts'] ) || WPEL_Mailgun_Monitor::instance()->sms_enabled( $o ) ) {
			return;
		}
		$o['submission_texts'] = 0;
		update_option( WPEL_OPTION, $o );
	}

	/**
	 * Unopened alerts used to have a "Send by" choice (unopened_channel);
	 * they now always go by email, plus text when alert phone numbers are
	 * saved, so they run whenever open tracking is on. A site that had "Text message" picked
	 * with SMS off wasn't running the check at all: skip the emails already
	 * in the log there, so the first run doesn't alert about every old
	 * unopened email at once.
	 */
	private static function drop_unopened_channel() {
		$o = get_option( WPEL_OPTION, array() );
		if ( ! is_array( $o ) || ! array_key_exists( 'unopened_channel', $o ) ) {
			return;
		}
		$monitor = WPEL_Mailgun_Monitor::instance();
		if ( ! empty( $o['track_opens'] ) && 'sms' === $o['unopened_channel'] && ! $monitor->sms_enabled( $o ) ) {
			$monitor->skip_unopened_backlog();
		}
		unset( $o['unopened_channel'] );
		update_option( WPEL_OPTION, $o );
	}

	/**
	 * Unopened alerts used to have their own checkbox (alert_unopened); they
	 * now just follow open tracking. On a site that had the
	 * checkbox off, skip the emails already in the log, so the first run
	 * after updating doesn't text about every old unopened email at once.
	 */
	private static function drop_alert_unopened() {
		$o = get_option( WPEL_OPTION, array() );
		if ( ! is_array( $o ) || ! array_key_exists( 'alert_unopened', $o ) ) {
			return;
		}
		if ( empty( $o['alert_unopened'] ) ) {
			WPEL_Mailgun_Monitor::instance()->skip_unopened_backlog();
		}
		unset( $o['alert_unopened'] );
		update_option( WPEL_OPTION, $o );
	}

	private static function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( 'wpel_prune_logs' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpel_prune_logs' );
		}
		if ( ! wp_next_scheduled( 'wpel_check_unopened' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'wpel_check_unopened' );
		}
	}

	public static function activate() {
		self::create_or_upgrade_table();
		update_option( 'wpel_db_version', WPEL_VERSION, false );
		self::ensure_cron_scheduled();

		// Seed default settings if empty.
		$defaults = array(
			// Mailgun API sending (replaces WP Mail SMTP / any other SMTP plugin).
			// The webhook signing key isn't seeded: it's entered on the Sending
			// tab or defined in wp-config.php — see wpel_shared_credential().
			'sending_enabled'  => 1,
			'api_key'          => '',
			'domain'           => '',
			// Blank = resolved at send time (Site Title; SMTP login or admin
			// email), so values don't carry over from the boilerplate to clones.
			'from_email'       => '',
			'from_name'        => '',
			'force_from_name'  => 1,
			'force_from_email' => 1,
			'track_opens'      => 0,
			// SMTP fallback, used when the API above isn't set up. Shares the
			// From name/email above.
			'smtp_host'        => 'smtp.mailgun.org',
			'smtp_port'        => 587,
			'smtp_encryption'  => 'tls',
			'smtp_username'    => '',
			'smtp_password'    => '',
			// Logging + alerting.
			'alert_email'      => get_option( 'admin_email' ),
			'slack_webhook'    => '', // saved but currently unused -- Slack alerting is disabled and hidden
			// SMS via Twilio. sms_enabled is deliberately not seeded: a missing
			// key means "on if numbers are set" (see WPEL_Mailgun_Monitor::sms_enabled()),
			// which keeps texts going on sites upgraded from before the toggle.
			'twilio_account_sid' => '',
			'twilio_sid'         => '',
			'twilio_auth_token'  => '',
			'twilio_from_number' => '',
			'twilio_to_numbers'  => '',
			'retention_days'   => 30,
			'alert_temp_fail'  => 0,
			'outage_threshold' => 5,
			'outage_window'    => 15, // minutes
			// Unopened alerts run whenever track_opens is on, by email and by
			// text to the alert phone numbers (whether or not sms_enabled is).
			'unopened_hours'   => 24,
			// Second text for emails still unopened unopened_second_hours
			// after sending (always later than unopened_hours).
			'unopened_second'       => 0,
			'unopened_second_hours' => 48,
			// 'minutes' counts unopened_hours in minutes, for testing (the
			// secondary stays in hours); only where
			// WPEL_Mailgun_Monitor::minutes_allowed().
			'unopened_unit'         => 'hours',
			// "Watched emails" (a list of sources, see WPEL_Sources): the only
			// emails unopened alerts cover, and texted as soon as they're sent
			// with submission_texts on. Empty = neither kind of alert.
			'watched_sources'  => array(),
			'submission_texts' => 0,
		);
		$existing = get_option( WPEL_OPTION, array() );
		if ( is_array( $existing ) && ! isset( $existing['watched_sources'] ) ) {
			// Fold the older unopened_watch/submission_watch lists in, rather
			// than letting the empty default above replace them.
			$existing['watched_sources'] = WPEL_Sources::watched( $existing );
			unset( $existing['unopened_watch'], $existing['submission_watch'] );
		}
		if ( is_array( $existing ) && isset( $existing['force_from'] ) ) {
			// Carry the old combined "Force from address" over to both halves,
			// rather than letting the defaults above switch it back on.
			foreach ( array( 'name', 'email' ) as $which ) {
				$existing[ 'force_from_' . $which ] = wpel_force_from( $existing, $which ) ? 1 : 0;
			}
			unset( $existing['force_from'] );
		}
		update_option( WPEL_OPTION, array_merge( $defaults, is_array( $existing ) ? $existing : array() ) );
	}

	public static function deactivate() {
		$ts = wp_next_scheduled( 'wpel_prune_logs' );
		if ( $ts ) {
			wp_unschedule_event( $ts, 'wpel_prune_logs' );
		}
		$ts = wp_next_scheduled( 'wpel_check_unopened' );
		if ( $ts ) {
			wp_unschedule_event( $ts, 'wpel_check_unopened' );
		}
		wp_clear_scheduled_hook( WPEL_Mailgun_Monitor::MINUTE_CHECK_HOOK );
		wp_clear_scheduled_hook( WPEL_Mailgun_Monitor::DUE_CHECK_HOOK );
		// Scheduled by WPEL_Health_Report itself once reports are set up.
		wp_clear_scheduled_hook( WPEL_Health_Report::CRON_HOOK );
	}
}
