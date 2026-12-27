<?php
/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 * @version $Id: LinkedEmail.php 7607 2011-09-01 15:38:01Z <<USERNAME>> $
 * @copyright Copyright Intermesh
 * @author <<FIRST_NAME>> <<LAST_NAME>> <<EMAIL>>@intermesh.nl
 */

namespace GO\Email\Model;

use GO;
use GO\Base\Mail\CoreImap;
use GO\Base\Mail\Exception\ImapAuthenticationFailedException;
use GO\Base\Mail\Exception\MailboxNotFound;
use GO\Base\Mail\Imap;
use go\core\model\Module;
use go\modules\community\oauth2client\model\DefaultClient;
use go\modules\community\oauth2client\model\Oauth2Client;
use go\modules\community\oauth2client\model\Oauth2Account;
use League\OAuth2\Client\Grant\RefreshToken;

/**
 * The Email model
 *
 * @property boolean $ignore_sent_folder
 * @property int $password_encrypted
 * @property string $smtp_password
 * @property string $smtp_username
 * @property string $smtp_encryption 'ssl' or 'tls'
 * @property boolean $smtp_allow_self_signed Allow SSL/TLS and STARTTLS connection with self signed certificates. Enabling this will not check the identity of the server
 * @property boolean $imap_allow_self_signed Allow SSL/TLS and STARTTLS connection with self signed certificates. Enabling this will not check the identity of the server
 * @property string $imap_encryption 'ssl' or 'tls'
 * @property int $smtp_port
 * @property string $smtp_host
 * @property string $spam
 * @property string $trash
 * @property string $drafts
 * @property string $sent
 * @property bool $save_sent Save a copy to send items
 * @property string $mbroot
 * @property string $password
 * @property string $username
 * @property boolean $novalidate_cert
 * @property boolean $deprecated_use_ssl
 * @property boolean $do_not_mark_as_read
 * @property int $port
 * @property string $host
 * @property int $acl_id
 * @property int $user_id
 * @property int $id
 * @property string $check_mailboxes
 * @property boolean $signature_below_reply
 * @property int $sieve_port
 * @property boolean $sieve_tls
 * @property boolean $sieve_usetls
 * @property boolean $force_smtp_login
 */
class Account extends \GO\Base\Db\ActiveRecord
{
	
	const ACL_DELEGATED_PERMISSION=15;

	/**
	 * Set to false if you don't want the IMAP connection on save.
	 * 
	 * @var boolean 
	 */
	public $checkImapConnectionOnSave=true;
	
	
	private $_imap;

	/**
	 * Set to false if you want to keep the password in the session only.
	 * 
	 * @var boolean 
	 */
	public $store_password=true;
	
	/**
	 * Set to false if, for example from the imapauth module, the smtp password
	 * should not be stored in the database, only in the session.
	 * @var boolean
	 */
	public $store_smtp_password=true;
	
	
	/**
	 * Holds the password temporaily while saving the account model without storing it in the database. ($this->store_password=false)
	 * 
	 * @var boolean 
	 */
	private $_session_password='';
	private $_session_smtp_password='';
	

	/**
	 * Returns a static model of itself
	 *
	 * @param String $className
	 * @return Account
	 */
	public static function model($className=__CLASS__) {
		return parent::model($className);
	}

	/**
	 * Enable this function if you want this model to check the acl's automatically.
	 */
	public function aclField() {
		return 'acl_id';
	}

	public function title() {
		return $this->username . ' - '.$this->host;
	}

	/**
	 * Returns the table name
	 */
	public function tableName() {
		return 'em_accounts';
	}
	
	protected function init() {
		
		$this->columns['host']['required']=true;
		$this->columns['username']['required']=true;
		$this->columns['password']['required']=true;
		parent::init();
	}
	
	public function attributeLabels() {
		$attr = parent::attributeLabels();
		
		$attr['username']=\GO::t("Username");
		$attr['password']=\GO::t("Password");
		
		return $attr;
	}

