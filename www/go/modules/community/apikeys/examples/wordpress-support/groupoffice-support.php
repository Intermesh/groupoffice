<?php
/**
 * Plugin Name: GroupOffice Support Form
 * Description: Example plugin that adds a support form to WordPress with the [groupoffice_support_form] shortcode. A submitted form becomes a ticket in the GroupOffice Support module through the JMAP API.
 * Version: 1.1.0
 * Requires PHP: 8.0
 * Author: Intermesh BV
 * License: AGPLv3
 * Text Domain: groupoffice-support
 *
 * How it works
 *
 * 1. The visitor fills in name, e-mail, subject and message, and may attach files.
 * 2. The plugin checks the nonce, a honeypot field, a signed timestamp (bots submit too fast), a rate limit per IP
 *    address and in total, and optionally a Cloudflare Turnstile CAPTCHA.
 * 3. It finds the customer in GroupOffice by e-mail address (Principal/query, users first, like the IMAP import does),
 *    or creates a contact in the configured address book.
 * 4. It uploads the attachments and creates a SupportTicket in the configured support list. The message is the first
 *    comment of the ticket, posted as the customer with mailStatus "received", like a message imported from e-mail.
 *
 * GroupOffice mails a comment of anyone but the customer to the customer. A comment with mailStatus "received" is the
 * customer's own message and isn't mailed. GroupOffice only allows this for the first comment of a ticket that the API
 * user created, since 26.0.67. On older versions the plugin puts the message in the description of the ticket and
 * doesn't offer attachments: there a comment would be mailed, and the form could be abused to send e-mail to any
 * address.
 *
 * The API key is only used on the WordPress server and never sent to the browser.
 */

if (!defined('ABSPATH')) {
	exit;
}

final class GroupOfficeSupportForm
{
	private const OPTION = 'gosupport_settings';
	private const NONCE_ACTION = 'gosupport_submit';

	/** The first version of GroupOffice that accepts the message of the customer as comment */
	private const COMMENT_VERSION = '26.0.67';

	private const MAX_NAME = 100;
	private const MAX_SUBJECT = 200;
	private const MAX_MESSAGE = 10000;

	/** @var array{type: string, message: string}|null Result of a submit in this request, shown by the shortcode */
	private static ?array $result = null;

	public static function init(): void
	{
		add_shortcode('groupoffice_support_form', [self::class, 'renderForm']);
		add_action('template_redirect', [self::class, 'handleSubmit']);
		add_action('admin_menu', [self::class, 'addSettingsPage']);
		add_action('admin_init', [self::class, 'registerSettings']);
	}

	/**
	 * Settings with defaults
	 */
	private static function settings(): array
	{
		return wp_parse_args(get_option(self::OPTION, []), [
			'url' => '',               // GroupOffice URL, e.g. https://groupoffice.example.com
			'apiKey' => '',
			'tasklistId' => '',        // ID of the support list for website tickets
			'addressBookId' => '',     // Address book for new customers
			'minSeconds' => 5,         // Minimum time between showing and submitting the form
			'maxPerIp' => 3,           // Tickets per IP address per hour
			'maxTotal' => 30,          // Tickets in total per hour
			'maxFiles' => 3,           // Attachments per ticket, 0 to turn them off
			'maxFileSize' => 5,        // MB per attachment
			'fileTypes' => 'jpg,jpeg,png,gif,pdf,txt,doc,docx,xls,xlsx,odt,ods',
			'turnstileSiteKey' => '',
			'turnstileSecret' => '',
		]);
	}

	/**
	 * Whether GroupOffice accepts the message as first comment, so attachments are possible too.
	 *
	 * Checks the version of GroupOffice once per 12 hours. Use the "gosupport_supports_comment" filter to override it,
	 * for example for a development version that has the feature but still reports the previous version number.
	 */
	private static function supportsComment(): bool
	{
		$s = self::settings();
		$version = get_transient('gosupport_server_version');
		if ($version === false && !empty($s['url']) && !empty($s['apiKey'])) {
			try {
				$version = (new GroupOfficeSupportJmapClient($s['url'], $s['apiKey']))->getVersion();
				set_transient('gosupport_server_version', $version, 12 * HOUR_IN_SECONDS);
			} catch (Throwable $e) {
				error_log('GroupOffice support form: could not get the version of GroupOffice: ' . $e->getMessage());
				$version = '';
			}
		}

		$supported = is_string($version) && $version !== '' && version_compare($version, self::COMMENT_VERSION, '>=');
		return (bool)apply_filters('gosupport_supports_comment', $supported, $version);
	}

