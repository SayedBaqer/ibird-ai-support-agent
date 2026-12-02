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

		dbDelta( "CREATE TABLE {$p}aia_conversations (
			id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			public_key          CHAR(32)        NOT NULL,
			ref                 VARCHAR(20)     NOT NULL DEFAULT '',
			status              VARCHAR(10)     NOT NULL DEFAULT 'ai',
			assigned_user_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
			customer_name       VARCHAR(191)    NOT NULL DEFAULT '',
			customer_mobile     VARCHAR(30)     NOT NULL DEFAULT '',
			verified_model      VARCHAR(191)    NOT NULL DEFAULT '',
			verified_product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			page_product_id     BIGINT UNSIGNED NOT NULL DEFAULT 0,
			topic               VARCHAR(191)    NOT NULL DEFAULT '',
			lang                VARCHAR(5)      NOT NULL DEFAULT 'en',
			page_url            VARCHAR(255)    NOT NULL DEFAULT '',
			ip_hash             CHAR(64)        NOT NULL DEFAULT '',
			staff_read_id       BIGINT UNSIGNED NOT NULL DEFAULT 0,
			source              VARCHAR(10)     NOT NULL DEFAULT 'web',
			customer_user_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
			priority            TINYINT         NOT NULL DEFAULT 0,
			context             VARCHAR(255)    NOT NULL DEFAULT '',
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

		dbDelta( "CREATE TABLE {$p}aia_messages (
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

		dbDelta( "CREATE TABLE {$p}aia_availability_log (
			id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
			action     VARCHAR(20)     NOT NULL DEFAULT '',
			value      VARCHAR(191)    NOT NULL DEFAULT '',
			created_at DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_created (created_at)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aia_answers (
			id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			status                 VARCHAR(10)     NOT NULL DEFAULT 'live',
			question_en            TEXT,
			question_ar            TEXT,
			answer_en              TEXT,
			answer_ar              TEXT,
			link_url               VARCHAR(255)    NOT NULL DEFAULT '',
			photo_id               BIGINT UNSIGNED NOT NULL DEFAULT 0,
			product_id             BIGINT UNSIGNED NOT NULL DEFAULT 0,
			product_ids            VARCHAR(500)    NOT NULL DEFAULT '',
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

		dbDelta( "CREATE TABLE {$p}aia_knowledge (
			id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			source       VARCHAR(10)     NOT NULL DEFAULT 'post',
			ref_id       BIGINT UNSIGNED NOT NULL DEFAULT 0,
			chunk_no     SMALLINT        NOT NULL DEFAULT 0,
			type         VARCHAR(20)     NOT NULL DEFAULT '',
			product_id   BIGINT UNSIGNED NOT NULL DEFAULT 0,
			product_ids  VARCHAR(500)    NOT NULL DEFAULT '',
			lang         VARCHAR(5)      NOT NULL DEFAULT 'en',
			title        VARCHAR(255)    NOT NULL DEFAULT '',
			url          VARCHAR(255)    NOT NULL DEFAULT '',
			body         TEXT,
			norm         TEXT,
			content_hash CHAR(32)        NOT NULL DEFAULT '',
			updated_at   DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_ref (source, ref_id),
			FULLTEXT KEY ft_norm (norm)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aia_notes (
			id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			status     VARCHAR(10)     NOT NULL DEFAULT 'live',
			title      VARCHAR(191)    NOT NULL DEFAULT '',
			body_en    MEDIUMTEXT,
			body_ar    MEDIUMTEXT,
			link_url   VARCHAR(255)    NOT NULL DEFAULT '',
			product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			product_ids VARCHAR(500)   NOT NULL DEFAULT '',
			updated_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME        NOT NULL,
			updated_at DATETIME        NOT NULL,
			PRIMARY KEY  (id)
		) $charset;" );

		// Phase 3: photo Case Library.
		dbDelta( "CREATE TABLE {$p}aia_cases (
			id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			status                 VARCHAR(10)     NOT NULL DEFAULT 'draft',
			title_en               VARCHAR(255)    NOT NULL DEFAULT '',
			title_ar               VARCHAR(255)    NOT NULL DEFAULT '',
			symptom_en             TEXT,
			symptom_ar             TEXT,
			cause_en               TEXT,
			cause_ar               TEXT,
			fix_steps_en           TEXT,
			fix_steps_ar           TEXT,
			models                 VARCHAR(255)    NOT NULL DEFAULT '',
			warranty_impact        TEXT,
			escalate_when          TEXT,
			analysis               LONGTEXT,
			text_embedding         MEDIUMTEXT,
			uses                   INT UNSIGNED    NOT NULL DEFAULT 0,
			solved_count           INT UNSIGNED    NOT NULL DEFAULT 0,
			unsolved_count         INT UNSIGNED    NOT NULL DEFAULT 0,
			source_conversation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_by             BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_by             BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at             DATETIME        NOT NULL,
			updated_at             DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_status (status, updated_at)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aia_case_media (
			id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			case_id       BIGINT UNSIGNED NOT NULL,
			attachment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			role          VARCHAR(10)     NOT NULL DEFAULT 'symptom',
			embedding     MEDIUMTEXT,
			file_hash     CHAR(32)        NOT NULL DEFAULT '',
			created_at    DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_case (case_id)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aia_case_notes (
			id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			case_id        BIGINT UNSIGNED NOT NULL,
			author_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			kind           VARCHAR(10)     NOT NULL DEFAULT 'note',
			text           MEDIUMTEXT,
			created_at     DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_case (case_id, id)
		) $charset;" );

		dbDelta( "CREATE TABLE {$p}aia_photos (
			id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id BIGINT UNSIGNED NOT NULL,
			message_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
			file            VARCHAR(191)    NOT NULL DEFAULT '',
			mime            VARCHAR(30)     NOT NULL DEFAULT 'image/jpeg',
			file_hash       CHAR(32)        NOT NULL DEFAULT '',
			consent         TINYINT(1)      NOT NULL DEFAULT 0,
			case_id         BIGINT UNSIGNED NOT NULL DEFAULT 0,
			embedding       MEDIUMTEXT,
			created_at      DATETIME        NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_conv (conversation_id),
			KEY idx_created (created_at)
		) $charset;" );

		AIA_Photos::ensure_dir();

		if ( get_option( AIA_Settings::OPTION ) === false ) {
			add_option( AIA_Settings::OPTION, AIA_Settings::defaults(), '', 'no' );
		}
		if ( get_option( AIA_Availability::OPTION ) === false ) {
			add_option( AIA_Availability::OPTION, AIA_Availability::defaults(), '', 'no' );
		}
		if ( ! get_option( 'aia_secret' ) ) {
			add_option( 'aia_secret', wp_generate_password( 48, false, false ), '', 'no' );
		}

		if ( ! wp_next_scheduled( 'aia_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'aia_daily_cleanup' );
		}

		// First install (or upgrade to the knowledge index): build it in the background.
		if ( ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}aia_knowledge" ) && ! wp_next_scheduled( 'aia_reindex_start' ) ) {
			wp_schedule_single_event( time() + 30, 'aia_reindex_start' );
		}

		update_option( 'aia_db_version', AIA_VERSION );
	}
}