	/**
	 * Here you can define the relations of this model with other models.
	 * See the parent class for a more detailed description of the relations.
	 */
	public function relations() {
		return array(
			'aliases' => array('type'=>self::HAS_MANY, 'model'=>'GO\Email\Model\Alias', 'field'=>'account_id','delete'=>true),
			'filters' => array('type'=>self::HAS_MANY, 'model'=>'GO\Email\Model\Filter', 'field'=>'account_id','delete'=>true, 'findParams'=>  \GO\Base\Db\FindParams::newInstance()->order("priority")),
			'portletFolders' => array('type'=>self::HAS_MANY, 'model'=>'GO\Email\Model\PortletFolder', 'field'=>'account_id','delete'=>true)
		);
	}

	protected function _trimSpacesFromAttributes() {
		if(!static::$trimOnSave)
			return;
		foreach($this->columns as $field=>$col){

			// For passwords it is allowed to apply spaces at the begin or end.
			if($field == 'password' || $field == 'smtp_password'){
				return;
			}
			
			if(isset($this->_attributes[$field]) && $col['type'] == \PDO::PARAM_STR){
				$this->_attributes[$field] = trim($this->_attributes[$field]);
			}
		}
	}

	protected function beforeValidate() {
		$this->requirePasswordForNewServer();

		return parent::beforeValidate();
	}

	/**
	 * A stored password is only sent to the server it was entered for.
	 *
	 * Otherwise everyone who may change the account could read the password, by changing the host to a server of their
	 * own.
	 */
	private function requirePasswordForNewServer(): void
	{
		if($this->getIsNew()) {
			return;
		}

		// Not isModified(), because that's false when the old value is null
		$modified = $this->getModifiedAttributes();
		$old = array_merge([
			'host' => $this->host,
			'smtp_host' => $this->smtp_host,
			'force_smtp_login' => $this->force_smtp_login
		], $modified);

		$newServers = array_diff(
			self::getPasswordServers($this->host, $this->smtp_host, $this->force_smtp_login),
			self::getPasswordServers($old['host'], $old['smtp_host'], $old['force_smtp_login'])
		);
		if($newServers && !array_key_exists('password', $modified)) {
			$this->setValidationError('password', go()->t("The mail server has changed. Please enter the password again.", "legacy", "email"));
		}

		if(
			strcasecmp((string) $this->smtp_host, (string) $old['smtp_host']) !== 0
			&& !array_key_exists('smtp_password', $modified)
			&& !empty($this->smtp_password)
			&& $this->decryptSmtpPassword() !== '' // an empty password can be stored encrypted
		) {
			if(empty($this->force_smtp_login) && !empty($this->smtp_username)) {
				$this->setValidationError('smtp_password', go()->t("The mail server has changed. Please enter the password again.", "legacy", "email"));
			} else {
				// Not used now, but it would be sent to the new server when SMTP authentication is enabled later
				$this->smtp_password = '';
			}
		}
	}

	/**
	 * The OAuth 2.0 tokens of the account are only sent to the servers it was authorized for. After a change of the host
	 * the user must authorize the account again.
	 */
	private function clearOAuthTokensForNewServer(): void
	{
		if($this->getIsNew()) {
			return;
		}

		$old = array_merge(['host' => $this->host, 'smtp_host' => $this->smtp_host], $this->getModifiedAttributes());
		if(
			strcasecmp((string) $this->host, (string) $old['host']) === 0
			&& strcasecmp((string) $this->smtp_host, (string) $old['smtp_host']) === 0
		) {
			return;
		}

		// Also when the module is disabled, because it can be enabled again
		if(Module::isInstalled('community', 'oauth2client') && Oauth2Account::clearTokens($this->id)) {
			// It can't log in until it's authorized
			$this->checkImapConnectionOnSave = false;
		}
	}

	/**
	 * The servers that get the IMAP password
	 *
	 * @param mixed $useForSmtp The "force_smtp_login" attribute: use the IMAP credentials for SMTP
	 * @return string[]
	 */
	private static function getPasswordServers(?string $host, ?string $smtpHost, mixed $useForSmtp): array
	{
		$servers = [strtolower((string) $host)];
		if(!empty($useForSmtp)) {
			$servers[] = strtolower((string) $smtpHost);
		}
		return $servers;
	}

