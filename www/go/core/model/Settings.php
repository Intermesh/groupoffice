<?php
namespace go\core\model;

use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Exception;
use go\core;
use go\core\exception\Forbidden;
use go\core\jmap\Request as JmapRequest;
use go\core\mail\Util;
use go\core\util\Crypt;
use go\modules\business\license\model\License;
use go\modules\community\addressbook\model\AddressBook;

class Settings extends core\Settings
{

	use core\validate\ValidationTrait;


	/**
	 * Settings provided to clients without authentication
	 */

	const CLIENT_SETTINGS = [
		'title',
		'language',
		'maintenanceMode',
		'loginMessageEnabled',
		'loginMessage',
		'lostPasswordURL',
		'logoutWhenInactive',

		'primaryColor',
		'secondaryColor',
		'tertiaryColor',
		'accentColor',
		'logoId',

		'primaryDark',
		'secondaryDark',
		'tertiaryDark',
		'accentDark',
		'logoIdDark',

		'defaultAuthenticationDomain',
		'allowRegistration'

	];

	/**
	 * @throws Exception
	 */
	protected function __construct() {
		parent::__construct();

		$save = false;

		if(!isset($this->URL)) {
			$this->URL = $this->detectURL();
			$save = true;
		}

		if(!isset($this->language)) {
			$this->language = $this->getDefaultLanguage();
			$save = true;
		} else {
			// An old code like "cn" in config.php
			$this->language = core\Language::normalizeIsoCode($this->language);
		}

		// Clients show "Automatic" for an empty string. A saved null would show an empty field.
		$this->pdfFont ??= '';

		if($save) {
			try {
				$this->save();
			}catch(Exception $e) {

				//ignore error on install because core module is not there yet
				if(!core\Installer::isInProgress()) {
					throw $e;
				}
			}
		}
	}

	private function hasLanguage(string $lang): bool
	{
		// The code becomes part of a file path, so only allow codes like "nl", "pt_br" and "zh_tw"
		if(!preg_match('/^[a-z]{2,3}(_[a-z]{2,4})?$/', $lang)) {
			return false;
		}
		return core\Environment::get()->getInstallFolder()->getFile('go/core/language/'.$lang.'.php')->exists();
	}

	/**
	 * Find the language of a code like "ja-JP" from the browser: "ja_jp" if that exists, otherwise "ja"
	 */
	private function findLanguage(string $lang): ?string
	{
		$lang = strtolower(str_replace('-', '_', trim($lang)));
		$candidates = [$lang];
		if(($pos = strpos($lang, '_'))) {
			$candidates[] = substr($lang, 0, $pos);
		}

		foreach($candidates as $candidate) {
			$candidate = core\Language::normalizeIsoCode($candidate);
			if($this->hasLanguage($candidate)) {
				return $candidate;
			}
		}
		return null;
	}

	private function getDefaultLanguage() {
		//can't use Language here because an infinite loop will occur as it depends on this model.
		if(isset($_GET['SET_LANGUAGE']) && is_string($_GET['SET_LANGUAGE']) && ($lang = $this->findLanguage($_GET['SET_LANGUAGE']))) {
			return $lang;
		}

		$browserLanguages= JmapRequest::get()->getAcceptLanguages();
		foreach($browserLanguages as $lang){
			$lang = $this->findLanguage(explode(';', $lang)[0]);
			if($lang){
				return $lang;
			}
		}

		return "en";
	}


	/**
	 * Auto detects URL to Group-Office if we're running in a webserver
	 *
	 * @return string
	 */
	private function detectURL(): ?string
	{

		//check if this is ran on a webserver
		if(!isset($_SERVER['REQUEST_METHOD'])) {
			return null;
		}

		$path = dirname($_SERVER['SCRIPT_NAME']); // /index.php or /install/*.php

		if(basename($path) == 'install') {
			$path = dirname($path);
		}

		$url = JmapRequest::get()->isHttps() ? 'https://' : 'http://';
		$url .= JmapRequest::get()->getHost(false) . $path;

		return $url;
	}

	const SMTP_ENCRYPTION_TLS = 'tls';
	const SMTP_ENCRYPTION_SSL = 'ssl';
	
	/**
	 * System default language ISO code
	 * 
	 * @var string  eg. "en"
	 */
	public string $language;
	
