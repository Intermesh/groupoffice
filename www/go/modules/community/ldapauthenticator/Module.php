<?php /** @noinspection PhpUndefinedFieldInspection */

namespace go\modules\community\ldapauthenticator;

use Closure;
use Exception;
use go\core\auth\DomainProvider;
use go\core\db\Query;
use go\core;
use go\core\model\Module as CoreModelModule;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\Date;
use go\modules\community\addressbook\model\EmailAddress;
use go\modules\community\addressbook\model\PhoneNumber;
use go\modules\community\ldapauthenticator\model\Authenticator;
use go\core\model\Module as CoreModule;
use go\core\ldap\Record;
use go\core\model\User;
use go\core\fs\Blob;
use go\core\mail\Util;
use go\core\util\DateTime;

class Module extends core\Module implements DomainProvider
{
	/**
	 * The development status of this module
	 * @return string
	 */
	public function getStatus(): string
	{
		return self::STATUS_STABLE;
	}

	public static function getCategory(): string
	{
		return go()->t("Authentication", static::getPackage(), static::getName());
	}

	public function getAuthor(): string
	{
		return "Intermesh BV";
	}

	/**
	 * @throws Exception
	 */
	protected function afterInstall(CoreModule $model): bool
	{

		if (!Authenticator::register()) {
			return false;
		}

		return parent::afterInstall($model);
	}

	public static function getDomainNames(): array
	{
		return (new Query)
			->selectSingleValue('name')
			->from('ldapauth_server_domain')
			->all();
	}

	public static function mappedValues(Record $record): array
	{
		$cfg = go()->getConfig();
		if (empty($cfg['ldapMapping'])) {
			$cfg['ldapMapping'] = [
				'enabled' => function ($record) {
					//return $record->ou[0] != 'Delivering Crew';
					return true;
				},
				'diskQuota' => function ($record) {
					//return 1024 * 1024 * 1024;
					return null;
				},
				'email' => 'mail',

//				Example function to look for a preferred domain
//				'email' => function($record) {
//					// Look for email address with preferred domain
//					foreach($record->mail as $email) {
//						if(stristr($email, '@example.com')) {
//							return $email;
//						}
//					}
//
//					//If not found return first.
//					return $record->mail[0] ?? null;
//				},

				'recoveryEmail' => 'mail',
				'displayName' => 'cn',
				'firstName' => 'givenname',
				'lastName' => 'sn',
				'initials' => 'initials',

				'jobTitle' => 'title',
				'department' => 'department',
				'notes' => 'info',

//				'addressType' => function($record) {
//					return \go\modules\community\addressbook\model\Address::TYPE_WORK;
//				},
				'address' => 'street',
				'zipCode' => 'postalCode',
				'city' => 'l',
				'state' => 's',
//				'countryCode' => function($record) {
//					return "NL";
//				},

				'homePhone' => 'homePhone',
				'mobile' => 'mobile',
				'workFax' => 'facsimiletelephonenumber',
				'workPhone' => 'telephonenumber',

				'organization' => 'organizationname',

//				// birthday of the contact: a date like "1980-01-31", an LDAP GeneralizedTime like "19800131000000Z", or a
//				// function that returns a DateTime
//				'birthday' => 'extensionAttribute1',

//				// example for contact custom fields
//				'contactCustomFields' => [
//					'field' => 'employeeType'
//				],
//
//				// example for user custom fields
//				'userCustomFields' => [
//					'field' => 'ou'
//				]

//				'homeDir' => function($record) {
//					//relative path from group-office file_storage_path
//					return "ldap_homes/" . $record->uid[0] . "/files";
//				}

//				 example for imap and/or smtp password fields
//				'imapPassword' => 'imapPassword',
//				'smtpPassword' => 'smtpPassword'

			];
		}
		$mapping = self::map($cfg['ldapMapping'], $record);

		return $mapping;
	}