	/**
	 * @throws GO\Base\Mail\Exception\MailboxNotFound
	 */
	protected function beforeSave() {
		// before the connection below
		$this->clearOAuthTokensForNewServer();

		// Setting the same plain text password again (e.g. on every IMAP / ActiveSync login) should not
		// re-encrypt it. That would register a modification and log ciphertext in the history.
		$this->resetUnchangedPassword('password');
		$this->resetUnchangedPassword('smtp_password');

		if($this->isModified('password')){
			$encrypted = \GO\Base\Util\Crypt::encrypt($this->password);
			if($encrypted){
				$this->password = $encrypted;
				$this->password_encrypted=2;//deprecated. remove when email is mvc style.
			}

			unset(GO::session()->values['emailModule']['accountPasswords'][$this->id]);
		}

		if($this->isModified('smtp_password')){
			$encrypted = \GO\Base\Util\Crypt::encrypt($this->smtp_password);		
			if($encrypted)
				$this->smtp_password = $encrypted;
		}
		
		if(
				($this->isNew || $this->isModified("mbroot") || $this->isModified("host") || $this->isModified("port") || $this->isModified("username")  || $this->isModified("password") || $this->isModified("imap_encryption"))
				&& $this->checkImapConnectionOnSave
			){

			$this->createDefaultFolders();
		}
		
		if (empty($this->store_password)) {
			$this->_session_password = $this->password;
			$this->password = '';
			$this->password_encrypted = 0;
		}
		
		if (empty($this->store_smtp_password)) {
			$this->_session_smtp_password = $this->smtp_password;
			$this->smtp_password = '';
		}
		
		return parent::beforeSave();
	}

	public function getLogJSON($action, $modifiedCustomfieldAttrs = false)
	{
		$mod = parent::getLogJSON($action, $modifiedCustomfieldAttrs); // TODO: Change the autogenerated stub

		if(isset($mod['password'])) {
			$mod['password'] = ['***', '***'];
		}

		if(isset($mod['smtp_password'])) {
			$mod['smtp_password'] = ['***', '***'];
		}

		return $mod;
	}

	/**
	 * Clear the modification of an encrypted password attribute when the new plain text value equals the
	 * stored one.
	 *
	 * @param string $attributeName "password" or "smtp_password"
	 */
	private function resetUnchangedPassword(string $attributeName): void
	{
		if($this->getIsNew() || !$this->isModified($attributeName)) {
			return;
		}

		$old = $this->getOldAttributeValue($attributeName);
		$new = $this->$attributeName;
		// Only for encrypted old values, so legacy plain text passwords still get encrypted on save.
		if(empty($old) || !is_string($old) || !str_starts_with($old, '{GOCRYPT') || !is_string($new) || $new === '') {
			return;
		}

		if(hash_equals(\go\core\util\Crypt::decrypt($old), $new)) {
			$this->resetAttribute($attributeName);
		}
	}


	/**
	 * @throws MailboxNotFound
	 * @throws ImapAuthenticationFailedException
	 * @throws \Exception
	 */
	public function createDefaultFolders(): void
	{
		$imap = $this->openImapConnection();
		$this->mbroot=$imap->check_mbroot($this->mbroot ?? "INBOX");

		$this->_createDefaultFolder('sent');
		$this->_createDefaultFolder('trash');
		$this->_createDefaultFolder('spam');
		$this->_createDefaultFolder('drafts');
	}

	protected function afterLoad() {		
		$this->store_smtp_password = $this->store_password = !isset(\GO::session()->values['emailModule']['accountPasswords'][$this->id]);
		
		return parent::afterLoad();
	}
	
	protected function afterSave($wasNew) {
		if (!empty($this->_session_password)) {
			
			if (!isset(\GO::session()->values['emailModule']) || !isset(\GO::session()->values['emailModule']['accountPasswords']) || !is_array(\GO::session()->values['emailModule']['accountPasswords'])) {
				\GO::session()->values['emailModule']['accountPasswords'] = array();
			}
			\GO::session()->values['emailModule']['accountPasswords'][$this->id] = $this->_session_password;
		}
		if (!empty($this->_session_smtp_password)) {
			if (!isset(\GO::session()->values['emailModule']) || !isset(\GO::session()->values['emailModule']['smtpPasswords']) || !is_array(\GO::session()->values['emailModule']['smtpPasswords'])) {
				\GO::session()->values['emailModule']['smtpPasswords'] = array();
			}
			\GO::session()->values['emailModule']['smtpPasswords'][$this->id] = $this->_session_smtp_password;
		}

		if ($wasNew) {
			Label::model()->createDefaultLabels($this->id);

			$user = \go\core\model\User::findById($this->user_id);
			if($user->isAdmin()) {
				//add admin group
				$group = \go\core\model\Group::find()->where(['isUserGroupFor' => $user->id])->single();
				$this->getAcl()->addGroup($group->id, \go\core\model\Acl::LEVEL_MANAGE);
			}
		}

		return parent::afterSave($wasNew);
	}