	/**
	 * Default font of generated PDF files, for example "kozgopromedium" for Japanese.
	 *
	 * Empty picks a font that supports the system language. See {@see resolvePdfFont()}.
	 * It can also be set in config.php with $config['core']['pdfFont'].
	 *
	 * @var string|null
	 */
	public $pdfFont = '';

	/**
	 * TCPDF fonts that support the characters of a system language. Western fonts like
	 * DejaVu Sans don't have Chinese, Japanese and Korean characters. Each of these CID fonts
	 * only covers the character set of its own language.
	 */
	const PDF_LANGUAGE_FONTS = [
		'ja' => 'kozgopromedium',
		'zh_cn' => 'stsongstdlight',
		'zh_tw' => 'msungstdlight',
		'ko' => 'hysmyeongjostdmedium',
	];

	/**
	 * Get the font for generated PDF files
	 *
	 * Returns the "pdfFont" setting when it's set, otherwise a font that supports the
	 * system language, otherwise the given fallback.
	 *
	 * @param string|null $fallback Font of the PDF when the system language works with any font
	 * @return string|null
	 */
	public function resolvePdfFont(?string $fallback = 'dejavusans'): ?string
	{
		if(!empty($this->pdfFont)) {
			return $this->pdfFont;
		}

		return self::PDF_LANGUAGE_FONTS[$this->language] ?? $fallback;
	}

	/**
	 * The title of the GroupOffice environment
	 * 
	 * @var string
	 */
	public string $title = 'GroupOffice';
	
	
	/**
	 * The e-mail address for sending out system messages.
	 * 
	 * @var string
	 */
	public string $systemEmail = 'admin@intermesh.dev';
	
	
	/**
	 * SMTP host name
	 * 
	 * @var string
	 */
	public string $smtpHost = 'localhost';
	
	/**
	 * SMTP port
	 */
	public int $smtpPort = 587;
	
	/**
	 * SMTP username
	 */
	public string|null $smtpUsername = null;
	
	/**
	 * SMTP Password
	 */
	protected string|null $smtpPassword = null;

	/**
	 * Global SMTP timeout value in seconds
	 *
	 * Also used for the e-mail module.
	 *
	 * @var int
	 */
	public int $smtpTimeout = 30;


	/**
	 * @throws Exception
	 */
	public function decryptSmtpPassword(): ?string
	{
		return $this->smtpPassword ? Crypt::decrypt($this->smtpPassword) : null;
	}

	/**
	 * @throws EnvironmentIsBrokenException
	 */
	public function setSmtpPassword(?string $value) {
		$this->smtpPassword = empty($value) ? null : Crypt::encrypt($value);
	}
	
	
	protected $locale;

	/**
	 * Get locale for the system. We need a UTF8 locale so command line functions
	 * work with UTF8.
	 *
	 * initialized in old framework GO.php. What should we do with it later?
	 *
	 * @return string
	 * @throws Forbidden
	 */
	public function getLocale(): string
	{

		if(go()->getInstaller()->isInProgress()) {
			return 'C.UTF-8';
		}
		
		if(isset($this->locale)) {
			return $this->locale;
		}
		
		try {
			if(function_exists("exec")) {
				exec('locale -a', $output);

				if (isset($output) && is_array($output)) {
					foreach ($output as $locale) {
						if (stripos($locale, 'utf') !== false) {
							$this->locale = $locale;
							$this->save();
							return $this->locale;
						}
					}
				}
			}
		} catch(Exception $e) {
			go()->debug("Could not determine locale");
		}

		//This locale is often installed so try to fallback on C.UTF8
		$this->locale = "C.UTF8";
		$this->save();		
		
		return $this->locale;
	}
	
	public function setLocale($locale) {
		$this->locale = $locale;
	}

	/**
	 * @throws Forbidden
	 */
	public function resetLocale(): string
	{
		$this->locale = null;
		return $this->getLocale();
	}

	/**
	 * Encryption to use for SMTP
	 */
	public string|null $smtpEncryption = self::SMTP_ENCRYPTION_TLS;
	
	/**
	 * Set to false to ignore certificate errors. 
	 *
	 */
	public bool $smtpEncryptionVerifyCertificate = true;
	
