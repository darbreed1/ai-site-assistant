<?php
/**
 * Settings screen: the switchboard.
 *
 * Deliberately one page with grouped toggles rather than a wizard, because the
 * person using it is usually the agency, not the client, and wants to see
 * every switch at once when setting up a new site.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_Admin {

	const CAPABILITY = 'manage_options';

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_save' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'capture_meta_box' ) );
	}

	public static function menu() {
		add_menu_page(
			'Site Assistant',
			'Site Assistant',
			self::CAPABILITY,
			'wda-assistant',
			array( __CLASS__, 'render_settings' ),
			'dashicons-format-chat',
			58
		);

		add_submenu_page(
			'wda-assistant',
			'Assistant Settings',
			'Settings',
			self::CAPABILITY,
			'wda-assistant',
			array( __CLASS__, 'render_settings' )
		);

		add_submenu_page(
			'wda-assistant',
			'Assistant Activity',
			'Activity',
			self::CAPABILITY,
			'wda-assistant-activity',
			array( __CLASS__, 'render_activity' )
		);
	}

	public static function handle_save() {
		if ( ! isset( $_POST['wda_assistant_save'] ) ) {
			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Not allowed.' );
		}

		check_admin_referer( 'wda_assistant_settings' );

		// Preset button: overwrite the flag set and return.
		if ( ! empty( $_POST['wda_apply_preset'] ) ) {
			WDA_Config::apply_preset( sanitize_key( wp_unslash( $_POST['wda_apply_preset'] ) ) );
			wp_safe_redirect( add_query_arg( 'wda_notice', 'preset', admin_url( 'admin.php?page=wda-assistant' ) ) );
			exit;
		}

		// Sheet sync button: pull the linked sheet and return.
		if ( ! empty( $_POST['wda_sync_sheet'] ) ) {
			$url    = isset( $_POST['wda']['sheet_url'] ) ? esc_url_raw( wp_unslash( $_POST['wda']['sheet_url'] ) ) : '';
			$result = WDA_Knowledge::sync_from_url( $url );

			if ( is_wp_error( $result ) ) {
				set_transient( 'wda_sheet_error', $result->get_error_message(), 60 );
				$notice = 'sheet_failed';
			} else {
				// Keep the URL so the daily sync can use it.
				$settings = get_option( WDA_Config::OPTION_KEY, array() );
				$settings = is_array( $settings ) ? $settings : array();
				$settings['sheet_url'] = $url;
				update_option( WDA_Config::OPTION_KEY, $settings );
				WDA_Config::flush();
				$notice = 'sheet_synced';
			}

			wp_safe_redirect( add_query_arg( 'wda_notice', $notice, admin_url( 'admin.php?page=wda-assistant' ) ) );
			exit;
		}

		// Pasted CSV, for a client who would rather not publish their sheet.
		if ( ! empty( $_POST['wda_paste_csv'] ) && ! empty( $_POST['wda']['csv_raw'] ) ) {
			$parsed = WDA_Knowledge::parse_csv( wp_unslash( $_POST['wda']['csv_raw'] ) );

			if ( is_wp_error( $parsed ) ) {
				set_transient( 'wda_sheet_error', $parsed->get_error_message(), 60 );
				$notice = 'sheet_failed';
			} else {
				WDA_Knowledge::store( $parsed, 'Pasted CSV' );
				$notice = 'sheet_synced';
			}

			wp_safe_redirect( add_query_arg( 'wda_notice', $notice, admin_url( 'admin.php?page=wda-assistant' ) ) );
			exit;
		}

		$existing = get_option( WDA_Config::OPTION_KEY, array() );
		$existing = is_array( $existing ) ? $existing : array();
		$posted   = isset( $_POST['wda'] ) ? wp_unslash( $_POST['wda'] ) : array();

		$flags = array();
		foreach ( array_keys( WDA_Config::features() ) as $flag ) {
			$flags[ $flag ] = ! empty( $posted['flags'][ $flag ] );
		}

		$clean = array(
			'flags'             => $flags,
			'enabled_site_wide' => ! empty( $posted['enabled_site_wide'] ),
			'mock_mode'         => ! empty( $posted['mock_mode'] ),
			'rule_pack'         => sanitize_key( $posted['rule_pack'] ?? 'general' ),
			'business_name'     => sanitize_text_field( $posted['business_name'] ?? '' ),
			'assistant_name'    => sanitize_text_field( $posted['assistant_name'] ?? '' ),
			'greeting'          => sanitize_textarea_field( $posted['greeting'] ?? '' ),
			'persona'           => sanitize_textarea_field( $posted['persona'] ?? '' ),
			'accent_colour'     => sanitize_hex_color( $posted['accent_colour'] ?? '' ) ?: '#1f6feb',
			'accent_secondary'  => sanitize_hex_color( $posted['accent_secondary'] ?? '' ) ?: '',
			'logo_url'          => esc_url_raw( $posted['logo_url'] ?? '' ),
			'position'          => in_array( $posted['position'] ?? '', array( 'left', 'right' ), true ) ? $posted['position'] : 'right',
			'launcher_label'    => sanitize_text_field( $posted['launcher_label'] ?? '' ),
			'provider'          => in_array( $posted['provider'] ?? '', array( 'anthropic', 'openai' ), true ) ? $posted['provider'] : 'anthropic',
			'model'             => sanitize_text_field( $posted['model'] ?? '' ),
			'max_tokens'        => max( 100, min( 2000, (int) ( $posted['max_tokens'] ?? 600 ) ) ),
			'history_turns'     => max( 2, min( 20, (int) ( $posted['history_turns'] ?? 8 ) ) ),
			'rate_limit_hits'   => max( 5, (int) ( $posted['rate_limit_hits'] ?? 25 ) ),
			'rate_limit_mins'   => max( 5, (int) ( $posted['rate_limit_mins'] ?? 60 ) ),
			'handover_channel'  => in_array( $posted['handover_channel'] ?? '', array( 'whatsapp', 'email', 'both' ), true ) ? $posted['handover_channel'] : 'email',
			'whatsapp_number'   => preg_replace( '/[^0-9+]/', '', $posted['whatsapp_number'] ?? '' ),
			'handover_email'    => sanitize_email( $posted['handover_email'] ?? '' ),
			'hours'             => sanitize_text_field( $posted['hours'] ?? '' ),
			'timezone_note'     => sanitize_text_field( $posted['timezone_note'] ?? '' ),
			'coupon_code'       => sanitize_text_field( $posted['coupon_code'] ?? '' ),
			'sheet_url'         => esc_url_raw( $posted['sheet_url'] ?? '' ),
			'sheet_auto_sync'   => ! empty( $posted['sheet_auto_sync'] ),
			'disclaimer'        => sanitize_textarea_field( $posted['disclaimer'] ?? '' ),
			'audience_note'     => sanitize_textarea_field( $posted['audience_note'] ?? '' ),
			'dwell_seconds'     => max( 5, min( 180, (int) ( $posted['dwell_seconds'] ?? 25 ) ) ),
			'welcome_text'      => sanitize_textarea_field( $posted['welcome_text'] ?? '' ),
			'welcome_parting'   => sanitize_textarea_field( $posted['welcome_parting'] ?? '' ),
			'welcome_hold'      => max( 2, min( 12, (int) ( $posted['welcome_hold'] ?? 4 ) ) ),
			'faq'               => self::parse_faq( $posted['faq_raw'] ?? '' ),
			'custom_refusals'   => self::parse_refusals( $posted['refusals_raw'] ?? '' ),
		);

		// Only overwrite the key when a new one was typed, so it survives saves.
		$submitted_key = trim( (string) ( $posted['api_key'] ?? '' ) );
		if ( $submitted_key && 0 !== strpos( $submitted_key, '•' ) ) {
			$clean['api_key'] = $submitted_key;
		} elseif ( isset( $existing['api_key'] ) ) {
			$clean['api_key'] = $existing['api_key'];
		}

		update_option( WDA_Config::OPTION_KEY, array_merge( $existing, $clean ) );
		WDA_Config::flush();
		WDA_Catalog::flush_cache();

		wp_safe_redirect( add_query_arg( 'wda_notice', 'saved', admin_url( 'admin.php?page=wda-assistant' ) ) );
		exit;
	}

	/** "Question | Answer" per line. */
	private static function parse_faq( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
			if ( false === strpos( $line, '|' ) ) {
				continue;
			}
			list( $q, $a ) = array_map( 'trim', explode( '|', $line, 2 ) );
			if ( $q && $a ) {
				$out[] = array( 'q' => sanitize_text_field( $q ), 'a' => sanitize_textarea_field( $a ) );
			}
		}
		return $out;
	}

	/** "pattern | reason | wording" per line. */
	private static function parse_refusals( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
			$parts = array_map( 'trim', explode( '|', $line ) );
			if ( empty( $parts[0] ) ) {
				continue;
			}
			$out[] = array(
				'pattern' => sanitize_text_field( $parts[0] ),
				'reason'  => sanitize_text_field( $parts[1] ?? 'Site-specific rule' ),
				'copy'    => sanitize_textarea_field( $parts[2] ?? '' ),
			);
		}
		return $out;
	}

	private static function faq_to_text( $faq ) {
		$lines = array();
		foreach ( (array) $faq as $entry ) {
			if ( ! empty( $entry['q'] ) ) {
				$lines[] = $entry['q'] . ' | ' . ( $entry['a'] ?? '' );
			}
		}
		return implode( "\n", $lines );
	}

	private static function refusals_to_text( $rules ) {
		$lines = array();
		foreach ( (array) $rules as $rule ) {
			if ( ! empty( $rule['pattern'] ) ) {
				$lines[] = $rule['pattern'] . ' | ' . ( $rule['reason'] ?? '' ) . ' | ' . ( $rule['copy'] ?? '' );
			}
		}
		return implode( "\n", $lines );
	}

	public static function render_settings() {
		$c        = WDA_Config::all();
		$features = WDA_Config::features();
		$packs    = WDA_Guardrails::rule_packs();

		$groups = array();
		foreach ( $features as $key => $meta ) {
			$groups[ $meta['group'] ][ $key ] = $meta;
		}

		$notice = isset( $_GET['wda_notice'] ) ? sanitize_key( wp_unslash( $_GET['wda_notice'] ) ) : '';
		?>
		<div class="wrap">
			<h1>Site Assistant</h1>

			<?php if ( 'saved' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
			<?php elseif ( 'preset' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p>Preset applied. Check the switches below before going live.</p></div>
			<?php elseif ( 'sheet_synced' === $notice ) :
				$meta = WDA_Knowledge::meta(); ?>
				<div class="notice notice-success is-dismissible">
					<p>Approved content updated: <?php echo (int) ( $meta['count'] ?? 0 ); ?> rows, columns recognised:
					<?php echo esc_html( implode( ', ', (array) ( $meta['fields'] ?? array() ) ) ); ?>.</p>
				</div>
			<?php elseif ( 'sheet_failed' === $notice ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( get_transient( 'wda_sheet_error' ) ?: 'Could not read that sheet.' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $c['mock_mode'] ) ) : ?>
				<div class="notice notice-warning">
					<p><strong>Demo mode is on.</strong> The assistant is replying from a small set of canned answers and is not calling any AI provider. Turn this off once the API key is in.</p>
				</div>
			<?php endif; ?>

			<?php if ( empty( $c['enabled_site_wide'] ) ) : ?>
				<div class="notice notice-info">
					<p>The assistant is not showing on the site yet. Tick <strong>Show on the site</strong> below when you are ready.</p>
				</div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'wda_assistant_settings' ); ?>
				<input type="hidden" name="wda_assistant_save" value="1" />

				<h2>Start from a preset</h2>
				<p>Applies a sensible set of switches for a type of client, then you adjust.</p>
				<p>
					<?php foreach ( WDA_Config::presets() as $key => $preset ) : ?>
						<button type="submit" class="button" name="wda_apply_preset" value="<?php echo esc_attr( $key ); ?>">
							<?php echo esc_html( $preset['label'] ); ?>
						</button>
					<?php endforeach; ?>
				</p>

				<hr />

				<h2>Features</h2>
				<?php foreach ( $groups as $group => $items ) : ?>
					<h3><?php echo esc_html( $group ); ?></h3>
					<table class="form-table" role="presentation"><tbody>
					<?php foreach ( $items as $key => $meta ) :
						$blocked = in_array( 'woocommerce', $meta['requires'], true ) && ! WDA_Config::has_woocommerce();
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $meta['label'] ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="wda[flags][<?php echo esc_attr( $key ); ?>]" value="1"
										<?php checked( ! empty( $c['flags'][ $key ] ) ); ?>
										<?php disabled( $blocked ); ?> />
									<?php echo esc_html( $meta['help'] ); ?>
								</label>
								<?php if ( $blocked ) : ?>
									<p class="description"><em>Needs WooCommerce, which is not active on this site.</em></p>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endforeach; ?>

				<hr />

				<h2>Guardrails</h2>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row">Rule pack</th>
						<td>
							<select name="wda[rule_pack]">
								<?php foreach ( $packs as $key => $pack ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $c['rule_pack'], $key ); ?>>
										<?php echo esc_html( $pack['label'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">Decides which topics are refused, in the visitor's question and in the answer.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Extra refusal rules</th>
						<td>
							<textarea name="wda[refusals_raw]" rows="4" class="large-text code"
								placeholder="pattern | reason | what to say instead"><?php echo esc_textarea( self::refusals_to_text( $c['custom_refusals'] ) ); ?></textarea>
							<p class="description">One per line. The pattern is matched against the visitor's message, case insensitive.</p>
						</td>
					</tr>
				</tbody></table>

				<h2>Published answers (FAQ)</h2>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row">Entries</th>
						<td>
							<textarea name="wda[faq_raw]" rows="8" class="large-text"
								placeholder="How long does delivery take? | Courier delivery is 2 to 4 working days in main centres."><?php echo esc_textarea( self::faq_to_text( $c['faq'] ) ); ?></textarea>
							<p class="description">One per line, question and answer separated by a pipe. This is the assistant's only source for policy questions.</p>
						</td>
					</tr>
				</tbody></table>

				<?php $sheet = WDA_Knowledge::meta(); ?>
				<h2>Approved content sheet</h2>
				<p>The signed-off wording for each product. Where a sheet is in use the assistant quotes it instead of the page copy, and declines on any product the sheet does not cover. Price and stock still come live from the shop.</p>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row">Status</th>
						<td>
							<?php if ( WDA_Knowledge::has_sheet() ) : ?>
								<strong><?php echo (int) ( $sheet['count'] ?? 0 ); ?> approved rows</strong>,
								last updated <?php echo esc_html( $sheet['synced_at'] ?? 'unknown' ); ?>.
								<p class="description">Columns in use: <?php echo esc_html( implode( ', ', (array) ( $sheet['fields'] ?? array() ) ) ); ?></p>
							<?php else : ?>
								<em>No sheet loaded. The assistant is answering from page copy only.</em>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">Sheet URL</th>
						<td>
							<input type="url" name="wda[sheet_url]" class="large-text" value="<?php echo esc_attr( $c['sheet_url'] ?? '' ); ?>"
								placeholder="https://docs.google.com/spreadsheets/d/..." />
							<p class="description">Paste the normal Google Sheet link and set its sharing to "Anyone with the link can view". Any other CSV address works too.</p>
							<p>
								<button type="submit" class="button" name="wda_sync_sheet" value="1">Sync now</button>
								<label style="margin-left:12px">
									<input type="checkbox" name="wda[sheet_auto_sync]" value="1" <?php checked( ! empty( $c['sheet_auto_sync'] ) ); ?> />
									Re-sync daily
								</label>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Or paste CSV</th>
						<td>
							<textarea name="wda[csv_raw]" rows="4" class="large-text code" placeholder="sku,name,strength,pack size,ingredients,benefits,description"></textarea>
							<p>
								<button type="submit" class="button" name="wda_paste_csv" value="1">Load pasted CSV</button>
							</p>
							<p class="description">Recognised columns: sku, name, category, description, strength, pack size, price, benefits, ingredients, notes, status. A status of no/draft/hold keeps a row out.</p>
						</td>
					</tr>
				</tbody></table>

				<h2>Disclaimer and audience</h2>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row">Health disclaimer</th>
						<td>
							<textarea name="wda[disclaimer]" rows="2" class="large-text"><?php echo esc_textarea( $c['disclaimer'] ?? '' ); ?></textarea>
							<p class="description">Added to any answer that touches a health topic, when the Health disclaimer switch is on.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Audience note</th>
						<td>
							<textarea name="wda[audience_note]" rows="2" class="large-text" placeholder="e.g. Retail customers only. Wholesale and practitioner accounts go to the team."><?php echo esc_textarea( $c['audience_note'] ?? '' ); ?></textarea>
							<p class="description">Told to the assistant so it knows who it is serving and hands anyone else to a person.</p>
						</td>
					</tr>
				</tbody></table>

				<h2>Voice and appearance</h2>
				<table class="form-table" role="presentation"><tbody>
					<?php
					self::text_row( 'business_name', 'Business name', $c );
					self::text_row( 'assistant_name', 'Assistant name', $c );
					self::textarea_row( 'greeting', 'Opening message', $c );
					self::textarea_row( 'persona', 'Tone instruction', $c );
					self::text_row( 'launcher_label', 'Button label', $c );
					self::text_row( 'accent_colour', 'Primary colour', $c, 'Hex. Used for the header, launcher and buttons.' );
					self::text_row( 'accent_secondary', 'Secondary colour', $c, 'Optional. Used for the logo mark and highlights. Leave blank to use the primary.' );
					self::text_row( 'logo_url', 'Logo', $c, 'Optional image URL shown in the chat header. A square or round mark works best.' );
					?>
					<tr>
						<th scope="row">Position</th>
						<td>
							<select name="wda[position]">
								<option value="right" <?php selected( $c['position'], 'right' ); ?>>Bottom right</option>
								<option value="left" <?php selected( $c['position'], 'left' ); ?>>Bottom left</option>
							</select>
						</td>
					</tr>
				</tbody></table>

				<h2>Model</h2>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row">Provider</th>
						<td>
							<select name="wda[provider]">
								<option value="anthropic" <?php selected( $c['provider'], 'anthropic' ); ?>>Anthropic (Claude)</option>
								<option value="openai" <?php selected( $c['provider'], 'openai' ); ?>>OpenAI</option>
							</select>
						</td>
					</tr>
					<?php self::text_row( 'model', 'Model', $c ); ?>
					<tr>
						<th scope="row">API key</th>
						<td>
							<input type="password" name="wda[api_key]" class="regular-text" autocomplete="new-password"
								value="<?php echo $c['api_key'] ? '••••••••••••' : ''; ?>" />
							<p class="description">Stored server side. Never sent to the browser. Leave the dots to keep the current key.</p>
						</td>
					</tr>
					<?php
					self::number_row( 'max_tokens', 'Max answer length (tokens)', $c );
					self::number_row( 'history_turns', 'Turns of history sent', $c );
					self::number_row( 'rate_limit_hits', 'Messages allowed per visitor', $c );
					self::number_row( 'rate_limit_mins', 'Per how many minutes', $c );
					?>
				</tbody></table>

				<h2>Handover and hours</h2>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row">Route handovers to</th>
						<td>
							<select name="wda[handover_channel]">
								<option value="email" <?php selected( $c['handover_channel'], 'email' ); ?>>Email</option>
								<option value="whatsapp" <?php selected( $c['handover_channel'], 'whatsapp' ); ?>>WhatsApp</option>
								<option value="both" <?php selected( $c['handover_channel'], 'both' ); ?>>Both</option>
							</select>
						</td>
					</tr>
					<?php
					self::text_row( 'whatsapp_number', 'WhatsApp number', $c, 'International format, e.g. 27821234567' );
					self::text_row( 'handover_email', 'Notification email', $c );
					self::text_row( 'hours', 'Trading hours', $c );
					self::text_row( 'timezone_note', 'Timezone label', $c );
					self::text_row( 'coupon_code', 'Exit-offer coupon code', $c );
					self::number_row( 'dwell_seconds', 'Proactive greeting delay (seconds)', $c );
					?>
					<tr>
						<th scope="row">Welcome greeting</th>
						<td>
							<textarea name="wda[welcome_text]" rows="2" class="large-text" placeholder="Leave blank to reuse the opening message"><?php echo esc_textarea( $c['welcome_text'] ?? '' ); ?></textarea>
							<p class="description">Said on arrival, before the assistant moves to the corner.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Parting line</th>
						<td>
							<textarea name="wda[welcome_parting]" rows="2" class="large-text"><?php echo esc_textarea( $c['welcome_parting'] ?? '' ); ?></textarea>
							<p class="description">Said as it tucks away. Leave blank to skip straight to the corner.</p>
						</td>
					</tr>
					<?php self::number_row( 'welcome_hold', 'Hold the greeting for (seconds)', $c ); ?>
				</tbody></table>

				<hr />

				<h2>Go live</h2>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row">Show on the site</th>
						<td>
							<label>
								<input type="checkbox" name="wda[enabled_site_wide]" value="1" <?php checked( ! empty( $c['enabled_site_wide'] ) ); ?> />
								Render the assistant for visitors.
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Demo mode</th>
						<td>
							<label>
								<input type="checkbox" name="wda[mock_mode]" value="1" <?php checked( ! empty( $c['mock_mode'] ) ); ?> />
								Reply from canned answers instead of calling the provider. For client walkthroughs.
							</label>
						</td>
					</tr>
				</tbody></table>

				<?php submit_button( 'Save settings' ); ?>
			</form>
		</div>
		<?php
	}

	private static function text_row( $key, $label, $c, $help = '' ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<input type="text" name="wda[<?php echo esc_attr( $key ); ?>]" class="regular-text"
					value="<?php echo esc_attr( $c[ $key ] ?? '' ); ?>" />
				<?php if ( $help ) : ?><p class="description"><?php echo esc_html( $help ); ?></p><?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private static function textarea_row( $key, $label, $c ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td><textarea name="wda[<?php echo esc_attr( $key ); ?>]" rows="2" class="large-text"><?php echo esc_textarea( $c[ $key ] ?? '' ); ?></textarea></td>
		</tr>
		<?php
	}

	private static function number_row( $key, $label, $c ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td><input type="number" name="wda[<?php echo esc_attr( $key ); ?>]" class="small-text" value="<?php echo esc_attr( (int) ( $c[ $key ] ?? 0 ) ); ?>" /></td>
		</tr>
		<?php
	}

	public static function render_activity() {
		$summary  = WDA_Log::summary( 30 );
		$totals   = $summary['totals'];
		$refusals = $summary['refusals'];
		$insights = WDA_Log::insights( 30 );
		$refresh  = isset( $_GET['wda_refresh_gaps'] ) && check_admin_referer( 'wda_refresh_gaps' );
		$gaps     = WDA_Knowledge::gap_report( $refresh );
		$recent   = WDA_Log::recent( 40 );
		?>
		<div class="wrap">
			<h1>Assistant Activity</h1>
			<p>Last 30 days.</p>

			<table class="widefat striped" style="max-width:640px">
				<tbody>
					<tr><td>Messages answered</td><td><strong><?php echo (int) ( $totals['conversations'] ?? 0 ); ?></strong></td></tr>
					<tr><td>Refusals</td><td><strong><?php echo (int) ( $totals['refusals'] ?? 0 ); ?></strong></td></tr>
					<tr><td>Marked helpful</td><td><strong><?php echo (int) ( $totals['helpful'] ?? 0 ); ?></strong></td></tr>
					<tr><td>Marked unhelpful</td><td><strong><?php echo (int) ( $totals['unhelpful'] ?? 0 ); ?></strong></td></tr>
				</tbody>
			</table>

			<?php if ( $refusals ) : ?>
				<h2>What is being refused</h2>
				<table class="widefat striped" style="max-width:640px">
					<thead><tr><th>Rule</th><th>Times</th></tr></thead>
					<tbody>
					<?php foreach ( $refusals as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['refused_rule'] ); ?></td>
							<td><?php echo (int) $row['hits']; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( ! empty( $insights['top_questions'] ) ) : ?>
				<h2>Most asked</h2>
				<table class="widefat striped" style="max-width:760px">
					<thead><tr><th>Question</th><th style="width:80px">Times</th></tr></thead>
					<tbody>
					<?php foreach ( $insights['top_questions'] as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['question'] ); ?></td>
							<td><?php echo (int) $row['hits']; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( ! empty( $insights['popular'] ) ) : ?>
				<h2>Products drawing the most interest</h2>
				<table class="widefat striped" style="max-width:600px">
					<thead><tr><th>Product</th><th style="width:120px">Times surfaced</th></tr></thead>
					<tbody>
					<?php foreach ( $insights['popular'] as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['name'] ); ?></td>
							<td><?php echo (int) $row['hits']; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description">Useful for stock planning: these are the products customers are asking about, not the ones they bought.</p>
			<?php endif; ?>

			<?php if ( ! empty( $insights['unanswered'] ) ) : ?>
				<h2>Questions the assistant could not answer</h2>
				<p>These are gaps in your published content rather than refusals. Each one is something worth adding to the FAQ or the approved sheet.</p>
				<table class="widefat striped" style="max-width:760px">
					<thead><tr><th>Question</th><th style="width:170px">When</th></tr></thead>
					<tbody>
					<?php foreach ( $insights['unanswered'] as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['question'] ); ?></td>
							<td><?php echo esc_html( $row['created_at'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php
			$gap_total = 0;
			foreach ( $gaps as $list ) {
				$gap_total += count( $list );
			}
			?>
			<h2>Catalogue gaps
				<a class="button button-small" style="vertical-align:middle;margin-left:8px"
					href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=wda-assistant-activity&wda_refresh_gaps=1' ), 'wda_refresh_gaps' ) ); ?>">Refresh</a>
			</h2>
			<p class="description">Checked hourly. Use Refresh after changing products.</p>
			<?php if ( ! $gap_total ) : ?>
				<p>Nothing flagged.</p>
			<?php else : ?>
				<p>The assistant can only answer from what exists. These are the things it currently cannot speak to.</p>
				<table class="widefat striped">
					<thead><tr><th style="width:280px">Gap</th><th style="width:70px">Count</th><th>Which</th></tr></thead>
					<tbody>
					<?php foreach ( WDA_Knowledge::gap_labels() as $key => $label ) :
						if ( empty( $gaps[ $key ] ) ) {
							continue;
						}
						$items = $gaps[ $key ];
						?>
						<tr>
							<td><strong><?php echo esc_html( $label ); ?></strong></td>
							<td><?php echo count( $items ); ?></td>
							<td><?php
								echo esc_html( implode( ', ', array_slice( $items, 0, 12 ) ) );
								if ( count( $items ) > 12 ) {
									echo ' … and ' . ( count( $items ) - 12 ) . ' more';
								}
							?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2>Recent messages</h2>
			<table class="widefat striped">
				<thead><tr><th>When</th><th>Asked</th><th>Answered</th><th>Refused</th><th>Rating</th></tr></thead>
				<tbody>
				<?php if ( ! $recent ) : ?>
					<tr><td colspan="5">Nothing logged yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( (array) $recent as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['created_at'] ); ?></td>
						<td><?php echo esc_html( wp_trim_words( $row['question'], 18 ) ); ?></td>
						<td><?php echo esc_html( wp_trim_words( $row['answer'], 22 ) ); ?></td>
						<td><?php echo esc_html( $row['refused_rule'] ); ?></td>
						<td><?php echo 1 === (int) $row['rating'] ? 'Helpful' : ( -1 === (int) $row['rating'] ? 'Unhelpful' : '' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function capture_meta_box() {
		add_meta_box(
			'wda-capture-detail',
			'Submission',
			array( __CLASS__, 'render_capture_meta_box' ),
			WDA_Leads::POST_TYPE,
			'normal',
			'high'
		);
	}

	public static function render_capture_meta_box( $post ) {
		$kind       = get_post_meta( $post->ID, '_wda_kind', true );
		$fields     = get_post_meta( $post->ID, '_wda_fields', true );
		$page       = get_post_meta( $post->ID, '_wda_page', true );
		$transcript = get_post_meta( $post->ID, '_wda_transcript', true );
		?>
		<p><strong>Type:</strong> <?php echo esc_html( $kind ); ?></p>
		<table class="widefat striped" style="max-width:600px"><tbody>
		<?php foreach ( (array) $fields as $field => $value ) : ?>
			<tr>
				<th style="width:160px"><?php echo esc_html( ucwords( str_replace( '_', ' ', $field ) ) ); ?></th>
				<td><?php echo esc_html( is_scalar( $value ) ? $value : wp_json_encode( $value ) ); ?></td>
			</tr>
		<?php endforeach; ?>
			<?php if ( $page ) : ?>
				<tr><th>Page</th><td><a href="<?php echo esc_url( $page ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $page ); ?></a></td></tr>
			<?php endif; ?>
		</tbody></table>

		<?php if ( ! empty( $transcript ) && is_array( $transcript ) ) : ?>
			<h4>Conversation</h4>
			<div style="background:#f6f7f7;padding:12px;max-height:320px;overflow:auto">
				<?php foreach ( $transcript as $turn ) : ?>
					<p style="margin:0 0 8px">
						<strong><?php echo 'user' === $turn['role'] ? 'Visitor' : 'Assistant'; ?>:</strong>
						<?php echo esc_html( $turn['content'] ); ?>
					</p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php
	}
}