	protected function afterDelete() {
		Label::model()->deleteAccountLabels($this->id);
		return true;
	}
		
	private $_mailboxes;

	/**
	 * Get all mailboxes on the active connection in a namesapce
	 * 
	 * @return array All mailboxes
	 */
	public function getMailboxes(){
		if(!isset($this->_mailboxes)){
			$this->_mailboxes= $this->openImapConnection()->get_folders($this->mbroot);
		}
		return $this->_mailboxes;
	}

	private $_subscribed;

	/**
	 * Get the mailboxes the user is subscribed to in a namespace
	 * 
	 * @return array Subscribed mailboxes
	 */
	public function getSubscribed(){
		if(!isset($this->_subscribed)){
			$this->_subscribed= $this->openImapConnection()->get_folders($this->mbroot, true);
		}
		return $this->_subscribed;
	}


	private function _createDefaultFolder($name){

		if(empty($this->$name))
			return false;

		$mailboxes = $this->getMailboxes();
		
		if(!isset($mailboxes[$this->$name])){			
			$imap = $this->openImapConnection();
			if(!$imap->create_folder($this->$name)){
				//clear errors like:
				//A5 NO Client tried to access nonexistent namespace. ( Mailbox name should probably be prefixed with: INBOX. )
				$imap->clear_errors();
				$this->mbroot= $this->openImapConnection()->check_mbroot("INBOX");

				$this->$name = $this->mbroot.$this->$name;

				if(!isset($mailboxes[$this->$name])){
					$imap->create_folder($this->$name);
				}
			}
		}
	}
	

	public function decryptPassword() {
		if (!empty(GO::session()->values['emailModule']['accountPasswords'][$this->id])) {
			$decrypted = \GO\Base\Util\Crypt::decrypt(GO::session()->values['emailModule']['accountPasswords'][$this->id]);
		} else {
			
			//support for z-push without storing passwords
			if (empty($this->password) &&	method_exists('Request','GetAuthPassword') && Request::GetAuthUser()==$this->username) {
				
				$decrypted = Request::GetAuthPassword();
			}else {
				if(empty($this->password)) {
					return "";
				}
				$decrypted = \GO\Base\Util\Crypt::decrypt($this->password);
			}
		}
		
		return $decrypted;
	}

	public function decryptSmtpPassword(){
		if (!empty(\GO::session()->values['emailModule']['smtpPasswords'][$this->id])) {
			$decrypted = \GO\Base\Util\Crypt::decrypt(\GO::session()->values['emailModule']['smtpPasswords'][$this->id]);
		} else {
			
			//support for z-push without storing passwords
			if (empty($this->smtp_password) &&	method_exists('Request','GetAuthPassword') && Request::GetAuthUser()==$this->smtp_username) {
				
				$decrypted = Request::GetAuthPassword();
			}else
			{			
				$decrypted = \GO\Base\Util\Crypt::decrypt($this->smtp_password);
			}
		}
		
		return $decrypted;
	}

	/**
	 * Whether the user may add and delete aliases and change e-mail addresses. Everybody who may change the account
	 * can, unless aliases are disabled ($config['email_disable_aliases']): then only users with the "Change accounts"
	 * right.
	 *
	 * @return bool
	 */
	public static function mayChangeAddresses(): bool
	{
		return !\GO::config()->email_disable_aliases || \GO::$ignoreAclPermissions || self::mayChangeAccounts();
	}

	/**
	 * The server settings of the Server tab. Only users with the "Change accounts" right may change them.
	 */
	public const SERVER_ATTRIBUTES = [
		'host', 'port', 'username', 'password', 'store_password', 'imap_encryption', 'imap_allow_self_signed', 'mbroot',
		'sieve_port', 'sieve_usetls', 'oauth2_client_id',
		'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_allow_self_signed', 'force_smtp_login', 'smtp_auth',
		'smtp_username', 'smtp_password', 'store_smtp_password'
	];