	/**
	 * When maintenance mode is enabled, only admin users can login.
	 * @var boolean 
	 */
	public bool $maintenanceMode = false;

	/**
	 * When true the user interface will show a confirm dialog before moving item with drag and drop
	 * @var bool
	 */
	public bool $defaultConfirmOnMove = false;
	
	
	/**
	 * Enable HTML message that will show on the login screen.
	 *
	 */
	public bool $loginMessageEnabled = false;
	
	/**
	 * HTML message that will show on the login screen.
	 * 
	 * @var string 
	 */
	public $loginMessage = null;
	
	
	/**
	 * Minimum password length
	 * 
	 * @var int
	 */
	public int $passwordMinLength = 6;


	/**
	 * Maximum password length to prevent brute force attacks with large data.
	 *
	 * @var int
	 */
	public int $passwordMaxLength = 255;


	/**
	 * Number of seconds to auto logout the user if inactive.
	 * Also disables the "remember login" feature as it would make no sense.
	 * @var int
	 */
	public int $logoutWhenInactive = 0;
	
	
	/**
	 * Default domain name to append to username for authentication
	 */
	public string|null $defaultAuthenticationDomain = null;

	/**
	 * An alternative URL to handle lost passwords
	 *
	 * @var string
	 */
	public string|null $lostPasswordURL = null;


	/**
	 * Force apps like WebDAV to authenticate with app passwords created by the user
	 *
	 * @var bool
	 */
	public $forceAppPasswords = false;

	/**
	 * The full URL to Group-Office. With trailing /.
	 * 
	 * eg. https://my.groupoffice.net/
	 *
	 * Alternatively to generate a URL based on the request you can use:
	 *
	 * @example
	 * ```
	 * Extjs3::get()->getBaseUrl();
	 * ```
	 *
	 * @var string
	 */
	public string $URL = "";

	/**
	 * @var string
	 */
	protected $corsAllowOrigin = "";

	public function setCorsAllowOrigin($origins) {
		if(empty($origins)) {
			$this->corsAllowOrigin = "";
		} else{
			$origins = array_map(function($host) {
				return rtrim($host, '/');
			}, $origins);

			$this->corsAllowOrigin = implode(" ", $origins);
		}
	}

	public function getCorsAllowOrigin() : array {
		return empty($this->corsAllowOrigin) ? [] : explode(" ", $this->corsAllowOrigin);
	}

	/**
	 * Entity names that are left out of the global search, separated by a space.
	 *
	 * @var string
	 */
	protected $searchExcludedEntities = "";

	/**
	 * Set the entities to leave out of the global search
	 *
	 * Their keywords are removed from the search index. The core_search record stays because links depend on it.
	 *
	 * @param string[]|null $entities Entity names like "File" or "Comment". Unknown names are skipped.
	 * @throws Exception
	 */
	public function setSearchExcludedEntities(?array $entities): void
	{
		$names = [];
		foreach($entities ?? [] as $name) {
			if(is_string($name) && core\orm\EntityType::existsByName($name)) {
				$names[] = core\orm\EntityType::findByName($name)->getName();
			}
		}
		$names = array_unique($names);
		sort($names);
		$this->searchExcludedEntities = implode(" ", $names);
	}

	/**
	 * Get the entities that are left out of the global search
	 *
	 * @return string[] Entity names
	 */
	public function getSearchExcludedEntities(): array
	{
		return empty($this->searchExcludedEntities) ? [] : explode(" ", $this->searchExcludedEntities);
	}

	/**
	 * Remove the keywords of newly excluded entities and mark the search records of entities that are included again
	 * for a rebuild of the search index.
	 *
	 * @throws Exception
	 */
	private function applySearchExcludedEntities(): void
	{
		if(!$this->isModified('searchExcludedEntities')) {
			return;
		}

		$old = (new core\db\Query)
			->selectSingleValue('value')
			->from('core_setting')
			->where(['moduleId' => $this->getModuleId(), 'name' => 'searchExcludedEntities'])
			->single();

		$old = empty($old) ? [] : explode(" ", $old);
		$new = $this->getSearchExcludedEntities();

		$toIds = function(array $names) : array {
			return array_values(array_map(function($name) {
				return core\orm\EntityType::findByName($name)->getId();
			}, array_filter($names, [core\orm\EntityType::class, 'existsByName'])));
		};

		$excludedIds = $toIds(array_diff($new, $old));
		if(!empty($excludedIds)) {
			go()->getDbConnection()->delete('core_search_word', (new core\db\Query)
				->join('core_search', 's', 's.id = t.searchId')
				->where('s.entityTypeId', 'IN', $excludedIds)
			)->execute();
		}

		$includedIds = $toIds(array_diff($old, $new));
		if(!empty($includedIds)) {
			go()->getDbConnection()->update('core_search', ['rebuild' => true], ['entityTypeId' => $includedIds])->execute();
		}

		Search::resetExcludedEntityTypeIds();
	}