	/**
	 * @return string[] Allowed file extensions, lower case
	 */
	private static function fileTypes(): array
	{
		return array_values(array_filter(array_map(
			fn($ext) => strtolower(trim($ext, " .\t\n\r")),
			explode(',', (string)self::settings()['fileTypes'])
		)));
	}

	private static function attachmentsEnabled(): bool
	{
		return (int)self::settings()['maxFiles'] > 0 && self::supportsComment();
	}

	// ----- Form -------------------------------------------------------------------------------------------------

	public static function renderForm(): string
	{
		$s = self::settings();
		$sent = isset($_GET['gosupport']) && $_GET['gosupport'] === 'sent';

		ob_start();

		if ($sent) {
			echo '<div class="gosupport-notice gosupport-success">' .
				esc_html__('Thank you. We received your request and will reply by e-mail.', 'groupoffice-support') .
				'</div>';
			return ob_get_clean();
		}

		if (self::$result) {
			echo '<div class="gosupport-notice gosupport-' . esc_attr(self::$result['type']) . '">' . esc_html(self::$result['message']) . '</div>';
		}

		// Keep the values after an error, but never after a successful submit
		$v = static function (string $name): string {
			return isset($_POST[$name]) ? esc_attr(wp_unslash((string)$_POST[$name])) : '';
		};
		$message = isset($_POST['gosupport_message']) ? esc_textarea(wp_unslash((string)$_POST['gosupport_message'])) : '';

		if (!empty($s['turnstileSiteKey'])) {
			wp_enqueue_script('cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', [], null, true);
		}
		$attachments = self::attachmentsEnabled();
		?>
		<form class="gosupport-form" method="post"<?php if ($attachments) echo ' enctype="multipart/form-data"'; ?>>
			<?php wp_nonce_field(self::NONCE_ACTION, 'gosupport_nonce'); ?>
			<input type="hidden" name="gosupport_token" value="<?php echo esc_attr(self::createTimeToken()); ?>">

			<p>
				<label for="gosupport_name"><?php esc_html_e('Name', 'groupoffice-support'); ?></label><br>
				<input type="text" id="gosupport_name" name="gosupport_name" required maxlength="<?php echo self::MAX_NAME; ?>" value="<?php echo $v('gosupport_name'); ?>">
			</p>
			<p>
				<label for="gosupport_email"><?php esc_html_e('E-mail', 'groupoffice-support'); ?></label><br>
				<input type="email" id="gosupport_email" name="gosupport_email" required maxlength="190" value="<?php echo $v('gosupport_email'); ?>">
			</p>

			<?php /* Honeypot: hidden for people, bots fill it in. Not "display:none" on the input itself, some bots skip those. */ ?>
			<p class="gosupport-hp" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;">
				<label for="gosupport_website">Website</label>
				<input type="text" id="gosupport_website" name="gosupport_website" tabindex="-1" autocomplete="off" value="">
			</p>

			<p>
				<label for="gosupport_subject"><?php esc_html_e('Subject', 'groupoffice-support'); ?></label><br>
				<input type="text" id="gosupport_subject" name="gosupport_subject" required maxlength="<?php echo self::MAX_SUBJECT; ?>" value="<?php echo $v('gosupport_subject'); ?>">
			</p>
			<p>
				<label for="gosupport_message"><?php esc_html_e('Message', 'groupoffice-support'); ?></label><br>
				<textarea id="gosupport_message" name="gosupport_message" rows="8" required maxlength="<?php echo self::MAX_MESSAGE; ?>"><?php echo $message; ?></textarea>
			</p>

			<?php if ($attachments): ?>
				<p>
					<label for="gosupport_files"><?php esc_html_e('Attachments', 'groupoffice-support'); ?></label><br>
					<input type="file" id="gosupport_files" name="gosupport_files[]" multiple
						accept="<?php echo esc_attr(implode(',', array_map(fn($ext) => '.' . $ext, self::fileTypes()))); ?>"><br>
					<small><?php echo esc_html(sprintf(
						/* translators: 1: number of files, 2: size in MB, 3: file types */
						__('At most %1$d files of %2$d MB each: %3$s', 'groupoffice-support'),
						(int)$s['maxFiles'], (int)$s['maxFileSize'], implode(', ', self::fileTypes())
					)); ?></small>
				</p>
			<?php endif; ?>

			<?php if (!empty($s['turnstileSiteKey'])): ?>
				<div class="cf-turnstile" data-sitekey="<?php echo esc_attr($s['turnstileSiteKey']); ?>"></div>
			<?php endif; ?>

			<p><button type="submit" name="gosupport_submit" value="1"><?php esc_html_e('Send', 'groupoffice-support'); ?></button></p>
		</form>
		<?php
		return ob_get_clean();
	}