	/**
	 * Users without the "Change accounts" right may change the name, signature and other settings of an account they
	 * manage, but not its server settings. The e-mail address only when aliases aren't disabled. The dialog sends
	 * the fields of the disabled Server tab too, so they are left out instead of refusing the save. This goes for
	 * every controller that sets attributes from a request, like batch edit.
	 *
	 * @return string[]
	 */
	public function systemAttributes(): array
	{
		// New accounts are refused by getPermissionLevelForNewModel()
		if($this->isNew() || self::mayChangeAccounts()) {
			return parent::systemAttributes();
		}

		$attributes = self::SERVER_ATTRIBUTES;
		if(!self::mayChangeAddresses()) {
			$attributes[] = 'email';
		}

		return array_merge(parent::systemAttributes(), $attributes);
	}

	/**
	 * Check if the current user has the "Change accounts" right of the e-mail module. It allows creating accounts and
	 * changing their server settings.
	 *
	 * @return bool
	 */
	public static function mayChangeAccounts(): bool
	{
		$module = \go\core\model\Module::findByName('legacy', 'email');
		return $module && !empty($module->getUserRights()->mayChangeAccounts);
	}

	/**
	 * Only users with the "Change accounts" right of the e-mail module may create accounts.
	 *
	 * @return int
	 */
	protected function getPermissionLevelForNewModel()
	{
		return self::mayChangeAccounts() ? \GO\Base\Model\Acl::MANAGE_PERMISSION : \GO\Base\Model\Acl::READ_PERMISSION;
	}

	/**
	 * Throw an AccessDenied exception when the current user doesn't have the given permission level on this account.
	 *
	 * Use Acl::CREATE_PERMISSION ("Use account") for sending and changing mail, ACL_DELEGATED_PERMISSION for marking
	 * mail as read or flagged and Acl::MANAGE_PERMISSION for managing the account, for example filters or folder sharing.
	 *
	 * @param int $level \GO\Base\Model\Acl::*_PERMISSION or self::ACL_DELEGATED_PERMISSION
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	public function requirePermissionLevel(int $level): void
	{
		if(!$this->checkPermissionLevel($level)) {
			throw new \GO\Base\Exception\AccessDenied();
		}
	}

	/**
	 * Open a connection to the imap server.
	 *
	 * @param string $mailbox
	 * @return Imap
	 * @throws GO\Base\Mail\Exception\MailboxNotFound
	 * @throws ImapAuthenticationFailedException
	 */
	public function openImapConnection(string $mailbox = 'INBOX') :Imap
	{
		$imap = $this->justConnect();

		if (!$imap->select_mailbox($mailbox)) {
			throw new \GO\Base\Mail\Exception\MailboxNotFound($mailbox, $imap);
		}
		return $imap;
	}

	/**
	 * Check if access token needs to be refreshed
	 *
	 * @throws \Exception
	 */
	public function maybeRenewAccessToken()
	{
		if (!go()->getModule('community', 'oauth2client')) {
			return;
		}
		$accountEntity = \go\modules\community\email\model\Account::findById($this->id);
		if ($acctSettings = $accountEntity->oauth2_account) {
			if (!$acctSettings->refreshToken || !$acctSettings->expires) {
				go()->debug("The new refresh token needs to be generated.");
				return;
			}

			$client = Oauth2Client::findById($acctSettings->oauth2ClientId);
			$tokenParams = [
				'access_token' => $acctSettings->token,
				'refresh_token' => $acctSettings->refreshToken,
				'expires_in' => $acctSettings->expires - time()
			];

			$client->maybeRefreshAccessToken($accountEntity, $tokenParams);
		}
	}


