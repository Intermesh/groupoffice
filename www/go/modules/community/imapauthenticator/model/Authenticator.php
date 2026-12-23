<?php
namespace go\modules\community\imapauthenticator\model;

use Exception;
use go\core\model\User;
use go\core\auth\PrimaryAuthenticator;
use go\core\imap\Connection;
use go\core\mail\Util;
use GO\Email\Model\Account;
use function GO;

class Authenticator extends PrimaryAuthenticator {
	
	public static function id() : string{
		return "imap";
	}

	public static function isAvailableFor(string $username) : bool
	{
		return static::findServer($username) != false;
	}
	
	/**
	 * 
	 * @param string $email
	 * @return Server|boolean
	 */
	private static function findServer($email) {
		$adPos = strpos($email, '@');
		if(!$adPos) {
			return false;
		}
		
		$domain = substr($email, $adPos + 1);
		
		return Server::find()
						->join('imapauth_server_domain', 'd', 's.id = d.serverId')
						->where(['d.name' => $domain])
						->orWhere(['d.name' => '*'])
						->single();
	}
	
	public function authenticate(string $username, string $password): bool|User
	{

		$this->fireEvent('beforeauthenticate' , [$username]);

		$server = $this->findServer($username);
		
		go()->debug("Attempting IMAP authentication on ".$server->imapHostname);
		
		$connection = new Connection();
		if(!$connection->connect($server->imapHostname, $server->imapPort, $server->imapEncryption == 'ssl', 10, !$server->imapValidateCertificate)) {
			throw new Exception("Could not connect to IMAP server");
		}

		if($server->imapEncryption == 'tls') {
			if(!$connection->startTLS()) {
				throw new Exception("Could not enable TLS on " . $server->imapHostname .' at port ' .$server->imapPort);
			}
		}

		$imapUsername = $server->removeDomainFromUsername ? explode('@', $username)[0] : $username;
		
		if(!$connection->authenticate($imapUsername, $password)) {
			return false;
		}
		
		$user = User::find()->where(['username' => $username])->single();
		if($user && !Util::isSameAddress($user->username, $username)) {
			// The database also finds a look-alike username, which can be the mailbox of somebody else
			go()->debug("Refusing IMAP login of '" . $username . "' because it only looks like user '" . $user->username . "'");
			return false;
		}
		if(!$user) {
			$user = $this->createUser($username);
		} else if($user->hasPassword()){
			$user->clearPassword();
		}
		
		foreach($server->groups as $group) {
			$user->addGroup($group->groupId);
		}
		if($user->isModified()) {
			if(!$user->save()) {
				throw new \Exception("Could not save user");
			}
		}
		
		
		$this->setEmailAccount($imapUsername, $password, $username, $server, $user);
		
		return $user;
	
	}

	/**
	 * @throws Exception
	 */
	private function createUser($email): User
	{
		$user = new User();
		$user->displayName = explode('@', $email)[0];
		$user->username = $email;
		$user->email = $user->recoveryEmail = $email;
		
		if(!$user->save()) {
			throw new Exception("Could not save user after succesful IMAP login");
		}
		
		return $user;
	}

	/**
	 * @throws Exception
	 */
	private function setEmailAccount($username, $password, $email, Server $server, User $user) {
		
		if(!$user->hasModule('legacy', 'email')) {
			return;
		}
		
		//old framework code here		
		$accounts = Account::model()->findByAttributes(array(
					'host' => $server->imapHostname,
					'username' => $username
							))->fetchAll();
		
		$foundForUser = false;
		foreach($accounts as $account) {
			if($account->user_id == $user->id) {
				$foundForUser = true;
				break;
			}
		}
		
		if(!$foundForUser) {
			/** @noinspection DuplicatedCode */
			$account = new Account();
			$account->user_id = $user->id;
			$account->host = $server->imapHostname;
			$account->port = $server->imapPort;
			$account->username = $username;
			$account->password = $password;
			$account->imap_encryption = $server->imapEncryption ?? "";
			
			$account->imap_allow_self_signed = !$server->imapValidateCertificate;
			$account->smtp_allow_self_signed = !$server->smtpValidateCertificate;
			$account->smtp_username = $server->smtpUsername;
			$account->smtp_password = $server->decryptSmtpPassword();
			$account->smtp_host = $server->smtpHostname;
			$account->smtp_port = $server->smtpPort;
			$account->smtp_encryption = $server->smtpEncryption ?? "";
			
			$account->mbroot = "";
			
			$accounts = [$account];
			
		}
		
		foreach($accounts as $account) {
			$account->checkImapConnectionOnSave = true;
			
			$account->password = $password;			
			
			if($server->smtpUseUserCredentials) {				
				$account->smtp_username = $username;
				$account->smtp_password = $password;
			}
			
			$wasNew = $account->getIsNew();
			
			if(!$account->save(true)){
				throw new \Exception("Could not save e-mail account: ".implode("\n", $account->getValidationErrors()));				
			}
			
			if($wasNew) {
				$account->addAlias($email, $user->displayName);
			}
		}
		
	}
	

}