	/** @var bool Allow registration via the auth.php endpoint */
	public bool $allowRegistration = false;


	/**
	 * Keep log in core_change for this number of days.
	 *
	 * When a client has not logged in for this period the sync data will be deleted and resynchronized.
	 *
	 * @var int
	 */
	public int $syncChangesMaxAge = 30;

	/**
	 * This variable is checked against the code version.
	 * If it doesn't match /install/upgrade.php will be executed.
	 */
	public string|null $databaseVersion = null;

	/**
	 * The version before the last upgrade. The web client shows administrators the changes since this version when it
	 * doesn't know which version they saw last.
	 */
	public string|null $upgradedFrom = null;


	/** @var int Time the db cache was cleared. The client will invalidate it's indexeddb cache when this changes.
	 */
	public int|null $cacheClearedAt = null;

	/** Primary color in html notation 000000; */
	public string|null $primaryColor = null;

	/** Secondary color in html notation 000000; */
	public string|null $secondaryColor = null;

	/** Secondary color in html notation 000000; */
	public string|null $tertiaryColor = null;

	/**  Secondary color in html notation 000000; */
	public string|null $accentColor = null;

	/** Blob ID for the logo */
	public string|null $logoId = null;

	protected string|null $defaultPinnedTabs = null;

	public function getDefaultPinnedTabs() {
		return !empty($this->defaultPinnedTabs) ? json_decode($this->defaultPinnedTabs, true) : [];
	}

	public function setDefaultPinnedTabs(array $tabs) : void {
		$this->defaultPinnedTabs = json_encode($tabs);
	}

	/** Primary color in html notation 000000; */
	public string|null $primaryDark = null;

	/** Secondary color in html notation 000000; */
	public string|null $secondaryDark = null;

	/** Secondary color in html notation 000000; */
	public string|null $tertiaryDark = null;

	/** Secondary color in html notation 000000; */
	public string|null $accentDark = null;

	/** Blob ID for the logo */
	public string|null $logoIdDark = null;

	/**
	 * Get's the transparent color based on the primary color.
	 * 
	 * @return ?string
	 */
	public function getPrimaryColorTransparent($theme = 'Color'): ?string
	{
		if(!isset($this->{'primary'.$theme})) {
			return null;
		}
		list($r, $g, $b) = sscanf($this->{'primary'.$theme}, "%02x%02x%02x");
		
		return "rgba($r, $g, $b, .16)";
	}

	public function printCssVars($theme = 'Color') {
		$str = !empty($this->{'primary'.$theme}) ? '--fg-main-tp: '.$this->getPrimaryColorTransparent($theme).';' : '';

		foreach(['--fg-main'=>'primary',
					  '--c-primary'=>'secondary',
					  '--c-secondary'=>'tertiary',
					  '--c-accent'=>'accent'] as $css => $type) {
			if(!empty($this->{$type.$theme})) $str .= $css.': #'.$this->{$type.$theme}.';';
		}
		return $str;
	}

	/**
	 * Default time zone for users
	 * 
	 * @var string
	 */
	public string $defaultTimezone = "Europe/Amsterdam";
	
	/**
	 * Default date format for users
	 * 
	 * @link https://secure.php.net/manual/en/function.date.php
	 * @var string
	 */
	public string $defaultDateFormat = "d-m-Y";
	
	/**
	 * Default time format for users
	 * 
	 * @link https://secure.php.net/manual/en/function.date.php
	 * @var string 
	 */
	public string $defaultTimeFormat = "G:i";
	
