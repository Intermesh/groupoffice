<?php /** @noinspection PhpUnused */

namespace go\core\model;

use DateTimeZone;
use Exception;
use GO\Base\Model\AbstractUserDefaultModel;
use GO\Base\Model\User as LegacyUser;
use GO\Base\Util\Http;
use go\core\acl\model\AclItemEntity;
use go\core\App;
use go\core\auth\Authenticate;
use go\core\auth\BaseAuthenticator;
use go\core\auth\DomainProvider;
use go\core\convert\UserSpreadsheet;
use go\core\data\Model;
use go\core\db\Criteria;
use go\core\Environment;
use go\core\exception\ConfigurationException;
use go\core\exception\NotFound;
use go\core\jmap\Request;
use go\core\mail\Address;
use go\core\mail\Message;
use go\core\mail\Util;
use go\core\orm\exception\SaveException;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\PrincipalTrait;
use go\core\orm\Query;
use go\core\exception\Forbidden;
use go\core\orm\CustomFieldsTrait;
use go\core\orm\Relation;
use go\core\util\ClassFinder;
use go\core\util\DateTime;
use go\core\util\Password;
use go\core\validate\ErrorCode;
use go\modules\community\files\service\FilesService;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\EmailAddress;
use go\modules\community\addressbook\model\UserSettings;
use go\modules\community\notes\model\NoteBook;
use go\modules\community\notes\model\UserSettings as NotesUserSettings;
use go\modules\community\tasks\model\TaskList;
use go\modules\community\tasks\model\UserSettings as TasksUserSettings;


/**
 * @property ?TasksUserSettings $tasksSettings
 * @property ?NotesUserSettings $notesSettings
 * @property ?UserSettings $addressBookSettings
 * @property ?\go\modules\community\calendar\model\Preferences $calendarPreferences
 */
class User extends AclItemEntity {
	
	use CustomFieldsTrait;
	use PrincipalTrait;

	const ID_SUPER_ADMIN = 1;

	/**
	 * The only properties somebody who registers themselves may set
	 *
	 * @see filterRegistrationValues()
	 */
	const REGISTRATION_PROPERTIES = ['username', 'displayName', 'email', 'password', 'recoveryEmail', 'language', 'timezone'];

	/**
	 * Properties only admins and users with the "mayChangeUsers" right may change. Users may not change them on their own
	 * account.
	 */
	const MANAGER_PROPERTIES = ['enabled', 'forcePasswordChange', 'disk_quota', 'disk_usage', 'homeDir', 'loginCount', 'lastLogin'];

	/**
	 * Strip everything that a user who registers themselves may not choose, like "groups" and "enabled".
	 *
	 * Saving an entity doesn't check permissions. That's done by the JMAP controller. Registration doesn't use that so
	 * the input must be limited here.
	 *
	 * @param array $values Input as supplied by the client
	 * @return array
	 */
	public static function filterRegistrationValues(array $values): array
	{
		return array_intersect_key($values, array_flip(self::REGISTRATION_PROPERTIES));
	}

	/**
	 * Fires when the password is verified during login via the web only.
	 * Login might not be complete.
	 *
	 * @param User $user
	 * @param string $password
	 */
	const EVENT_PASSWORD_VERIFIED = 'passwordverified';

	/**
	 * Fires on login
	 *
	 * @param User $user
	 */
	const EVENT_LOGIN = 'login';

	/**
	 * Fires on logout
	 *
	 * @param User $user
	 */
	const EVENT_LOGOUT = 'logout';

	/**
	 * @param string $username
	 * @param User $user Can be null
	 */
	const EVENT_BADLOGIN = 'badlogin';

	/**
	 * Fires when user is archived. Used mostly to remove user from any shared items
	 *
	 * @param User $user
	 * @param array $aclIds
	 */
	const EVENT_ARCHIVE = 'archive';

	/**
	 * The whole username must match. Without the anchors one valid character was enough to accept a name.
	 * The D modifier makes "$" mean the end of the string, not also before a final new line.
	 */
	const USERNAME_REGEX = '/^[A-Za-z0-9_\-\.@]+$/D';
	
	private bool $validatePassword = true;

	/**
	 * Check or set if password validation is enabled
	 *
	 * @param bool|null $enabled Supply if you want to change the setting
	 * @return bool
	 */
	public function validatePasswordEnabled(bool|null $enabled = null) {

		$old = $this->validatePassword;

		if(isset($enabled)) {
			$this->validatePassword = $enabled;
		}

		return $old;
	}

	/**
	 * The ID
	 */
	public ?string $id = null;

	/**
	 * Username eg. "john"
	 * @var string
	 */
	public string $username;

	/**
	 * Display name eg. "John Smith"
	 * @var string
	 */
	public string $displayName;

	/**
	 * User profile picture blob ID. Can be downloaded via the download endpoint.
	 *
	 * @var ?string
	 */
	public ?string $avatarId = null;

	/**
	 * Enabled for login
	 *
	 * @var bool
	 */
	public bool $enabled = true;

	/**
	 * E-mail address
	 * 
	 * @var string
	 */
	public string $email;

	/**
	 * Flag indicating if the user is allowed to receive newsletters
	 *
	 * @var bool
	 */
	public bool $newsletterAllowed = true;

	/**
	 * Alternative e-mail address for password reset
	 * 
	 * @var string
	 */
	public ?string $recoveryEmail;
	protected ?string $recoveryHash;
	protected ?DateTime $recoverySendAt;
	
	/**
	 * Login count
	 * 
	 * @var int
	 */
	public int $loginCount = 0;
	
	/**
	 * Last login time
	 * 
	 * @var ?DateTime
	 */
	public ?\DateTimeInterface $lastLogin = null;

	/**
	 * The version of which the user saw the changes in the "What's new" window that administrators get after an
	 * upgrade. Stored on the user, so they don't see the same changes again on another device.
	 */
	public ?string $whatsNewVersion = null;

	public ?\DateTimeInterface $modifiedAt;

	public ?\DateTimeInterface $createdAt;
	
	/**
	 * Date format
	 * @var string
	 */
	public string $dateFormat = "d-m-Y";
	
	/**
	 * Display dates short in lists.
	 * 
	 * @var bool
	 */
	public bool $shortDateInList = true;
	
	/**
	 * Time format
	 * 
	 * @var string
	 */
	public string $timeFormat = "H:i";
	
