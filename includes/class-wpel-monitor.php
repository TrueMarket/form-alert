<?php
/**
 * Core monitor: pre-send capture, send-time enrich, webhook reconcile,
 * failure handling/alerting, and log table access.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPEL_Mailgun_Monitor {

	/** @var WPEL_Mailgun_Monitor */
	private static $instance;

	/** Marker header we add to our own alert emails so we never log/alert on them (loop guard). */
	const SKIP_HEADER = 'X-WPEL-Skip: 1';

	/**
	 * Mailgun user variable WPEL_Mailer attaches to our alert emails. Mailgun
	 * sends it back in every webhook event for that message, so handle_webhook()
	 * can tell our alerts apart (the SKIP_HEADER itself never reaches Mailgun).
	 */
	const ALERT_VARIABLE = 'wpel_alert';

	/** Subject prefix of our failure alert emails, see handle_failure(). */
	const ALERT_SUBJECT_PREFIX = '[Form Alert] Send failure on ';

	/** Alert subject prefix from before the rename to Form Alert, still matched by handle_webhook(). */
	const LEGACY_ALERT_SUBJECT_PREFIX = '[Mailgun Watch] Send failure on ';

	/** Option key holding recent-failure timestamps used for outage detection. */
	const FAILWIN_OPTION = 'wpel_recent_failures';

	/** Option key tracking recent failure alerts by recipient + reason, see claim_failure_group(). */
	const GROUPS_OPTION = 'wpel_alert_groups';

	/** Seconds after a failure alert during which identical failures aren't alerted again. */
	const GROUP_WINDOW = 3600;

	/** Option key tracking this hour's alert texts, see apply_sms_limit(). */
	const SMS_LIMIT_OPTION = 'wpel_sms_limit';

	/** Most alert texts sent per hour (filterable: wpel_sms_max_per_hour). */
	const SMS_MAX_PER_HOUR = 10;

	/** Seconds an identical form email counts as a duplicate submission (filterable: wpel_duplicate_window), see find_duplicate(). */
	const DUPLICATE_WINDOW = 120;

	/** Cron hook for the every-minute unopened check, scheduled only while the first threshold is in minutes (see unopened_unit()). */
	const MINUTE_CHECK_HOOK = 'wpel_check_unopened_minutely';

	/** Cron hook for the one-off check booked for when the next unopened alert falls due, see book_next_due_check(). */
	const DUE_CHECK_HOOK = 'wpel_check_unopened_due';

	/** Seconds after an alert falls due that its check is booked for, so the email is safely past its threshold when it runs. */
	const DUE_MARGIN = 5;

	/**
	 * How far along its life each status is, so a late event can't move a row
	 * back (see advance_status()). Equal stages may replace each other: a
	 * message to several recipients can be delivered to one and fail for
	 * another, and the last event wins, as before.
	 */
	const STATUS_STAGES = array(
		'pending'    => 0,
		'sent'       => 1,
		'temp-fail'  => 2,
		'delivered'  => 3,
		'failed'     => 3,
		'complained' => 4,
	);

	/**
	 * Row id created in the wp_mail filter, consumed by WPEL_Mailer's pre_wp_mail
	 * hook. The two fire in sequence within a single wp_mail() call ('wp_mail'
	 * filter, then 'pre_wp_mail' filter), so this hands the just-created row to
	 * the mailer that knows the real Mailgun send outcome and message id. When
	 * the mailer declines (SMTP fallback / default transport), it's consumed
	 * later in the same wp_mail() call by on_local_success() / on_local_failure().
	 *
	 * @var int
	 */
	private $last_row_id = 0;

	/**
	 * True while the current wp_mail() call is one of our own alert emails
	 * (SKIP_HEADER), so the local success/failure handlers ignore it — a
	 * failed alert email must never raise another alert.
	 *
	 * @var bool
	 */
	private $last_is_skip = false;

	/**
	 * True while the current wp_mail() call repeats a form email sent moments
	 * ago (see find_duplicate()), so WPEL_Mailer::send() drops it instead of
	 * sending it again.
	 *
	 * @var bool
	 */
	private $last_is_duplicate = false;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Capture + result hooks. wp_mail_succeeded/wp_mail_failed only fire
		// natively for sends that go through PHPMailer (i.e. when WPEL_Mailer
		// declines a send and it goes out via the SMTP fallback or WordPress's
		// default transport); Mailgun API send results are reported directly by
		// WPEL_Mailer via mark_sent() / mark_failed_and_alert().
		add_filter( 'wp_mail', array( $this, 'capture_outgoing' ), 99 );
		add_action( 'wp_mail_succeeded', array( $this, 'on_local_success' ), 10, 1 );
		add_action( 'wp_mail_failed', array( $this, 'on_local_failure' ), 10, 1 );
		// Last, so it sees the From that WPEL_Mailer::configure_smtp() settled on.
		add_action( 'phpmailer_init', array( $this, 'capture_phpmailer_from' ), PHP_INT_MAX );

		// Webhook endpoint.
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Cron pruning + unopened-email sweep.
		add_action( 'wpel_prune_logs', array( $this, 'prune_logs' ) );
		add_action( 'wpel_check_unopened', array( $this, 'check_unopened' ) );
		add_action( self::MINUTE_CHECK_HOOK, array( $this, 'check_unopened_minutely' ) );
		add_action( self::DUE_CHECK_HOOK, array( $this, 'check_unopened' ) );
		add_filter( 'cron_schedules', array( $this, 'add_minute_schedule' ) );
		// A changed threshold or watch list moves when the next alert is due.
		add_action( 'update_option_' . WPEL_OPTION, array( $this, 'book_next_due_check' ), 10, 0 );
	}

	/* -------------------------------------------------------------------- */
	/* Schema helper                                                          */
	/* -------------------------------------------------------------------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wpel_email_log';
	}

	private function opt( $key, $fallback = '' ) {
		$o = get_option( WPEL_OPTION, array() );
		return isset( $o[ $key ] ) ? $o[ $key ] : $fallback;
	}

	/**
	 * The given settings array, or the saved one when null — lets the
	 * settings page ask the same questions of the values being saved and
	 * the ones they replace (see WPEL_Admin::sanitize_settings()).
	 */
	private function settings( $o ) {
		if ( null === $o ) {
			$o = get_option( WPEL_OPTION, array() );
		}
		return is_array( $o ) ? $o : array();
	}

	/* -------------------------------------------------------------------- */
	/* Path 1: local pre-send capture                                        */
	/* -------------------------------------------------------------------- */

	/**
	 * Filters wp_mail args: logs a pending row and stashes its id for WPEL_Mailer's
	 * pre_wp_mail hook (which fires immediately after this) to enrich with the
	 * real send outcome and Mailgun's message id.
	 *
	 * We do NOT modify the message here — no header injection.
	 *
	 * @param array $args to, subject, message, headers, attachments
	 * @return array unchanged
	 */
	public function capture_outgoing( $args ) {
		// Reset first so a skipped (alert) email or a non-wp_mail send can't leave
		// a stale id for the next pre_wp_mail call (WPEL_Mailer::send()) to mis-attribute.
		$this->last_row_id       = 0;
		$this->last_is_skip      = false;
		$this->last_is_duplicate = false;

		// Normalize headers to an array of strings (for logging only).
		$headers = isset( $args['headers'] ) ? $args['headers'] : array();
		if ( is_string( $headers ) ) {
			$headers = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r\n", "\n", $headers ) ) ) );
		} elseif ( ! is_array( $headers ) ) {
			$headers = array();
		}

		// Never log our own alert emails (loop guard). Leaves last_row_id at 0 so
		// WPEL_Mailer::send() skips logging/alerting for this message.
		foreach ( $headers as $h ) {
			if ( stripos( $h, 'X-WPEL-Skip' ) === 0 ) {
				$this->last_is_skip = true;
				return $args;
			}
		}

		$to = isset( $args['to'] ) ? $args['to'] : '';
		if ( is_array( $to ) ) {
			$to = implode( ', ', $to );
		}

		$source  = WPEL_Sources::instance()->current();
		$subject = isset( $args['subject'] ) ? (string) $args['subject'] : '';
		$body    = isset( $args['message'] ) ? (string) $args['message'] : '';

		// The same submission arriving twice: not sent, logged or texted again.
		$original = $this->find_duplicate( $source['source'], $to, $subject, $body );
		if ( $original ) {
			$this->last_is_duplicate = true;
			$this->log_event( $original, 'duplicate_suppressed' );
			return $args;
		}

		$this->last_row_id = $this->insert_row(
			array(
				'recipient'   => $to,
				'subject'     => $subject,
				'headers'     => wp_json_encode( $headers ),
				'body'        => $body,
				'status'      => 'pending',
				'source'      => $source['source'],
				'source_page' => $source['page'],
			)
		);

		$this->notify_submission( $this->last_row_id, $to, $headers, $source );

		// Make sure a check runs when this email's unopened alert falls due.
		if ( WPEL_Sources::is_watched( $source['source'] ) && $this->unopened_alerts_enabled() ) {
			$this->book_due_check( time() + $this->unopened_first_seconds() + self::DUE_MARGIN );
		}

		return $args;
	}

	/**
	 * Consume (read and reset) the row id created a moment earlier in
	 * capture_outgoing(). Called once by WPEL_Mailer's pre_wp_mail hook per
	 * wp_mail() call. Returns 0 for sends that capture_outgoing chose not to
	 * log (our own alert emails, see SKIP_HEADER).
	 *
	 * @return int
	 */
	public function consume_last_row_id() {
		$row_id             = (int) $this->last_row_id;
		$this->last_row_id  = 0;
		$this->last_is_skip = false;
		return $row_id;
	}

	/**
	 * Whether the wp_mail() call in progress is a duplicate that
	 * capture_outgoing() chose not to log; reads and resets the flag. Called
	 * once per wp_mail() call by WPEL_Mailer's pre_wp_mail hook.
	 *
	 * @return bool
	 */
	public function consume_duplicate() {
		$is_duplicate            = $this->last_is_duplicate;
		$this->last_is_duplicate = false;
		return $is_duplicate;
	}

	/**
	 * A form email identical to this one (same form email, recipient,
	 * subject and message) sent in the last DUPLICATE_WINDOW seconds: the
	 * same submission arriving twice, usually a double-clicked submit button
	 * (HTML Forms doesn't disable it while the form is sending). A failed one
	 * doesn't count, so a retry after a failure still goes out. Only form
	 * plugin emails are checked; anything else may legitimately repeat.
	 *
	 * @return int The earlier row's id, or 0.
	 */
	private function find_duplicate( $source, $to, $subject, $body ) {
		global $wpdb;
		$window = (int) apply_filters( 'wpel_duplicate_window', self::DUPLICATE_WINDOW );
		if ( $window <= 0 || ! WPEL_Sources::is_form( $source ) ) {
			return 0;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, body FROM " . self::table() . "
				 WHERE source = %s AND recipient = %s AND subject = %s AND status <> 'failed' AND created_at >= %s
				 ORDER BY id DESC LIMIT 10",
				$source,
				$to,
				$subject,
				$this->local_mysql_time( time() - $window )
			)
		);
		// Compared here rather than in SQL, where the column's collation would
		// ignore case and trailing spaces.
		foreach ( (array) $rows as $row ) {
			if ( (string) $row->body === $body ) {
				return (int) $row->id;
			}
		}
		return 0;
	}

	/**
	 * Stamps the From address a message actually went out with, which can
	 * differ from the caller's From header when "Force from" is on. A query of
	 * its own, so a site whose table hasn't gained the column yet only loses
	 * this, not the status update alongside it.
	 *
	 * @param int    $row_id
	 * @param string $from "Name <email>" or a bare address.
	 */
	public function record_sender( $row_id, $from ) {
		global $wpdb;
		if ( ! $row_id || '' === (string) $from ) {
			return;
		}
		$wpdb->update( self::table(), array( 'from_address' => (string) $from ), array( 'id' => $row_id ) );
	}

	/**
	 * phpmailer_init callback: records the From of a send going out through
	 * PHPMailer (SMTP fallback or WordPress's default transport). The row id
	 * is only peeked at here; on_local_success / on_local_failure consume it.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer
	 */
	public function capture_phpmailer_from( $phpmailer ) {
		if ( $this->last_is_skip || ! $this->last_row_id ) {
			return;
		}
		$this->record_sender(
			$this->last_row_id,
			$phpmailer->FromName ? "{$phpmailer->FromName} <{$phpmailer->From}>" : $phpmailer->From
		);
	}

	/**
	 * Called by WPEL_Mailer after Mailgun's API accepts a message. Stamps the
	 * assigned message id onto the row so the async delivery webhook can
	 * correlate by message id with no ambiguity.
	 *
	 * Deliberately does NOT count as a "success" for outage detection — API
	 * acceptance isn't delivery confirmation; only the webhook's `delivered`
	 * event resets the outage window (see handle_webhook / record_success).
	 *
	 * @param int    $row_id
	 * @param string $message_id
	 */
	public function mark_sent( $row_id, $message_id ) {
		$fields = array();
		if ( $message_id ) {
			$fields['mailgun_message_id'] = $this->normalize_message_id( $message_id );
		}
		$this->update_row( $row_id, $fields, 'mailgun_api: accepted' );
		// A fast delivery's webhook can beat this here, matched by recipient + subject.
		$this->advance_status( $row_id, 'sent' );
	}

	/**
	 * Called by WPEL_Mailer when the Mailgun API send itself fails. Marks the
	 * row failed and runs it through the same alerting path as every other
	 * failure source (dedupes with a webhook failure for the same row via the
	 * shared 'send:<row_id>' key).
	 *
	 * @param int    $row_id
	 * @param string $recipient
	 * @param string $subject
	 * @param string $error_message
	 * @param string $source
	 */
	public function mark_failed_and_alert( $row_id, $recipient, $subject, $error_message, $source = 'Mailgun API send' ) {
		$this->update_row(
			$row_id,
			array(
				'status'        => 'failed',
				'error_message' => $error_message,
			),
			$source
		);

		$this->handle_failure(
			array(
				'recipient'  => $recipient,
				'subject'    => $subject,
				'reason'     => $error_message,
				'source'     => $source,
				'row_id'     => $row_id,
				'dedupe_key' => 'send:' . $row_id, // dedupes with a later webhook failure for the same row
			)
		);
	}

	/** Mailgun's API returns the id wrapped in angle brackets; webhooks send it bare. */
	private function normalize_message_id( $id ) {
		return trim( (string) $id, " \t\n\r<>" );
	}

	/**
	 * PHPMailer accepted the message: the SMTP fallback (or WordPress's default
	 * transport) handed it off. That's as far as these sends can be followed —
	 * there's no webhook for the shared SMTP domain — so 'sent' is final.
	 *
	 * Unlike Mailgun API acceptance, an SMTP handoff does count as a success
	 * for outage detection: it's the only success signal SMTP sends ever get,
	 * and without it a few scattered failures would look like a total outage.
	 * PHP mail() returning true proves nothing, so the default transport doesn't.
	 *
	 * @param array $mail_data to, subject, message, headers, attachments.
	 */
	public function on_local_success( $mail_data ) {
		$is_skip = $this->last_is_skip;
		$row_id  = $this->consume_last_row_id();
		if ( $is_skip || ! $row_id ) {
			return;
		}

		if ( 'smtp' === WPEL_Mailer::instance()->transport() ) {
			$this->update_row( $row_id, array( 'status' => 'sent' ), 'smtp: accepted' );
			$this->record_success();
		} else {
			$this->update_row( $row_id, array( 'status' => 'sent' ), 'wp_mail: sent' );
		}
	}

	/**
	 * Immediate, local (PHP-level) send failure. Only fires for sends that went
	 * through PHPMailer — i.e. WPEL_Mailer declined to handle this send and it
	 * went out via the SMTP fallback or WordPress's default transport (Mailgun
	 * API failures are reported directly via WPEL_Mailer::send() ->
	 * mark_failed_and_alert(), which never reaches this handler). A strong
	 * signal the site may be unable to send at all.
	 *
	 * @param WP_Error $error
	 */
	public function on_local_failure( $error ) {
		// One of our own alert emails failing must not raise another alert
		// (which would send another alert email, which would fail, ...).
		$is_skip = $this->last_is_skip;
		$row_id  = $this->consume_last_row_id();
		if ( $is_skip ) {
			return;
		}

		$mailer = WPEL_Mailer::instance();
		$smtp   = 'smtp' === $mailer->transport();
		$source = $smtp ? 'SMTP send (' . $mailer->smtp_host() . ')' : 'local wp_mail_failed';

		$data       = $error->get_error_data();
		$to         = '';
		$subject    = '';
		if ( is_array( $data ) ) {
			$to      = isset( $data['to'] ) ? ( is_array( $data['to'] ) ? implode( ', ', $data['to'] ) : $data['to'] ) : '';
			$subject = isset( $data['subject'] ) ? $data['subject'] : '';
		}
		$message = $error->get_error_message();

		// Attach to the row captured for this send, else the most recent matching
		// pending row; otherwise log a new failed row.
		if ( ! $row_id || ! $this->row_exists( $row_id ) ) {
			$row_id = $this->find_recent_pending( $to, $subject );
		}
		if ( $row_id ) {
			$this->update_row(
				$row_id,
				array(
					'status'        => 'failed',
					'error_message' => $message,
				),
				( $smtp ? 'smtp: ' : 'local_failure: ' ) . $message
			);
		} else {
			$row_id = $this->insert_row(
				array(
					'recipient'     => $to,
					'subject'       => $subject,
					'status'        => 'failed',
					'error_message' => $message,
				)
			);
		}

		$this->handle_failure(
			array(
				'recipient'  => $to,
				'subject'    => $subject,
				'reason'     => $message,
				'source'     => $source,
				'row_id'     => $row_id,
				'dedupe_key' => 'send:' . $row_id, // shares the key space WPEL_Mailer uses for the same row
			)
		);
	}

	/* -------------------------------------------------------------------- */
	/* Path 2: Mailgun webhook reconcile                                     */
	/* -------------------------------------------------------------------- */

	public function register_routes() {
		register_rest_route(
			'wpel/v1',
			'/mailgun-webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_webhook' ),
				'permission_callback' => '__return_true', // We verify Mailgun's signature ourselves.
			)
		);
	}

	public function handle_webhook( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		if ( empty( $payload ) || ! is_array( $payload ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid payload' ), 400 );
		}

		if ( ! $this->verify_signature( isset( $payload['signature'] ) ? $payload['signature'] : array() ) ) {
			WPEL_Health_Report::mark( 'webhook_rejected' );
			return new WP_REST_Response( array( 'error' => 'bad signature' ), 403 );
		}
		// Any verified event proves webhooks reach this site, including the
		// ones ignored below.
		WPEL_Health_Report::mark( 'webhook' );

		$event = isset( $payload['event-data'] ) ? $payload['event-data'] : array();
		$type  = isset( $event['event'] ) ? $event['event'] : '';

		// The SMTP fallback domain is shared by every site, and the signing key
		// is account-wide, so a webhook registered on that domain would deliver
		// (validly signed) events for every site's SMTP mail here — and the
		// "create a fresh row" fallback below would fill this site's log with
		// them. Acknowledge with a 200 so Mailgun doesn't retry, but drop them.
		$event_domain = $this->event_sending_domain( $event );
		$smtp_domain  = WPEL_Mailer::instance()->smtp_domain();
		$api_domain   = strtolower( trim( (string) $this->opt( 'domain', '' ) ) );
		if ( $event_domain && $event_domain === $smtp_domain && $event_domain !== $api_domain ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'smtp fallback domain' ), 200 );
		}

		$recipient  = isset( $event['recipient'] ) ? $event['recipient'] : '';
		$message_id = isset( $event['message']['headers']['message-id'] ) ? $this->normalize_message_id( $event['message']['headers']['message-id'] ) : '';
		$subject    = isset( $event['message']['headers']['subject'] ) ? $event['message']['headers']['subject'] : '';
		$severity   = isset( $event['severity'] ) ? $event['severity'] : '';
		$reason     = isset( $event['delivery-status']['message'] ) ? $event['delivery-status']['message'] : ( isset( $event['reason'] ) ? $event['reason'] : '' );

		// Events for our own alert emails. These are never logged at send time,
		// so a failure here would match no row, get logged as a new one and
		// raise another alert email — which, if the alert address is bouncing,
		// fails too, endlessly. The subject check covers alerts sent before the
		// ALERT_VARIABLE tag existed.
		if ( ! empty( $event['user-variables'][ self::ALERT_VARIABLE ] ) || 0 === strpos( $subject, self::ALERT_SUBJECT_PREFIX ) || 0 === strpos( $subject, self::LEGACY_ALERT_SUBJECT_PREFIX ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'alert email' ), 200 );
		}

		// UPSERT resolution: message id (stamped at send time) -> recent unlinked
		// row by recipient+subject (covers the case where send_after didn't fire) ->
		// create a fresh row from the webhook payload. Shared by every event type,
		// including 'opened' below.
		$row_id = 0;
		if ( $message_id ) {
			$row_id = $this->find_by_message_id( $message_id );
		}
		if ( ! $row_id ) {
			$row_id = $this->find_recent_unlinked( $recipient, $subject );
		}

		// 'opened' can fire long after (and possibly many times after) 'delivered',
		// so it must not clobber the delivery status — record it on its own
		// counters instead and skip the status upsert below entirely. A row that
		// can't be matched (e.g. already pruned) is silently dropped: with no send
		// row to attach to, there's nothing useful to log.
		if ( 'opened' === $type ) {
			$sent_at = $row_id ? $this->row_created_at( $row_id ) : null;
			if ( null !== $sent_at ) {
				$bot    = $this->open_bot( $event );
				$detail = $this->describe_open( $event, $sent_at );
				// A bot open isn't counted, so the email can still be alerted as
				// missed; it's kept on the timeline so it's clear why Opens
				// stayed at 0. Either way the entry says who and what opened it.
				$this->record_open( $row_id, ( '' === $bot ? 'opened' : 'automatic_open: ' . $bot ) . $detail, '' === $bot );
			}
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		// Map Mailgun event -> our status.
		$is_failure = false;
		switch ( $type ) {
			case 'delivered':
				$status = 'delivered';
				$this->record_success(); // resets outage window
				break;
			case 'accepted':
				$status = 'sent';
				break;
			case 'failed':
				if ( 'temporary' === $severity ) {
					$status     = 'temp-fail';
					$is_failure = (bool) $this->opt( 'alert_temp_fail', 0 );
				} else {
					$status     = 'failed';
					$is_failure = true;
				}
				break;
			case 'complained':
				$status = 'complained';
				break;
			default:
				$status = $type ? $type : 'unknown';
		}

		$fields = array(
			'status'             => $status,
			'mailgun_message_id' => $message_id,
		);
		if ( $reason ) {
			$fields['error_message'] = $reason;
		}

		if ( $row_id && $this->row_exists( $row_id ) ) {
			// Logged in the timeline either way, but the status only moves forward.
			unset( $fields['status'] );
			$this->update_row( $row_id, $fields, $type . ( $severity ? ':' . $severity : '' ) );
			$this->advance_status( $row_id, $status );
		} else {
			$fields['recipient'] = $recipient;
			$fields['subject']   = $subject;
			$row_id              = $this->insert_row( $fields, $type );
			if ( ! empty( $event['message']['headers']['from'] ) ) {
				$this->record_sender( $row_id, $event['message']['headers']['from'] );
			}
		}

		if ( $is_failure ) {
			$this->handle_failure(
				array(
					'recipient'  => $recipient,
					'subject'    => $subject,
					'reason'     => $reason ? $reason : ( $type . ' / ' . $severity ),
					'source'     => 'Mailgun webhook (' . $type . ')',
					'row_id'     => $row_id,
					// Distinct phase from the send-time failure: an accepted message
					// that bounces later is genuinely new information and should alert.
					'dedupe_key' => 'delivery:' . $row_id . ':' . $type,
				)
			);
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Sending domain a webhook event belongs to, from the envelope sender
	 * (Mailgun's bounce address on the sending domain), else the From header.
	 * Lowercased; '' when neither is present.
	 */
	private function event_sending_domain( $event ) {
		$address = '';
		if ( ! empty( $event['envelope']['sender'] ) ) {
			$address = (string) $event['envelope']['sender'];
		} elseif ( ! empty( $event['message']['headers']['from'] ) ) {
			$address = (string) $event['message']['headers']['from'];
		}
		$at = strrpos( $address, '@' );
		return false === $at ? '' : strtolower( trim( substr( $address, $at + 1 ), " \t<>\"'" ) );
	}

	/**
	 * Verify Mailgun's HMAC signature: hexdigest = HMAC-SHA256(key, timestamp + token).
	 * Also rejects stale timestamps to blunt replay attacks.
	 */
	private function verify_signature( $sig ) {
		$key = wpel_shared_credential( 'WPEL_MAILGUN_SIGNING_KEY', 'signing_key' );
		if ( ! $key ) {
			// No key configured => refuse rather than trust unsigned input.
			return false;
		}
		if ( empty( $sig['timestamp'] ) || empty( $sig['token'] ) || empty( $sig['signature'] ) ) {
			return false;
		}
		if ( abs( time() - (int) $sig['timestamp'] ) > 15 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$computed = hash_hmac( 'sha256', $sig['timestamp'] . $sig['token'], $key );
		return hash_equals( $computed, (string) $sig['signature'] );
	}

	/* -------------------------------------------------------------------- */
	/* Failure handling + notifications                                      */
	/* -------------------------------------------------------------------- */

	/**
	 * Central failure handler: always tells Slack, attempts an alert email,
	 * and escalates to a distinct outage alarm when sends are failing en masse.
	 */
	private function handle_failure( $ctx ) {
		$recipient = isset( $ctx['recipient'] ) ? $ctx['recipient'] : '(unknown)';
		$subject   = isset( $ctx['subject'] ) ? $ctx['subject'] : '(no subject)';
		$reason    = isset( $ctx['reason'] ) ? $ctx['reason'] : '(no reason given)';
		$source    = isset( $ctx['source'] ) ? $ctx['source'] : '';
		$row_id    = isset( $ctx['row_id'] ) ? (int) $ctx['row_id'] : 0;

		// Dedupe: a send failure and a later webhook failure for the same row
		// share the 'send:<row_id>' key. Alert only once per key within a short window.
		if ( ! empty( $ctx['dedupe_key'] ) ) {
			$lock = 'wpel_alerted_' . md5( $ctx['dedupe_key'] );
			if ( get_transient( $lock ) ) {
				return;
			}
			set_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
		}

		$outage = $this->record_failure(); // true when threshold crossed

		// A failure just like one alerted on in the last hour (same recipient and
		// reason, e.g. every Wordfence email to an address Mailgun won't deliver
		// to) is only counted, and mentioned in the next alert for it. It still
		// counts toward outage detection above.
		$held = $this->claim_failure_group( $recipient, $reason );
		if ( null === $held ) {
			if ( $outage ) {
				$this->notify_outage_alarm();
			}
			return;
		}
		$repeats = $held ? sprintf( "%d more like this since the last alert.\n", $held ) : '';

		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		// 1) Slack — disabled for now (SMS via Twilio below covers this channel instead).
		// See notify_slack() further down if this needs to be re-enabled.
		// $this->notify_slack(
		// 	sprintf(
		// 		"*Email send failed on %s*\n• To: %s\n• Subject: %s\n• Reason: %s\n• Source: %s\n• Log row: %s",
		// 		$host,
		// 		$recipient,
		// 		$subject,
		// 		$reason,
		// 		$source,
		// 		$row_id ? '#' . $row_id : 'n/a'
		// 	)
		// );

		// 1b) SMS via Twilio — same trigger, independent channel, survives an email outage.
		if ( $this->sms_enabled() ) {
			$this->notify_twilio(
				sprintf(
					"Your website form isn't sending your email notifications properly - %s\nTo: %s\nSubject: %s\nReason: %s\nSource: %s\n%sFurther failures in the next hour won't be texted.\n%s",
					$host,
					$recipient,
					$subject,
					$reason,
					$this->failure_source( $row_id, $source ),
					$repeats,
					admin_url( 'admin.php?page=wpel-log' )
				)
			);
		}

		// 2) Escalate: whole-site email outage. The alert email cannot get out
		//    in this state, so this specifically leans on the Twilio SMS channel.
		if ( $outage ) {
			$this->notify_outage_alarm();
		}

		// 3) Best-effort alert email (may itself fail if email is down; SMS has it covered).
		$this->notify_email(
			self::ALERT_SUBJECT_PREFIX . $host,
			sprintf(
				"A message failed to send.\n\nTo: %s\nSubject: %s\nReason: %s\nSource: %s\nLog row: %s\n\n%sFailures with the same recipient and reason over the next hour won't be alerted separately; they're all in the Email Log.\n\nReview: %s",
				$recipient,
				$subject,
				$reason,
				$source,
				$row_id ? '#' . $row_id : 'n/a',
				$repeats ? $repeats . "\n" : '',
				admin_url( 'admin.php?page=wpel-log' )
			)
		);
	}

	/**
	 * Groups repeat failures by recipient + reason. The first one alerts as
	 * normal; identical ones within GROUP_WINDOW after it are only counted.
	 *
	 * @return int|null Null to stay quiet (already alerted within the window);
	 *                  otherwise how many identical failures were held back
	 *                  since this group's previous alert, for the new alert to mention.
	 */
	private function claim_failure_group( $recipient, $reason ) {
		$key    = md5( strtolower( trim( (string) $recipient ) ) . '|' . trim( (string) $reason ) );
		$now    = time();
		$groups = get_option( self::GROUPS_OPTION, array() );
		if ( ! is_array( $groups ) ) {
			$groups = array();
		}

		$held = 0;
		if ( isset( $groups[ $key ] ) ) {
			if ( $now - (int) $groups[ $key ]['t'] < self::GROUP_WINDOW ) {
				$groups[ $key ]['held'] = (int) $groups[ $key ]['held'] + 1;
				update_option( self::GROUPS_OPTION, $groups, false );
				return null;
			}
			$held = (int) $groups[ $key ]['held'];
		}

		// Forget groups that have been quiet for a day, so the option stays small.
		$groups = array_filter(
			$groups,
			function ( $g ) use ( $now ) {
				return is_array( $g ) && $now - (int) $g['t'] < DAY_IN_SECONDS;
			}
		);
		$groups[ $key ] = array( 't' => $now, 'held' => 0 );
		update_option( self::GROUPS_OPTION, $groups, false );

		return $held;
	}

	/**
	 * The form (or other source) a failed email came from, for the failure
	 * text, e.g. "Contact Us (Forminator) — Admin Email on Contact Us";
	 * $fallback (how it was being sent) when the log doesn't know.
	 */
	private function failure_source( $row_id, $fallback ) {
		global $wpdb;
		$row = $row_id ? $wpdb->get_row( $wpdb->prepare( "SELECT source, source_page FROM " . self::table() . " WHERE id = %d", $row_id ) ) : null;
		if ( ! $row || '' === (string) $row->source ) {
			return $fallback;
		}
		$label = WPEL_Sources::instance()->label( $row->source );
		return $row->source_page ? $label . ' on ' . WPEL_Sources::page_title( $row->source_page ) : $label;
	}

	private function notify_email( $subject, $body ) {
		// A blank field (saved or never set) falls back to the admin email,
		// matching where "Send test email" goes.
		$to = $this->opt( 'alert_email', '' );
		if ( ! $to ) {
			$to = get_option( 'admin_email' );
		}
		if ( ! $to ) {
			return;
		}
		// SKIP_HEADER prevents this email from being logged or re-triggering alerts.
		wp_mail( $to, $subject, $body, array( self::SKIP_HEADER ) );
	}

	private function notify_slack( $text ) {
		$url = $this->opt( 'slack_webhook', '' );
		if ( ! $url && defined( 'WPEL_SLACK_WEBHOOK' ) ) {
			$url = WPEL_SLACK_WEBHOOK;
		}
		if ( ! $url ) {
			return;
		}
		wp_remote_post(
			$url,
			array(
				'timeout'  => 8,
				'blocking' => false, // fire-and-forget so a slow Slack never stalls a request
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode( array( 'text' => $text ) ),
			)
		);
	}

	private function notify_outage_alarm() {
		// Throttle: at most one outage alarm per window.
		if ( get_transient( 'wpel_outage_alarm_sent' ) ) {
			return;
		}
		$window = (int) $this->opt( 'outage_window', 15 );
		set_transient( 'wpel_outage_alarm_sent', 1, $window * MINUTE_IN_SECONDS );
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		// Slack — disabled for now, see notify_slack() and the note in handle_failure().
		// $this->notify_slack(
		// 	":rotating_light: *POSSIBLE TOTAL EMAIL OUTAGE* on " . $host . "\n" .
		// 	"Multiple sends have failed with no successful delivery in the last {$window} minutes. " .
		// 	"The site may be unable to send *any* email right now, so email alerts likely aren't getting through — this Slack message is the fallback. " .
		// 	"Check Mailgun status/credentials and the plugin log: " . admin_url( 'admin.php?page=wpel-log' )
		// );

		if ( $this->sms_enabled() ) {
			$this->notify_twilio(
				sprintf(
					"%s - POSSIBLE EMAIL NOTIFICATION OUTAGE\nMultiple email notifications have been sent with no successful delivery in the last %d minutes. This could be a website issue, or an issue with your email.\nContact True Market for website assistance ( communications@truemarket.io ) and your IT provider for email assistance.\n%s",
					$host,
					$window,
					admin_url( 'admin.php?page=wpel-log' )
				),
				true // already throttled above, and it's the one text that must get through
			);
		}
	}

	/**
	 * Whether SMS alerts ("Delivery failure" on the General tab) are switched
	 * on in Settings: failure and outage texts only. Submission texts have
	 * their own switch, see submission_texts_enabled(), and unopened alerts
	 * text whenever numbers are saved, see notify_unopened(). Installs saved
	 * before the toggle existed have no sms_enabled key; they count as
	 * enabled if they already had alert phone numbers, so upgrading doesn't
	 * silently stop their texts.
	 */
	public function sms_enabled( $o = null ) {
		$o = $this->settings( $o );
		if ( isset( $o['sms_enabled'] ) ) {
			return ! empty( $o['sms_enabled'] );
		}
		return ! empty( $o['twilio_to_numbers'] );
	}

	/**
	 * Resolves the four Twilio credentials, saved in Settings (Alerting &
	 * Logging tab, under "SMS alerts"). A blank field falls back to its
	 * WPEL_TWILIO_* constant, for sites set up while these lived only in
	 * wp-config.php.
	 *
	 *   account_sid  the real Account SID (starts with AC) — always goes in
	 *                the URL path, regardless of which credential pair
	 *                authenticates the request.
	 *   sid          Basic Auth username — either that same Account SID +
	 *                auth_token (the master auth token), OR an API Key SID
	 *                (starts with SK) + its Secret. Twilio accepts both pairs
	 *                equally for auth; only the URL path requires the real
	 *                Account SID. Blank = the Account SID.
	 *   from_number  the sending number, E.164 format (+1...).
	 *
	 * @return array{account_sid: string, sid: string, auth_token: string, from_number: string}
	 */
	public function get_twilio_credentials() {
		$creds = array(
			'account_sid' => $this->twilio_setting( 'twilio_account_sid', 'WPEL_TWILIO_ACCOUNT_SID' ),
			'sid'         => $this->twilio_setting( 'twilio_sid', 'WPEL_TWILIO_SID' ),
			'auth_token'  => $this->twilio_setting( 'twilio_auth_token', 'WPEL_TWILIO_AUTH_TOKEN' ),
			'from_number' => $this->twilio_setting( 'twilio_from_number', 'WPEL_TWILIO_FROM_NUMBER' ),
		);
		if ( '' === $creds['sid'] ) {
			$creds['sid'] = $creds['account_sid'];
		}
		return $creds;
	}

	private function twilio_setting( $key, $constant ) {
		$value = trim( (string) $this->opt( $key, '' ) );
		if ( '' === $value && defined( $constant ) ) {
			$value = trim( (string) constant( $constant ) );
		}
		return $value;
	}

	/**
	 * Sends a plain-text SMS via the Twilio Messages API to every configured
	 * recipient number. Unlike ntfy, SMS has no title/priority/click concept,
	 * so callers fold everything (including any deep link) into one body.
	 * Recipients need nothing beyond a phone that can receive texts — no app,
	 * no account, no subscribing to anything.
	 *
	 * Callers check that their kind of text is turned on first: SMS alerts
	 * (sms_enabled()) or submission texts (submission_texts_enabled()).
	 * Unopened alerts have no switch of their own beyond open tracking.
	 *
	 * @param string $body
	 * @param bool   $bypass_limit Send even past the hourly limit (still counted).
	 * @return bool Whether the text was handed to Twilio (false: not
	 *              configured, or over the hourly limit).
	 */
	private function notify_twilio( $body, $bypass_limit = false ) {
		$creds = $this->get_twilio_credentials();
		if ( ! $creds['account_sid'] || ! $creds['sid'] || ! $creds['auth_token'] || ! $creds['from_number'] ) {
			return false;
		}
		$to_numbers = array_filter( array_map( 'trim', explode( ',', $this->opt( 'twilio_to_numbers', '' ) ) ) );
		if ( ! $to_numbers ) {
			return false;
		}

		// Trimmed before the limit notes are added, so they can't be cut off.
		$body = $this->apply_sms_limit( mb_substr( $body, 0, 1300 ), $bypass_limit );
		if ( null === $body ) {
			return false;
		}

		foreach ( $to_numbers as $to ) {
			wp_remote_post(
				'https://api.twilio.com/2010-04-01/Accounts/' . $creds['account_sid'] . '/Messages.json',
				array(
					'timeout'  => 8,
					'blocking' => false, // fire-and-forget, same as Slack before it
					'headers'  => array(
						'Authorization' => 'Basic ' . base64_encode( $creds['sid'] . ':' . $creds['auth_token'] ),
					),
					'body'     => array(
						'To'   => $to,
						'From' => $creds['from_number'],
						'Body' => $body, // under ~1600 chars (trimmed above), which Twilio auto-segments/concatenates
					),
				)
			);
		}
		return true;
	}

	/**
	 * Hard cap on alert texts per hour, whatever is triggering them — the
	 * backstop if some new failure pattern slips past the grouping in
	 * handle_failure(). The text that reaches the cap says so; the first one
	 * after the hour is up says how many were held back. Counted once per
	 * alert, however many numbers it goes to.
	 *
	 * @param string $body
	 * @param bool   $bypass Send regardless of the cap (it still counts toward it).
	 * @return string|null The body to send, with any notes added, or null to stay quiet.
	 */
	private function apply_sms_limit( $body, $bypass ) {
		$max = (int) apply_filters( 'wpel_sms_max_per_hour', self::SMS_MAX_PER_HOUR );
		if ( $max <= 0 ) {
			return $body; // limit switched off via the filter
		}

		$now   = time();
		$state = get_option( self::SMS_LIMIT_OPTION, array() );
		if ( ! is_array( $state ) || empty( $state['start'] ) || $now - (int) $state['start'] >= HOUR_IN_SECONDS ) {
			if ( is_array( $state ) && ! empty( $state['held'] ) ) {
				$body = sprintf(
					"(%d earlier %s not texted: SMS limit reached. See the Email Log.)\n",
					(int) $state['held'],
					1 === (int) $state['held'] ? 'alert was' : 'alerts were'
				) . $body;
			}
			$state = array( 'start' => $now, 'sent' => 0, 'held' => 0 );
		}

		if ( ! $bypass && $state['sent'] >= $max ) {
			$state['held']++;
			update_option( self::SMS_LIMIT_OPTION, $state, false );
			return null;
		}

		$state['sent']++;
		if ( ! $bypass && $state['sent'] === $max ) {
			$body .= sprintf(
				"\nSMS limit reached (%d an hour): no more alert texts until %s.",
				$max,
				wp_date( get_option( 'time_format' ), $state['start'] + HOUR_IN_SECONDS )
			);
		}
		update_option( self::SMS_LIMIT_OPTION, $state, false );

		return $body;
	}

	/**
	 * Blocking Twilio send used only by the Settings page's "Send test SMS"
	 * button. notify_twilio() above is fire-and-forget (blocking => false)
	 * since real alerts fire from request-serving code paths that shouldn't
	 * wait on Twilio; a manual test click can afford to wait a couple of
	 * seconds, and doing so is the only way to hand back Twilio's actual
	 * error message (bad number, auth failure, etc.) instead of just "sent".
	 *
	 * @param string $body
	 * @return array<int, array{to: string, ok: bool, detail: string}> One
	 *         entry per configured number, or a single not-ok entry
	 *         explaining why nothing was attempted (not configured / no
	 *         numbers saved).
	 */
	public function send_test_sms( $body ) {
		// Works with SMS alerts off too: the numbers also get submission texts and unopened alerts.
		$creds = $this->get_twilio_credentials();
		if ( ! $creds['account_sid'] || ! $creds['sid'] || ! $creds['auth_token'] || ! $creds['from_number'] ) {
			return array(
				array(
					'to'     => '',
					'ok'     => false,
					'detail' => 'Twilio isn\'t configured — fill in the Account SID, auth token and Twilio phone number on the Alerting & Logging tab, save, then try again.',
				),
			);
		}

		$to_numbers = array_filter( array_map( 'trim', explode( ',', $this->opt( 'twilio_to_numbers', '' ) ) ) );
		if ( ! $to_numbers ) {
			return array(
				array(
					'to'     => '',
					'ok'     => false,
					'detail' => 'No alert phone numbers are saved yet — add one on the General tab, save, then try again.',
				),
			);
		}

		$results = array();

		foreach ( $to_numbers as $to ) {
			$response = wp_remote_post(
				'https://api.twilio.com/2010-04-01/Accounts/' . $creds['account_sid'] . '/Messages.json',
				array(
					'timeout' => 15,
					'headers' => array(
						'Authorization' => 'Basic ' . base64_encode( $creds['sid'] . ':' . $creds['auth_token'] ),
					),
					'body'    => array(
						'To'   => $to,
						'From' => $creds['from_number'],
						'Body' => mb_substr( $body, 0, 1500 ),
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$results[] = array(
					'to'     => $to,
					'ok'     => false,
					'detail' => $response->get_error_message(),
				);
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 300 ) {
				$results[] = array(
					'to'     => $to,
					'ok'     => true,
					'detail' => 'Sent.',
				);
			} else {
				$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
				$results[] = array(
					'to'     => $to,
					'ok'     => false,
					'detail' => isset( $decoded['message'] ) ? $decoded['message'] : ( 'Twilio returned HTTP ' . $code ),
				);
			}
		}

		return $results;
	}

	/* -------------------------------------------------------------------- */
	/* Submission texts                                                      */
	/* -------------------------------------------------------------------- */

	/**
	 * Texts the alert numbers as soon as an email ticked under "Watched
	 * emails" (WPEL_Sources::watched()) is about to go out, typically a form's
	 * notification to the team, so a new lead is seen without waiting for the
	 * email. Needs "Submission texts" on, but not SMS alerts (see
	 * submission_texts_enabled()). Runs before the send, so the text still
	 * goes out if the email then fails (which alerts separately). Counts
	 * toward the hourly text limit like any other alert.
	 *
	 * @param int      $row_id Log row just created for this email.
	 * @param string   $to
	 * @param string[] $headers
	 * @param array    $source From WPEL_Sources::current().
	 */
	private function notify_submission( $row_id, $to, $headers, $source ) {
		if ( ! $row_id || ! $this->submission_texts_enabled() || ! WPEL_Sources::is_watched( $source['source'] ) ) {
			return;
		}

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		list( $is_form, $where ) = $this->describe_watched( $source['source'], $source['page'] );

		$text = $is_form
			? sprintf( 'You have a new form submission from %s%s.', $host, '' !== $where ? ' - ' . $where : '' )
			: sprintf( 'A watched email was just sent from %s (%s).', $host, $where );
		$text .= "\nSent to: " . $to;
		$by    = $this->submitter( $headers );
		if ( '' !== $by ) {
			$text .= "\nSubmitted by: " . $by;
		}

		if ( $this->notify_twilio( $text ) ) {
			$this->update_row( $row_id, array(), 'submission_text' );
		}
	}

	/**
	 * Whether watched emails are texted as they're sent: "Submission texts"
	 * ticked, whether or not SMS alerts are on (2.2.19 also needed SMS
	 * alerts, see WPEL_Activator::decouple_submission_texts()). Off unless
	 * ticked: 2.2.14 to 2.2.18 texted every watched email, including ones
	 * only ticked for unopened alerts.
	 *
	 * @param array|null $o Settings to check; null for the saved ones.
	 */
	public function submission_texts_enabled( $o = null ) {
		$o = $this->settings( $o );
		return ! empty( $o['submission_texts'] );
	}

	/**
	 * How the submission and unopened texts describe a watched email: a form
	 * submission when it's from a form plugin or was sent from a page (e.g.
	 * Contact Form 7's REST posts), named by that page; otherwise a watched
	 * email, named by its source.
	 *
	 * @param string $source
	 * @param int    $page
	 * @return array{0: bool, 1: string} Whether it's a form submission, and
	 *         the place to name it by ('' for a form with no known page).
	 */
	private function describe_watched( $source, $page ) {
		if ( WPEL_Sources::is_form( $source ) || $page ) {
			return array( true, $page ? WPEL_Sources::page_title( $page ) . ' page' : '' );
		}
		return array( false, WPEL_Sources::instance()->label( $source ) );
	}

	/**
	 * The visitor's address on a form notification: its Reply-To header,
	 * else the From header the form set (e.g. HTML Forms' From: [EMAIL]),
	 * which "Force from email" swaps for the site's own address and keeps as
	 * the Reply-To (see WPEL_Mailer). '' when there's neither, or the From is
	 * just one of the site's own addresses.
	 *
	 * @param string[]|string $headers Header lines, or the log's JSON copy of them.
	 */
	public function submitter( $headers ) {
		if ( is_string( $headers ) ) {
			$headers = json_decode( $headers, true );
		}
		$from = '';
		foreach ( (array) $headers as $h ) {
			if ( ! is_string( $h ) || false === strpos( $h, ':' ) ) {
				continue;
			}
			list( $name, $value ) = explode( ':', $h, 2 );
			$name  = strtolower( trim( $name ) );
			$value = trim( $value );
			if ( '' === $value ) {
				continue;
			}
			$address = preg_match( '/<([^>]+)>/', $value, $m ) ? trim( $m[1] ) : $value;
			if ( 'reply-to' === $name ) {
				return $address;
			}
			if ( 'from' === $name && '' === $from ) {
				$from = $address;
			}
		}
		return ( '' !== $from && ! WPEL_Mailer::instance()->is_own_address( $from ) ) ? $from : '';
	}

	/* -------------------------------------------------------------------- */
	/* Unopened-email sweep                                                  */
	/* -------------------------------------------------------------------- */

	/**
	 * Hourly cron (wpel_check_unopened), plus a one-off run booked for when
	 * the next alert falls due (DUE_CHECK_HOOK, see book_next_due_check()),
	 * so an alert goes out at its threshold rather than at the next hourly
	 * run: flags 'delivered' emails that have
	 * sat with open_count = 0 past the configured threshold. Each row is
	 * alerted at most once per stage (unopened_alerted), and each run sends
	 * one text per form (source + page) per stage however many rows it flags,
	 * so a busy form can't turn one run into a flood of texts.
	 *
	 * Only rows from the sources ticked under "Watched emails" (WPEL_Sources::watched()) count. The
	 * filter is applied here rather than at send time, so a change to the
	 * list also covers emails still waiting out the threshold. Rows that
	 * don't match are left unflagged.
	 *
	 * With the secondary notice on, a row still unopened past
	 * unopened_second_hours (counted from sending, like unopened_hours) is
	 * alerted once more. unopened_alerted counts the alerts sent: 0 none, 1
	 * the first, 2 the secondary.
	 *
	 * The first threshold is counted in unopened_unit(): hours, or minutes
	 * for testing where minutes_allowed(), when MINUTE_CHECK_HOOK runs this
	 * every minute too. The secondary one is always in hours.
	 *
	 * Runs whenever open tracking is on (see unopened_alerts_enabled()):
	 * there's no separate switch, and it can't run without, since every
	 * delivered email would look unopened.
	 */
	public function check_unopened() {
		// For health reports: shows this cron event is still firing.
		WPEL_Health_Report::mark( 'unopened_check', 0 );
		if ( ! $this->unopened_alerts_enabled() ) {
			return;
		}
		$scope = $this->unopened_scope();
		if ( '' === $scope ) {
			return; // no sources ticked
		}

		// Secondary first, so a row flagged by the first alert below waits
		// at least until the next run for its second.
		if ( $this->opt( 'unopened_second', 0 ) ) {
			$after = $this->unopened_second_hours() * HOUR_IN_SECONDS;
			$rows  = $this->flag_unopened( 1, $after, $scope );
			if ( $rows ) {
				$this->notify_unopened( $rows, $after, true );
			}
		}

		$after = $this->unopened_first_seconds();
		$rows  = $this->flag_unopened( 0, $after, $scope );
		if ( $rows ) {
			$this->notify_unopened( $rows, $after );
		}

		$this->book_next_due_check();
	}

	/**
	 * Books DUE_CHECK_HOOK for when the next unopened alert falls due (see
	 * next_due_time()), so an email sent at 10:20 with a 1-hour threshold
	 * is alerted on at 11:20, not at whichever hourly run comes after. Runs
	 * after every check, when the settings are saved and on update;
	 * capture_outgoing() books each watched email as it's logged. Like any
	 * WP-Cron event, it runs on the first page load after that time.
	 */
	public function book_next_due_check() {
		$at = $this->next_due_time();
		if ( $at ) {
			$this->book_due_check( $at );
		}
	}

	/**
	 * Makes sure a DUE_CHECK_HOOK run is booked at or before $at. Only one
	 * is ever booked, however many emails are waiting, since each run books
	 * the next: an earlier booking is kept, and a later one moves to $at.
	 *
	 * @param int $at Unix time.
	 */
	private function book_due_check( $at ) {
		$booked = wp_next_scheduled( self::DUE_CHECK_HOOK );
		if ( $booked && $booked <= $at ) {
			return;
		}
		if ( $booked ) {
			wp_clear_scheduled_hook( self::DUE_CHECK_HOOK );
		}
		wp_schedule_single_event( $at, self::DUE_CHECK_HOOK );
	}

	/**
	 * When the next unopened alert falls due, as a Unix time: the oldest
	 * watched email still within its first threshold (or, with the secondary
	 * notice on, its second) plus that threshold and DUE_MARGIN. Emails not
	 * yet delivered count, since most are within seconds. 0 when nothing is
	 * waiting or alerts aren't running. An email already past its threshold
	 * that wasn't flagged (still undelivered then) is left to the hourly run.
	 *
	 * @return int
	 */
	private function next_due_time() {
		global $wpdb;
		if ( ! $this->unopened_alerts_enabled() ) {
			return 0;
		}
		$scope = $this->unopened_scope();
		if ( '' === $scope ) {
			return 0;
		}

		$stages = array( 0 => $this->unopened_first_seconds() );
		if ( $this->opt( 'unopened_second', 0 ) ) {
			$stages[1] = $this->unopened_second_hours() * HOUR_IN_SECONDS;
		}

		$next = 0;
		foreach ( $stages as $stage => $after ) {
			// $scope is already prepared, so it's appended rather than run through prepare() again.
			$oldest = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT MIN(created_at) FROM ' . self::table() . "
					 WHERE status IN ('pending', 'sent', 'temp-fail', 'delivered') AND open_count = 0 AND unopened_alerted = %d AND created_at > %s",
					$stage,
					$this->local_mysql_time( time() - $after )
				) . $scope
			);
			if ( $oldest ) {
				$due  = (int) get_gmt_from_date( $oldest, 'U' ) + $after + self::DUE_MARGIN;
				$next = $next ? min( $next, $due ) : $due;
			}
		}
		return $next;
	}

	/**
	 * Seconds after sending the first unopened alert goes out:
	 * unopened_hours, counted in unopened_unit()s.
	 *
	 * @param array|null $o Settings to check; null for the saved ones.
	 */
	public function unopened_first_seconds( $o = null ) {
		$o = $this->settings( $o );
		return max( 1, (int) ( isset( $o['unopened_hours'] ) ? $o['unopened_hours'] : 24 ) ) * $this->unopened_unit( $o );
	}

	/**
	 * Hours after sending the secondary notice goes out: always later than
	 * the first alert, and always in hours, even while the first is in minutes.
	 */
	public function unopened_second_hours() {
		return max( $this->unopened_second_min_hours(), (int) $this->opt( 'unopened_second_hours', 48 ) );
	}

	/**
	 * The fewest whole hours the secondary notice can wait and still come
	 * after the first alert: first + 1 in hours, 1 for a first alert under
	 * an hour.
	 *
	 * @param array|null $o Settings to check; null for the saved ones.
	 */
	public function unopened_second_min_hours( $o = null ) {
		return intdiv( $this->unopened_first_seconds( $o ), HOUR_IN_SECONDS ) + 1;
	}

	/**
	 * The unit unopened_hours (the first threshold) is counted in, in
	 * seconds: an hour, or a minute when unopened_unit is 'minutes' on a site
	 * where minutes_allowed(). Minutes exist to test unopened alerts without
	 * waiting hours, so a database with them saved, cloned to a site where
	 * they aren't allowed, goes back to hours.
	 *
	 * @param array|null $o Settings to check; null for the saved ones.
	 * @return int
	 */
	public function unopened_unit( $o = null ) {
		$o = $this->settings( $o );
		$minutes = isset( $o['unopened_unit'] ) && 'minutes' === $o['unopened_unit'];
		return ( $minutes && self::minutes_allowed() ) ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS;
	}

	/**
	 * Whether the minutes unit for the first unopened alert shows and applies
	 * here. WPEL_ALLOW_MINUTES in wp-config.php decides when it's defined
	 * (true allows minutes on any site, false turns them off even on a dev
	 * site); otherwise only local and development sites
	 * (wp_get_environment_type()) allow them. It's a wp-config.php constant,
	 * not a setting, because wp-config.php isn't copied along with the
	 * database.
	 */
	public static function minutes_allowed() {
		if ( defined( 'WPEL_ALLOW_MINUTES' ) ) {
			return (bool) WPEL_ALLOW_MINUTES;
		}
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/** cron_schedules filter: the one-minute recurrence MINUTE_CHECK_HOOK runs on. */
	public function add_minute_schedule( $schedules ) {
		$schedules['wpel_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => 'Every minute (Form Alert unopened alert testing)',
		);
		return $schedules;
	}

	/**
	 * Starts or stops the every-minute unopened check to match the settings:
	 * it runs only while the first threshold is in minutes, which the hourly
	 * wpel_check_unopened would only catch once an hour.
	 *
	 * @param array|null $o Settings to match; null for the saved ones.
	 */
	public function sync_minute_check( $o = null ) {
		$scheduled = wp_next_scheduled( self::MINUTE_CHECK_HOOK );
		if ( MINUTE_IN_SECONDS === $this->unopened_unit( $o ) ) {
			if ( ! $scheduled ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, 'wpel_minute', self::MINUTE_CHECK_HOOK );
			}
		} elseif ( $scheduled ) {
			wp_clear_scheduled_hook( self::MINUTE_CHECK_HOOK );
		}
	}

	/**
	 * MINUTE_CHECK_HOOK callback. Unschedules itself once minutes no longer
	 * apply, such as on a production copy of a database they were saved in.
	 */
	public function check_unopened_minutely() {
		if ( MINUTE_IN_SECONDS !== $this->unopened_unit() ) {
			wp_clear_scheduled_hook( self::MINUTE_CHECK_HOOK );
			return;
		}
		$this->check_unopened();
	}

	/**
	 * The ticked sources (WPEL_Sources::watched()) as a prepared SQL
	 * condition, or '' when none are ticked.
	 */
	private function unopened_scope() {
		global $wpdb;
		$watch = WPEL_Sources::watched();
		if ( ! $watch ) {
			return '';
		}
		return $wpdb->prepare(
			' AND source IN (' . implode( ', ', array_fill( 0, count( $watch ), '%s' ) ) . ')',
			$watch
		);
	}

	/**
	 * Finds the delivered, unopened rows at alert stage $stage that were sent
	 * at least $after seconds ago, moves them to the next stage and returns
	 * them.
	 *
	 * @param int    $stage unopened_alerted value to look for.
	 * @param int    $after Seconds.
	 * @param string $scope From unopened_scope().
	 * @return object[]
	 */
	private function flag_unopened( $stage, $after, $scope ) {
		global $wpdb;
		$table  = self::table();
		$cutoff = $this->local_mysql_time( time() - $after );

		// $scope is already prepared, so it's appended rather than run through prepare() again.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, recipient, subject, headers, created_at, source, source_page FROM {$table}
				 WHERE status = 'delivered' AND open_count = 0 AND unopened_alerted = %d AND created_at <= %s",
				$stage,
				$cutoff
			) . $scope . ' ORDER BY id ASC LIMIT 200'
		);

		$flagged = array();
		foreach ( (array) $rows as $row ) {
			// Marked before notifying, so a slow/failed notify can't cause the
			// next run to re-alert the same row; and only if still at $stage, so
			// two checks running at once (the hourly one and a due one, say)
			// can't both alert it.
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET unopened_alerted = %d WHERE id = %d AND unopened_alerted = %d",
					$stage + 1,
					$row->id,
					$stage
				)
			);
			if ( 1 === (int) $claimed ) {
				$this->log_event( $row->id, $stage ? 'unopened_alert_second' : 'unopened_alert' );
				$flagged[] = $row;
			}
		}
		return $flagged;
	}

	/**
	 * Whether check_unopened() runs: whenever open tracking is on, since the
	 * email always has somewhere to go (notify_email() falls back to the
	 * admin email). Older versions let the admin pick a channel, saved as
	 * unopened_channel; that setting is no longer read.
	 *
	 * @param array|null $o Settings to check; null for the saved ones.
	 */
	public function unopened_alerts_enabled( $o = null ) {
		$o = $this->settings( $o );
		return ! empty( $o['track_opens'] );
	}

	/**
	 * Flags every delivered, unopened email already in the log as alerted,
	 * so the next check_unopened() run only covers emails sent from now on.
	 * Used when unopened alerts start running (older emails were either sent
	 * without the pixel, so they'd all look unopened, or went unchecked
	 * while alerts were off) and on the upgrade that turned unopened alerts
	 * on for every site with SMS + open tracking. Skips the secondary notice
	 * for them too.
	 */
	public function skip_unopened_backlog() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( "UPDATE {$table} SET unopened_alerted = 2 WHERE status = 'delivered' AND open_count = 0 AND unopened_alerted < 2" );
	}

	/**
	 * Skips the secondary notice for emails that already had their first
	 * alert and are past the secondary threshold, so switching the notice
	 * on doesn't text about every older unopened email at once. Emails still
	 * short of the threshold get theirs as usual.
	 *
	 * @param int $hours The secondary threshold being saved.
	 */
	public function skip_second_unopened_backlog( $hours ) {
		global $wpdb;
		$table  = self::table();
		$cutoff = $this->local_mysql_time( time() - $hours * HOUR_IN_SECONDS );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET unopened_alerted = 2 WHERE status = 'delivered' AND open_count = 0 AND unopened_alerted = 1 AND created_at <= %s",
				$cutoff
			)
		);
	}

	/**
	 * Alerts for everything a check_unopened() pass flagged, one per form
	 * (source + page), naming who each went to and who submitted it. Sent by
	 * email (the alert email, else the admin email) and by text to the alert
	 * phone numbers when any are saved. Neither depends on SMS alerts
	 * (sms_enabled()) or submission texts; up to 2.2.21 these went by text
	 * with SMS alerts on, otherwise by email.
	 *
	 * @param object[] $rows
	 * @param int      $after  The threshold they passed, in seconds.
	 * @param bool     $second Whether these are secondary notices.
	 */
	private function notify_unopened( $rows, $after, $second = false ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$link = admin_url( 'admin.php?page=wpel-log&status=delivered' );
		$tag  = $second ? ' (2nd notice)' : '';
		// "24hrs", or "5 min" for a first alert set in minutes.
		$for = 0 === $after % HOUR_IN_SECONDS ? ( $after / HOUR_IN_SECONDS ) . 'hrs' : ( $after / MINUTE_IN_SECONDS ) . ' min';

		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row->source . '|' . (int) $row->source_page ][] = $row;
		}

		foreach ( $groups as $group ) {
			$count = count( $group );
			list( $is_form, $where ) = $this->describe_watched( $group[0]->source, (int) $group[0]->source_page );
			$from = $host . ( '' !== $where ? ' (' . $where . ')' : '' );

			if ( 1 === $count ) {
				$text = sprintf( "%s from %s hasn't been opened for %s.", $is_form ? 'Your new form submission' : 'Your watched email', $from, $for );
			} else {
				$text = sprintf( "%d %s from %s haven't been opened for %s.", $count, $is_form ? 'new form submissions' : 'watched emails', $from, $for );
			}
			$text .= "\nSent to: " . $this->list_of( wp_list_pluck( $group, 'recipient' ) );
			$by    = $this->list_of( array_map( array( $this, 'submitter' ), wp_list_pluck( $group, 'headers' ) ) );
			if ( '' !== $by ) {
				$text .= "\nSubmitted by: " . $by;
			}

			// Slack — disabled for now, see notify_slack() and the note in handle_failure().
			// $this->notify_slack( $text );

			// Both channels, whatever else is ticked: notify_twilio() skips the
			// text when no numbers are saved or Twilio isn't set up.
			$this->notify_twilio( $text );
			$this->notify_email(
				sprintf(
					'[Form Alert] %s%s on %s',
					1 === $count ? 'Unopened email' : $count . ' unopened emails',
					$tag,
					$host
				),
				$text . "\n\nReview: " . $link
			);
		}
	}

	/** Distinct, non-blank values as a comma-separated list: the first 10, then "+N more". */
	private function list_of( $values ) {
		$values = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $values ) ) ) ) );
		$shown  = 10;
		$out    = implode( ', ', array_slice( $values, 0, $shown ) );
		if ( count( $values ) > $shown ) {
			$out .= sprintf( ' +%d more', count( $values ) - $shown );
		}
		return $out;
	}

	/**
	 * A Unix timestamp in the same form and timezone as the log's created_at
	 * column, which is stored in site-local time (current_time( 'mysql' )).
	 * Cutoffs compared against created_at must use this, not gmdate(), or
	 * they're off by the site's UTC offset.
	 */
	private function local_mysql_time( $timestamp ) {
		return wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Record a failure timestamp; return true if the outage threshold is met
	 * within the configured window (and there were no recent successes).
	 */
	private function record_failure() {
		$window    = (int) $this->opt( 'outage_window', 15 ) * MINUTE_IN_SECONDS;
		$threshold = (int) $this->opt( 'outage_threshold', 5 );
		$now       = time();

		$fails = get_option( self::FAILWIN_OPTION, array() );
		if ( ! is_array( $fails ) ) {
			$fails = array();
		}
		$fails[] = $now;
		// Keep only failures inside the window.
		$fails = array_values( array_filter( $fails, function ( $t ) use ( $now, $window ) {
			return ( $now - (int) $t ) <= $window;
		} ) );
		update_option( self::FAILWIN_OPTION, $fails, false );

		$last_success = (int) get_option( 'wpel_last_success', 0 );
		$success_in_window = $last_success && ( $now - $last_success ) <= $window;

		return ( count( $fails ) >= $threshold ) && ! $success_in_window;
	}

	private function record_success() {
		update_option( 'wpel_last_success', time(), false );
		update_option( self::FAILWIN_OPTION, array(), false ); // reset failure window
		delete_transient( 'wpel_outage_alarm_sent' );
	}

	/* -------------------------------------------------------------------- */
	/* DB helpers                                                             */
	/* -------------------------------------------------------------------- */

	private function insert_row( $fields, $event = '' ) {
		global $wpdb;
		$now  = current_time( 'mysql' );
		$data = wp_parse_args(
			$fields,
			array(
				'created_at' => $now,
				'updated_at' => $now,
				'status'     => 'pending',
				'event_log'  => $event ? wp_json_encode( array( array( 't' => $now, 'e' => $event ) ) ) : null,
			)
		);
		$wpdb->insert( self::table(), $data );
		return (int) $wpdb->insert_id;
	}

	/** Appends an entry to a row's timeline without changing anything else. */
	public function log_event( $id, $event ) {
		$this->update_row( $id, array(), $event );
	}

	private function update_row( $id, $fields, $event = '' ) {
		global $wpdb;
		$now              = current_time( 'mysql' );
		$fields['updated_at'] = $now;

		if ( $event ) {
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT event_log FROM " . self::table() . " WHERE id = %d", $id ) );
			$log      = $existing ? json_decode( $existing, true ) : array();
			if ( ! is_array( $log ) ) {
				$log = array();
			}
			$log[]              = array( 't' => $now, 'e' => $event );
			$fields['event_log'] = wp_json_encode( $log );
		}

		$wpdb->update( self::table(), $fields, array( 'id' => $id ) );
	}

	/**
	 * Sets a row's status unless it has already moved past it. Mailgun doesn't
	 * send webhooks in any guaranteed order, and 'accepted' and 'delivered'
	 * usually fire within a second of each other (or 'accepted' is retried
	 * later), so 'accepted' can land after 'delivered'. Letting it through
	 * left the row at 'sent' for good, which also kept it out of the
	 * unopened check (only 'delivered' rows count) and could hide a failure.
	 * One conditional UPDATE, so two webhooks handled at once can't both pass
	 * a separate check. Statuses outside STATUS_STAGES are set as they come.
	 *
	 * @param int    $id
	 * @param string $status
	 */
	private function advance_status( $id, $status ) {
		global $wpdb;
		$later = array();
		if ( isset( self::STATUS_STAGES[ $status ] ) ) {
			foreach ( self::STATUS_STAGES as $other => $stage ) {
				if ( $stage > self::STATUS_STAGES[ $status ] ) {
					$later[] = $other;
				}
			}
		}
		if ( ! $later ) {
			$wpdb->update( self::table(), array( 'status' => $status ), array( 'id' => $id ) );
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET status = %s WHERE id = %d AND status NOT IN (' . implode( ', ', array_fill( 0, count( $later ), '%s' ) ) . ')',
				array_merge( array( $status, $id ), $later )
			)
		);
	}

	/**
	 * What opened the email when it wasn't a person, from Mailgun's bot
	 * detection (client-info.bot on the 'opened' event): 'apple' (Apple Mail
	 * Privacy Protection loading every email as it arrives), 'gmail' (Gmail
	 * fetching images on delivery), 'generic' (most likely a firewall or
	 * antivirus scan), or '' for an open Mailgun thinks a person made. An
	 * event without the field counts as a person, as every open did before.
	 *
	 * @param array $event The webhook's event-data.
	 * @return string
	 */
	private function open_bot( $event ) {
		$bot = isset( $event['client-info']['bot'] ) && is_scalar( $event['client-info']['bot'] ) ? (string) $event['client-info']['bot'] : '';
		return sanitize_key( $bot );
	}

	/**
	 * Where an 'opened' event came from, for the timeline: which recipient
	 * opened it, the mail client, OS and device Mailgun detected, the IP and
	 * its rough location, how long after sending, and the user agent. A
	 * security scanner or a mail app fetching images for every message
	 * usually shows up as a datacenter IP, an open seconds after sending, or
	 * a recipient nobody expected. Fields Mailgun leaves out or reports as
	 * unknown are skipped.
	 *
	 * @param array  $event   The webhook's event-data.
	 * @param string $sent_at The row's created_at (site time).
	 * @return string The details, each starting with " · "; '' when there are none.
	 */
	private function describe_open( $event, $sent_at ) {
		$info  = isset( $event['client-info'] ) && is_array( $event['client-info'] ) ? $event['client-info'] : array();
		$geo   = isset( $event['geolocation'] ) && is_array( $event['geolocation'] ) ? $event['geolocation'] : array();
		$parts = array();

		$recipient = $this->event_text( $event, 'recipient' );
		if ( '' !== $recipient ) {
			$parts[] = 'by ' . $recipient;
		}

		// "Outlook 2016 (email client, Windows, desktop)".
		$client = $this->event_text( $info, 'client-name' );
		$about  = array_filter(
			array(
				$this->event_text( $info, 'client-type' ),
				$this->event_text( $info, 'client-os' ),
				$this->event_text( $info, 'device-type' ),
			),
			'strlen'
		);
		if ( '' !== $client || $about ) {
			$parts[] = trim( ( '' !== $client ? $client : 'unknown client' ) . ( $about ? ' (' . implode( ', ', $about ) . ')' : '' ) );
		}

		$ip    = $this->event_text( $event, 'ip' );
		$place = implode(
			', ',
			array_filter(
				array(
					$this->event_text( $geo, 'city' ),
					$this->event_text( $geo, 'region' ),
					$this->event_text( $geo, 'country' ),
				),
				'strlen'
			)
		);
		if ( '' !== $ip || '' !== $place ) {
			$parts[] = trim( ( '' !== $ip ? 'IP ' . $ip : '' ) . ( '' !== $place ? ( '' !== $ip ? ', ' : '' ) . $place : '' ) );
		}

		$sent = (int) get_gmt_from_date( $sent_at, 'U' );
		if ( $sent > 0 ) {
			$when    = isset( $event['timestamp'] ) && is_numeric( $event['timestamp'] ) ? (int) $event['timestamp'] : time();
			$parts[] = human_time_diff( $sent, $sent + max( 0, $when - $sent ) ) . ' after sending';
		}

		$agent = $this->event_text( $info, 'user-agent' );
		if ( '' !== $agent ) {
			$parts[] = 'user agent: ' . ( strlen( $agent ) > 300 ? substr( $agent, 0, 300 ) . '…' : $agent );
		}

		return $parts ? ' · ' . implode( ' · ', $parts ) : '';
	}

	/**
	 * A scalar field from a webhook payload array as trimmed, single-line
	 * text; '' when it's missing, not scalar, or Mailgun's "unknown".
	 *
	 * @param array  $data
	 * @param string $key
	 * @return string
	 */
	private function event_text( $data, $key ) {
		if ( ! isset( $data[ $key ] ) || ! is_scalar( $data[ $key ] ) ) {
			return '';
		}
		$text = trim( preg_replace( '/\s+/', ' ', (string) $data[ $key ] ) );
		return 'unknown' === strtolower( $text ) ? '' : $text;
	}

	/**
	 * Records an 'opened' webhook event: appends $event to the row's
	 * timeline and, when $counted (Mailgun didn't flag it as automatic, see
	 * open_bot()), bumps open_count and stamps first/last_opened_at. One raw
	 * UPDATE rather than update_row()'s read-then-write, so opens arriving
	 * together (a scanner opening every recipient's copy at once, say) all
	 * count and all land on the timeline. The append mirrors update_row(): a
	 * missing or unreadable timeline starts over with this entry.
	 *
	 * @param int    $id
	 * @param string $event   Timeline text.
	 * @param bool   $counted Whether it counts as an open.
	 */
	private function record_open( $id, $event, $counted ) {
		global $wpdb;
		$now   = current_time( 'mysql' );
		$entry = wp_json_encode( array( 't' => $now, 'e' => $event ) );
		$set   = '';
		$args  = array();
		if ( $counted ) {
			$set  = 'open_count = open_count + 1, first_opened_at = COALESCE(first_opened_at, %s), last_opened_at = %s,';
			$args = array( $now, $now );
		}
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET {$set}
				     event_log = CASE
				         WHEN event_log IS NULL OR event_log NOT LIKE '[{%%}]' THEN CONCAT('[', %s, ']')
				         ELSE CONCAT(LEFT(event_log, CHAR_LENGTH(event_log) - 1), ',', %s, ']')
				     END,
				     updated_at = %s
				 WHERE id = %d",
				array_merge( $args, array( $entry, $entry, $now, $id ) )
			)
		);
	}

	/**
	 * A row's created_at (when it was sent, in site time), or null when
	 * there's no such row.
	 *
	 * @param int $id
	 * @return string|null
	 */
	private function row_created_at( $id ) {
		global $wpdb;
		$created = $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM " . self::table() . " WHERE id = %d", $id ) );
		return null === $created ? null : (string) $created;
	}

	private function row_exists( $id ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::table() . " WHERE id = %d", $id ) );
	}

	private function find_by_message_id( $message_id ) {
		global $wpdb;
		$message_id = $this->normalize_message_id( $message_id );
		if ( '' === $message_id ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM " . self::table() . " WHERE mailgun_message_id = %s ORDER BY id DESC LIMIT 1", $message_id )
		);
	}

	private function find_recent_pending( $to, $subject ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM " . self::table() . "
				 WHERE status = 'pending' AND recipient = %s AND subject = %s
				 ORDER BY id DESC LIMIT 1",
				$to,
				$subject
			)
		);
	}

	/**
	 * Fallback correlation for when send_after didn't fire and the row therefore
	 * has no message id yet: the most recent row for this recipient+subject that
	 * isn't already linked to a Mailgun id, within a short window.
	 */
	private function find_recent_unlinked( $recipient, $subject ) {
		global $wpdb;
		if ( '' === $recipient && '' === $subject ) {
			return 0;
		}
		$cutoff = $this->local_mysql_time( time() - 30 * MINUTE_IN_SECONDS );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM " . self::table() . "
				 WHERE ( mailgun_message_id IS NULL OR mailgun_message_id = '' )
				   AND recipient = %s AND subject = %s AND created_at >= %s
				 ORDER BY id DESC LIMIT 1",
				$recipient,
				$subject,
				$cutoff
			)
		);
	}

	private function row_recipient( $id ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT recipient FROM " . self::table() . " WHERE id = %d", $id ) );
	}

	private function row_subject( $id ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT subject FROM " . self::table() . " WHERE id = %d", $id ) );
	}

	public function prune_logs() {
		global $wpdb;
		$days = (int) $this->opt( 'retention_days', 30 );
		if ( $days <= 0 ) {
			return;
		}
		$cutoff = $this->local_mysql_time( time() - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM " . self::table() . " WHERE created_at < %s", $cutoff ) );
	}
}