	/**
	 * Connect to the IMAP server without selecting a mailbox
	 *
	 * @return Imap|null
	 * @throws ImapAuthenticationFailedException|\go\core\exception\NotFound
	 */
	public function justConnect() :?Imap
	{
		$token = null;
		$auth = 'plain';
		if(!$this->isNew() && go()->getModule('community', 'oauth2client')) {
			$acct = \go\modules\community\email\model\Account::findById($this->id);
			$acctSettings = $acct->oauth2_account;
			if($acctSettings) {

				$client = Oauth2Client::findById($acctSettings->oauth2ClientId);
				$tokenParams = [
					'access_token' => $acctSettings->token,
					'refresh_token' => $acctSettings->refreshToken,
					'expires_in' => $acctSettings->expires - time()
				];

				$client->maybeRefreshAccessToken($acct, $tokenParams);

				//token may have been changed
				$token = $acct->oauth2_account->token;

				if(!$token) {
					throw new ImapAuthenticationFailedException('OAuth2: Error retrieving token. Please update your refresh token.');
				}

				$defaultClientId = $client->defaultClientId;
				$auth = strtolower(DefaultClient::findById($defaultClientId)->authenticationMethod);
			}
		}

		if (empty($this->_imap)) {
			// the IMAP client on top of go\core\imap, when the installation has it switched on
			$this->_imap = !empty(go()->getConfig()['coreImap']) && CoreImap::supports($auth) ? new CoreImap() : new Imap();
			$this->_imap->ignoreInvalidCertificates = $this->imap_allow_self_signed;
			$useTLS = $this->imap_encryption == 'tls' ? true : false;
			$useSSL = $this->imap_encryption == 'ssl' ? true : false;

			try {
				$this->_imap->connect($this->host, $this->port, $this->username, $this->decryptPassword(), $useSSL, $useTLS, $auth, $token);
			} catch (\Throwable $e) {
				// don't keep the failed connection for the next call
				$this->_imap = null;
				throw $e;
			}
		} else {
			$this->_imap->checkConnection();
		}

		return $this->_imap;
	}
	
	/**
	 * Close the connection to imap
	 */
	public function closeImapConnection()
	{
		if(!empty($this->_imap)){
			$this->_imap->disconnect();
			$this->_imap=null;		
		}
	}
	
	public function __wakeup() {
		//reestablish imap connection after deserialization
		$this->_imap=null;
	}
	
	/**
	 * Get the imap connection if it's open.
	 * 
	 * @return Imap|false
	 */
	public function getImapConnection()
	{
		if(isset($this->_imap)){
			return $this->_imap;
		}
		return false;
	}

	/**
	 * Find an account by e-mail address.
	 *
	 * @param string $email
	 * @return Account
	 */
	public function findByEmail($email)
	{

		$joinCriteria = \GO\Base\Db\FindCriteria::newInstance()
						->addRawCondition('t.id', 'a.account_id');

		$findParams = \GO\Base\Db\FindParams::newInstance()
						->single()
						->join(Alias::model()->tableName(), $joinCriteria,'a')
						->criteria(\GO\Base\Db\FindCriteria::newInstance()->addCondition('email', $email,'=','a'));

		return $this->find($findParams);
	}

	/**
	 * Get the default alias for this account.
	 *
	 * @return Alias
	 */
	public function getDefaultAlias()
	{
		return Alias::model()->findSingleByAttributes(array(
				'default'=>1,
				'account_id'=>$this->id
		));
	}

	/**
	 * The ID of the default e-mail template for new messages from this account
	 *
	 * The template set for the account, or else the default template of the current user. 0 means no template.
	 *
	 * @param bool $createUserDefault Save a default for the user when they have none yet. It gets the first template.
	 */
	public function getDefaultTemplateId(bool $createUserDefault = false): int
	{
		$forAccount = DefaultTemplateForAccount::model()->findByPk($this->id);
		if ($forAccount && $forAccount->template_id) {
			return (int) $forAccount->template_id;
		}

		$forUser = DefaultTemplate::model()->findByPk(GO::user()->id);
		if (!$forUser && $createUserDefault) {
			$forUser = new DefaultTemplate();
			$forUser->user_id = GO::user()->id;
			$forUser->save();
		}
		return $forUser ? (int) $forUser->template_id : 0;
	}

	public function saveToSentItems(\GO\Base\Mail\Message $message, $params = []) {
		//if a sent items folder is set in the account then save it to the imap folder
		if(!$this->sent || !$this->save_sent)
			return true;
		GO::debug("Sent");
		$imap = $this->openImapConnection($this->sent);
		$success = $imap->append_message($this->sent, $message->toString(), "\Seen");
		if($success) {
			$this->fireEvent('savedsentitem',[$this, $message, $params]);
		}
		return $success;
	}