	/**
	 * char to separate thousands in numbers
	 * 
	 * @var string
	 */
	public string $thousandsSeparator = ".";
	
	/**
	 * Char to separate decimals in numbers
	 * @var string
	 */
	public string $decimalSeparator = ",";
	
	/**
	 * Currency char
	 * 
	 * @var string
	 */
	public string $currency = "€";
	
	/**
	 * Separator for CSV lists. eg. ; or ,
	 * @var string
	 */
	public string $listSeparator = ",";
	
	/**
	 * Separator for text in CSV. eg. '"'
	 * 
	 * @var string
	 */
	public string $textSeparator = '"';

	/**
	 * Home directory of the user
	 *
	 * eg. users/admin
	 *
	 * @var ?string
	 */
	public ?string $homeDir;

	/**
	 * When true the user interface will show a confirm dialog before moving item with drag and drop
	 * @var bool
	 */
	public bool $confirmOnMove = false;
	
	
	public int $max_rows_list = 50;

	/**
	 *
	 * @var bool
	 */
	protected $archive = false;
	
	/**
	 * The user timezone
	 * 
	 * @var ?string eg. europe/amsterdam
	 */
	public ?string $timezone;
	public $language;
	public $theme;
	public $themeColorScheme;
	public $firstWeekday;
	public $sort_name;

	public $mute_sound;
	public $mute_reminder_sound;
	public $mute_new_mail_sound;
	public $show_smilies;
	public $auto_punctuation;


	/**
	 * @var bool
	 */
	public $enableSendShortcut = true;
	
	
	protected $files_folder_id;
	/**
	 * Disk quota in MB
	 * @var int
	 */
	public $disk_quota;
	
	/**
	 * Disk usage in bytes
	 * 
	 * @var int
	 */
	public $disk_usage;
	
	public $mail_reminders;
	public $popup_reminders;
	public $popup_emails;
	public $holidayset;
	public $sort_email_Addresses_by_time;
	public $no_reminders;
	
	protected ?DateTime $passwordModifiedAt = null;
	public bool $forcePasswordChange = false;

	public function getDateTimeFormat(): string
	{
		return $this->dateFormat . ' ' . $this->timeFormat;
	}

	/**
	 * The user password hashed
	 * @var string
	 */
	protected $password;

	/**
	 * The group ID's of the user
	 * 
	 * @var int[]
	 */
	public $groups = [];
	
	/**
	 * Changed to false in setValues() so when the the jmap api is used it needs to be verified
	 * @var bool 
	 */
	private ?bool $passwordVerified = null;

	public $clients;

	/**
	 * The program that the user opens files with by default, per file extension: ['docx' => UserFileHandler]
	 *
	 * @var UserFileHandler[]|null
	 */
	public ?array $fileHandlers = null;


	public function isPasswordVerified() : ?bool {
		return $this->passwordVerified;
	}

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('core_user', 'u')
			->addTable('core_auth_password', 'p', ['id' => 'userId'])
			->add('clients', Relation::array(Client::class)
				->keys(['id' => 'userId'])
				->orderBy(['createdAt' => 'DESC']))
			->add('groups', Relation::scalar('core_user_group')
				->keys(['id' => 'userId']))
			->add('fileHandlers', Relation::map(UserFileHandler::class)
				->keys(['id' => 'userId']));
	}