	private static function map(array $mapping, Record $record): array
	{
		foreach ($mapping as $local => $ldap) {
			if (is_array($ldap)) {
				$mapping[$local] = self::map($ldap, $record);
			} else if ($ldap instanceof Closure) {
				$mapping[$local] = $ldap($record);
			} else if (isset($record->{$ldap})) {
				$mapping[$local] = $record->{$ldap}[0];
			} else {
				unset($mapping[$local]);
			}
		}
		return $mapping;
	}


	/**
	 * Set the birthday of the contact to the mapped LDAP value. A value that isn't a date is logged and skipped.
	 *
	 * @param Contact $contact
	 * @param mixed $value A date string, an LDAP GeneralizedTime string or a DateTimeInterface
	 */
	private static function syncBirthday(Contact $contact, mixed $value): void
	{
		$birthday = self::parseDate($value);
		if ($birthday === null) {
			go()->warn("Ignoring invalid LDAP birthday " . var_export($value, true) . " of contact " . $contact->name);
			return;
		}

		$date = $contact->findDateByType(Date::TYPE_BIRTHDAY, false);
		if ($date) {
			// The same date doesn't modify the contact
			$date->date = $birthday;
		} else {
			$contact->dates[] = (new Date($contact))->setValues(['type' => Date::TYPE_BIRTHDAY, 'date' => $birthday]);
		}
	}

