<?php
/**
 * Plugin Name: GroupOffice Support Form
 * Description: Example plugin that adds a support form to WordPress with the [groupoffice_support_form] shortcode. A submitted form becomes a ticket in the GroupOffice Support module through the JMAP API.
 * Version: 1.0.0
 * Requires PHP: 8.0
 * Author: Intermesh BV
 * License: AGPLv3
 * Text Domain: groupoffice-support
 *
 * How it works
 *
 * 1. The visitor fills in name, e-mail, subject and message.
 * 2. The plugin checks the nonce, a honeypot field, a signed timestamp (bots submit too fast), a rate limit per IP
 *    address and in total, and optionally a Cloudflare Turnstile CAPTCHA.
 * 3. It finds the customer in GroupOffice by e-mail address (Principal/query, users first, like the IMAP import does),
 *    or creates a contact in the configured address book.
 * 4. It creates a SupportTicket in the configured support list with the message as description.
 *
 * The message is deliberately not posted as a comment. GroupOffice mails a comment that isn't written by the customer
 * to the customer, so a form that posts comments could be abused to send e-mail to any address. A ticket created
 * through the API doesn't send an auto-reply either: only agents get the "new ticket" notification, when the support
 * list has it enabled.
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
			'turnstileSiteKey' => '',
			'turnstileSecret' => '',
		]);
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
		?>
		<form class="gosupport-form" method="post">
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
		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['gosupport_submit'])) {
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
		$message = sanitize_textarea_field(wp_unslash($_POST['gosupport_message'] ?? ''));

		if ($name === '' || $subject === '' || $message === '' || !is_email($email)) {
			throw new GroupOfficeSupportUserError(__('Please fill in all fields with a valid e-mail address.', 'groupoffice-support'));
		}
		if (mb_strlen($name) > self::MAX_NAME || mb_strlen($subject) > self::MAX_SUBJECT || mb_strlen($message) > self::MAX_MESSAGE) {
			throw new GroupOfficeSupportUserError(__('One of the fields is too long.', 'groupoffice-support'));
		}

		// Count the attempt only after the cheap checks, so a bot that fails them doesn't lock out a real visitor
		self::checkRateLimit((int)$s['maxPerIp'], (int)$s['maxTotal']);

		$client = new GroupOfficeSupportJmapClient($s['url'], $s['apiKey']);
		$customerId = $client->findOrCreateCustomer($email, $name, $s['addressBookId']);
		$client->createTicket(
			(string)$s['tasklistId'],
			$customerId,
			$subject,
			sprintf(
				"%s\n%s: %s\n%s: %s\n\n%s",
				__('Submitted with the website support form', 'groupoffice-support'),
				__('Name', 'groupoffice-support'), $name,
				__('E-mail', 'groupoffice-support'), $email,
				$message
			)
		);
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

		return [
			'url' => esc_url_raw(rtrim(trim($input['url'] ?? ''), '/')),
			// Leave the key field empty to keep the stored key. The page never shows it.
			'apiKey' => !empty($input['apiKey']) ? sanitize_text_field($input['apiKey']) : $old['apiKey'],
			'tasklistId' => preg_replace('/\D/', '', (string)($input['tasklistId'] ?? '')),
			'addressBookId' => preg_replace('/\D/', '', (string)($input['addressBookId'] ?? '')),
			'minSeconds' => max(0, (int)($input['minSeconds'] ?? 5)),
			'maxPerIp' => max(0, (int)($input['maxPerIp'] ?? 3)),
			'maxTotal' => max(0, (int)($input['maxTotal'] ?? 30)),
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
	 * Creates a support ticket. The message is the description, not a comment, see the top of this file.
	 *
	 * @return string Ticket ID
	 */
	public function createTicket(string $tasklistId, string $customerId, string $title, string $description): string
	{
		$today = gmdate('Y-m-d');
		$responses = $this->request([
			['SupportTicket/set', ['create' => ['t' => [
				'tasklistId' => $tasklistId,
				'customerId' => $customerId,
				'title' => $title,
				'description' => $description,
				'start' => $today,
				'due' => gmdate('Y-m-d', strtotime('+1 day')),
			]]], 't'],
		]);

		return $this->createdId($responses, 't', 't');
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

		if (is_wp_error($response)) {
			throw new RuntimeException('Request to GroupOffice failed: ' . $response->get_error_message());
		}

		$code = wp_remote_retrieve_response_code($response);
		$body = wp_remote_retrieve_body($response);
		if ($code !== 200) {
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
