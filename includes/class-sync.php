<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_FTS_Sync {

	const CRON_HOOK     = 'cdc_fts_cron_sync';
	const NOTICE_OPTION = 'cdc_fts_admin_notice';

	public static function init() {
		add_action( 'gform_after_submission', array( __CLASS__, 'on_submission' ), 20, 2 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_all_forms' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_popup' ) );
	}

	public static function schedules( $schedules ) {
		$schedules['cdc_fts_5min']  = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Every 5 minutes (CD Creative Form to Sheets)',
		);
		$schedules['cdc_fts_10min'] = array(
			'interval' => 10 * MINUTE_IN_SECONDS,
			'display'  => 'Every 10 minutes (CD Creative Form to Sheets)',
		);
		return $schedules;
	}

	public static function reschedule() {
		$settings = CDC_FTS_Google::settings();
		$interval = isset( $settings['cron_interval'] ) ? $settings['cron_interval'] : '10';
		wp_clear_scheduled_hook( self::CRON_HOOK );
		if ( 'off' === $interval ) {
			return;
		}
		$recurrence = ( '5' === (string) $interval ) ? 'cdc_fts_5min' : 'cdc_fts_10min';
		wp_schedule_event( time() + 60, $recurrence, self::CRON_HOOK );
	}

	public static function dedupe_on() {
		$s = CDC_FTS_Google::settings();
		return ! empty( $s['dedupe_enabled'] );
	}

	public static function on_submission( $entry, $form ) {
		$form_id = (int) $form['id'];
		$dest    = CDC_FTS_Google::destination( $form_id, $form );
		if ( empty( $dest['enabled'] ) || empty( $dest['spreadsheet_id'] ) ) {
			return;
		}
		if ( self::dedupe_on() ) {
			$entry = self::dedupe_keep_latest( array( $entry ), $form );
			$entry = $entry[0];
		}
		$result = self::push_entry( $entry, $form, $dest, true );
		self::record_result( $form_id, $dest, $entry, $result );
	}

	public static function record_result( $form_id, $dest, $entry, $result, $context = 'live' ) {
		$settings = CDC_FTS_Google::settings();
		$when     = current_time( 'mysql' );
		if ( is_wp_error( $result ) ) {
			$msg = $when . ' — Form ' . $form_id . ' entry ' . rgar( $entry, 'id' ) . ': ' . $result->get_error_message();
			$settings['last_error']   = $msg;
			$settings['last_status']  = 'fail';
			$settings['last_push']    = $when;
			CDC_FTS_Google::save_settings( $settings );
			if ( function_exists( 'gf_add_note' ) && ! empty( $entry['id'] ) ) {
				gf_add_note( $entry['id'], 0, 'CD Creative Form to Sheets', 'Google Sheets sync failed: ' . $result->get_error_message() );
			}
			self::notify_failure( $msg );
			return;
		}
		$skipped = is_array( $result ) && ! empty( $result['skipped'] );
		$settings['last_success'] = $when . ' — Form ' . $form_id . ' → ' . $dest['spreadsheet_title'] . ' / ' . $dest['tab_name'] . ' (entry ' . rgar( $entry, 'id' ) . ( $skipped ? ', already on sheet' : '' ) . ')';
		$settings['last_error']   = '';
		$settings['last_status']  = 'success';
		$settings['last_push']    = $when;
		CDC_FTS_Google::save_settings( $settings );
	}

	public static function notify_failure( $message ) {
		$settings = CDC_FTS_Google::settings();
		if ( ! empty( $settings['notify_popup'] ) ) {
			update_option(
				self::NOTICE_OPTION,
				array(
					'type'    => 'error',
					'message' => 'Form to Sheets sync failed: ' . $message,
					'time'    => time(),
				)
			);
		}
		if ( empty( $settings['notify_email'] ) ) {
			return;
		}
		$to = ! empty( $settings['notify_to'] ) ? $settings['notify_to'] : get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return;
		}
		$subject = '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] Form to Sheets sync failed';
		$body    = "CD Creative Form to Sheets reported a sync failure.\n\n"
			. $message . "\n\n"
			. "Site: " . home_url() . "\n"
			. "Time: " . current_time( 'mysql' ) . "\n\n"
			. "This is an automated notice from the plugin. Check Settings → Form to Sheets.\n";
		wp_mail( $to, $subject, $body );
	}

	public static function maybe_popup() {
		if ( ! current_user_can( CDC_FTS_CAP ) ) {
			return;
		}
		$notice = get_option( self::NOTICE_OPTION );
		if ( empty( $notice['message'] ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error is-dismissible"><p><strong>Form to Sheets:</strong> %s</p></div>',
			esc_html( $notice['message'] )
		);
		delete_option( self::NOTICE_OPTION );
	}

	public static function default_headers( $form ) {
		$headers = array( 'Entry ID', 'Submitted At', 'Source Form' );
		foreach ( $form['fields'] as $field ) {
			if ( in_array( $field->type, array( 'html', 'section', 'page', 'captcha', 'honeypot' ), true ) ) {
				continue;
			}
			$headers[] = self::field_label( $field );
		}
		$headers[] = 'User IP';
		$headers[] = 'Source URL';
		return $headers;
	}

	public static function field_label( $field ) {
		$label = trim( (string) $field->label );
		return '' === $label ? ( 'Field ' . $field->id ) : $label;
	}

	public static function row_from_entry( $entry, $form, $headers ) {
		$map = array(
			'Entry ID'     => rgar( $entry, 'id' ),
			'Submitted At' => rgar( $entry, 'date_created' ),
			'Source Form'  => $form['title'],
			'User IP'      => rgar( $entry, 'ip' ),
			'Source URL'   => rgar( $entry, 'source_url' ),
		);
		foreach ( $form['fields'] as $field ) {
			if ( in_array( $field->type, array( 'html', 'section', 'page', 'captcha', 'honeypot' ), true ) ) {
				continue;
			}
			$map[ self::field_label( $field ) ] = self::field_value( $entry, $field );
		}
		$row = array();
		foreach ( $headers as $h ) {
			$row[] = isset( $map[ $h ] ) ? (string) $map[ $h ] : '';
		}
		return $row;
	}

	public static function field_value( $entry, $field ) {
		if ( is_callable( array( $field, 'get_value_export' ) ) ) {
			$val = $field->get_value_export( $entry, '', true, true );
			if ( is_array( $val ) ) {
				$val = implode( ', ', $val );
			}
			return wp_strip_all_tags( (string) $val );
		}
		$raw = rgar( $entry, (string) $field->id );
		if ( is_array( $raw ) ) {
			$raw = implode( ', ', $raw );
		}
		return wp_strip_all_tags( (string) $raw );
	}

	public static function email_from_entry( $entry, $form ) {
		if ( ! empty( $entry['email'] ) ) {
			return strtolower( trim( $entry['email'] ) );
		}
		foreach ( $form['fields'] as $field ) {
			if ( 'email' === $field->type ) {
				return strtolower( trim( (string) rgar( $entry, (string) $field->id ) ) );
			}
		}
		return '';
	}

	public static function name_from_entry( $entry, $form ) {
		$first = '';
		$last  = '';
		foreach ( $form['fields'] as $field ) {
			if ( 'name' === $field->type ) {
				$first = trim( (string) rgar( $entry, $field->id . '.3' ) );
				$last  = trim( (string) rgar( $entry, $field->id . '.6' ) );
				if ( ! $first && ! $last ) {
					$first = trim( self::field_value( $entry, $field ) );
				}
				break;
			}
		}
		return strtolower( preg_replace( '/\s+/', ' ', trim( $first . ' ' . $last ) ) );
	}

	public static function dedupe_keep_latest( $entries, $form ) {
		$by_id  = array();
		$by_key = array();
		usort(
			$entries,
			function ( $a, $b ) {
				$ta = strtotime( rgar( $a, 'date_updated' ) ? rgar( $a, 'date_updated' ) : rgar( $a, 'date_created' ) );
				$tb = strtotime( rgar( $b, 'date_updated' ) ? rgar( $b, 'date_updated' ) : rgar( $b, 'date_created' ) );
				return $tb <=> $ta;
			}
		);
		$out = array();
		foreach ( $entries as $entry ) {
			$id = (string) rgar( $entry, 'id' );
			if ( $id && isset( $by_id[ $id ] ) ) {
				continue;
			}
			$email = self::email_from_entry( $entry, $form );
			$name  = self::name_from_entry( $entry, $form );
			$key   = ( $email || $name ) ? $name . '|' . $email : '';
			if ( $key && isset( $by_key[ $key ] ) ) {
				continue;
			}
			if ( $id ) {
				$by_id[ $id ] = true;
			}
			if ( $key ) {
				$by_key[ $key ] = true;
			}
			$out[] = $entry;
		}
		return array_reverse( $out );
	}

	public static function maybe_dedupe( $entries, $form ) {
		if ( ! self::dedupe_on() ) {
			return $entries;
		}
		return self::dedupe_keep_latest( $entries, $form );
	}

	public static function collect_entries( $form_id ) {
		$paging = array( 'offset' => 0, 'page_size' => 200 );
		$all    = array();
		do {
			$entries = GFAPI::get_entries( $form_id, array(), null, $paging );
			if ( is_wp_error( $entries ) ) {
				return $entries;
			}
			$count = count( $entries );
			$all   = array_merge( $all, $entries );
			$paging['offset'] += $paging['page_size'];
		} while ( $count === $paging['page_size'] );
		return $all;
	}

	public static function push_entry( $entry, $form, $dest = null, $skip_if_exists = true ) {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'cdc_fts_gf', 'Gravity Forms is not active.' );
		}
		if ( null === $dest ) {
			$dest = CDC_FTS_Google::destination( (int) $form['id'], $form );
		}
		if ( empty( $dest['spreadsheet_id'] ) ) {
			return new WP_Error( 'cdc_fts_sheet', 'No spreadsheet selected for this form.' );
		}
		$tab = $dest['tab_name'] ? $dest['tab_name'] : 'GF Entries';
		$ok  = CDC_FTS_Google::ensure_tab( $dest['spreadsheet_id'], $tab );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$wanted  = self::default_headers( $form );
		$headers = CDC_FTS_Google::ensure_headers( $dest['spreadsheet_id'], $tab, $wanted );
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}
		if ( $skip_if_exists ) {
			$existing = CDC_FTS_Google::get_column_values( $dest['spreadsheet_id'], $tab, 'A' );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( in_array( (string) rgar( $entry, 'id' ), $existing, true ) ) {
				return array( 'skipped' => true );
			}
		}
		$row = self::row_from_entry( $entry, $form, $headers );
		return CDC_FTS_Google::append_row( $dest['spreadsheet_id'], $tab, $row );
	}

	public static function sync_new( $form_id ) {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'cdc_fts_gf', 'Gravity Forms is not active.' );
		}
		$form = GFAPI::get_form( $form_id );
		if ( ! $form ) {
			return new WP_Error( 'cdc_fts_form', 'Form not found.' );
		}
		$dest = CDC_FTS_Google::destination( $form_id, $form );
		if ( empty( $dest['spreadsheet_id'] ) ) {
			return new WP_Error( 'cdc_fts_sheet', 'Assign a spreadsheet to this form (or set a shared workbook) first.' );
		}
		$tab = $dest['tab_name'] ? $dest['tab_name'] : 'GF Entries';
		$ok  = CDC_FTS_Google::ensure_tab( $dest['spreadsheet_id'], $tab );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$wanted  = self::default_headers( $form );
		$headers = CDC_FTS_Google::ensure_headers( $dest['spreadsheet_id'], $tab, $wanted );
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}
		$existing_ids = CDC_FTS_Google::get_column_values( $dest['spreadsheet_id'], $tab, 'A' );
		if ( is_wp_error( $existing_ids ) ) {
			return $existing_ids;
		}
		$existing_ids = array_flip( $existing_ids );
		$entries      = self::collect_entries( $form_id );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}
		$before  = count( $entries );
		$entries = self::maybe_dedupe( $entries, $form );
		$rows    = array();
		foreach ( $entries as $entry ) {
			$id = (string) rgar( $entry, 'id' );
			if ( isset( $existing_ids[ $id ] ) ) {
				continue;
			}
			$rows[] = self::row_from_entry( $entry, $form, $headers );
		}
		if ( $rows ) {
			$res = CDC_FTS_Google::append_rows( $dest['spreadsheet_id'], $tab, $rows );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}
		return array(
			'sent'     => count( $rows ),
			'dropped'  => $before - count( $entries ),
			'skipped'  => count( $entries ) - count( $rows ),
			'total_gf' => $before,
			'unique'   => count( $entries ),
			'mode'     => 'new_only',
			'tab'      => $tab,
		);
	}

	public static function clear_and_resync( $form_id ) {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'cdc_fts_gf', 'Gravity Forms is not active.' );
		}
		$form = GFAPI::get_form( $form_id );
		if ( ! $form ) {
			return new WP_Error( 'cdc_fts_form', 'Form not found.' );
		}
		$dest = CDC_FTS_Google::destination( $form_id, $form );
		if ( empty( $dest['spreadsheet_id'] ) ) {
			return new WP_Error( 'cdc_fts_sheet', 'Assign a spreadsheet first.' );
		}
		$tab = $dest['tab_name'] ? $dest['tab_name'] : 'GF Entries';
		$ok  = CDC_FTS_Google::ensure_tab( $dest['spreadsheet_id'], $tab );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$headers = self::default_headers( $form );
		$entries = self::collect_entries( $form_id );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}
		$before  = count( $entries );
		$entries = self::maybe_dedupe( $entries, $form );
		$rows    = array();
		foreach ( $entries as $entry ) {
			$rows[] = self::row_from_entry( $entry, $form, $headers );
		}
		$res = CDC_FTS_Google::rewrite_tab( $dest['spreadsheet_id'], $tab, $headers, $rows );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'sent'     => count( $rows ),
			'dropped'  => $before - count( $entries ),
			'skipped'  => 0,
			'total_gf' => $before,
			'unique'   => count( $entries ),
			'mode'     => 'clear_resync',
			'tab'      => $tab,
		);
	}

	public static function push_all_enabled() {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'cdc_fts_gf', 'Gravity Forms is not active.' );
		}
		$forms   = GFAPI::get_forms();
		$sent    = 0;
		$errors  = array();
		$ran     = 0;
		foreach ( $forms as $form ) {
			$fid  = (int) $form['id'];
			$dest = CDC_FTS_Google::destination( $fid, $form );
			if ( empty( $dest['enabled'] ) || empty( $dest['spreadsheet_id'] ) ) {
				continue;
			}
			$ran++;
			$result = self::sync_new( $fid );
			if ( is_wp_error( $result ) ) {
				$errors[] = 'Form ' . $fid . ': ' . $result->get_error_message();
			} else {
				$sent += (int) $result['sent'];
			}
		}
		$settings              = CDC_FTS_Google::settings();
		$settings['last_push'] = current_time( 'mysql' );
		$settings['last_cron'] = current_time( 'mysql' );
		if ( $errors ) {
			$settings['last_status'] = 'fail';
			$settings['last_error']  = current_time( 'mysql' ) . ' — Push: ' . implode( ' | ', $errors );
			CDC_FTS_Google::save_settings( $settings );
			self::notify_failure( $settings['last_error'] );
			return new WP_Error( 'cdc_fts_push', $settings['last_error'] );
		}
		$settings['last_status']  = 'success';
		$settings['last_error']   = '';
		$settings['last_success'] = current_time( 'mysql' ) . ' — Push complete. ' . $ran . ' form(s), ' . $sent . ' new row(s).';
		CDC_FTS_Google::save_settings( $settings );
		return array(
			'forms' => $ran,
			'sent'  => $sent,
		);
	}

	public static function cron_all_forms() {
		$result = self::push_all_enabled();
		$settings              = CDC_FTS_Google::settings();
		$settings['last_cron'] = current_time( 'mysql' );
		if ( is_wp_error( $result ) && empty( $settings['last_error'] ) ) {
			$settings['last_error']  = $result->get_error_message();
			$settings['last_status'] = 'fail';
		}
		CDC_FTS_Google::save_settings( $settings );
	}
}
