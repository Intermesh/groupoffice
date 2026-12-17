<?php

namespace go\core\mail;

use GO\Base\Html\Error;
use go\core\ErrorHandler;
use go\core\http\PostResponseProcessor;
use go\core\http\Request;
use go\core\model\SmtpAccount;
use go\core\model\User;
use go\core\util\StringUtil;
use GO\Email\Model\Account;
use go\modules\community\history\model\LogEntry;
use go\modules\community\oauth2client\model\Oauth2Client;
use League\OAuth2\Client\Provider\Google;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\OAuth;
use PHPMailer\PHPMailer\SMTP;

/**
 * Sends mail messages
 * 
 * @example
 * ````
 * $message = go()->getMailer()->compose();
 * $message->setTo()->setFrom()->setBody()->send();
 * ```
 *
 * @author Merijn Schering <mschering@intermesh.nl>
 * @copyright Intermesh BV
 */
class Mailer {

	private PHPMailer $mail;
	private ?SmtpAccount $smtpAccount = null;
	private Account|SendingAccount|null $emailAccount = null;
	/**
	 * @var true
	 */
	private bool $sent = false;

	/**
	 * From e-mail that will be used when you use {@see compose()}
	 *
	 * This is set when you use {@see App::getMailer()}
	 */
	/**
	 * When set, sending is refused with this reason. For example during the request of an AI assistant (MCP), so text
	 * written by others, like an e-mail it reads, can't make it send data to someone.
	 */
	public static ?string $sendingDisabled = null;

	public string|null $fromEmail;

	/**
	 * From name that will be used when you use {@see compose()}
	 *
	 * This is set when you use {@see App::getMailer()}
	 */
	public string|null $fromName;

	/**
	 * Reply-To header that will be used when you use {@see compose()}
	 *
	 * This is set when you use {@see App::getMailer()}
	 */
	public string|null $replyTo;

	/**
	 * Create a new mail message
	 * @return Message
	 */
	public function compose(): Message
	{
		$message = new Message();

		if(!isset($this->fromEmail)) {
			if($this->emailAccount instanceof Account) {
				$alias = $this->emailAccount->getDefaultAlias();
				$this->fromEmail = $alias->email;
				$this->fromName = $alias->name;
			} else if(isset($this->smtpAccount)){
				$this->fromEmail = $this->smtpAccount->fromEmail;
				$this->fromName = $this->smtpAccount->fromName;
			}
		}

		$message->setMailer($this);

		return $message;
	}
	/**
	 * Provide SMTP account. If omited the system notification settings will be used.
	 * 
	 * @param SmtpAccount $account
	 * @return $this
	 */
	public function setSmtpAccount(SmtpAccount $account): static
	{
		$this->smtpAccount = $account;

		$this->emailAccount = null;
		return $this;
	}

	/**
	 * Set an e-mail account for sending
	 *
	 * With a {@see SendingAccount}, {@see compose()} doesn't set a from address: set it on the message.
	 *
	 * @param Account|SendingAccount $account An account of the old or the new e-mail module
	 * @return $this
	 */
	public function setEmailAccount(Account|SendingAccount $account): static
	{
		$this->emailAccount = $account;
		$this->smtpAccount = null;

		return $this;
	}

	/**
	 * Check if the mailer is configured with a user e-mail account
	 *
	 * @return bool
	 */
	public function hasAccount() : bool {
		return isset($this->emailAccount);
	}

	/**
	 * @param bool $sending With the config option "debugEmail", only that address gets the message. A message that is
	 *   only stored, like a draft, keeps its recipients.
	 */
	private function prepareMessage(Message $message, bool $sending): void
	{
		if($sending && !empty(go()->getConfig()['debugEmail'])){
			$message->setTo(go()->getConfig()['debugEmail']);
			$message->setBcc('');
			$message->setCc('');
			go()->warn("E-mail debugging is enabled in the Group-Office configuration. All emails are send to: ".go()->getConfig()['debugEmail']);
		}

		$this->initTransport();

		$this->applyMessage($message);

		if($message->isSmimeSinged()) {
			$this->mail->smimeSign(
				$message->getSmimeCertificate(),
				$message->getSmimePrivateKey(),
				$message->getSmimePassword(),
				$message->getSmimeExtraCertsFile()
			);
		}

		if($message->isSmimeEncrypted()) {
			$this->mail->smimeEncrypt($message->getSmimeEncryptRecipientCertificates());
		}
	}

	/**
	 * Send the given Message like it would be sent in a mail client.
	 *
	 * All recipients (with the exception of Bcc) will be able to see the other
	 * recipients this message was sent to.
	 *
	 * Recipient/sender data will be retrieved from the Message object.
	 *
	 *
	 * @throws Exception
	 */
	public function send(Message $message) : void
	{
		self::checkSendingAllowed();

		$message->setMailer($this);
		$this->prepareMessage($message, true);

		$this->log($message);

		$this->mail->send();
		$this->sent = true;
	}