	/**
	 * A timestamp signed with the WordPress salts, so a bot can't fake when the form was shown
	 */
	private static function createTimeToken(): string
	{
		$time = (string)time();
		return $time . '.' . wp_hash('gosupport' . $time);
	}

	private static function secondsSinceToken(string $token): ?int
	{
		$parts = explode('.', $token, 2);
		if (count($parts) !== 2 || !ctype_digit($parts[0]) || !hash_equals(wp_hash('gosupport' . $parts[0]), $parts[1])) {
			return null;
		}
		return time() - (int)$parts[0];
	}

	// ----- Submit -----------------------------------------------------------------------------------------------

	public static function handleSubmit(): void
	{
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			return;
		}

		// When the request is larger than post_max_size of PHP, $_POST and $_FILES are empty
		if (empty($_POST) && !empty($_SERVER['CONTENT_LENGTH']) && is_singular() && has_shortcode((string)get_post()?->post_content, 'groupoffice_support_form')) {
			self::$result = ['type' => 'error', 'message' => __('The attachments are too large.', 'groupoffice-support')];
			return;
		}

		if (empty($_POST['gosupport_submit'])) {
			return;
		}

		try {
			self::validateAndSend();
			// Post/Redirect/Get, so reloading the page doesn't submit again. Not wp_get_referer(): it returns false when the
			// referer is the current page, which it always is here. wp_safe_redirect() only allows this site.
			wp_safe_redirect(add_query_arg('gosupport', 'sent', wp_get_raw_referer() ?: home_url('/')));
			exit;
		} catch (GroupOfficeSupportUserError $e) {
			self::$result = ['type' => 'error', 'message' => $e->getMessage()];
		} catch (Throwable $e) {
			// Details go to the PHP log, not to the visitor
			error_log('GroupOffice support form: ' . $e->getMessage());
			self::$result = ['type' => 'error', 'message' => __('Sorry, your request could not be sent. Please try again later or contact us by e-mail.', 'groupoffice-support')];
		}
	}

	/**
	 * @throws GroupOfficeSupportUserError for errors the visitor can fix
	 * @throws RuntimeException for errors of the configuration or the API
	 */
	private static function validateAndSend(): void
	{
		$s = self::settings();

		if (empty($s['url']) || empty($s['apiKey']) || empty($s['tasklistId'])) {
			throw new RuntimeException('The plugin is not configured. Go to Settings -> GroupOffice Support.');
		}

		$generic = __('Your request could not be verified. Please try again.', 'groupoffice-support');

		if (!isset($_POST['gosupport_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['gosupport_nonce'])), self::NONCE_ACTION)) {
			throw new GroupOfficeSupportUserError($generic);
		}

		// Honeypot and time check. Bots get the same message as people, so they don't learn which check failed.
		if (!empty($_POST['gosupport_website'])) {
			throw new GroupOfficeSupportUserError($generic);
		}
		$seconds = self::secondsSinceToken(sanitize_text_field(wp_unslash($_POST['gosupport_token'] ?? '')));
		if ($seconds === null || $seconds < (int)$s['minSeconds'] || $seconds > DAY_IN_SECONDS) {
			throw new GroupOfficeSupportUserError($generic);
		}

		if (!empty($s['turnstileSecret']) && !self::verifyTurnstile($s['turnstileSecret'])) {
			throw new GroupOfficeSupportUserError(__('Please complete the CAPTCHA.', 'groupoffice-support'));
		}

		$name = sanitize_text_field(wp_unslash($_POST['gosupport_name'] ?? ''));
		$email = sanitize_email(wp_unslash($_POST['gosupport_email'] ?? ''));
		$subject = sanitize_text_field(wp_unslash($_POST['gosupport_subject'] ?? ''));
		// Not sanitize_textarea_field(): it removes everything between < and >, like code a customer pasted. The message
		// is escaped when it's sent.
		$message = trim(wp_check_invalid_utf8(wp_unslash((string)($_POST['gosupport_message'] ?? '')), true));

		if ($name === '' || $subject === '' || $message === '' || !is_email($email)) {
			throw new GroupOfficeSupportUserError(__('Please fill in all fields with a valid e-mail address.', 'groupoffice-support'));
		}
		if (mb_strlen($name) > self::MAX_NAME || mb_strlen($subject) > self::MAX_SUBJECT || mb_strlen($message) > self::MAX_MESSAGE) {
			throw new GroupOfficeSupportUserError(__('One of the fields is too long.', 'groupoffice-support'));
		}

		$asComment = self::supportsComment();
		$files = $asComment ? self::validateFiles() : [];

		// Count the attempt only after the cheap checks, so a bot that fails them doesn't lock out a real visitor
		self::checkRateLimit((int)$s['maxPerIp'], (int)$s['maxTotal']);

		$client = new GroupOfficeSupportJmapClient($s['url'], $s['apiKey']);
		$customerId = $client->findOrCreateCustomer($email, $name, $s['addressBookId']);

		if (!$asComment) {
			$client->createTicketWithDescription((string)$s['tasklistId'], $customerId, $subject, sprintf(
				"%s\n%s: %s\n%s: %s\n\n%s",
				__('Submitted with the website support form', 'groupoffice-support'),
				__('Name', 'groupoffice-support'), $name,
				__('E-mail', 'groupoffice-support'), $email,
				$message
			));
			return;
		}

		$attachments = [];
		foreach ($files as $file) {
			$attachments[] = [
				'blobId' => $client->upload($file['tmp_name'], $file['name'], $file['type']),
				'name' => $file['name'],
			];
		}

		$client->createTicketWithComment((string)$s['tasklistId'], $customerId, $subject, self::toHtml($message), $attachments);
	}

	/**
	 * Plain text of the visitor to HTML. The text is escaped, never sent as HTML.
	 *
	 * GroupOffice refuses a comment that looks like a script, also when it's escaped or encoded, like a customer who
	 * pastes code with <script>. Then the ticket would be created without its message. The look-alikes ‹ and › replace
	 * < and >, and a zero-width space breaks "javascript:", "style=" and encoded characters like %3C, so the message
	 * reads the same and is accepted.
	 */
	private static function toHtml(string $text): string
	{
		$zw = "\u{200B}";
		$text = str_replace(['<', '>'], ['‹', '›'], $text);
		$text = preg_replace([
			'/(script|mocha|binding)(\s*):/iu',    // javascript: and the like
			'/(style)(\s*)=/iu',                   // style=...expression()
			'/%(?=[0-9a-f]{2})/iu',                // URL encoding: %3C
			'/(&#|\\\\)(?=x[0-9a-f])/iu',          // hexadecimal codes: &#x3C; \x3C
		], ["$1$zw$2:", "$1$zw$2=", "%$zw", "$1$zw"], $text);
		return nl2br(esc_html($text), false);
	}

	/**
	 * Checks the uploaded files: number, size and type. The type is detected from the file name and content by
	 * WordPress, not taken from the browser.
	 *
	 * @return array<array{tmp_name: string, name: string, type: string}>
	 * @throws GroupOfficeSupportUserError
	 */
	private static function validateFiles(): array
	{
		$s = self::settings();
		if ((int)$s['maxFiles'] <= 0 || empty($_FILES['gosupport_files']['name']) || !is_array($_FILES['gosupport_files']['name'])) {
			return [];
		}

		$upload = $_FILES['gosupport_files'];
		$maxSize = (int)$s['maxFileSize'] * MB_IN_BYTES;
		$allowed = self::fileTypes();
		$files = [];

		foreach ($upload['name'] as $i => $originalName) {
			$error = (int)$upload['error'][$i];
			if ($error === UPLOAD_ERR_NO_FILE) {
				continue;
			}
			if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($error === UPLOAD_ERR_OK && $upload['size'][$i] > $maxSize)) {
				throw new GroupOfficeSupportUserError(sprintf(
					/* translators: 1: file name, 2: size in MB */
					__('The file "%1$s" is larger than %2$d MB.', 'groupoffice-support'), $originalName, (int)$s['maxFileSize']));
			}
			if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'][$i])) {
				throw new GroupOfficeSupportUserError(sprintf(
					/* translators: %s: file name */
					__('The file "%s" could not be uploaded.', 'groupoffice-support'), $originalName));
			}

			$name = sanitize_file_name(wp_unslash($originalName));
			$check = wp_check_filetype_and_ext($upload['tmp_name'][$i], $name);
			$ext = strtolower((string)($check['ext'] ?: pathinfo($name, PATHINFO_EXTENSION)));
			if (empty($check['type']) || !in_array($ext, $allowed, true)) {
				throw new GroupOfficeSupportUserError(sprintf(
					/* translators: 1: file name, 2: file types */
					__('The file "%1$s" is not allowed. Allowed are: %2$s', 'groupoffice-support'), $originalName, implode(', ', $allowed)));
			}

			$files[] = [
				'tmp_name' => $upload['tmp_name'][$i],
				'name' => $check['proper_filename'] ?: $name,
				'type' => $check['type'],
			];
		}

		if (count($files) > (int)$s['maxFiles']) {
			throw new GroupOfficeSupportUserError(sprintf(
				/* translators: %d: number of files */
				__('You can attach at most %d files.', 'groupoffice-support'), (int)$s['maxFiles']));
		}

		return $files;
	}

	/**
	 * The visitor's IP address. Behind a reverse proxy or CDN, set the real address with the "gosupport_client_ip"
	 * filter from a header that your proxy sets and the visitor can't, instead of trusting X-Forwarded-For.
	 */
	private static function clientIp(): string
	{
		$ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
		return (string)apply_filters('gosupport_client_ip', $ip);
	}

	private static function checkRateLimit(int $maxPerIp, int $maxTotal): void
	{
		$ipKey = 'gosupport_ip_' . md5(self::clientIp());
		$totalKey = 'gosupport_total';

		$ipCount = (int)get_transient($ipKey);
		$totalCount = (int)get_transient($totalKey);

		if (($maxPerIp > 0 && $ipCount >= $maxPerIp) || ($maxTotal > 0 && $totalCount >= $maxTotal)) {
			throw new GroupOfficeSupportUserError(__('Too many requests were sent. Please try again later or contact us by e-mail.', 'groupoffice-support'));
		}

		// The expiry restarts with every set, so the limit holds per hour after the last attempt
		set_transient($ipKey, $ipCount + 1, HOUR_IN_SECONDS);
		set_transient($totalKey, $totalCount + 1, HOUR_IN_SECONDS);
	}

	private static function verifyTurnstile(string $secret): bool
	{
		$token = sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'] ?? ''));
		if ($token === '') {
			return false;
		}

		$response = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
			'timeout' => 10,
			'body' => [
				'secret' => $secret,
				'response' => $token,
				'remoteip' => self::clientIp(),
			],
		]);

		if (is_wp_error($response)) {
			error_log('GroupOffice support form: Turnstile check failed: ' . $response->get_error_message());
			return false;
		}

		$data = json_decode(wp_remote_retrieve_body($response), true);
		return !empty($data['success']);
	}

	// ----- Settings ---------------------------------------------------------------------------------------------

	public static function addSettingsPage(): void
	{
		add_options_page('GroupOffice Support', 'GroupOffice Support', 'manage_options', 'gosupport', [self::class, 'renderSettingsPage']);
	}

	public static function registerSettings(): void
	{
		register_setting('gosupport', self::OPTION, [
			'type' => 'array',
			'sanitize_callback' => [self::class, 'sanitizeSettings'],
		]);
	}

	public static function sanitizeSettings($input): array
	{
		$old = self::settings();
		$input = is_array($input) ? $input : [];

		// Another server or key may have another version
		delete_transient('gosupport_server_version');

		return [
			'url' => esc_url_raw(rtrim(trim($input['url'] ?? ''), '/')),
			// Leave the key field empty to keep the stored key. The page never shows it.
			'apiKey' => !empty($input['apiKey']) ? sanitize_text_field($input['apiKey']) : $old['apiKey'],
			'tasklistId' => preg_replace('/\D/', '', (string)($input['tasklistId'] ?? '')),
			'addressBookId' => preg_replace('/\D/', '', (string)($input['addressBookId'] ?? '')),
			'minSeconds' => max(0, (int)($input['minSeconds'] ?? 5)),
			'maxPerIp' => max(0, (int)($input['maxPerIp'] ?? 3)),
			'maxTotal' => max(0, (int)($input['maxTotal'] ?? 30)),
			'maxFiles' => max(0, (int)($input['maxFiles'] ?? 3)),
			'maxFileSize' => max(1, (int)($input['maxFileSize'] ?? 5)),
			'fileTypes' => preg_replace('/[^a-z0-9,]/', '', strtolower((string)($input['fileTypes'] ?? ''))),
			'turnstileSiteKey' => sanitize_text_field($input['turnstileSiteKey'] ?? ''),
			'turnstileSecret' => !empty($input['turnstileSecret']) ? sanitize_text_field($input['turnstileSecret']) : (empty($input['turnstileSiteKey']) ? '' : $old['turnstileSecret']),
		];
	}

	public static function renderSettingsPage(): void
	{
		if (!current_user_can('manage_options')) {
			return;
		}
		$s = self::settings();
		$field = static function (string $key, string $label, string $help = '', string $type = 'text') use ($s): void {
			$secret = in_array($key, ['apiKey', 'turnstileSecret'], true);
			$value = $secret ? '' : (string)$s[$key];
			$placeholder = $secret && !empty($s[$key]) ? __('Stored. Leave empty to keep it.', 'groupoffice-support') : '';
			printf(
				'<tr><th scope="row"><label for="gosupport_%1$s">%2$s</label></th><td><input type="%3$s" class="regular-text" id="gosupport_%1$s" name="%4$s[%1$s]" value="%5$s" placeholder="%6$s" autocomplete="off"><p class="description">%7$s</p></td></tr>',
				esc_attr($key), esc_html($label), esc_attr($type), esc_attr(self::OPTION), esc_attr($value), esc_attr($placeholder), esc_html($help)
			);
		};
		?>
		<div class="wrap">
			<h1>GroupOffice Support</h1>
			<p><?php esc_html_e('Put the [groupoffice_support_form] shortcode on a page to show the form.', 'groupoffice-support'); ?></p>
			<?php if (!empty($s['url']) && !self::supportsComment()): ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html(sprintf(
					/* translators: %s: version number */
					__('GroupOffice %s or newer is needed for attachments and to add the message as comment. With this version the message is the description of the ticket.', 'groupoffice-support'),
					self::COMMENT_VERSION
				)); ?></p></div>
			<?php endif; ?>
			<form method="post" action="options.php">
				<?php settings_fields('gosupport'); ?>
				<table class="form-table">
					<?php
					$field('url', __('GroupOffice URL', 'groupoffice-support'), 'https://groupoffice.example.com', 'url');
					$field('apiKey', __('API key', 'groupoffice-support'), __('Of a dedicated API user. See README.md for its permissions.', 'groupoffice-support'), 'password');
					$field('tasklistId', __('Support list ID', 'groupoffice-support'), __('The list the tickets are created in.', 'groupoffice-support'), 'number');
					$field('addressBookId', __('Address book ID', 'groupoffice-support'), __('New customers are created as a contact in this address book.', 'groupoffice-support'), 'number');
					$field('minSeconds', __('Minimum seconds to fill in', 'groupoffice-support'), __('Faster submits are refused as automated.', 'groupoffice-support'), 'number');
					$field('maxPerIp', __('Tickets per IP address per hour', 'groupoffice-support'), __('0 is unlimited.', 'groupoffice-support'), 'number');
					$field('maxTotal', __('Tickets in total per hour', 'groupoffice-support'), __('0 is unlimited. Limits a flood from many addresses.', 'groupoffice-support'), 'number');
					$field('maxFiles', __('Attachments per ticket', 'groupoffice-support'), __('0 turns attachments off.', 'groupoffice-support'), 'number');
					$field('maxFileSize', __('Maximum size per attachment (MB)', 'groupoffice-support'), __('PHP limits uploads too, with upload_max_filesize and post_max_size.', 'groupoffice-support'), 'number');
					$field('fileTypes', __('Allowed file types', 'groupoffice-support'), __('Extensions separated by commas, e.g. jpg,png,pdf.', 'groupoffice-support'));
					$field('turnstileSiteKey', __('Cloudflare Turnstile site key', 'groupoffice-support'), __('Optional CAPTCHA.', 'groupoffice-support'));
					$field('turnstileSecret', __('Cloudflare Turnstile secret key', 'groupoffice-support'), '', 'password');
					?>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}