	/**
	 * Parse a date from LDAP. GeneralizedTime ("19800131000000Z") only uses the date part.
	 */
	private static function parseDate(mixed $value): ?DateTime
	{
		if ($value instanceof \DateTimeInterface) {
			return new DateTime($value->format('Y-m-d'));
		}
		if (!is_string($value) || trim($value) === '') {
			return null;
		}
		$value = trim($value);
		if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{6}(\.\d+)?)?(Z|[+-]\d{4})?$/', $value, $matches)) {
			$value = $matches[1] . '-' . $matches[2] . '-' . $matches[3];
		}
		try {
			$date = new DateTime($value);
		} catch (\Exception $e) {
			return null;
		}
		return new DateTime($date->format('Y-m-d'));
	}

	/**
	 * Disable the user and archive it when it isn't archived yet.
	 *
	 * Archiving removes the user from all groups and shares, so it only runs once. It needs the right to change users,
	 * so it runs in the sync but not at login, where the user is only disabled.
	 *
	 * @throws Exception
	 */
	private static function archiveUser(User $user): void
	{
		$user->enabled = false;

		if (self::isArchived($user)) {
			return;
		}

		if (!go()->getModel()->getUserRights()->mayChangeUsers) {
			go()->debug("Not archiving user '" . $user->username . "' because the current user may not change users");
			return;
		}

		$user->setArchive(true);
	}

	/**
	 * A user is archived when its profile is in the address book for archived users. Without the address book module
	 * a user counts as archived when it was disabled already.
	 */
	private static function isArchived(User $user): bool
	{
		if ($user->isNew()) {
			return false;
		}

		if (!CoreModelModule::isInstalled('community', 'addressbook')) {
			return !$user->getOldValue('enabled');
		}

		$archivedAddressBookId = go()->getSettings()->archivedUsersAddressBook;
		if (empty($archivedAddressBookId)) {
			return false;
		}

		return Contact::find(['id'])
			->where('goUserId', '=', $user->id)
			->andWhere('addressBookId', '=', $archivedAddressBookId)
			->single() !== null;
	}

	/**
	 * Find the GroupOffice user of an LDAP account by username, or else by e-mail address
	 *
	 * The match on e-mail address takes over an existing user, for example when switching to LDAP authentication.
	 * A user found by e-mail address isn't taken over when its username still belongs to another LDAP account,
	 * because then two LDAP accounts share one e-mail address. Taking it over would rename the user of the other account.
	 *
	 * @param string $username GroupOffice username of the LDAP account
	 * @param string|null $email E-mail address of the LDAP account
	 * @param string $dn DN of the LDAP account
	 * @param callable(string): ?string $findDn Returns the DN of the LDAP account of a GroupOffice username, or null when it doesn't exist
	 * @return User|null null when the user doesn't exist yet
	 * @throws Exception When the user with the e-mail address belongs to another LDAP account or has a look-alike address
	 */
	public static function findUserForRecord(string $username, ?string $email, string $dn, callable $findDn): ?User
	{
		$user = User::find()->where(['username' => $username])->single();
		if ($user || empty($email)) {
			return $user;
		}

		$user = User::find()->where(['email' => $email])->single();
		if (!$user) {
			return null;
		}

		if (!Util::isSameAddress($user->email, $email)) {
			throw new Exception("The e-mail address '" . $email . "' of LDAP account '" . $dn . "' only differs in accents from '" . $user->email . "' of user '" . $user->username . "'. Change one of the addresses.");
		}

		$otherDn = $findDn($user->username);
		if ($otherDn !== null && strcasecmp($otherDn, $dn) !== 0) {
			throw new Exception("The e-mail address '" . $email . "' of LDAP account '" . $dn . "' is already used by user '" . $user->username . "' of LDAP account '" . $otherDn . "'. Give each LDAP account its own e-mail address.");
		}

		return $user;
	}

	/**
	 * Find the GroupOffice user of a member of an LDAP group by username, or else by e-mail address
	 *
	 * The database also finds look-alikes, see {@see Util::isSameAddress()}. They don't become a member of the group.
	 */
	public static function findGroupMember(?string $username, ?string $email): ?User
	{
		foreach (['username' => $username, 'email' => $email] as $property => $value) {
			if (empty($value)) {
				continue;
			}
			$user = User::find(['id', 'username', 'email'])->where([$property => $value])->single();
			if ($user && Util::isSameAddress($user->$property, $value)) {
				return $user;
			}
		}

		return null;
	}

	/**
	 * @throws Exception
	 */
	public static function ldapRecordToUser(string $username, Record $record, User $user): User
	{
		go()->debug("cn: " . $record->cn[0] ?? "NULL");

		$user->username = mb_strtolower($username);

		if (!empty($record->jpegPhoto[0])) {
			$blob = Blob::fromString($record->jpegPhoto[0]);
			$blob->type = 'image/jpeg';
			$blob->name = $username . '.jpg';
			if (!$blob->save()) {
				throw new Exception("Could not save blob");
			}
			$user->avatarId = $blob->id;
		} else {
			// leave field alone if not there.
			//$user->avatarId = null;
		}

		$user->displayName = $record->cn[0];

		$values = self::mappedValues($record);

		if (isset($values['diskQuota'])) $user->disk_quota = $values['diskQuota'];
		if (isset($values['recoveryEmail'])) $user->recoveryEmail = mb_strtolower($values['recoveryEmail']);
		if (isset($values['enabled'])) $user->enabled = $values['enabled'];
		if (isset($values['email'])) $user->email = mb_strtolower($values['email']);
		if (isset($values['displayName'])) $user->displayName = $values['name'] = $values['displayName'];
		if (isset($values['homeDir'])) $user->homeDir = $values['homeDir'];

		if (!empty($values['archived'])) {
			self::archiveUser($user);
		}

		if (!isset($user->recoveryEmail)) {
			$user->recoveryEmail = $user->email;
		}

		if (CoreModelModule::isInstalled('community', 'addressbook')) {

			if(!$user->isNew())
				$contact = Contact::findForUser($user->id);
			if(empty($contact)) {
				$contact = $user->getProfile();
				// The contact is saved below, before the user. Link it now, or every sync adds a new contact without a user.
				// For a new user, User::saveContact() links it when the user is saved.
				if(!$user->isNew()) {
					$contact->goUserId = $user->id;
				}
			}

			$phoneNbs = [];
			if (isset($values['homePhone'])) {
				if(!$contact->hasPhone($values['homePhone'])) {
					$contact->phoneNumbers[] = (new PhoneNumber($contact))->setValues(['number' => $values['homePhone'], 'type' => 'home']);
				}
			}
			if (isset($values['workPhone'])) {
				if(!$contact->hasPhone($values['workPhone'])) {
					$contact->phoneNumbers[] = (new PhoneNumber($contact))->setValues(['number' => $values['workPhone'], 'type' => 'work']);
				}
			}
			if (isset($values['mobile'])) {
				if(!$contact->hasPhone($values['mobile'])) {
					$contact->phoneNumbers[] = (new PhoneNumber($contact))->setValues(['number' => $values['mobile'], 'type' => 'mobile']);
				}
			}
			if (isset($values['workFax'])) {
				if(!$contact->hasPhone($values['workFax'])) {
					$contact->phoneNumbers[] = (new PhoneNumber($contact))->setValues(['number' => $values['workFax'], 'type' => 'workfax']);
				}
			}

			if (isset($values['email'])) {
				if(!$contact->hasEmail($values['email'])) {
					$contact->emailAddresses[] = (new EmailAddress($contact))->setValues(['email' => $values['email'], 'type' => 'work']);
				}
			}

			$addrAttrs = [];
			if (!empty($values['address'])) $addrAttrs['address'] = $values['address'];
			if (!empty($values['zipCode'])) $addrAttrs['zipCode'] = $values['zipCode'];
			if (!empty($values['city'])) $addrAttrs['city'] = $values['city'];
			if (!empty($values['state'])) $addrAttrs['state'] = $values['state'];
			if (!empty($values['country'])) $addrAttrs['country'] = $values['country'];
			if (!empty($values['countryCode'])) $addrAttrs['countryCode'] = $values['countryCode'];
			if (!empty($values['addressType'])) $addrAttrs['type'] = $values['addressType'];
			if (!empty($addrAttrs) && isset($addrAttrs['address'])) {
				//$values['addresses'] = [$addrAttrs];
				if(!$contact->hasAddress($addrAttrs['address'])) {
					$contact->addresses[] = (new Address($contact))->setValues($addrAttrs);
				}
			}

			if (!empty($values['organization'])) {

				$org = Contact::find(['id'])->where([
						'name' => $values['organization'],
						'isOrganization' => true]
				)->single();
				if (!$org) {
					$org = new Contact();
					$org->name = $values['organization'];
					$org->isOrganization = true;
					$org->addressBookId = go()->getSettings()->userAddressBook()->id;
					if (!$org->save()) {
						throw new Exception("Could not save organization");
					}
				}

				$orgIds = $contact->getOrganizationIds();
				if(!in_array($org->id, $orgIds)) {
					$orgIds[] = $org->id;
					$contact->setOrganizationIds($orgIds);
				}

			} else {
				// if empty then leave existing ones alone
				//$values['organizationIds'] = [];
			}

			if (isset($values['userCustomFields'])) {
				$user->getCustomFields()->setValues($values['userCustomFields']);
			}

			if (isset($values['contactCustomFields'])) {
				$contact->getCustomFields()->setValues($values['contactCustomFields']);
			}

			if (isset($values['birthday'])) {
				self::syncBirthday($contact, $values['birthday']);
			}

			if (!isset($contact->photoBlobId) && isset($blob)) {
				$contact->photoBlobId = $blob->id;
			}

			if($contact->isModified() && !$contact->save()) {
				throw new core\orm\exception\SaveException($contact);
			}

//			//strip out unsupported properties.
//			$props = Contact::getApiProperties();
//			$values = array_intersect_key($values, $props);
//
//			if (!empty($values)) {
//				if (isset($blob)) {
//					$values['photoBlobId'] = $blob->id;
//				}
//				$user->setProfile($values);
//			}
		}

		return $user;
	}

	public function getDocumentationURL(): ?string
	{
		return "https://www.group-office.com/docs/latest/system-settings/authentication/ldap.html";
	}
}
