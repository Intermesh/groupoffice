<?php

namespace go\core\imap;

use go\core\data\Model;
use go\core\validate\ValidationTrait;


/**
 * Detects the IMAP server and login of an e-mail address
 *
 * Tries imap.<domain>, mail.<domain> and the MX hosts on port 143 with STARTTLS and on port 993 with SSL.
 *
 * @link https://tools.ietf.org/html/rfc3501
 * 
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class IMAPDetector extends Model {
	
	use ValidationTrait;
	
	public ?string $hostname = null;
	
	public ?int $port = null;
	
	/**
	 * "tls", "ssl" or null for none
	 */
	public ?string $encryption = null;
	
	public ?string $username = null;
	
	public bool $authenticated = false;	
	
	public string $email = "";
	
	/**
	 * Log in without encryption when the server doesn't support STARTTLS
	 */
	public bool $allowInsecure = false;
	
	private ?string $password = null;
	
	public mixed $smtpAccount = null;
	
	public function __construct() {
		// the e-mail address of the logged in user
		$this->email = (string) go()->getAuthState()?->getUser(['email'])?->email;
	}
	
	public function setPassword(string $password): void {
		$this->password = $password;
	}
	
	private function getDomain(): string {
		return explode('@', $this->email)[1] ?? '';
	}
	
	private function getMailbox(): string {
		return explode('@', $this->email)[0];
	}
	
	/**
	 * @return string[]
	 */
	private function possibleServers(): array {
		$hosts = ['imap.' . $this->getDomain(), 'mail.' . $this->getDomain()];
		
		if (getmxrr($this->getDomain(), $mxhosts)) {
			$hosts = array_merge($hosts, $mxhosts);
		}
		
		return array_unique($hosts);
	}
	
	/**
	 * Find the server and log in with the e-mail address, or its part before the @, as username
	 *
	 * @return bool True when a login succeeded
	 * @throws \Exception
	 */
	public function detect(): bool {
		foreach ($this->possibleServers() as $server) {
			$connection = new Connection();
			if ($response = $connection->connect($server, 143, false, 3)) {
				$this->port = 143;
				$this->hostname = $server;
				if (str_contains($response, 'STARTTLS') && $connection->startTLS()) {
					$this->encryption = 'tls';
					return $this->tryLoginAndDisconnect($connection);
				} else if ($this->allowInsecure) {
					return $this->tryLoginAndDisconnect($connection);
				}
			}
			
			$connection->disconnect();	
			
			//TRY SSL
			if ($connection->connect($server, 993, true, 3)) {
				$this->port = 993;
				$this->encryption = 'ssl';	
				$this->hostname = $server;
				return $this->tryLoginAndDisconnect($connection);
			}
		}
		
		return false;
	}

	/**
	 * @throws \Exception
	 */
	private function tryLoginAndDisconnect(Connection $connection): bool {
		$success = $this->tryLogin($connection);
		$connection->disconnect();
		return $success;
	}
	
	/**
	 * @throws \Exception
	 */
	private function tryLogin(Connection $connection): bool {
		foreach ([$this->getMailbox(), $this->email] as $username) {
			$this->username = $username;
			if ($connection->authenticate($username, (string) $this->password)) {
				$this->authenticated = true;
				return true;
			}
		}
		return false;
	}

	protected function internalValidate() {
		
	}

}
