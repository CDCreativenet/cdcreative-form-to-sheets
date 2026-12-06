<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_FTS_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CDC_FTS_FILE ), array( __CLASS__, 'links' ) );
	}

	public static function links( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=cdc-form-to-sheets' ) ) . '">Settings</a>';
		return $links;
	}

	public static function menu() {
		add_menu_page(
			'Form to Sheets',
			'Form to Sheets',
			CDC_FTS_CAP,
			'cdc-form-to-sheets',
			array( __CLASS__, 'render' ),
			'dashicons-media-spreadsheet',
			58
		);
	}

	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'cdc-form-to-sheets' ) ) {
			return;
		}
		wp_enqueue_style( 'cdc-fts-admin', CDC_FTS_URL . 'assets/admin.css', array(), CDC_FTS_VERSION );
	}

	public static function handle_post() {
		if ( ! current_user_can( CDC_FTS_CAP ) ) {
			return;
		}
		if ( empty( $_POST['cdc_fts_action'] ) || empty( $_POST['_wpnonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'cdc_fts_save' ) ) {
			return;
		}

		$settings = CDC_FTS_Google::settings();
		$action   = sanitize_key( wp_unslash( $_POST['cdc_fts_action'] ) );

		if ( 'save_account' === $action ) {
			$json = isset( $_POST['cdc_fts_service_account'] ) ? wp_unslash( $_POST['cdc_fts_service_account'] ) : '';
			$json = trim( $json );
			if ( $json ) {
				$decoded = json_decode( $json, true );
				if ( ! is_array( $decoded ) || empty( $decoded['client_email'] ) || empty( $decoded['private_key'] ) ) {
					add_settings_error( 'cdc_fts', 'bad_json', 'That does not look like a Google service account JSON key.', 'error' );
				} else {
					$settings['service_account'] = wp_json_encode( $decoded );
					delete_transient( CDC_FTS_Google::TOKEN_TRANSIENT );
					CDC_FTS_Google::save_settings( $settings );
					$token = CDC_FTS_Google::access_token( true );
					if ( is_wp_error( $token ) ) {
						add_settings_error( 'cdc_fts', 'token', $token->get_error_message(), 'error' );
					} else {
						add_settings_error( 'cdc_fts', 'ok', 'Service account connected as ' . $decoded['client_email'], 'updated' );
					}
				}
			} else {
				add_settings_error( 'cdc_fts', 'empty', 'Paste the full service account JSON.', 'error' );
			}
		}

		if ( 'disconnect' === $action ) {
			$settings['service_account'] = '';
			delete_transient( CDC_FTS_Google::TOKEN_TRANSIENT );
			CDC_FTS_Google::save_settings( $settings );
			add_settings_error( 'cdc_fts', 'disc', 'Google account disconnected.', 'updated' );
		}

		if ( 'save_options' === $action ) {
			$settings['dedupe_enabled']   = ! empty( $_POST['cdc_fts_dedupe'] ) ? 1 : 0;
			$settings['destination_mode'] = ( isset( $_POST['cdc_fts_mode'] ) && 'shared' === $_POST['cdc_fts_mode'] ) ? 'shared' : 'per_form';
			$settings['notify_email']     = ! empty( $_POST['cdc_fts_notify_email'] ) ? 1 : 0;
			$settings['notify_popup']     = ! empty( $_POST['cdc_fts_notify_popup'] ) ? 1 : 0;
			$settings['notify_to']        = isset( $_POST['cdc_fts_notify_to'] ) ? sanitize_email( wp_unslash( $_POST['cdc_fts_notify_to'] ) ) : '';
			$sid                          = isset( $_POST['cdc_fts_shared_sheet'] ) ? sanitize_text_field( wp_unslash( $_POST['cdc_fts_shared_sheet'] ) ) : '';
			$title                        = isset( $_POST['cdc_fts_shared_title'] ) ? sanitize_text_field( wp_unslash( $_POST['cdc_fts_shared_title'] ) ) : '';
			$settings['shared_spreadsheet_id']    = $sid;
			$settings['shared_spreadsheet_title'] = $title;
			$interval = isset( $_POST['cdc_fts_cron_interval'] ) ? sanitize_text_field( wp_unslash( $_POST['cdc_fts_cron_interval'] ) ) : '10';
			if ( ! in_array( $interval, array( 'off', '5', '10' ), true ) ) {
				$interval = '10';
			}
			$settings['cron_interval'] = $interval;
			CDC_FTS_Google::save_settings( $settings );
			CDC_FTS_Sync::reschedule();
			add_settings_error( 'cdc_fts', 'opts', 'Options saved.', 'updated' );
		}

		if ( 'save_feeds' === $action ) {
			$feeds  = isset( $settings['form_feeds'] ) && is_array( $settings['form_feeds'] ) ? $settings['form_feeds'] : array();
			$posted = isset( $_POST['cdc_fts_feed'] ) && is_array( $_POST['cdc_fts_feed'] ) ? wp_unslash( $_POST['cdc_fts_feed'] ) : array();
			foreach ( $posted as $fid => $row ) {
				$fid   = (int) $fid;
				$sid   = isset( $row['spreadsheet_id'] ) ? sanitize_text_field( $row['spreadsheet_id'] ) : '';
				$title = isset( $row['spreadsheet_title'] ) ? sanitize_text_field( $row['spreadsheet_title'] ) : '';
				$tab   = isset( $row['tab_name'] ) ? sanitize_text_field( $row['tab_name'] ) : '';
				$feeds[ $fid ] = array(
					'enabled'           => ! empty( $row['enabled'] ),
					'spreadsheet_id'    => $sid,
					'spreadsheet_title' => $title,
					'tab_name'          => $tab,
				);
			}
			$settings['form_feeds'] = $feeds;
			CDC_FTS_Google::save_settings( $settings );
			add_settings_error( 'cdc_fts', 'feeds', 'Form destinations saved.', 'updated' );
		}

		if ( 'sync_new' === $action ) {
			$form_id = isset( $_POST['cdc_fts_sync_form'] ) ? (int) $_POST['cdc_fts_sync_form'] : 0;
			if ( ! $form_id ) {
				add_settings_error( 'cdc_fts', 'nof', 'Pick a form.', 'error' );
			} else {
				$result = CDC_FTS_Sync::sync_new( $form_id );
				self::flash_sync( $result );
			}
		}

		if ( 'clear_resync' === $action ) {
			$form_id = isset( $_POST['cdc_fts_sync_form'] ) ? (int) $_POST['cdc_fts_sync_form'] : 0;
			if ( ! $form_id ) {
				add_settings_error( 'cdc_fts', 'nof', 'Pick a form.', 'error' );
			} else {
				$result = CDC_FTS_Sync::clear_and_resync( $form_id );
				self::flash_sync( $result );
			}
		}

		if ( 'push_now' === $action ) {
			$result = CDC_FTS_Sync::push_all_enabled();
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'cdc_fts', 'push', $result->get_error_message(), 'error' );
			} else {
				add_settings_error(
					'cdc_fts',
					'push',
					sprintf( 'Push complete. %d enabled form(s), %d new row(s).', $result['forms'], $result['sent'] ),
					'updated'
				);
			}
		}

		wp_safe_redirect( add_query_arg( 'settings-updated', '1', admin_url( 'admin.php?page=cdc-form-to-sheets' ) ) );
		exit;
	}

	protected static function flash_sync( $result ) {
		$s = CDC_FTS_Google::settings();
		if ( is_wp_error( $result ) ) {
			$s['last_status'] = 'fail';
			$s['last_error']  = current_time( 'mysql' ) . ' — ' . $result->get_error_message();
			$s['last_push']   = current_time( 'mysql' );
			CDC_FTS_Google::save_settings( $s );
			CDC_FTS_Sync::notify_failure( $s['last_error'] );
			add_settings_error( 'cdc_fts', 'sync', $result->get_error_message(), 'error' );
			return;
		}
		$s['last_status']  = 'success';
		$s['last_error']   = '';
		$s['last_success'] = current_time( 'mysql' ) . ' — ' . $result['sent'] . ' row(s) written to ' . $result['tab'];
		$s['last_push']    = current_time( 'mysql' );
		CDC_FTS_Google::save_settings( $s );
		add_settings_error(
			'cdc_fts',
			'sync',
			sprintf(
				'Sync finished: %d rows written. %d Gravity Forms entries, %d after optional dedupe, %d already on the sheet.',
				$result['sent'],
				$result['total_gf'],
				$result['unique'],
				$result['skipped']
			),
			'updated'
		);
	}

	public static function render() {
		if ( ! current_user_can( CDC_FTS_CAP ) ) {
			return;
		}
		$settings  = CDC_FTS_Google::settings();
		$acct      = CDC_FTS_Google::account();
		$forms     = class_exists( 'GFAPI' ) ? GFAPI::get_forms() : array();
		$sheets    = array();
		$sheet_err = '';
		if ( $acct ) {
			$list = CDC_FTS_Google::list_spreadsheets();
			if ( is_wp_error( $list ) ) {
				$sheet_err = $list->get_error_message();
			} else {
				$sheets = $list;
			}
		}
		$status = isset( $settings['last_status'] ) ? $settings['last_status'] : 'idle';
		?>
		<div class="wrap cdc-fts-wrap">
			<h1>CD Creative Form to Sheets</h1>
			<p class="cdc-fts-lead">Send Gravity Forms entries to Google Sheets. Built by <a href="https://cdcreative.net" target="_blank" rel="noopener">CD Creative</a> — CD Creative. Development assistance by Grok (xAI).</p>
			<?php settings_errors( 'cdc_fts' ); ?>

			<section class="cdc-fts-card cdc-fts-card-wide cdc-fts-status-card">
				<h2>Sync status</h2>
				<div class="cdc-fts-status-row">
					<span class="cdc-fts-dot cdc-fts-dot-<?php echo esc_attr( $status ); ?>" aria-hidden="true"></span>
					<strong>
						<?php
						if ( 'success' === $status ) {
							echo 'Success';
						} elseif ( 'fail' === $status ) {
							echo 'Fail';
						} else {
							echo 'Idle — no push yet';
						}
						?>
					</strong>
					<form method="post" class="cdc-fts-push">
						<?php wp_nonce_field( 'cdc_fts_save' ); ?>
						<input type="hidden" name="cdc_fts_action" value="push_now" />
						<button class="button button-primary">Push now</button>
					</form>
				</div>
				<p><strong>Last success:</strong> <?php echo $settings['last_success'] ? esc_html( $settings['last_success'] ) : '—'; ?></p>
				<p><strong>Last error:</strong> <?php echo $settings['last_error'] ? esc_html( $settings['last_error'] ) : '—'; ?></p>
				<p><strong>Last cron:</strong> <?php echo $settings['last_cron'] ? esc_html( $settings['last_cron'] ) : '—'; ?>
					&nbsp;·&nbsp;<strong>Last push:</strong> <?php echo $settings['last_push'] ? esc_html( $settings['last_push'] ) : '—'; ?></p>
				<p class="description">Push now runs the same incremental sync as the timer: every enabled form, add missing Entry IDs only.</p>
			</section>

			<section class="cdc-fts-card cdc-fts-card-wide cdc-fts-guide">
				<h2>Connect Google (once)</h2>
				<ol class="cdc-fts-steps">
					<li>Open <a href="https://console.cloud.google.com" target="_blank" rel="noopener">Google Cloud Console</a> on the Google account that will own the sheets.</li>
					<li>Create a project. Enable <strong>Google Sheets API</strong> and <strong>Google Drive API</strong>.</li>
					<li>Credentials → Create credentials → <strong>Service account</strong>. Skip optional roles.</li>
					<li>Keys → Add key → JSON. Copy the <code>client_email</code> (ends in <code>iam.gserviceaccount.com</code>).</li>
					<li>Paste the full JSON below → Save &amp; test connection.</li>
					<li>Share each destination spreadsheet with that email as <strong>Editor</strong>.</li>
				</ol>
				<p class="description">There is no “Sign in with Google” button. Full steps: SETUP-GOOGLE.md in the plugin folder.</p>
			</section>

			<section class="cdc-fts-card cdc-fts-card-wide">
				<h2>1. Google connector</h2>
				<?php if ( $acct ) : ?>
					<p class="cdc-fts-ok">Connected as <code><?php echo esc_html( $acct['client_email'] ); ?></code></p>
					<form method="post">
						<?php wp_nonce_field( 'cdc_fts_save' ); ?>
						<input type="hidden" name="cdc_fts_action" value="disconnect" />
						<button class="button">Disconnect</button>
					</form>
				<?php else : ?>
					<form method="post">
						<?php wp_nonce_field( 'cdc_fts_save' ); ?>
						<input type="hidden" name="cdc_fts_action" value="save_account" />
						<textarea name="cdc_fts_service_account" rows="6" class="large-text code" placeholder='{"type":"service_account","client_email":"...@....iam.gserviceaccount.com","private_key":"-----BEGIN PRIVATE KEY-----\\n...",...}'></textarea>
						<p><button class="button button-primary">Save &amp; test connection</button></p>
					</form>
				<?php endif; ?>
				<?php if ( $sheet_err ) : ?>
					<p class="cdc-fts-err"><?php echo esc_html( $sheet_err ); ?></p>
				<?php endif; ?>
			</section>

			<section class="cdc-fts-card cdc-fts-card-wide">
				<h2>2. Options</h2>
				<form method="post">
					<?php wp_nonce_field( 'cdc_fts_save' ); ?>
					<input type="hidden" name="cdc_fts_action" value="save_options" />
					<p>
						<label>
							<input type="checkbox" name="cdc_fts_dedupe" value="1" <?php checked( ! empty( $settings['dedupe_enabled'] ) ); ?> />
							<strong>Remove duplicates</strong> — keep the latest row per Name + Email. Entry ID is never written twice either way.
						</label>
					</p>
					<p>
						<label>
							<input type="radio" name="cdc_fts_mode" value="per_form" <?php checked( $settings['destination_mode'], 'per_form' ); ?> />
							<strong>One spreadsheet per form</strong> (recommended for separate events)
						</label><br />
						<label>
							<input type="radio" name="cdc_fts_mode" value="shared" <?php checked( $settings['destination_mode'], 'shared' ); ?> />
							<strong>All enabled forms → one spreadsheet, different tabs</strong>
						</label>
					</p>
					<p>
						<label>Shared spreadsheet (used only in “one workbook” mode)<br />
						<select name="cdc_fts_shared_sheet" class="cdc-fts-sheet-select regular-text">
							<option value="">— Select shared workbook —</option>
							<?php foreach ( $sheets as $file ) : ?>
								<option value="<?php echo esc_attr( $file['id'] ); ?>" <?php selected( $settings['shared_spreadsheet_id'], $file['id'] ); ?> data-title="<?php echo esc_attr( $file['name'] ); ?>">
									<?php echo esc_html( $file['name'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<input type="hidden" name="cdc_fts_shared_title" class="cdc-fts-sheet-title" value="<?php echo esc_attr( $settings['shared_spreadsheet_title'] ); ?>" />
						</label>
					</p>
					<p>
						<label>
							<input type="checkbox" name="cdc_fts_notify_email" value="1" <?php checked( ! empty( $settings['notify_email'] ) ); ?> />
							Email the site admin when a sync fails
						</label><br />
						<label>Notify address (blank = WordPress admin email)<br />
							<input type="email" name="cdc_fts_notify_to" class="regular-text" value="<?php echo esc_attr( $settings['notify_to'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
						</label>
					</p>
					<p>
						<label>
							<input type="checkbox" name="cdc_fts_notify_popup" value="1" <?php checked( ! empty( $settings['notify_popup'] ) ); ?> />
							Show a WordPress admin notice after a failed sync
						</label>
					</p>
					<p>
						<label><strong>Auto-sync</strong><br />
						<select name="cdc_fts_cron_interval">
							<option value="off" <?php selected( $settings['cron_interval'], 'off' ); ?>>Off (live submit hook only)</option>
							<option value="5" <?php selected( $settings['cron_interval'], '5' ); ?>>Every 5 minutes</option>
							<option value="10" <?php selected( $settings['cron_interval'], '10' ); ?>>Every 10 minutes</option>
						</select>
						</label>
					</p>
					<p><button class="button button-primary">Save options</button></p>
				</form>
			</section>

			<section class="cdc-fts-card cdc-fts-card-wide">
				<h2>3. Forms</h2>
				<?php if ( ! class_exists( 'GFAPI' ) ) : ?>
					<p class="cdc-fts-err">Gravity Forms is required and is not active. This plugin does not include Gravity Forms.</p>
				<?php else : ?>
					<form method="post" id="cdc-fts-feeds">
						<?php wp_nonce_field( 'cdc_fts_save' ); ?>
						<input type="hidden" name="cdc_fts_action" value="save_feeds" />
						<table class="widefat striped">
							<thead>
								<tr>
									<th>On</th>
									<th>Gravity Form</th>
									<th>Spreadsheet (per-form mode)</th>
									<th>Tab name</th>
									<th></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $forms as $form ) : ?>
								<?php
								$fid  = (int) $form['id'];
								$feed = CDC_FTS_Google::feed( $fid );
								$dest = CDC_FTS_Google::destination( $fid, $form );
								?>
								<tr>
									<td><input type="checkbox" name="cdc_fts_feed[<?php echo esc_attr( $fid ); ?>][enabled]" value="1" <?php checked( ! empty( $feed['enabled'] ) ); ?> /></td>
									<td>
										<strong><?php echo esc_html( $form['title'] ); ?></strong><br />
										<span class="description">ID <?php echo esc_html( $fid ); ?>
										<?php if ( 'shared' === $settings['destination_mode'] && ! empty( $dest['spreadsheet_id'] ) ) : ?>
											· writes to shared tab <code><?php echo esc_html( $dest['tab_name'] ); ?></code>
										<?php endif; ?>
										</span>
									</td>
									<td>
										<select name="cdc_fts_feed[<?php echo esc_attr( $fid ); ?>][spreadsheet_id]" class="cdc-fts-sheet-select regular-text">
											<option value="">— Select spreadsheet —</option>
											<?php foreach ( $sheets as $file ) : ?>
												<option value="<?php echo esc_attr( $file['id'] ); ?>" <?php selected( $feed['spreadsheet_id'], $file['id'] ); ?> data-title="<?php echo esc_attr( $file['name'] ); ?>">
													<?php echo esc_html( $file['name'] ); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<input type="hidden" name="cdc_fts_feed[<?php echo esc_attr( $fid ); ?>][spreadsheet_title]" class="cdc-fts-sheet-title" value="<?php echo esc_attr( $feed['spreadsheet_title'] ); ?>" />
									</td>
									<td>
										<input type="text" name="cdc_fts_feed[<?php echo esc_attr( $fid ); ?>][tab_name]" value="<?php echo esc_attr( $feed['tab_name'] ); ?>" class="regular-text" placeholder="<?php echo 'shared' === $settings['destination_mode'] ? esc_attr( CDC_FTS_Google::sanitize_tab( $form['title'] ) ) : 'GF Entries'; ?>" />
									</td>
									<td>
										<?php if ( ! empty( $dest['spreadsheet_id'] ) ) : ?>
											<a href="<?php echo esc_url( 'https://docs.google.com/spreadsheets/d/' . $dest['spreadsheet_id'] . '/edit' ); ?>" target="_blank" rel="noopener">Open</a>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<p class="description">Per-form mode uses the spreadsheet column. Shared mode uses the workbook in Options and creates one tab per form (blank tab name = form title).</p>
						<p><button class="button button-primary">Save form destinations</button></p>
					</form>

					<hr />
					<h3>One form at a time</h3>
					<form method="post" style="margin-bottom:10px;">
						<?php wp_nonce_field( 'cdc_fts_save' ); ?>
						<input type="hidden" name="cdc_fts_action" value="sync_new" />
						<select name="cdc_fts_sync_form">
							<?php foreach ( $forms as $form ) : ?>
								<option value="<?php echo esc_attr( $form['id'] ); ?>"><?php echo esc_html( $form['title'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<button class="button">Add missing rows</button>
					</form>
					<form method="post" onsubmit="return confirm('This clears ONLY that form’s destination tab, then rewrites current entries. Other tabs stay. Continue?');">
						<?php wp_nonce_field( 'cdc_fts_save' ); ?>
						<input type="hidden" name="cdc_fts_action" value="clear_resync" />
						<select name="cdc_fts_sync_form">
							<?php foreach ( $forms as $form ) : ?>
								<option value="<?php echo esc_attr( $form['id'] ); ?>"><?php echo esc_html( $form['title'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<button class="button">Clear tab and resync</button>
					</form>
				<?php endif; ?>
			</section>

			<section class="cdc-fts-card cdc-fts-card-wide cdc-fts-legal">
				<h2>License, credit, and disclaimer</h2>
				<p>Author: <strong>CD Creative</strong> · Company: <strong>CD Creative</strong> · <a href="https://cdcreative.net" target="_blank" rel="noopener">cdcreative.net</a></p>
				<p>Development assistance: <strong>Grok (xAI)</strong>.</p>
				<p>Licensed under GPL-2.0-or-later. Gravity Forms is a third-party product and is not included. Google Sheets / Drive APIs are subject to Google’s terms.</p>
				<p><strong>No warranty.</strong> This plugin is provided “as is.” CD Creative, CD Creative, and xAI make no promise of fitness, security, uptime, or suitability for every site, country, or use case. You are responsible for complying with applicable privacy, data-protection, employment, advertising, and corporate laws (including GDPR, CCPA, and similar rules) for any personal data you collect or send to Google. Use is entirely at your risk. See <code>DISCLAIMER.txt</code>.</p>
			</section>
		</div>
		<script>
		(function(){
			document.querySelectorAll('.cdc-fts-sheet-select').forEach(function(sel){
				sel.addEventListener('change', function(){
					var opt = sel.options[sel.selectedIndex];
					var hid = sel.parentNode.querySelector('.cdc-fts-sheet-title');
					if (hid) hid.value = opt ? (opt.getAttribute('data-title') || '') : '';
				});
			});
		})();
		</script>
		<?php
	}
}