	public function saveStrToSentItems(string $message, $params = []) {
		//if a sent items folder is set in the account then save it to the imap folder
		if(!$this->sent || !$this->save_sent)
			return true;
		GO::debug("Sent");
		$imap = $this->openImapConnection($this->sent);
		$success = $imap->append_message($this->sent, $message, "\Seen");

		return $success;
	}
	
	/**
	 * Get an array of mailboxes that should be checked periodically for new mail
	 * 
	 * @return array
	 */
	public function getAutoCheckMailboxes() :array
	{
		$checkMailboxArray = empty($this->check_mailboxes) ? array() : explode(',',$this->check_mailboxes);
		return $checkMailboxArray;
	}


	public function addAlias($email, $name, $signature='', $default=1){
		$a = new Alias();
		$a->account_id=$this->id;
		$a->email=$email;
		$a->name=$name;
		$a->signature=$signature;
		$a->default=$default;
		$a->save(true);

		return $a;
	}

	/**
	 * @param bool $withStatus
	 * @param bool|null $subscribed
	 * @return array
	 * @throws GO\Base\Mail\Exception\MailboxNotFound
	 * @throws ImapAuthenticationFailedException
	 */
	public function getRootMailboxes(bool $withStatus = false, ?bool $subscribed = false) :array
	{
		$imap = $this->openImapConnection();
		
		$rootMailboxes = array();
	
		$folders = $imap->list_folders($subscribed,$withStatus,"","{$this->mbroot}%", true);

		foreach($folders as $folder){
			$mailbox = new ImapMailbox($this,$folder);
			$rootMailboxes[]=$mailbox;
		}
		
		$namespaces = $imap ->get_namespaces();
		
		foreach ($namespaces as $namespace) {
			if ($namespace['name'] != '') {
				$namespace['noselect'] =  strtoupper($namespace['name'])!='INBOX';
				$namespace['subscribed'] = true;
				$rootMailboxes[] = new ImapMailbox($this, $namespace);
			}
		}
		
		return $rootMailboxes;
	}

	
	/**
	 *
	 * @param bool $hierarchy
	 * @param bool $withStatus
	 * @return array
	 * @throws GO\Base\Mail\Exception\MailboxNotFound
	 * @throws ImapAuthenticationFailedException
	 */
	public function getAllMailboxes(bool $hierarchy=true, bool $withStatus=false) :array
	{
		$imap = $this->openImapConnection();
		
		$folders = $imap->list_folders(true, $withStatus,'','*',true);

		$rootMailboxes = array();
		
		$mailboxModels =array();
		
		foreach($folders as $folder){
			$mailbox = new ImapMailbox($this,$folder);
			if($hierarchy){
				$mailboxModels[$folder['name']]=$mailbox;
				$parentName = $mailbox->getParentName();
				if($parentName===false){
					$rootMailboxes[]=$mailbox;
				} else {
					$mailboxModels[$parentName]->addChild($mailbox);
				}
			} else {
				$rootMailboxes[]=$mailbox;
			}
			
		}
		
		return $rootMailboxes;
	}

	/**
	 * @return array|GO\Base\Db\Array
	 */
	public function defaultAttributes()
	{
		$attr = parent::defaultAttributes();
		
		$attr['check_mailboxes']="INBOX";
		$attr['sieve_port'] = !empty(\GO::config()->sieve_port) ? \GO::config()->sieve_port : '4190';
		if (isset(\GO::config()->sieve_usetls)) {
			$attr['sieve_usetls'] = !empty(\GO::config()->sieve_usetls);
		} else {
			$attr['sieve_usetls'] = true;
		}
		return $attr;
	}

	public function getDefaultTemplate()
	{
		$defaultAccountTemplateModel = \GO\Email\Model\DefaultTemplateForAccount::model()->findByPk($this->id);
		if (!$defaultAccountTemplateModel) {
			$defaultUserTemplateModel = \GO\Email\Model\DefaultTemplate::model()->findByPk(\GO::user()->id);
			if (!$defaultUserTemplateModel) {
				return false;
			} else {
				return $defaultUserTemplateModel;
			}
		} else {
			return $defaultAccountTemplateModel;
		}
	}
}
