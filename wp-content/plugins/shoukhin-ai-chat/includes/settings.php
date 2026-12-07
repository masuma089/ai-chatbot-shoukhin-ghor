<?php
// Settings > AI Chatbot page
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sgc_default_welcome() {
	return "Hi! I'm Mati, Shoukhin Ghor's shopping assistant 🌿 Ask me about products, prices, delivery or your order – in English or বাংলায়।";
}

// API key: wp-config.php te SGC_OPENAI_KEY thakle oita age nibo, na hole settings theke
function sgc_get_key() {
	if ( defined( 'SGC_OPENAI_KEY' ) && SGC_OPENAI_KEY ) {
		return SGC_OPENAI_KEY;
	}
	return trim( (string) get_option( 'sgc_api_key', '' ) );
}

add_action( 'admin_menu', 'sgc_add_menu' );

function sgc_add_menu() {
	add_options_page( 'AI Chatbot', 'AI Chatbot', 'manage_options', 'sgc-settings', 'sgc_settings_page' );
}

add_action( 'admin_init', 'sgc_register_settings' );

function sgc_register_settings() {
	register_setting( 'sgc_group', 'sgc_api_key', array( 'sanitize_callback' => 'sgc_clean_key' ) );
	register_setting( 'sgc_group', 'sgc_model', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'gpt-4o-mini' ) );
	register_setting( 'sgc_group', 'sgc_bot_name', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Mati' ) );
	register_setting( 'sgc_group', 'sgc_welcome', array( 'sanitize_callback' => 'sanitize_textarea_field' ) );
	register_setting( 'sgc_group', 'sgc_enabled', array( 'sanitize_callback' => 'sgc_clean_yes_no', 'default' => 'yes' ) );
}

// key er ghor faka rakhle ager key thakbe (key kokhono page e dekhano hoy na)
// "-" likhle key muche jabe
function sgc_clean_key( $new ) {
	$new = trim( (string) $new );
	if ( $new === '' ) {
		return get_option( 'sgc_api_key', '' );
	}
	if ( $new === '-' ) {
		return '';
	}
	return sanitize_text_field( $new );
}

function sgc_clean_yes_no( $v ) {
	return ( $v === 'yes' ) ? 'yes' : 'no';
}

function sgc_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$key     = sgc_get_key();
	$from_wp = defined( 'SGC_OPENAI_KEY' ) && SGC_OPENAI_KEY;
	$log     = get_option( 'sgc_log', array() );
	?>
	<div class="wrap">
		<h1>AI Chatbot (Shoukhin AI Chat)</h1>

		<p>
			<strong>Status:</strong>
			<?php if ( $key ) : ?>
				<span style="color:#038f81">● AI mode is ON</span> – answers come from the OpenAI API
				(key ending in <code><?php echo esc_html( substr( $key, -4 ) ); ?></code><?php echo $from_wp ? ', set in wp-config.php' : ''; ?>).
			<?php else : ?>
				<span style="color:#b26a00">● Demo mode</span> – no API key yet. The bot answers from the store data with simple keyword matching.
			<?php endif; ?>
		</p>

		<form method="post" action="options.php">
			<?php settings_fields( 'sgc_group' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="sgc_enabled">Show chat on site</label></th>
					<td>
						<select name="sgc_enabled" id="sgc_enabled">
							<option value="yes" <?php selected( get_option( 'sgc_enabled', 'yes' ), 'yes' ); ?>>Yes</option>
							<option value="no" <?php selected( get_option( 'sgc_enabled', 'yes' ), 'no' ); ?>>No</option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sgc_api_key">OpenAI API key</label></th>
					<td>
						<input type="password" name="sgc_api_key" id="sgc_api_key" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo $key ? 'Saved – leave empty to keep it' : 'sk-...'; ?>">
						<p class="description">The key is stored on the server only and is never sent to the browser. Leave empty to keep the saved key, type <code>-</code> to remove it.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sgc_model">Model</label></th>
					<td><input type="text" name="sgc_model" id="sgc_model" value="<?php echo esc_attr( get_option( 'sgc_model', 'gpt-4o-mini' ) ); ?>" class="regular-text"></td>
				</tr>
				<tr>
					<th scope="row"><label for="sgc_bot_name">Bot name</label></th>
					<td><input type="text" name="sgc_bot_name" id="sgc_bot_name" value="<?php echo esc_attr( get_option( 'sgc_bot_name', 'Mati' ) ); ?>" class="regular-text"></td>
				</tr>
				<tr>
					<th scope="row"><label for="sgc_welcome">Welcome message</label></th>
					<td><textarea name="sgc_welcome" id="sgc_welcome" rows="3" class="large-text"><?php echo esc_textarea( get_option( 'sgc_welcome', sgc_default_welcome() ) ); ?></textarea></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<h2>What the bot knows (context)</h2>
		<p>Every question is sent together with: all published products (price, sale, stock, category), delivery / payment / coupon / return rules, the product the customer is looking at, their cart, and – if logged in – their last orders.</p>

		<h2>Latest questions</h2>
		<?php if ( empty( $log ) ) : ?>
			<p>No questions yet.</p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th>Time</th><th>Question</th><th>Mode</th></tr></thead>
				<tbody>
				<?php foreach ( $log as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['time'] ); ?></td>
						<td><?php echo esc_html( $row['q'] ); ?></td>
						<td><?php echo esc_html( $row['mode'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}
