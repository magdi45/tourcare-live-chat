<?php
/**
 * Plugin Name: TourCare Live Chat
 * Description: The pharmacy's live chat bubble (Layla + pharmacists). The chat itself runs on Pharmacy Pro's public server; this plugin only adds its script to every page.
 * Version: 1.1.0
 * Update URI: https://github.com/magdi45/tourcare-live-chat
 * Requires PHP: 7.4
 * Author: TourCare Apteka
 *
 * Everything the chat does — the assistant, the product search, the
 * conversation with the pharmacists — lives on Pharmacy Pro and is answered in
 * its inbox. This file holds no keys and no customer data: one setting, the
 * chat server's address, and a <script> tag.
 *
 * Replaces the older «tourcare-chatbot» plugin: deactivate that one when this
 * is switched on (it showed a second bubble, and put its API key in the page).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TCLC_VERSION = '1.1.0';   // = the header's Version; release-live-chat.ps1 sets both
const TCLC_OPTION  = 'tclc_settings';
define( 'TCLC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Updates come from the GitHub releases of magdi45/tourcare-live-chat.
require_once __DIR__ . '/includes/class-tclc-updater.php';
TCLC_Updater::init();
const TCLC_DEFAULT = 'https://app.tourcareapteka.com';

function tclc_settings() {
	$saved = get_option( TCLC_OPTION, [] );
	return wp_parse_args( is_array( $saved ) ? $saved : [], [
		'enabled' => '0',
		'server'  => TCLC_DEFAULT,
	] );
}

/** The chat server address: https only, no path, no trailing slash. */
function tclc_server( $value ) {
	$value = esc_url_raw( trim( (string) $value ), [ 'https' ] );
	$parts = wp_parse_url( $value );
	if ( empty( $parts['host'] ) ) {
		return TCLC_DEFAULT;
	}
	return 'https://' . $parts['host'] . ( empty( $parts['port'] ) ? '' : ':' . (int) $parts['port'] );
}

add_action( 'wp_footer', function () {
	$s = tclc_settings();
	if ( '1' !== $s['enabled'] || is_admin() ) {
		return;
	}
	$server = tclc_server( $s['server'] );
	printf(
		'<script src="%1$s/chat/widget.js" data-context="site" data-api="%1$s" defer></script>' . "\n",
		esc_url( $server )
	);
}, 50 );

add_action( 'admin_menu', function () {
	add_options_page( 'TourCare Live Chat', 'TourCare Live Chat', 'manage_options', 'tourcare-live-chat', 'tclc_page' );
} );

add_action( 'admin_init', function () {
	register_setting( 'tclc', TCLC_OPTION, [
		'type'              => 'array',
		'sanitize_callback' => function ( $input ) {
			$input = is_array( $input ) ? $input : [];
			return [
				'enabled' => empty( $input['enabled'] ) ? '0' : '1',
				'server'  => tclc_server( $input['server'] ?? '' ),
			];
		},
	] );
} );

function tclc_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s = tclc_settings();
	?>
	<div class="wrap">
		<h1>TourCare Live Chat</h1>
		<p>The chat runs on Pharmacy Pro. Staff answer it in «واتساب العملاء»; Layla, the product search and the opening hours are set there too.</p>
		<form method="post" action="options.php">
			<?php settings_fields( 'tclc' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Show the chat bubble</th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( TCLC_OPTION ); ?>[enabled]" value="1" <?php checked( '1', $s['enabled'] ); ?>> On every page of the website</label></td>
				</tr>
				<tr>
					<th scope="row"><label for="tclc-server">Chat server</label></th>
					<td>
						<input id="tclc-server" class="regular-text" type="url" name="<?php echo esc_attr( TCLC_OPTION ); ?>[server]" value="<?php echo esc_attr( $s['server'] ); ?>">
						<p class="description">Pharmacy Pro's public address (https). Default <?php echo esc_html( TCLC_DEFAULT ); ?>.</p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php if ( is_plugin_active( 'tourcare-chatbot/tourcare-chatbot.php' ) ) : ?>
			<div class="notice notice-warning inline"><p>The old «TourCare Chatbot» plugin is still active. Deactivate it, or the website shows two chat bubbles.</p></div>
		<?php endif; ?>
	</div>
	<?php
}