/**
 * An error with a message for the visitor
 */
final class GroupOfficeSupportUserError extends Exception
{
}

/**
 * Minimal JMAP client for the GroupOffice API
 *
 * @link https://www.group-office.com/docs/latest/developer/jmap.html
 */
final class GroupOfficeSupportJmapClient
{
	public function __construct(private string $url, private string $apiKey)
	{
	}

	/**
	 * The version of GroupOffice, from the JMAP session
	 */
	public function getVersion(): string
	{
		$response = wp_remote_get($this->url . '/api/jmap.php', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer ' . $this->apiKey],
		]);
		$session = $this->decode($response);
		return (string)($session['version'] ?? '');
	}

	/**
	 * Uploads a file
	 *
	 * @return string The blob ID
	 */
	public function upload(string $path, string $name, string $type): string
	{
		$response = wp_remote_post($this->url . '/api/upload.php', [
			'timeout' => 60,
			'headers' => [
				'Authorization' => 'Bearer ' . $this->apiKey,
				'Content-Type' => $type,
				// RFC 5987 encoding, which also keeps line breaks out of the header
				'X-File-Name' => "UTF-8''" . rawurlencode($name),
			],
			'body' => file_get_contents($path),
		]);
		$blob = $this->decode($response, 201);
		// "blobId" for older versions
		$id = $blob['id'] ?? $blob['blobId'] ?? null;
		if (empty($id)) {
			throw new RuntimeException('GroupOffice did not return a blob ID for ' . $name);
		}
		return (string)$id;
	}

	/**
	 * Finds the principal ID of a user or contact with this e-mail address, or creates a contact.
	 *
	 * @return string Principal ID, like "4" for a user or "Contact:12" for a contact
	 */
	public function findOrCreateCustomer(string $email, string $name, string $addressBookId): string
	{
		$responses = $this->request([
			['Principal/query', ['filter' => ['email' => $email, 'preferUser' => true], 'limit' => 1], 'q'],
		]);
		$ids = $this->result($responses, 'q')['ids'] ?? [];
		if (!empty($ids)) {
			return (string)$ids[0];
		}

		if ($addressBookId === '') {
			throw new RuntimeException('No address book configured for new customers.');
		}

		$parts = preg_split('/\s+/', trim($name));
		$firstName = array_shift($parts);

		$responses = $this->request([
			['Contact/set', ['create' => ['c' => [
				'addressBookId' => (int)$addressBookId,
				'isOrganization' => false,
				'firstName' => $firstName,
				'lastName' => implode(' ', $parts),
				'emailAddresses' => [['type' => 'work', 'email' => $email]],
			]]], 'c'],
		]);

		return 'Contact:' . $this->createdId($responses, 'c', 'c');
	}

	/**
	 * Creates a support ticket with the message of the customer as first comment, in one request.
	 *
	 * The comment has mailStatus "received": it's the customer's own message, so GroupOffice doesn't mail it to the
	 * customer and shows the customer as author. Needs GroupOffice 26.0.67 or newer.
	 *
	 * @param string $html The message as HTML
	 * @param array<array{blobId: string, name: string}> $attachments
	 * @return string Ticket ID
	 */
	public function createTicketWithComment(string $tasklistId, string $customerId, string $title, string $html, array $attachments): string
	{
		$responses = $this->request([
			['SupportTicket/set', ['create' => ['t' => $this->ticket($tasklistId, $customerId, $title)]], 't'],
			['Comment/set', ['create' => ['c' => [
				'entity' => 'SupportTicket',
				// The ID of the ticket created by the call above
				'#entityId' => ['resultOf' => 't', 'name' => 'SupportTicket/set', 'path' => '/created/t/id'],
				'text' => $html,
				'mailStatus' => 'received',
				'attachments' => $attachments,
			]]], 'c'],
		]);

		$ticketId = $this->createdId($responses, 't', 't');
		try {
			$this->createdId($responses, 'c', 'c');
		} catch (RuntimeException $e) {
			// The ticket exists without the message. The API user may not delete it, so tell the admin which one it is.
			throw new RuntimeException('Ticket ' . $ticketId . ' was created, but its message was not saved: ' . $e->getMessage(), 0, $e);
		}
		return $ticketId;
	}

	/**
	 * Creates a support ticket with the message as description, for GroupOffice versions before 26.0.67
	 *
	 * @return string Ticket ID
	 */
	public function createTicketWithDescription(string $tasklistId, string $customerId, string $title, string $description): string
	{
		$responses = $this->request([
			['SupportTicket/set', ['create' => ['t' => $this->ticket($tasklistId, $customerId, $title) + ['description' => $description]]], 't'],
		]);

		return $this->createdId($responses, 't', 't');
	}

	private function ticket(string $tasklistId, string $customerId, string $title): array
	{
		return [
			'tasklistId' => $tasklistId,
			'customerId' => $customerId,
			'title' => $title,
			'start' => gmdate('Y-m-d'),
			'due' => gmdate('Y-m-d', strtotime('+1 day')),
		];
	}

	private function request(array $calls): array
	{
		$response = wp_remote_post($this->url . '/api/jmap.php', [
			'timeout' => 15,
			'headers' => [
				'Authorization' => 'Bearer ' . $this->apiKey,
				'Content-Type' => 'application/json; charset=utf-8',
			],
			'body' => wp_json_encode($calls),
		]);

		return $this->decode($response);
	}

	/**
	 * @param array|WP_Error $response
	 */
	private function decode($response, int $expectedCode = 200): array
	{
		if (is_wp_error($response)) {
			throw new RuntimeException('Request to GroupOffice failed: ' . $response->get_error_message());
		}

		$code = wp_remote_retrieve_response_code($response);
		$body = wp_remote_retrieve_body($response);
		if ($code !== $expectedCode) {
			throw new RuntimeException('GroupOffice returned HTTP ' . $code . ': ' . substr($body, 0, 500));
		}

		$data = json_decode($body, true);
		if (!is_array($data)) {
			throw new RuntimeException('GroupOffice returned invalid JSON: ' . substr($body, 0, 500));
		}

		return $data;
	}

	/**
	 * The result of the call with this call ID. Throws on a JMAP method error.
	 */
	private function result(array $responses, string $callId): array
	{
		foreach ($responses as $r) {
			if (($r[2] ?? null) !== $callId) {
				continue;
			}
			if ($r[0] === 'error') {
				throw new RuntimeException('GroupOffice API error: ' . wp_json_encode($r[1]));
			}
			return $r[1];
		}
		throw new RuntimeException('No response for call ' . $callId);
	}

	private function createdId(array $responses, string $callId, string $clientId): string
	{
		$result = $this->result($responses, $callId);
		if (!empty($result['notCreated'][$clientId])) {
			throw new RuntimeException('GroupOffice refused to save: ' . wp_json_encode($result['notCreated'][$clientId]));
		}
		if (empty($result['created'][$clientId]['id'])) {
			throw new RuntimeException('GroupOffice did not return an ID: ' . wp_json_encode($result));
		}
		return (string)$result['created'][$clientId]['id'];
	}
}

GroupOfficeSupportForm::init();