	/**
	 * @throws Exception When sending is disabled, see {@see $sendingDisabled}
	 */
	private static function checkSendingAllowed(): void
	{
		if (isset(self::$sendingDisabled)) {
			throw new Exception(self::$sendingDisabled);
		}
	}

	/**
	 * Send the message after the response has been sent and the client connection has been closed.
	 *
	 * @param Message $message
	 * @param callable|null $onSuccess Called on success with message as parameter
	 * @param callable|null $onError Called on error with message and exception as parameter
	 * @return void
	 * @see PostResponseProcessor
	 *
	 */
	public function sendAfterResponse(Message $message, callable|null $onSuccess = null, callable|null $onError = null) {
		PostResponseProcessor::get()->addTask(function() use ($message, $onSuccess, $onError){
			go()->debug("Post response sending message");
			try {
				$this->send($message);
				if(isset($onError)) {
					call_user_func($onSuccess, $message);
				}
			} catch(\Throwable $e) {
				if(isset($onError)) {
					call_user_func($onError, $message, $e);
				} else {
					ErrorHandler::logException($e, "Failed to send message");
				}
			}
		});
	}

	/**
	 * Output message to a readable stream
	 *
	 * @param Message $message
	 * @return false|resource
	 * @throws Exception
	 */
	public function toStream(Message $message) {

		if(!$this->sent) {
			$this->prepareMessage($message, false);

			$this->mail->preSend();
		}
		$mime = $this->mail->getSentMIMEMessage();

		$stream = fopen('php://memory','r+');
		fwrite($stream, $mime);
		rewind($stream);

		return $stream;
	}

	/**
	 * Output message to string
	 *
	 * @param Message $message
	 * @return string
	 * @throws Exception
	 */
	public function toString(Message $message) :string {

		if(!$this->sent) {
			$this->prepareMessage($message, false);

			$this->mail->preSend();
		}
		return $this->mail->getSentMIMEMessage();
	}

	public function lastError(): string
	{
		return isset($this->mail) ? $this->mail->ErrorInfo : "";
	}

	private function initTransport() {

		$this->mail = new PHPMailer();
		if(go()->getConfig()['mailerDebugLevel'] > 0) {
			$this->mail->SMTPDebug = min(intval(go()->getConfig()['mailerDebugLevel']), SMTP::DEBUG_LOWLEVEL);
			$this->mail->Debugoutput = function($msg, $level)  {
				go()->debug($msg);
			};
		}
		$this->mail->setSMTPInstance(new PHPMailerSMTP());
		$this->mail->isSMTP();
		$this->mail->SMTPAutoTLS = false;
		$this->mail->XMailer = 'Group-Office';

		if(!empty(go()->getConfig()['mailerDebugHost'])) {
			$this->initTransportTesting();
		} else	if(isset($this->smtpAccount)) {
			$this->initTransportSmtpAccount();
		} else if (isset($this->emailAccount)) {
			$this->initTransportEmailAccount();
		} else {
			$this->initTransportSystemSettings();
		}

		$this->mail->getSMTPInstance()->setTimeout(go()->getSettings()->smtpTimeout);

		//speeds up multiple sends.
		$this->mail->SMTPKeepAlive = true;

		go()->debug("SMTP Host: ".$this->mail->Host);

	}

	private function disableSSLVerification() {
		$this->mail->SMTPOptions = array(
			'ssl' => array(
				'verify_peer' => false,
				'verify_peer_name' => false,
				'allow_self_signed' => true
			)
		);
	}

	private function initTransportTesting(): void
	{

		go()->debug("Using " . go()->getConfig()['mailerDebugHost'] ." for testing");

		$this->mail->Host = go()->getConfig()['mailerDebugHost'];
		$this->mail->Port = go()->getConfig()['mailerDebugPort'] ?? 1025;
	}


	/**
	 * @return void
	 */
	public function initTransportSmtpAccount(): void
	{
		$this->mail->Host = $this->smtpAccount->hostname;                     //Set the SMTP server to send through
		$this->mail->SMTPSecure = $this->smtpAccount->encryption;
		$this->mail->Port = $this->smtpAccount->port;

		if (!empty($this->smtpAccount->username)) {
			$this->mail->SMTPAuth = true;                                   //Enable SMTP authentication
			$this->mail->Username = $this->smtpAccount->username;                     //SMTP username
			$this->mail->Password = $this->smtpAccount->decryptPassword();                               //SMTP password
		}

		if (!$this->smtpAccount->verifyCertificate) {
			$this->disableSSLVerification();
		}
	}

