<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_FTS_Google {

	const TOKEN_TRANSIENT = 'cdc_fts_google_access_token';
	const SHEETS_SCOPE    = 'https://www.googleapis.com/auth/spreadsheets';
	const DRIVE_SCOPE     = 'https://www.googleapis.com/auth/drive.readonly';

	public static function defaults() {
		return array(
			'service_account'        => '',
			'form_feeds'             => array(),
			'cron_interval'          => '10',
			'dedupe_enabled'         => 1,
			'destination_mode'       => 'per_form',
			'shared_spreadsheet_id'  => '',
			'shared_spreadsheet_title' => '',
			'notify_email'           => 1,
			'notify_popup'           => 1,
			'notify_to'              => '',
			'last_error'             => '',
			'last_success'           => '',
			'last_cron'              => '',
			'last_status'            => 'idle',
			'last_push'              => '',
		);
	}

	public static function settings() {
		return wp_parse_args( get_option( 'cdc_fts_settings', array() ), self::defaults() );
	}

	public static function save_settings( $settings ) {
		update_option( 'cdc_fts_settings', $settings );
	}

	public static function feed( $form_id ) {
		$settings = self::settings();
		$feeds    = isset( $settings['form_feeds'] ) && is_array( $settings['form_feeds'] ) ? $settings['form_feeds'] : array();
		$form_id  = (int) $form_id;
		$feed     = isset( $feeds[ $form_id ] ) && is_array( $feeds[ $form_id ] ) ? $feeds[ $form_id ] : array();
		return wp_parse_args(
			$feed,
			array(
				'enabled'           => false,
				'spreadsheet_id'    => '',
				'spreadsheet_title' => '',
				'tab_name'          => '',
			)
		);
	}

	public static function sanitize_tab( $name ) {
		$name = wp_strip_all_tags( (string) $name );
		$name = preg_replace( '/[\[\]\*\/\\\?\:]/', '', $name );
		$name = trim( $name );
		if ( strlen( $name ) > 90 ) {
			$name = substr( $name, 0, 90 );
		}
		return $name ? $name : 'Form';
	}

	/**
	 * Resolve spreadsheet + tab for a form based on destination mode.
	 */
	public static function destination( $form_id, $form = null ) {
		$settings = self::settings();
		$feed     = self::feed( $form_id );
		$title    = $form && ! empty( $form['title'] ) ? $form['title'] : ( 'Form ' . $form_id );

		if ( 'shared' === $settings['destination_mode'] && ! empty( $settings['shared_spreadsheet_id'] ) ) {
			$tab = $feed['tab_name'] ? $feed['tab_name'] : self::sanitize_tab( $title );
			return array(
				'enabled'           => ! empty( $feed['enabled'] ),
				'spreadsheet_id'    => $settings['shared_spreadsheet_id'],
				'spreadsheet_title' => $settings['shared_spreadsheet_title'],
				'tab_name'          => $tab,
			);
		}

		$tab = $feed['tab_name'] ? $feed['tab_name'] : 'GF Entries';
		return array(
			'enabled'           => ! empty( $feed['enabled'] ),
			'spreadsheet_id'    => $feed['spreadsheet_id'],
			'spreadsheet_title' => $feed['spreadsheet_title'],
			'tab_name'          => $tab,
		);
	}

	public static function account() {
		$raw = self::settings()['service_account'];
		if ( ! $raw ) {
			return null;
		}
		$json = json_decode( $raw, true );
		if ( ! is_array( $json ) || empty( $json['client_email'] ) || empty( $json['private_key'] ) ) {
			return null;
		}
		return $json;
	}

	public static function access_token( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( $cached ) {
				return $cached;
			}
		}
		$acct = self::account();
		if ( ! $acct ) {
			return new WP_Error( 'cdc_fts_no_sa', 'No valid service account JSON saved.' );
		}
		$header = self::b64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$now    = time();
		$claim  = self::b64url(
			wp_json_encode(
				array(
					'iss'   => $acct['client_email'],
					'scope' => self::SHEETS_SCOPE . ' ' . self::DRIVE_SCOPE,
					'aud'   => 'https://oauth2.googleapis.com/token',
					'exp'   => $now + 3500,
					'iat'   => $now,
				)
			)
		);
		$unsigned = $header . '.' . $claim;
		$ok       = openssl_sign( $unsigned, $signature, $acct['private_key'], OPENSSL_ALGO_SHA256 );
		if ( ! $ok ) {
			return new WP_Error( 'cdc_fts_sign', 'Could not sign JWT. Check the private_key in the service account JSON.' );
		}
		$jwt      = $unsigned . '.' . self::b64url( $signature );
		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || empty( $body['access_token'] ) ) {
			$msg = isset( $body['error_description'] ) ? $body['error_description'] : wp_remote_retrieve_body( $response );
			return new WP_Error( 'cdc_fts_token', 'Google token error: ' . $msg );
		}
		set_transient( self::TOKEN_TRANSIENT, $body['access_token'], 50 * MINUTE_IN_SECONDS );
		return $body['access_token'];
	}

	public static function request( $method, $url, $json_body = null ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $json_body ) {
			$args['body'] = wp_json_encode( $json_body );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : wp_remote_retrieve_body( $response );
			return new WP_Error( 'cdc_fts_api', 'Google API ' . $code . ': ' . $msg );
		}
		return is_array( $data ) ? $data : array();
	}

	public static function list_spreadsheets() {
		$url  = 'https://www.googleapis.com/drive/v3/files?pageSize=100&orderBy=modifiedTime desc&q=' . rawurlencode( "mimeType='application/vnd.google-apps.spreadsheet' and trashed=false" ) . '&fields=files(id,name)';
		$data = self::request( 'GET', $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return isset( $data['files'] ) ? $data['files'] : array();
	}

	public static function list_tabs( $spreadsheet_id ) {
		$url  = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . '?fields=sheets.properties';
		$data = self::request( 'GET', $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$tabs = array();
		if ( ! empty( $data['sheets'] ) ) {
			foreach ( $data['sheets'] as $sheet ) {
				$tabs[] = $sheet['properties']['title'];
			}
		}
		return $tabs;
	}

	public static function ensure_tab( $spreadsheet_id, $tab_name ) {
		$tabs = self::list_tabs( $spreadsheet_id );
		if ( is_wp_error( $tabs ) ) {
			return $tabs;
		}
		if ( in_array( $tab_name, $tabs, true ) ) {
			return true;
		}
		$url  = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . ':batchUpdate';
		$body = array(
			'requests' => array(
				array(
					'addSheet' => array(
						'properties' => array(
							'title' => $tab_name,
						),
					),
				),
			),
		);
		$res = self::request( 'POST', $url, $body );
		return is_wp_error( $res ) ? $res : true;
	}

	public static function get_headers( $spreadsheet_id, $tab_name ) {
		$range = self::range( $tab_name, '1:1' );
		$url   = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . '/values/' . rawurlencode( $range );
		$data  = self::request( 'GET', $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['values'][0] ) ) {
			return array();
		}
		return array_map( 'strval', $data['values'][0] );
	}

	public static function ensure_headers( $spreadsheet_id, $tab_name, $wanted ) {
		$existing = self::get_headers( $spreadsheet_id, $tab_name );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( empty( $existing ) ) {
			$res = self::update_values( $spreadsheet_id, self::range( $tab_name, '1:1' ), array( $wanted ) );
			return is_wp_error( $res ) ? $res : $wanted;
		}
		$to_add = array();
		foreach ( $wanted as $h ) {
			if ( ! in_array( $h, $existing, true ) ) {
				$to_add[] = $h;
			}
		}
		if ( empty( $to_add ) ) {
			return $existing;
		}
		$merged = array_merge( $existing, $to_add );
		$res    = self::update_values( $spreadsheet_id, self::range( $tab_name, '1:1' ), array( $merged ) );
		return is_wp_error( $res ) ? $res : $merged;
	}

	public static function update_values( $spreadsheet_id, $range, $values ) {
		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . '/values/' . rawurlencode( $range ) . '?valueInputOption=USER_ENTERED';
		return self::request( 'PUT', $url, array( 'values' => $values ) );
	}

	public static function append_row( $spreadsheet_id, $tab_name, $row ) {
		$range = self::range( $tab_name, 'A1' );
		$url   = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id )
			. '/values/' . rawurlencode( $range )
			. ':append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS';
		return self::request( 'POST', $url, array( 'values' => array( $row ) ) );
	}

	public static function append_rows( $spreadsheet_id, $tab_name, $rows ) {
		if ( empty( $rows ) ) {
			return true;
		}
		$range = self::range( $tab_name, 'A1' );
		$url   = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id )
			. '/values/' . rawurlencode( $range )
			. ':append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS';
		return self::request( 'POST', $url, array( 'values' => $rows ) );
	}

	public static function clear_tab( $spreadsheet_id, $tab_name ) {
		$range = self::range( $tab_name, 'A:ZZ' );
		$url   = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id )
			. '/values/' . rawurlencode( $range ) . ':clear';
		return self::request( 'POST', $url, new stdClass() );
	}

	public static function get_column_values( $spreadsheet_id, $tab_name, $col = 'A' ) {
		$range = self::range( $tab_name, $col . ':' . $col );
		$url   = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . '/values/' . rawurlencode( $range );
		$data  = self::request( 'GET', $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out = array();
		if ( ! empty( $data['values'] ) ) {
			foreach ( $data['values'] as $i => $row ) {
				if ( 0 === $i ) {
					continue;
				}
				$out[] = isset( $row[0] ) ? (string) $row[0] : '';
			}
		}
		return $out;
	}

	public static function rewrite_tab( $spreadsheet_id, $tab_name, $headers, $rows ) {
		$cleared = self::clear_tab( $spreadsheet_id, $tab_name );
		if ( is_wp_error( $cleared ) ) {
			return $cleared;
		}
		$values = array_merge( array( $headers ), $rows );
		return self::update_values( $spreadsheet_id, self::range( $tab_name, 'A1' ), $values );
	}

	public static function range( $tab_name, $a1 ) {
		$safe = str_replace( "'", "''", $tab_name );
		return "'" . $safe . "'!" . $a1;
	}

	protected static function b64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