	/**
	 * Default currency
	 * @var string
	 */
	public string $defaultCurrency = "€";
	
	/**
	 * Default first week day
	 * 
	 * 0 = sunday
	 * 1 = monday
	 * 
	 * @var int 
	 */
	public int $defaultFirstWeekday = 1;
	
	
	/**
	 * The default address book for new users
	 */
	public string|null $userAddressBookId = null;


	private $userAddressBook;

	/**
	 * @return AddressBook
	 * @throws Exception
	 */
	public function userAddressBook(): ?AddressBook
	{
		if(!Module::findByName('community', 'addressbook')) {
			return null;
		}

		if(isset($this->userAddressBook)) {
			return $this->userAddressBook;
		}
		
		if(isset($this->userAddressBookId)) {
			$this->userAddressBook = AddressBook::findById($this->userAddressBookId);
		} else{
			$this->userAddressBook = null;
		}

		if(!$this->userAddressBook) {
			go()->getDbConnection()->beginTransaction();
			$this->userAddressBook = new AddressBook();
			$this->userAddressBook->name = go()->t("Users");

			if(!$this->userAddressBook->save()) {
				throw new Exception("Could not save address book");
			}
			$this->userAddressBookId = $this->userAddressBook->id;

			//Share users address book with internal
			$this->userAddressBook->findAcl()->addGroup(Group::ID_INTERNAL)->save();
			if(!$this->save()) {
				throw new Exception("Could not save core settings");
			}
			go()->getDbConnection()->commit();
		}

		return $this->userAddressBook;
	}

	/**
	 * @var int
	 */
	public int|null $archivedUsersAddressBook = null;
	/**
	 * When archiving a user, move profile user
	 *
	 * @return AddressBook | null
	 * @throws Exception
	 */

	public function archivedUsersAddressBook()
	{
		if(!Module::findByName('community', 'addressbook')) {
			return null;
		}

		$ab = isset($this->archivedUsersAddressBook) ? AddressBook::findById($this->archivedUsersAddressBook) : null;

		if (!$ab) {
			go()->getDbConnection()->beginTransaction();
			$ab = new AddressBook();
			$ab->name = go()->t("Archived users");
			if(!$ab->save()) {
				throw new Exception("Could not save address book");
			}
			$this->archivedUsersAddressBook = $ab->id;

			//Share users address book with admins only
			$ab->findAcl()->addGroup(Group::ID_ADMINS)->save();
			if(!$this->save()) {
				throw new Exception("Could not save core settings");
			}
			go()->getDbConnection()->commit();
		}

		return $ab;
	}

	
	
	/**
	 * Default list separator for import and export
	 * 
	 * @var string
	 */
	public string $defaultListSeparator = ';';
	
	/**
	 * Default text separator for import and export
	 * 
	 * @var string
	 */
	public string $defaultTextSeparator = '"';
	
	/**
	 * Default thousands separator for numbers
	 * @var string
	 */
	public string $defaultThousandSeparator = '.';
	
	/**
	 * Default decimal separator for numbers
	 * 
	 * @var string
	 */
	public string $defaultDecimalSeparator = ',';
	
	/**
	 * Default setting for users to have short date and times in lists.
	 * @var boolean
	 */
	public bool $defaultShortDateInList = true;


	/**
	 * License for Group-Office
	 *
	 * @var string
	 */
	public string|null $license = null;

	/**
	 * Set to true when the license dialog has been presented and the user denied.
	 *
	 * @var bool
	 */
	public bool $licenseDenied = false;


	/**
	 * Set to true when the welcome dialog has been presented and the user denied.
	 *
	 * @var bool
	 */
	public bool $welcomeShown = false;


	/**
	 *
	 * @var bool
	 */
	public bool $demoDataAsked = false;


	private $defaultGroups;
	
	/**
	 * New users will be member of these groups
	 * 
	 * @return string[]
	 */
	public function getDefaultGroups(): array
	{
		if(!isset($this->defaultGroups)) {
			$this->defaultGroups = array_map("strval", (new core\db\Query)
				->selectSingleValue('groupId')
				->from("core_group_default_group")
				->all());

			go()->getCache()->set(static::class, $this);
		}

		return $this->defaultGroups;

	}

