<?php
defined( 'ABSPATH' ) || exit;

/**
 * Creates / upgrades the plugin's tables. dbDelta only adds, so re-running on every
 * version change is safe and never loses data.
 */
class AIA_Activator {

	public static function activate(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$p       = $wpdb->prefix;
		$charset = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE {$p}aiagent_conversations (
			id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			public_key          CHAR(32)        NOT NULL,
			ref                 VARCHAR(20)     NOT NULL DEFAULT '',
			status              VARCHAR(10)     NOT NULL DEFAULT 'ai',
			assigned_user_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
			customer_name       VARCHAR(191)    NOT NULL DEFAULT '',
			customer_mobile     VARCHAR(30)     NOT NULL DEFAULT '',
			verified_model      VARCHAR(191)    NOT NULL DEFAULT '',
			verified_product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			topic               VARCHAR(191)    NOT NULL DEFAULT '',
			lang                VARCHAR(5)      NOT NULL DEFAULT 'en',
			page_url            VARCHAR(255)    NOT NULL DEFAULT '',
			ip_hash             CHAR(64)        NOT NULL DEFAULT '',
			staff_read_id       BIGINT UNSIGNED NOT NULL DEFAULT 0,
			handoff_at          DATETIME        DEFAULT NULL,
			closed_at           DATETIME        DEFAULT NULL,
			last_seen_at        DATETIME        DEFAULT NULL,
			created_at          DATETIME        NOT NULL,
			updated_at          DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uq_key (public_key),
			KEY idx_status (status, updated_at),
			KEY idx_assigned (assigned_user_id),
			KEY idx_ref (ref),
			KEY idx_updated (updated_at)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aiagent_messages (
			id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id BIGINT UNSIGNED NOT NULL,
			sender          VARCHAR(10)     NOT NULL DEFAULT 'customer',
			staff_user_id   BIGINT UNSIGNED NOT NULL DEFAULT 0,
			text            TEXT,
			payload         LONGTEXT,
			layer           VARCHAR(20)     NOT NULL DEFAULT '',
			client_uuid     VARCHAR(64)     DEFAULT NULL,
			created_at      DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_conv (conversation_id, id),
			UNIQUE KEY uq_client_uuid (client_uuid)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aiagent_availability_log (
			id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
			action     VARCHAR(20)     NOT NULL DEFAULT '',
			value      VARCHAR(191)    NOT NULL DEFAULT '',
			created_at DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_created (created_at)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aiagent_answers (
			id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			status                 VARCHAR(10)     NOT NULL DEFAULT 'live',
			question_en            TEXT,
			question_ar            TEXT,
			answer_en              TEXT,
			answer_ar              TEXT,
			link_url               VARCHAR(255)    NOT NULL DEFAULT '',
			photo_id               BIGINT UNSIGNED NOT NULL DEFAULT 0,
			product_id             BIGINT UNSIGNED NOT NULL DEFAULT 0,
			uses                   INT UNSIGNED    NOT NULL DEFAULT 0,
			last_used              DATETIME        DEFAULT NULL,
			source_conversation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_by             BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_by             BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at             DATETIME        NOT NULL,
			updated_at             DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_status (status, updated_at)
		) $charset;" );

		if ( get_option( AIA_Settings::OPTION ) === false ) {
			add_option( AIA_Settings::OPTION, AIA_Settings::defaults(), '', 'no' );
		}
		if ( get_option( AIA_Availability::OPTION ) === false ) {
			add_option( AIA_Availability::OPTION, AIA_Availability::defaults(), '', 'no' );
		}
		if ( ! get_option( 'aiagent_secret' ) ) {
			add_option( 'aiagent_secret', wp_generate_password( 48, false, false ), '', 'no' );
		}

		if ( ! wp_next_scheduled( 'aiagent_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'aiagent_daily_cleanup' );
		}

		update_option( 'aiagent_db_version', AIA_VERSION );
	}
}