	/**
	 * @return void
	 * @throws \go\core\exception\NotFound
	 */
	public function initTransportEmailAccount(): void
	{
		$account = $this->emailAccount;
		$settings = $account instanceof SendingAccount ? [
			'id' => $account->getSendingAccountId(),
			'allowSelfSigned' => $account->getSmtpAllowSelfSigned(),
			'encryption' => (string) $account->getSmtpEncryption(),
			'host' => $account->getSmtpHost(),
			'port' => $account->getSmtpPort(),
			'smtpUsername' => $account->getSmtpUsername(),
			'username' => $account->getUsername(),
			'forceSmtpLogin' => $account->getForceSmtpLogin(),
		] : [
			'id' => $account->id,
			'allowSelfSigned' => $account->smtp_allow_self_signed,
			'encryption' => (string) $account->smtp_encryption,
			'host' => $account->smtp_host,
			'port' => $account->smtp_port,
			'smtpUsername' => $account->smtp_username,
			'username' => $account->username,
			'forceSmtpLogin' => $account->force_smtp_login,
		];

		if ($settings['allowSelfSigned']) {
			$this->disableSSLVerification();
		}

		$this->mail->SMTPSecure = $settings['encryption'] == 'starttls' ? 'tls' : $settings['encryption'];
		$this->mail->Host = $settings['host'];
		$this->mail->Port = $settings['port'];

		$cltAcct = null;
		if (go()->getModule('community', 'oauth2client')) {
			$cltAcct = go()->getDbConnection()->select('refreshToken,oauth2ClientId')
				->from('oauth2client_account', 'a')
				->where(['accountId' => $settings['id']])
				->single();

		}
		if ($cltAcct) {

			$this->mail->SMTPAuth = true;
			$this->mail->AuthType = 'XOAUTH2';

			$client = Oauth2Client::findById($cltAcct['oauth2ClientId']);

			$provider = $client->getProvider();

				$username = !empty($settings['smtpUsername']) ? $settings['smtpUsername'] : $settings['username'];

				go()->debug("SMTP XOAUTH2 username: $username");

			$this->mail->setOAuth(new OAuth([
				'provider' => $provider,
				'clientId' => $client->clientId,
				'clientSecret' => $client->clientSecret,
				'refreshToken' => $cltAcct['refreshToken'],
					'userName' => $username,
			]));

		} else if (!empty($settings['forceSmtpLogin'])) {
			// weird name force_smtp_login but it means use the IMAP credentials
			$this->mail->SMTPAuth = true;                                   //Enable SMTP authentication
			$this->mail->Username = $settings['username'];                     //SMTP username
			$this->mail->Password = $account->decryptPassword();

		} else if (!empty($settings['smtpUsername'])) {
			$this->mail->SMTPAuth = true;                                   //Enable SMTP authentication
			$this->mail->Username = $settings['smtpUsername'];                     //SMTP username
			$this->mail->Password = $account->decryptSmtpPassword();
		}
	}

	/**
	 * @return void
	 * @throws \Exception
	 */
	public function initTransportSystemSettings(): void
	{
		$this->mail->Host = go()->getSettings()->smtpHost;                     //Set the SMTP server to send through
		$this->mail->SMTPSecure = go()->getSettings()->smtpEncryption;
		$this->mail->Port = go()->getSettings()->smtpPort;

		if (!empty(go()->getSettings()->smtpUsername)) {
			$this->mail->SMTPAuth = true;                                   //Enable SMTP authentication
			$this->mail->Username = go()->getSettings()->smtpUsername;                     //SMTP username
			$this->mail->Password = go()->getSettings()->decryptSmtpPassword();                               //SMTP password
		}

		if (!go()->getSettings()->smtpEncryptionVerifyCertificate) {
			$this->disableSSLVerification();
		}
	}