public function historyLog(): bool|array
{
	$log = parent::historyLog();

	if(isset($log['otp'])) {
		if(isset($log['otp'][0])) {
			$log['otp'][0] = "MASKED";
		}

		if(isset($log['otp'][1])) {
			$log['otp'][1] = "MASKED";
		}
	}

	if(isset($log['password'])) {
		if(isset($log['password'][0])) {
			$log['password'][0] = "MASKED";
		}

		if(isset($log['password'][1])) {
			$log['password'][1] = "MASKED";
		}
	}

	if(isset($log['recoveryHash'])) {
		if(isset($log['recoveryHash'][0])) {
			$log['recoveryHash'][0] = "MASKED";
		}

		if(isset($log['recoveryHash'][1])) {
			$log['recoveryHash'][1] = "MASKED";
		}
	}

	if(isset($log['recoveryEmail'])) {
		foreach([0, 1] as $i) {
			if(isset($log['recoveryEmail'][$i])) {
				$log['recoveryEmail'][$i] = "MASKED";
			}
		}
	}

	return $log;
}


	/**
	 * @var Group
	 */
	private $personalGroup;

  /**
   * Get the user's personal group used for granting permissions
   *
   * @return Group
   */
	public function getPersonalGroup(): ?Group
	{
		if(empty($this->personalGroup)){
			$this->personalGroup = Group::find()->where(['isUserGroupFor' => $this->id])->single();
			if(!$this->personalGroup) {
				$this->createPersonalGroup();
			}
		}

		return $this->personalGroup;
	}

	/**
	 * @throws Exception
	 */
	/**
	 * Only admins may change the personal group. Users with the "mayChangeUsers" right may only change who can see the
	 * user (the ACL). Members of the personal group get access to everything that is shared with the user.
	 *
	 * @throws Forbidden
	 */
	public function setPersonalGroup($values) {
		$state = go()->getAuthState();
		if($state && !$state->isAdmin()) {
			if(!go()->getModel()->getUserRights()->mayChangeUsers || !empty(array_diff(array_keys($values), ['acl']))) {
				throw new Forbidden();
			}
		}
		$this->getPersonalGroup()->setValues($values);
	}
	
	public function setValues(array $values, bool $checkAPIRights = true) : Model
	{
		$this->passwordVerified = null;
		return parent::setValues($values, $checkAPIRights);
	}


	/**
	 * @throws Forbidden
	 */
	public function setArchive($v)
	{
		if(!go()->getModel()->getUserRights()->mayChangeUsers) {
			throw new Forbidden();
		}
		$this->archive = $v;
		if($v) {
			$this->enabled = false;
		}
	}

	protected function canCreate(): bool
	{
		return go()->getModel()->getUserRights()->mayChangeUsers && $this->currentUserMayAssignGroups();
	}

	/**
	 * Check if the logged-in user may add this user to the groups that were added to it.
	 *
	 * Only administrators may add users to any group. Others, like users with the "mayChangeUsers" right, may only use the
	 * default groups for new users and group "Everyone". Otherwise they could create an administrator or give users
	 * permissions they don't have themselves.
	 *
	 * Saves without a logged-in user, like the installer, LDAP sync or auto registration on login, are not restricted.
	 *
	 * @return bool
	 */
	public function currentUserMayAssignGroups(): bool
	{
		if(!$this->isModified('groups')) {
			return true;
		}

		$state = go()->getAuthState();
		if(!$state || !$state->isAuthenticated() || $state->isAdmin()) {
			return true;
		}

		$oldGroups = $this->isNew() ? [] : ($this->getOldValue('groups') ?? []);
		$added = array_diff(array_map('intval', $this->groups), array_map('intval', $oldGroups));
		$allowed = array_map('intval', array_merge(Settings::get()->getDefaultGroups(), [Group::ID_EVERYONE]));

		return empty(array_diff($added, $allowed));
	}

	/**
	 * Check if the logged-in user may change this user, like its e-mail address or display name.
	 *
	 * Administrators may change all users, users may change themselves and users with the "mayChangeUsers" right may
	 * change users that are not administrators. Saves without a logged-in user, like the installer, are not restricted.
	 *
	 * @return bool
	 */
	public function currentUserMayChange(): bool
	{
		$state = go()->getAuthState();
		if(!$state || !$state->isAuthenticated() || $state->isAdmin()) {
			return true;
		}

		if($this->id == $state->getUserId()) {
			return true;
		}

		return go()->getModel()->getUserRights()->mayChangeUsers && !$this->isAdmin() && $this->hasPermissionLevel(Acl::LEVEL_READ);
	}

	/**
	 * The recovery address is often a private address
	 */
	public static function privateProperties(): array
	{
		return array_merge(parent::privateProperties(), ['recoveryEmail']);
	}

	/**
	 * The user, administrators and users with the "mayChangeUsers" right. Code without a user, like cron jobs, isn't
	 * restricted.
	 */
	protected function mayReadPrivateProperties(): bool
	{
		$state = go()->getAuthState();
		if(!$state) {
			return true;
		}

		return $state->isAuthenticated()
			&& ($this->id == $state->getUserId() || $state->isAdmin() || !empty(go()->getModel()->getUserRights()->mayChangeUsers));
	}

	/** @noinspection PhpCastIsUnnecessaryInspection */
	protected function init() {
		parent::init();
		
		if($this->isNew()) {
			$s = Settings::get();
			$this->language = $s->language;
			$this->timeFormat = $s->defaultTimeFormat;	
			$this->dateFormat = $s->defaultDateFormat;
			$this->timezone = $s->defaultTimezone;
			$this->firstWeekday = (int) $s->defaultFirstWeekday;
			$this->currency = $s->defaultCurrency;
			$this->shortDateInList = (bool) $s->defaultShortDateInList;
			$this->confirmOnMove = (bool) $s->defaultConfirmOnMove;
			$this->listSeparator = $s->defaultListSeparator;
			$this->textSeparator = $s->defaultTextSeparator;
			$this->thousandsSeparator = $s->defaultThousandSeparator;
			$this->decimalSeparator = $s->defaultDecimalSeparator;
			
			$this->groups = array_merge($this->groups, $s->getDefaultGroups());
			if(!in_array(Group::ID_EVERYONE, $this->groups)) { 			
				$this->groups[] = Group::ID_EVERYONE;
			}
		}
	}

	private $currentPassword;

  /**
   * @param $currentPassword
   * @throws Exception
   */
	public function setCurrentPassword($currentPassword){
		$this->currentPassword = $currentPassword;

		if(!$this->checkPassword($currentPassword)) {
			$this->setValidationError("currentPassword", ErrorCode::INVALID_INPUT);
		}
	}

  /**
   * Check if the password is correct for this user.
   *
   * @param string $password
   * @return boolean
   * @throws Exception
   */
	public function checkPassword(string $password): bool
	{
		// The username can be changed in the same request as the password is given in. Always check with the stored
		// username, and only accept the password when it's of this user. Otherwise the password of another account
		// would be accepted after setting its username.
		$username = $this->isNew() ? $this->username : ($this->getOldValue('username') ?? $this->username);

		$auth = new Authenticate();
		$user = $auth->passwordLogin($username, $password);

		// false, not null: the password was given but it's wrong, see internalValidate()
		$this->passwordVerified = $user && $this->id !== null && $user->id == $this->id;

		return $this->passwordVerified;
	}
	
	/**
	 * Needed because password is protected
	 *
	 * @param string $password
	 * @return boolean
	 */
	public function passwordVerify(string $password): bool
	{
		$passwordLen = strlen($password);
		if($passwordLen > go()->getSettings()->passwordMaxLength) {
			return false;
		}
		return password_verify($password, $this->password);
	}

	private $plainPassword;
	
	public function plainPassword() {
		return $this->plainPassword;
	}

	public function setPassword($password, $recoveryHashChecked = false) {
		$this->recoveryHash = null;
		$this->recoverySendAt = null;
		$this->plainPassword = $password;
		if ($recoveryHashChecked) {
			$this->passwordVerified = true;
		}
	}

	/**
	 * Check if this user has a password stored in the database.
	 * 
	 * Used by authenticators (IMAP or LDAP) so they can clear it if it's not needed.
	 * 
	 * @return bool
	 */
	public function hasPassword(): bool
	{
		return !empty($this->password);
	}

  /**
   * Clear the password stored in the database.
   *
   * Used by authenticators (IMAP or LDAP) so they can clear it if it's not needed.
   *
   * @return bool
   */
	public function clearPassword(): bool
	{
		return go()->getDbConnection()->delete('core_auth_password', ['userId' => $this->id])->execute();
	}

	public function getPassword() {
		return null;
	}

	private function validatePasswordChange(): bool
	{

		// user entered correct password, OK
		if($this->passwordVerified) {
			return true;
		}

		// User didn't have a password yet, ok
		if(!$this->isModified(['password']) || $this->getOldValue('password') == null) {
			return true;
		}

		// During install we don't verify
		if(App::get()->getInstaller()->isInProgress()) {
			return true;
		}

		// Current user is admin, always OK
		if(go()->getAuthState() && go()->getAuthState()->isAdmin()) {
			return true;
		}

		// current user mayChangeUsers and is not changing itself or an admin
		if(go()->getAuthState() && go()->getModel()->getUserRights()->mayChangeUsers && $this->id != App::get()->getAuthState()->getUserId() && !$this->isAdmin()) {
			return true;
		}

		return false;
	}

	/**
	 * Check if the user changes their own e-mail or recovery e-mail address without the current password.
	 *
	 * The password reset mail is sent to these addresses, so someone who took over a logged-in session could take over
	 * the account by changing them. Administrators and user managers who change another user don't need it.
	 *
	 * @return bool
	 * @throws Exception
	 */
	private function changesRecoveryAddressWithoutPassword(): bool
	{
		if($this->isNew() || $this->passwordVerified) {
			return false;
		}

		$changed = false;
		foreach(['email', 'recoveryEmail'] as $propName) {
			if(!$this->isModified($propName) || empty($this->$propName)) {
				continue;
			}
			// Setting the recovery e-mail to the unchanged e-mail address is harmless
			if($propName == 'recoveryEmail' && !$this->isModified('email') && $this->recoveryEmail == $this->email) {
				continue;
			}
			$changed = true;
		}

		if(!$changed || App::get()->getInstaller()->isInProgress()) {
			return false;
		}

		$state = go()->getAuthState();
		if(!$state || !$state->isAuthenticated() || $state->isAdmin() || $state->getUserId() != $this->id) {
			return false;
		}

		return true;
	}

	protected function internalValidate() {

		// Must be checked before the recovery e-mail is set to the e-mail address below
		if($this->changesRecoveryAddressWithoutPassword()) {
			$this->setValidationError('currentPassword', $this->passwordVerified === null ? ErrorCode::REQUIRED : ErrorCode::INVALID_INPUT);
		}

		if(!isset($this->homeDir) && in_array("homeDir", $this->selectedProperties)) {
			$this->homeDir = "users/" . $this->username;
		}

		if(empty($this->recoveryEmail) && in_array("recoveryEmail", $this->selectedProperties)) {
			$this->recoveryEmail = $this->email;
		}

		if($this->isModified(['username'])) {

			if(!preg_match(self::USERNAME_REGEX, $this->username)) {
				$this->setValidationError('username', ErrorCode::MALFORMED, go()->t("You have invalid characters in the username") . " (a-z, 0-9, -, _, ., @).");
			}
		}

		if($this->isModified('groups')) {

			if(!in_array(Group::ID_EVERYONE, $this->groups)) {
				$this->groups[] = Group::ID_EVERYONE;
			}

			if(!$this->isNew()) {
				if(!in_array($this->getPersonalGroup()->id, $this->groups)) {
					$this->setValidationError('groups', ErrorCode::INVALID_INPUT, go()->t("You can't remove the user's personal group"));
				}
			}

			if($this->id == 1 && !in_array(Group::ID_ADMINS, $this->groups)) {
				$this->setValidationError('groups', ErrorCode::INVALID_INPUT, go()->t("You can't remove group Admins from the primary admin user"));
			}

			if(!$this->currentUserMayAssignGroups()) {
				$this->setValidationError('groups', ErrorCode::FORBIDDEN, go()->t("Only administrators may add users to groups other than the default groups"));
			}
		}

		if($this->profileForbidden) {
			$this->setValidationError('profile', ErrorCode::FORBIDDEN, go()->t("Permission denied"));
		}

		if(!$this->validatePasswordChange()) {
			if($this->passwordVerified === null) {
				$this->setValidationError('currentPassword', ErrorCode::REQUIRED);
			} else {
				$this->setValidationError('currentPassword', ErrorCode::INVALID_INPUT);
			}
		}

		if(isset($this->plainPassword) && $this->validatePassword) {
			$passwordLen = strlen($this->plainPassword);
			if($passwordLen < go()->getSettings()->passwordMinLength) {
				$this->setValidationError('password', ErrorCode::INVALID_INPUT, "Minimum password length is ".go()->getSettings()->passwordMinLength." chars");
			}

			if($passwordLen > go()->getSettings()->passwordMaxLength) {
				$this->setValidationError('password', ErrorCode::INVALID_INPUT, "Maximum password length is ".go()->getSettings()->passwordMaxLength." chars");
			}
		}

		if($this->isNew()) {
			$config = go()->getConfig();

			if(!empty($config['limits']['userCount']) && $config['limits']['userCount'] <= self::count()) {
				throw new Forbidden("The maximum number of users have been reached");
			}
		}

		if($this->isModified(['email'])) {

			if(!Util::validateEmail($this->email)) {
				$this->setValidationError('email', ErrorCode::MALFORMED);
			} else {

				// Also refuses an address that only differs in accents from the one of another user
				// nosemgrep: go-user-by-email-without-exact-match
				$id = User::find()->selectSingleValue('id')->where(['email' => $this->email])->single();

				if ($id && $id != $this->id) {
					$this->setValidationError('email', ErrorCode::UNIQUE, 'The e-mail address must be unique in the system');
				}
			}
		}

		$this->validateMaxUsers();

		if($this->isModified(['timezone'])) {
			try {
				new DateTimeZone($this->timezone);
			} catch(Exception $e) {
				$this->setValidationError('timezone', ErrorCode::INVALID_INPUT, go()->t("Invalid timezone"));
			}
		}

		parent::internalValidate();
	}

	private function validateMaxUsers () {
		if(!$this->isNew()) {
			return;
		}

		if($this->maxUsersReached()) {
			$this->setValidationError('password', ErrorCode::FORBIDDEN, go()->t("You're not allowed to create more than x users"));
		}
	}

	private function maxUsersReached(): bool
	{
	  if(empty(go()->getConfig()['max_users'])) {
	    return false;
    }

		$stmt = go()->getDbConnection()->query("SELECT count(*) AS count FROM `core_user` WHERE enabled = 1");
		$record = $stmt->fetch();
		$countActive = $record['count'];
		return $countActive >= go()->getConfig()['max_users'];
	}

	private static function count(): int
	{
		return (int) (new Query())
						->selectSingleValue('count(*)')
						->from('core_user')
						//->where('deletedAt is null')
						->single();
	}


	protected function internalGetPermissionLevel(): int
	{
		if($this->id == App::get()->getAuthState()->getUserId()) {
			return Acl::LEVEL_WRITE;
		}

		$level = parent::internalGetPermissionLevel();
		if(!$level) {
			return false;
		}

		return go()->getModel()->getUserRights()->mayChangeUsers ? $level : Acl::LEVEL_READ;

	}

	protected static function textFilterColumns(): array
	{
		return ['username', 'displayName', 'email'];
	}

	/**
	 * @throws Exception
	 */
	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
      ->add('permissionLevel', function(Criteria $criteria, $value, Query $query) {
        if(!$query->isJoined('core_group', 'g')) {
          $query->join('core_group', 'g', 'u.id = g.isUserGroupFor');
        }
        Acl::applyToQuery($query, 'g.aclId', $value);
      }, Acl::LEVEL_READ)
      ->add('showDisabled', function (Criteria $criteria, $value){
        if($value === false) {
          $criteria->andWhere('enabled', '=', 1);
        }
      }, false)
      ->add('groupId', function (Criteria $criteria, $value, Query $query){
        $query->join('core_user_group', 'ug', 'ug.userId = u.id')->andWhere(['ug.groupId' => $value]);
      })
			->addText("username", function(Criteria $criteria, $comparator, $value) {
				$criteria->where('username', $comparator, $value);
			})
			->addText("email", function(Criteria $criteria, $comparator, $value) {
				$criteria->where('email', $comparator, $value);
			})
			->addText("displayName", function(Criteria $criteria, $comparator, $value) {
				$criteria->where('displayName', $comparator, $value);
			});
	}

	private $isAdmin;

  /**
   * Check if use is an admin
   *
   * @return boolean
   */
	public function isAdmin(): bool
	{
		if(!isset($this->isAdmin)) {
			$this->isAdmin = !!(new Query)
				->select()
				->from('core_user_group')
				->where(['groupId' => Group::ID_ADMINS, 'userId' => $this->id])
				->single();
		}

		return $this->isAdmin;
	}

	public static function isAdminById($userId): bool
	{
		if($userId == User::ID_SUPER_ADMIN) {
			return true;
		}

		return !!(new Query)
				->select()
				->from('core_user_group')
				->where(['groupId' => Group::ID_ADMINS, 'userId' => $userId])->single();
	}

  /**
   * Alias for making isAdmin() a public property
   * @return bool
   */
	public function getIsAdmin(): bool
	{
		return $this->isAdmin();
	}


	/**
	 * Check if this user is in a group
	 *
	 * @param int $groupId
	 * @return bool
	 * @throws Exception
	 */
	public function isInGroup(int $groupId): bool
	{
		if(!$this->isFetched("groups")) {
			$this->fetchRelation("groups");
		}

		return in_array($groupId, $this->groups);
	}

	private array $authenticators;


	/**
	 * Get available authentication methods
	 * 
	 * @return BaseAuthenticator[]
	 */
	public function getAuthenticators(): array
	{

		if(isset($this->authenticators)) {
			return $this->authenticators;
		}

		$this->authenticators = [];

		$auth = new Authenticate();
		$primary = $auth->getPrimaryAuthenticatorForUser($this->username);

		if($primary) {
			$this->authenticators[] = $primary;
		}

		foreach ($auth->getSecondaryAuthenticatorsForUser($this->username) as $authenticator) {
			$this->authenticators[] = $authenticator;
		}

		foreach ($auth->getExternalAuthenticatorsForUser($this->username) as $authenticator) {
			$this->authenticators[] = $authenticator;
		}

		return $this->authenticators;
	}

	/**
	 * Check a password recovery hash from the client against the one of this user
	 *
	 * @param mixed $hash The hash from the request. Anything other than a string never matches.
	 * @return bool
	 */
	public function checkRecoveryHash(mixed $hash): bool
	{
		return is_string($hash) && !empty($this->recoveryHash) && hash_equals($this->recoveryHash, $hash);
	}

  /**
   * Send a password recovery link
   *
   * @param string $to
   * @param string $redirectUrl If given GroupOffice will redirect to this URL after creating a new password.
   * @throws Exception
   */
	public function sendRecoveryMail(string $to, string $redirectUrl = ""){
		
		$this->recoveryHash = bin2hex(random_bytes(20));
		$this->recoverySendAt = new DateTime();

		if(!$this->save()) {
			throw new Exception("Could not save user");
		}
		
		$siteTitle=go()->getSettings()->title;
		$url = go()->getSettings()->URL.'#recover/'.$this->recoveryHash . '-' . urlencode($redirectUrl);
		$emailBody = go()->t('recoveryMailBody');
		$emailBody = sprintf($emailBody,$this->displayName, $siteTitle, $this->username, $url);
		$emailBody = str_replace('{ip_address}', Http::getClientIp() , $emailBody);
		
		$message = go()->getMailer()->compose()	  
			->setFrom(go()->getSettings()->systemEmail, $siteTitle)
			->setTo(new Address(!empty($to) ? $to : $this->recoveryEmail, $this->displayName))
			->setSubject(go()->t('Lost password'))
			->setBody($emailBody);
		
		$message->send();

	}
	
	protected function internalSave(): bool
	{
		if($this->archive) {
			$this->groups = [Group::ID_EVERYONE, $this->getPersonalGroup()->id];
		}
		
		if(isset($this->plainPassword)) {
			$this->password = $this->passwordHash($this->plainPassword);

			if(!$this->isModified(['forcePasswordChange'])) {
				$this->forcePasswordChange = false;
			}

			if(!$this->isNew()) {

				//remove persistent remember me cookies on password change
				if(!RememberMe::delete(['userId' => $this->id])) {
					return false;
				}
			}
		}

		if ($this->isNew()) {
			$holiday = Holiday::getHolidaySet($this->language);
			if ($holiday) {
				$this->holidayset = $holiday;
			}
		}

		if($this->isModified(['password'])) {
			$this->passwordModifiedAt = new DateTime();
		}
		
		if(!parent::internalSave()) {
			return false;
		}

		$this->saveContact();

		if(isset($this->personalGroup) && $this->personalGroup->isModified()) {
			if(!$this->personalGroup->save()) {
				$this->setValidationError('personalGroup', ErrorCode::RELATIONAL, "Couldn't save personal group");
				return false;
			}
		}
		$this->checkPersonalGroup();

		if($this->isNew()) {
			$this->legacyOnSave();	
		}

		if($this->archive) {
			$this->archiveUser();
		}

		$this->changeHomeDir();

		if($this->isModified(['password'])) {
			Token::destroyOtherSessons($this->id);
		}

		if($this->isModified(['enabled']) && !$this->enabled) {
			Token::destroyAllSessions($this->id);
		}

		// Applications that were authorized with this account (OAuth2 / OpenID Connect server) must authorize again
		if($this->isModified(['password']) || ($this->isModified(['enabled']) && !$this->enabled)) {
			OauthRefreshToken::revokeAllForUser($this->id);
		}

		return true;
	}

	protected function commit(): bool
	{
		$this->plainPassword = null;
		return parent::commit();
	}


	protected function internalGetModified(array|string &$properties = [], bool $forIsModified = false): bool|array
	{
		if(!is_array($properties)) {
			$properties = [$properties];
		}
		// check if it's empty because the parent method will fill it with all props
		$allProps = empty($properties);

		$modified = parent::internalGetModified($properties, $forIsModified);

		if($forIsModified && $modified) {
			return true;
		}

		// A pending archive must be saved, also when no other property changed
		if($forIsModified && $this->archive && ($allProps || in_array('archive', $properties))) {
			return true;
		}

		// Add contact profile
		if (($allProps || in_array('profile', $properties)) && isset($this->contact) && $this->contact->isModified()) {
			if($forIsModified) {
				return true;
			}

			$modified['profile'] = $this->contact->getModified();
		}

		return $modified;
	}

	/**
	 * @throws Exception
	 */
	private function changeHomeDir() {
		if(!$this->isModified("homeDir") || !FilesService::isAvailable()) {
			return;
		}

		$oldDir = $this->getOldValue('homeDir');
		if(!$oldDir) {
			return;
		}

		FilesService::system()->moveHomeFolder($oldDir, $this->homeDir);
	}
	
	/**
	 * Hash a password for users
	 *
	 * @param string $password
	 * @return string
	 */
	public static function passwordHash(string $password): string
	{
		$passwordLen = strlen($password);

		if($passwordLen > go()->getSettings()->passwordMaxLength) {
			throw new \InvalidArgumentException("Maximum password length is ".go()->getSettings()->passwordMaxLength." chars");
		}
		return Password::hash($password);
	}

	/**
	 * @throws Exception
	 */
	private function saveContact(): bool
	{
		$contact = $this->getProfile();

		if (!$contact) {
			return true;
		}

		if (!$this->isModified(['displayName', 'email', 'avatarId']) && !$contact->isModified()) {
			return true;
		}

		if (isset($this->avatarId)) {
			$contact->photoBlobId = $this->avatarId;
		}

		$compare = $this->isModified('email') ? $this->getOldValue("email") : $this->email;
		if($this->isModified("email")) {
			$hasEmail = false;
			foreach ($contact->emailAddresses as $emailAddress) {
				if ($emailAddress->email == $compare) {
					$hasEmail = $emailAddress;
					break;
				}
			}

			if (!$hasEmail) {
				$contact->emailAddresses[] = (new EmailAddress($contact))->setValues(['email' => $this->email]);
			} else if($hasEmail != $this->email) {
				$hasEmail->email = $this->email;
			}
		}

		if (empty($contact->name) || ($this->isModified(['displayName']) && $contact->name != $this->displayName)) {
			$contact->name = $this->displayName;
			$parts = explode(' ', $this->displayName);
			$contact->firstName = array_shift($parts);
			$contact->middleName = "";
			$contact->lastName = implode(' ', $parts);
		}

		$contact->goUserId = $this->id;

		return $contact->save();
	}



	/**
	 * @throws SaveException
	 * @throws Exception
	 */
	private function checkPersonalGroup()
	{
		if ($this->isNew() || $this->isModified(['groups', 'username'])) {
			$personalGroup = $this->getPersonalGroup();
			if (!$this->isNew() && $this->isModified('username')) {
				$personalGroup->name = $this->username;
				if (!$this->appendNumberToGroupNameIfExists($personalGroup)) {
					throw new SaveException($personalGroup);
				}
			}

			if (!in_array($personalGroup->id, $this->groups)) {
				$this->groups[] = $personalGroup->id;
			}
		}
	}

	private function createPersonalGroup(): Group
	{
		$personalGroup = new Group();
		$personalGroup->createdBy = $this->id;
		$personalGroup->name = $this->username;
		$personalGroup->isUserGroupFor = $this->id;
		$personalGroup->users[] = $this->id;

		if (!$this->appendNumberToGroupNameIfExists($personalGroup)) {
			throw new SaveException($personalGroup);
		}

		$this->personalGroup = $personalGroup;

		return $personalGroup;
	}

	private function appendNumberToGroupNameIfExists(Group $personalGroup): bool {
		$i = 0;
		$name = $personalGroup->name;

		while (!$personalGroup->save()) {
			$personalGroup->name = $name .' (' . ++$i .')';
			if($i == 10) {
				//give up
				return false;
			}
		}

		return true;
	}

	public function legacyOnSave() {
		//for old framework. Remove when all is refactored!
		$defaultModels = AbstractUserDefaultModel::getAllUserDefaultModels($this->id);
		/** @noinspection PhpUnhandledExceptionInspection */
		$user = LegacyUser::model()->findByPk($this->id, false, true);
		foreach($defaultModels as $model){
			$model->getDefault($user);
		}
	}

	/**
	 * Get the current client device / browser info
	 *
	 * @return Client|null
	 * @throws Exception
	 */
	public function currentClient() : ?Client {
        if(Environment::get()->isCli()) {
            $where = [
                'userId' => $this->id,
                'ip' => 'CLI',
                'platform' => 'CLI',
                'name' => 'CLI'
            ];
        } else {
            $ua_info = \donatj\UserAgent\parse_user_agent();
            $where = [
                'userId' => $this->id,
                'ip' => Request::get()->getRemoteIpAddress() ?? 'CLI',
                'platform' => $ua_info['platform'],
                'name' => $ua_info['browser']
            ];
        }

		return Client::internalFind([],false, $this)->where($where)->single();
	}

	public function clientByDevice($deviceId) {
		if($deviceId === '-'){
			return null;
		}
		$client = Client::internalFind([],false, $this)->where(['deviceId' => $deviceId, 'userId' => $this->id])->single();
		if(empty($client)) {
			$client = new Client($this);
			$client->userId = $this->id;
			$client->deviceId = $deviceId;
			return $client;
		}
		return $client;
	}
	
	/**
	 * Add user to group if not already in it.
	 * 
	 * You need to call save() after this function.
	 * 
	 * @param int $groupId
	 * @return $this
	 */
	public function addGroup(int $groupId): User
	{
		if(!in_array($groupId, $this->groups)) {
			$this->groups[] = $groupId;
		}
		
		return $this;
	}
	
	
	/**
	 * Check if this user has a module
	 * 
	 * @param ?string $package
	 * @param string $name
	 * 
	 * @return boolean
	 */
	public function hasModule(?string $package,string $name): bool
	{
		return Module::isAvailableFor($package, $name, $this->id);		
	}


	/**
	 * Get the user disk quota in bytes
	 * @return int amount of bytes the user may use
	 * @throws ConfigurationException
	 * @throws ConfigurationException
	 * @throws ConfigurationException
	 */
	public function getStorageQuota(){
		if(!empty($this->disk_quota)) {
			return $this->disk_quota*1024*1024;
		} else 
		{
			return go()->getStorageQuota();
		}
	}

	public function getStorageFreeSpace() {
		if(!empty($this->disk_quota)) {
			return $this->disk_quota*1024*1024 - $this->disk_usage;
		} else
		{
			return go()->getStorageFreeSpace();
		}
	}
	
	protected static function internalDelete(Query $query): bool
	{

		$query->andWhere($query->getTableAlias() . '.id != 1');

		go()->getDbConnection()->delete('go_settings', (new Query)->where('user_id', 'in', $query))->execute();
		//go()->getDbConnection()->delete('go_reminders', (new Query)->where('user_id', 'in', $query))->execute();
		go()->getDbConnection()->delete('go_reminders_users', (new Query)->where('user_id', 'in', $query))->execute();

		Group::delete( (new Query)->where('isUserGroupFor', 'in', $query));

		if(!static::legacyOnDelete($query) || !parent::internalDelete($query)) {
			go()->getDbConnection()->rollBack();
			return false;
		}

		return true;
	}

	public static function legacyOnDelete(Query $query): bool
	{
		foreach($query as $pk) {
			/** @noinspection PhpUnhandledExceptionInspection */
			$user = LegacyUser::model()->findByPk($pk['id'], false, true);
			LegacyUser::model()->fireEvent("beforedelete", [$user, true]);
			//delete all acl records
			$defaultModels = AbstractUserDefaultModel::getAllUserDefaultModels();

			foreach ($defaultModels as $model) {
				if ($model->hasAttribute('user_id')) {
					$model->deleteByAttribute('user_id', $pk['id']);
				}
			}

			LegacyUser::model()->fireEvent("delete", [$user, true]);
		}

		return true;
	}

	/**
	 * Get authentication domains that authenticators can use to identify the user
	 * belongs to that authenticator.
	 *
	 * For example the IMAP and LDAP authenticator modules use this by implementing
	 * the \go\core\auth\DomainProvider interface.
	 *
	 * @return string[]
	 */
	public static function getAuthenticationDomains(): array
	{
		$classes = go()->getCache()->get("authentication-domains-providers");
		if(!is_array($classes)) {
			$classFinder = new ClassFinder();
			$classes = $classFinder->findByParent(DomainProvider::class);
			go()->getCache()->set("authentication-domains-providers", $classes);
		}
		$domains = [];
		foreach($classes as $cls) {
			$domains = array_merge($domains, $cls::getDomainNames());
		}
		return $domains;		
	}
	
	/**
	 *
	 * @var Contact
	 */
	private $contact;

	/**
	 * @throws Exception
	 */
	public function getProfile(): ?Contact
	{
		if(!Module::isInstalled('community', 'addressbook', true)) {
			return null;
		}

		if(isset($this->contact)) {
			return $this->contact;
		}
		
		$this->contact = !$this->isNew() ? Contact::findForUser($this->id) : null;
		if(!$this->contact) {

			if(!$this->isFetched('email', 'displayName')) {
				return null;
			}

			$this->contact = new Contact();
			$this->contact->addressBookId = go()->getSettings()->userAddressBook()->id;
			if(!empty($this->email)) {
				$this->contact->emailAddresses[0] = (new EmailAddress($this->contact))->setValues(['email' => $this->email]);
			}
			$nameParts = explode(" ", $this->displayName);
			$this->contact->firstName = array_shift($nameParts);
			$this->contact->middleName = "";
			$this->contact->lastName = implode(" ", $nameParts);
		}
		
		return $this->contact;
	}

	/**
	 * Set when the client tried to use a contact as profile that it may not use
	 */
	private bool $profileForbidden = false;

	/**
	 * @throws Exception
	 */
	public function setProfile($values) {
		if(!Module::isInstalled('community', 'addressbook')) {
			throw new Exception("Can't set profile without address book module.");
		}
		if(isset($values['id'])) {
			// Only the user's own profile or a contact that isn't the profile of another user and that the logged-in user
			// may change can become the profile. Otherwise it would be taken from its user and that user's e-mail address
			// could be changed through it.
			$contact = \go\modules\community\addressbook\model\Contact::findById($values['id']);
			$isOwnProfile = !empty($contact) && !$this->isNew() && $contact->goUserId == $this->id;
			if(empty($contact) ||
				(!$isOwnProfile && (isset($contact->goUserId) || !$contact->hasPermissionLevel(Acl::LEVEL_WRITE)))) {
				$this->profileForbidden = true;
				return;
			}
			$this->contact = $contact;
		} else {
			$this->contact = $this->getProfile();
			$this->contact->setValues($values);
			if ($this->contact->isModified("name")) {
				$this->displayName = $this->contact->name;
			}
		}
	}


	/**
	 * @inheritDoc
	 */
	public static function converters(): array
	{
		return array_merge(parent::converters(), [UserSpreadsheet::class]);
	}

	/**
	 * Decorate the message for newsletter sending.
	 * This function should at least add the to address.
	 *
	 * @param Message $message
	 */
	public function decorateMessage(Message $message)
	{
		$message->setTo(new Address($this->email, $this->displayName));
	}

	private $country;

	/**
	 * Get ISO country code by using the timezone
	 *
	 * @return string|null
	 */
	public function getCountry() : ?string {
		if(!isset($this->country)) {
			$tz = new DateTimeZone($this->timezone);
			$i = $tz->getLocation();
			$this->country = $i['country_code'];
		}

		return $this->country;
	}


	/**
	 * Archive a user - remove all shares instead of with admins only.
	 *
	 * If a user is archived, any shares with themselves and non-admin users are deleted.Please note that we only do
	 * this for community items. It is not entirely certain for other objects if they should be archived.
	 *
	 * @throws Exception
	 * @todo Make this modular?
	 */
	private function archiveUser()
	{
		// used ArrayObject so it will be passed by reference to event listener
		$aclIds = new \go\core\util\ArrayObject();

		if(Module::isInstalled("legacy", "email")) {
			$emailAclIds = go()->getDbConnection()
				->selectSingleValue("acl_id")
				->from("em_accounts")
				->where("user_id", "=", $this->id)
				->all();

			$aclIds->push(...$emailAclIds);
		}

		if(Module::isInstalled("community", "addressbook")) {

			$addressBooks = AddressBook::find()->where('createdBy','=', $this->id);
			foreach($addressBooks as $addressBook) {
				$aclIds[] = $addressBook->findAclId();
				AddressBook::entityType()->change($addressBook);
			}
			$profile = Contact::find()->where('goUserId', '=', $this->id)->single();
			if($profile) {
				$archivedAb = go()->getSettings()->archivedUsersAddressBook();
				$profile->addressBookId = $archivedAb->id;
				$profile->save();
			}
		}

		if(Module::isInstalled("community", "notes")) {
			$noteBooks = NoteBook::find()->where('createdBy','=', $this->id);
			foreach($noteBooks as $noteBook) {
				$aclIds[] = $noteBook->findAclId();
				NoteBook::entityType()->change($noteBook);
			}
		}

		if(Module::isInstalled("community", "tasks")) {
			$taskLists  = TaskList::find()->where('createdBy','=', $this->id)->andWhere('role','=', TaskList::List);
			foreach($taskLists as $taskList) {
				$aclIds[] = $taskList->findAclId();
				TaskList::entityType()->change($taskList);
			}
		}

		static::fireEvent(self::EVENT_ARCHIVE, $this, $aclIds);


		if (Module::isInstalled("legacy", "projects2")) {
			go()->getDbConnection()->delete('pr2_default_resources', ['user_id' => $this->id] )->execute();
		}

		if (count($aclIds)) {
			$grpId = $this->getPersonalGroup()->id();
			foreach (Acl::findByIds($aclIds->getArray()) as $rec) {
				foreach ($rec->groups as $aclGrp) {
					if ($aclGrp->groupId != $grpId) {
						$rec->removeGroup($aclGrp->groupId);
					}
				}
				$rec->save();
			}
		}
	}


	public function setTheme($v) {
		$this->theme = $v;
	}

	public function getTheme() {
		return $this->theme;
	}

	public function findAclId(): ?int
	{
		return $this->getPersonalGroup()->findAclId();
	}

	/**
	 * @param string $email
	 * @return int[]
	 * @throws Exception
	 */
	static function findIdsByEmailAliases(string $email) :array{
		if(!go()->getModule("legacy", "email")) {
			return [];
		}
		return go()->getDbConnection()
			->selectSingleValue("user_id")
			->from("em_accounts", "a")
			->join("em_aliases", "al", "al.account_id = a.id")
			->where("al.email", "LIKE", $email)
			->all();
	}


	/**
	 * Find all known e-mail aliases in lower case for a user ID
	 *
	 * @param int $userId
	 * @return string[]
	 * @throws Exception
	 */
	static function findEmailAliases(int $userId) : array {
		$scheduleIds = [go()->getDbConnection()
			->selectSingleValue('LOWER(email)')
			->from("core_user")
			->where("id", "=" , $userId)
			->single()];

		if(go()->getModule("legacy", "email")) {

			$scheduleIds = array_values(array_unique(array_merge($scheduleIds, go()->getDbConnection()
				->selectSingleValue("LOWER(al.email)")
				->from("em_accounts", "a")
				->join("em_aliases", "al", "al.account_id = a.id")
				->where("a.user_id", "=", $userId)
				->all())));
		}
		return $scheduleIds;
	}

	/**
	 * All email aliases this user is known to use
	 *
	 * The users' email accounts are used for this too if the email module is installed.
	 *
	 * @return array
	 * @throws Exception
	 */
	public function getEmailAliases() : array {

		$scheduleIds = [strtolower($this->email)];

		if(go()->getModule("legacy", "email")) {

			$scheduleIds = array_values(array_unique(array_merge($scheduleIds, go()->getDbConnection()
				->selectSingleValue("LOWER(al.email)")
				->from("em_accounts", "a")
				->join("em_aliases", "al", "al.account_id = a.id")
				->where("a.user_id", "=", $this->id)
				->all())));
		}

		return $scheduleIds;
	}

	/**
	 * Finds a user ID by email. Also uses e-mail aliases if evailable.
	 *
	 * @param string $email
	 * @return int[]
	 * @throws Exception
	 */
	static function findIdsByEmail(string $email) : array {

		$stmt = self::find()->selectSingleValue('id')
			->where('email','LIKE',$email);

		$ids = $stmt->all();
		return array_unique(array_merge($ids, self::findIdsByEmailAliases($email)));
	}


	public static function findOrCreateByUsername(string $username, string $email, string $displayName, array $values = [], array $properties = []) : User {

		// Only used to find the customer of an imported ticket, it doesn't give access.
		// nosemgrep: go-user-by-email-without-exact-match
		$user = User::find($properties)
			->where(['username' => $username])
			->orWhere(['email' => $email])
			->single();
		if (!$user) {

			if(!go()->getSettings()->allowRegistration) {
				throw new NotFound("User $username not found and registration not allowed");
			}

			$user = new User();
			$user->setValues($values);
			$user->username = $username;
			$user->email = $email;
			$user->displayName = $displayName;
			if(!isset($user->recoveryEmail)) {
				$user->recoveryEmail = $email;
			}
			if (!$user->save()) {
				throw new SaveException($user);
			}
		}

		return $user;
	}

	protected static function aclEntityClass(): string
	{
		return Group::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['id' => 'isUserGroupFor'];
	}

	protected function principalAttrs(): array
	{
		return [
			'name' => $this->displayName,
			'description' => $this->username,
			'email' => $this->email,
			'timeZone' => $this->timezone,
			'avatarId' => $this->avatarId
		];
	}

	protected function isPrincipalModified(): bool
	{
		return $this->isModified(['displayName', 'email', 'username', 'timezone', 'avatarId']) !== false;
	}

	protected function principalType(): string
	{
		return Principal::Individual;
	}
}