	/**
	 * Default groups set by setDefaultGroups() that are written on save()
	 *
	 * Private so the parent save() doesn't store it in core_setting.
	 *
	 * @var string[]|null
	 */
	private $pendingDefaultGroups;

	/**
	 * Set default groups for new users. They are stored when save() is called.
	 *
	 * @param int[] $groups eg [1, 3]
	 */
	public function setDefaultGroups(array $groups) {
		$this->pendingDefaultGroups = array_map("strval", $groups);
	}

	/**
	 * @throws Exception
	 */
	private function saveDefaultGroups(): void
	{
		if(!isset($this->pendingDefaultGroups)) {
			return;
		}

		// DELETE and not TRUNCATE because TRUNCATE commits the current transaction
		go()->getDbConnection()->exec("DELETE FROM core_group_default_group");

		foreach($this->pendingDefaultGroups as $groupId) {
			if(!go()->getDbConnection()->insert("core_group_default_group", ['groupId' => $groupId])->execute()) {
				throw new Exception("Could not save group id ".$groupId);
			}
		}

		$this->pendingDefaultGroups = null;
		unset($this->defaultGroups);
	}


	// SYNCHRONISATION SETTINGS
	/**
	 * when true user will get popup to allow its own device.
	 */
	public bool $activeSyncEnable2FA = false;
	/**
	 * When false administrator has to enable each new device
	 */
	public bool  $activeSyncCanConnect = true;

	/**
	 * @var int database usage in bytes. Refactored from old framework
	 */
	public int $databaseUsage = 0;

	/**
	 * @var int fily storage usage in bytes. Refactored from old framework
	 */
	public int $fileStorageUsage = 0;

	/**
	 * @var int mailbox usage in bytes. Refactored from old framework
	 */
	public int $mailboxUsage = 0;

	/**
	 * @var core\util\DateTime|null Last cron running time (is this still necessary?)
	 */
	public core\util\DateTime| null $cronLastRun = null;
	
	
	public function save(): bool
	{
		if(!$this->validate()){
			return false;
		}

		if($this->activeSyncCanConnect !== true) {
			$this->activeSyncCanConnect = "0"; // We save this into a varchar field, which will save a false as an empty string.
		}

		//todo settings should have real columns with real keys?
		foreach([$this->logoId ?? null, $this->logoIdDark ?? null] as $logoId) {
			if(!isset($logoId)) {
				continue;
			}
			$blob = core\fs\Blob::findById($logoId);
			if($blob && isset($blob->staleAt)) {
				$blob->staleAt = null;
				$blob->save();
			}
		}
		
		//for old framework config caching in GO\Base\Config
		if(isset($_SESSION)) {
			unset($_SESSION['GO_SESSION']['newconfig']);
		}
		
		//Make sure URL has trailing slash
		if(isset($this->URL)) {
			$this->URL = rtrim($this->URL, '/ ').'/';
		}

		if($this->isModified('maintenanceMode') && $this->maintenanceMode) {
			Token::logoutEveryoneButAdmins();
		}

		$this->saveDefaultGroups();

		$this->applySearchExcludedEntities();

		return parent::save();
	}

	/**
	 * @throws Exception
	 */
	protected function internalValidate()
	{
		if($this->isModified('systemEmail') && !Util::validateEmail($this->systemEmail)) {
			$this->setValidationError('systemEmail', core\validate\ErrorCode::MALFORMED);
		}

		// A font that doesn't exist breaks every PDF
		if($this->isModified('pdfFont') && !empty($this->pdfFont) && !core\util\PdfRenderer::fontExists($this->pdfFont)) {
			$this->setValidationError('pdfFont', core\validate\ErrorCode::INVALID_INPUT, go()->t("The PDF font isn't installed"));
		}

		if($this->isModified('license')) {
			if(isset($this->license)) {
				if(!go()->getEnvironment()->hasIoncube()) {
					throw new Exception("Please install SourceGuardian to use a license.");
				}

				$data = License::getLicenseData();
				if (!$data) {
					throw new Exception("License data was corrupted");
				}

				// force validation because the license was just replaced
				if (!License::validate($data, true)) {
					throw new Exception(License::$validationError);
				}
			}

			if(go()->getInstaller()->disableUnavailableModules()){
				go()->rebuildCache();
			}
		}
	}
}