	/**
	 * @throws Exception
	 */
	private function applyMessage(Message $message): void
	{
		// important to set before using encodeHeader in disposition-notification-to below.
		$this->mail->CharSet = PHPMailer::CHARSET_UTF8;

		$this->mail->setFrom($message->getFrom()->getEmail(), $message->getFrom()->getName());
		foreach($message->getTo() as $a) {
			$this->mail->addAddress($a->getEmail(), $a->getName());
		}
		foreach($message->getBcc() as $a) {
			$this->mail->addBCC($a->getEmail(), $a->getName());
		}
		foreach($message->getCc() as $a) {
			$this->mail->addCC($a->getEmail(), $a->getName());
		}

		foreach($message->getReplyTo() as $a) {
			$this->mail->addReplyTo($a->getEmail(), $a->getName());
		}

		$this->mail->Subject = $message->getSubject();

		$this->mail->MessageDate = $message->getDate()->format("D, j M Y H:i:s O");


		if($message->getId())
			$this->mail->MessageID = '<' . $message->getId() . '>';

		$this->mail->Priority = $message->getPriority();

		$refs = $message->getReferences();
		if(count($refs)) {
			$refStr = "<" . implode("> <", $refs) . ">";
			$this->mail->addCustomHeader("References", $refStr);
		}

		if($message->getInReplyTo()) {
			$this->mail->addCustomHeader('In-Reply-To', "<" . $message->getInReplyTo() . ">");
		}

		$readReceiptTo = $message->getReadReceiptTo();
		if(count($readReceiptTo)) {
			$headerValue = [];
			foreach ($readReceiptTo as $a) {
				// Only the address. A long non-ASCII name is encoded over several lines, which PHPMailer refuses in a custom header.
				$headerValue[] = $this->mail->addrFormat([$a->getEmail()]);
			}

			$this->mail->addCustomHeader("Disposition-Notification-To", implode(", ", $headerValue));
		}

		foreach($message->getAttachments() as $attachment) {

			// TODO, it seems PHPmailer is not so memory efficient. We can just as well add
			// attachments as string because the lib also reads the full file into a string before encoding.
			// Symfony mailer does this more memory efficient by using a stream filter. We might need to switch.

			if($attachment->getInline()) {
				$this->mail->addStringEmbeddedImage(
					$attachment->getString(),
					$attachment->getId(),
					$attachment->getFilename(),
					$attachment->getEncoding(),
					$attachment->getContentType()
				);
			} else {
				$this->mail->addStringAttachment(
					$attachment->getString(),
					$attachment->getFilename(),
					$attachment->getEncoding(),
					$attachment->getContentType()
				);
			}
		}

		if($message->getSender())
			$this->mail->Sender = (string) $message->getSender();

		$this->mail->Body = $message->getBody();
		$this->mail->ContentType = $message->getContentType();


		if($message->getAlternateBody()) {
			$this->mail->AltBody = $message->getAlternateBody();
		}

		if($message->getIcalendar()) {
			$this->mail->Ical = $message->getIcalendar();
		}

		foreach ($message->getHeaders() as $name => $value) {
			$this->mail->addCustomHeader($name, $value);
		}
	}

	private function log(Message $message): void
	{
		$this->writeLog($message->getFrom()->getEmail(), array_map(fn($a) => $a->getEmail(), $message->getTo()),
			$message->getSubject(), $message->getId());
	}

	/**
	 * Log a message that is sent, in the history
	 *
	 * @param string[] $to
	 */
	private function writeLog(string $from, array $to, ?string $subject, ?string $id): void
	{
		$logMsg = "From: " . $from.
			", To: ". implode(',', $to).
			", Subject: ".$subject.
			", Id: ".$id;

		go()->debug("Sending e-mail: ". $logMsg);

		if(!go()->getModule('community', 'history'))
			return;

		$log = new LogEntry();

		if($this->smtpAccount) {
			if(!isset($this->smtpAccount->id)) { return; }
			$log->setEntity($this->smtpAccount);
		} else if($this->emailAccount) {
			$log->setEntity($this->emailAccount);
		} else {
			if(go()->getAuthState() === null) {return;}
			$user = go()->getAuthState()->getUser();
			if(isset($user)) {
				$log->setEntity($user);
			} else{
				$log->entityTypeId = User::entityType()->getId();
			}
		}

		$log->description = StringUtil::cutString($logMsg, 384, false, "");

		$log->setAction('email');
		$log->changes = null;
		if(!$log->save()){
			ErrorHandler::log("Failed to write e-mail log: ". var_export($log->getValidationErrors(), true));
		}
	}


	/**
	 * Send a message as MIME, to the recipients in its To, Cc and Bcc headers
	 *
	 * The Bcc header isn't sent. With the config option "debugEmail", only that address gets the message. It's logged in
	 * the history like {@see send()}.
	 *
	 * @throws Exception When sending is disabled, see {@see $sendingDisabled}
	 */
	public function sendMime(string $mime) : bool {
		self::checkSendingAllowed();
		$this->initTransport();
		$redirectTo = go()->getConfig()['debugEmail'] ?? null;
		if (!empty($redirectTo)) {
			go()->warn("E-mail debugging is enabled in the GroupOffice configuration. All emails are sent to: " . $redirectTo);
		}
		$sent = $this->mail->sendMime($mime, empty($redirectTo) ? null : $redirectTo);
		if ($sent) {
			// like send(), with the headers PHPMailer read
			$header = substr($mime, 0, (int) strpos($mime, "\r\n\r\n"));
			$id = preg_match('/^Message-ID:\s*<([^>\r\n]+)>/mi', $header, $matches) ? $matches[1] : null;
			$this->writeLog($this->mail->From, array_column($this->mail->getToAddresses(), 0), $this->mail->Subject, $id);
		}
		return $sent;
	}
}
