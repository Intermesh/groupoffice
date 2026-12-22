<?php /** @noinspection PhpUndefinedFieldInspection */

/** @noinspection PhpUnused */

namespace go\modules\community\addressbook;

use Exception;
use Faker\Generator;
use go\core\db\Query;
use go\core\exception\Forbidden;
use go\core\http\Response;
use go\core;
use go\core\model\Permission;
use go\core\orm\exception\SaveException;
use go\core\orm\Mapping;
use go\core\orm\Property;
use go\core\util\ArrayObject;
use go\modules\community\addressbook\convert\VCard;
use go\modules\community\addressbook\files\ContactNavigation;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\EmailAddress;
use go\modules\community\addressbook\model\PhoneNumber;
use go\modules\community\addressbook\model\UserSettings;
use go\core\model\Link;
use go\core\demo\Scenario;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\core\model\Group;
use go\core\model\Acl;
use go\core\model\Module as GoModule;
use go\modules\community\files\navigation\Navigation;
use go\modules\community\files\service\FilesService;
use go\modules\community\addressbook\model\Settings;
use go\modules\community\comments\Module as CommentsModule;
use GO\Savemailas\SavemailasModule;

/**						
 * @copyright (c) 2018, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 * 
 * @todo 
 * Merge
 * Deduplicate
 * 
 */
class Module extends core\Module
{

	public static function getCategory(): string
	{
		return go()->t("Address book", static::getPackage(), static::getName());
	}

	/**
	 * The development status of this module
	 * @return string
	 */
	public function getStatus() : string{
		return self::STATUS_STABLE;
	}

	public function getAuthor(): string
	{
		return "Intermesh BV <info@intermesh.nl>";
	}

	protected function rights(): array
	{
		return [
			'mayChangeAddressbooks', // allows AddressBook/set (hide ui elements that use this)
			'mayExportContacts', // Allows users to export contacts
		];
	}

	public function autoInstall(): bool
	{
		return true;
	}

	/**
	 * Default sort order when installing. If null it will be auto generated.
	 * @return int|null
	 */
	public static function getDefaultSortOrder() : ?int{
		return 15;
	}


	public function defineListeners()
	{
		parent::defineListeners();

		Link::on(Link::EVENT_BEFORE_DELETE, Contact::class, 'onLinkDelete');
		Link::on(Link::EVENT_SAVE, Contact::class, 'onLinkSave');
		User::on(Property::EVENT_MAPPING, static::class, 'onMap');
		User::on(User::EVENT_BEFORE_DELETE, static::class, 'onUserDelete');
		User::on(User::EVENT_BEFORE_SAVE, static::class, 'onUserBeforeSave');
		Navigation::on(Navigation::EVENT_PROVIDERS, static::class, 'onFileNavigation');
	}

	/**
	 * Listener of {@see Navigation::EVENT_PROVIDERS}: contacts by address book and letter in the files module
	 */
	public static function onFileNavigation(ArrayObject $providers): void
	{
		$providers[] = ContactNavigation::class;
	}

	/**
	 * @throws Forbidden
	 * @throws Exception
	 */
	public function downloadVCard($contactId)
	{
		$contact = Contact::findById($contactId);
		if (!$contact || !$contact->getPermissionLevel()) {
			throw new Forbidden();
		}

		$c = new VCard();

		$vcard = $c->export($contact);

		Response::get()
			->setHeader('Content-Type', 'text/vcard;charset=utf-8')
			->setHeader('Content-Disposition', Response::contentDisposition('attachment', $contact->name . '.vcf'))
			->setHeader("Content-Length", strlen($vcard))
			->sendHeaders();

		echo $vcard;
	}


	/**
	 * @throws Exception
	 */
	public static function onMap(Mapping $mapping)
	{
		$mapping->addHasOne('addressBookSettings', UserSettings::class, ['id' => 'userId'], true);
		$mapping->addScalar('birthdayPortletAddressBooks', "addressbook_portlet_birthday", ['id' => 'userId']);
	}

	/**
	 * @throws Exception
	 */
	public static function onUserDelete(Query $query)
	{
		AddressBook::delete(['createdBy' => $query]);
	}

	public static function onUserBeforeSave(User $user)
	{
		if (!$user->isNew() && $user->isModified('displayName')) {
			$oldName = $user->getOldValue('displayName');
			$ab = AddressBook::find()->where(['createdBy' => $user->id, 'name' => $oldName])->single();
			if ($ab) {
				$ab->name = $user->displayName;
				$ab->save();
			}
		}
	}

	protected function beforeInstall(GoModule $model): bool
	{
		// Share module with Internal group
		$model->permissions[Group::ID_INTERNAL] = (new Permission($model))
			->setRights(['mayRead' => true, 'mayExportContacts' => true]);

		return parent::beforeInstall($model);
	}


	/**
	 * @throws Exception
	 */
	protected function afterInstall(GoModule $model): bool
	{
		// create Shared address book
		$addressBook = new AddressBook();
		$addressBook->name = go()->t("Shared");
		$addressBook->setAcl([
			Group::ID_INTERNAL => Acl::LEVEL_DELETE
		]);
		$addressBook->save();


		static::checkRootFolder();

		return parent::afterInstall($model);
	}

	/**
	 * @return core\Settings|null
	 */
	public function getSettings()
	{
		return Settings::get();
	}

	/**
	 * Create and check permission on the "addressbook" root folder.
	 * @throws Exception
	 */
	public static function checkRootFolder()
	{

		if (!FilesService::isAvailable()) {
			return false;
		}

		$roAclId = core\model\Module::findByName("community", "addressbook")->getShadowAclId();

		return FilesService::system()->ensureFolder('addressbook', $roAclId);
	}

	public function checkDatabase()
	{
		static::checkRootFolder();
		parent::checkDatabase(); // TODO: Change the autogenerated stub
	}

	private static $demoAddressBook;

	private static function demoAddressBook()
	{
		return self::$demoAddressBook ?? (self::$demoAddressBook = AddressBook::find()->single());
	}

	/**
	 * A random customer person of the demo scenario, for modules that need any contact
	 *
	 * @throws SaveException
	 */
	public function demoContact(Generator $faker): Contact
	{
		$this->demo($faker);
		$keys = [];
		foreach(Scenario::customers() as $orgKey => $org) {
			foreach(array_keys($org['contacts']) as $personKey) {
				$keys[] = $orgKey . '.' . $personKey;
			}
		}
		return Scenario::person($keys[$faker->numberBetween(0, count($keys) - 1)]);
	}

	/**
	 * A random customer organization of the demo scenario, for modules that need any organization
	 *
	 * @throws SaveException
	 */
	public function demoCompany(Generator $faker): Contact
	{
		$this->demo($faker);
		$keys = array_keys(Scenario::customers());
		return Scenario::organization($keys[$faker->numberBetween(0, count($keys) - 1)]);
	}

	/**
	 * Creates the customers and supplier of the demo scenario with their contact persons
	 *
	 * @throws SaveException
	 * @throws Exception
	 */
	public function demo(Generator $faker) {
		$orgs = Scenario::customers();
		$orgs['supplier'] = Scenario::supplier();
		$orgs['company'] = Scenario::company();

		foreach($orgs as $org) {
			if(Contact::find()->where(['name' => $org['name'], 'isOrganization' => true])->single()) {
				continue;
			}
			echo ".";

			$company = new Contact();
			$company->isOrganization = true;
			$company->addressBookId = self::demoAddressBook()->id;
			$company->name = $org['name'];
			$company->notes = $org['notes'];
			$company->emailAddresses[] = (new EmailAddress($company))->setValues(['email' => 'info@' . $org['domain'], 'type' => EmailAddress::TYPE_WORK]);
			$company->phoneNumbers[] = (new PhoneNumber($company))->setValues(['number' => $org['phone'], 'type' => PhoneNumber::TYPE_WORK]);
			$company->addresses[] = (new Address($company))->setValues([
				'type' => Address::TYPE_POSTAL,
				'address' => $org['street'],
				'zipCode' => $org['zip'],
				'city' => $org['city'],
				'state' => $org['state'],
				'countryCode' => $org['country']
			]);
			$company->setValues($org['details'] ?? []);
			if (!$company->save()) {
				throw new SaveException($company);
			}

			foreach($org['contacts'] as [$firstName, $lastName, $jobTitle, $phone]) {
				$contact = new Contact();
				$contact->addressBookId = self::demoAddressBook()->id;
				$contact->firstName = $firstName;
				$contact->lastName = $lastName;
				$contact->jobTitle = $jobTitle;
				$contact->emailAddresses[] = (new EmailAddress($contact))->setValues(['email' => strtolower($firstName) . '@' . $org['domain'], 'type' => EmailAddress::TYPE_WORK]);
				$contact->phoneNumbers[] = (new PhoneNumber($contact))->setValues(['number' => $phone, 'type' => PhoneNumber::TYPE_WORK]);
				$contact->setOrganizationIds([$company->id]);
				if (!$contact->save()) {
					throw new SaveException($contact);
				}
			}
		}
	}

	public function getDocumentationURL(): ?string
	{
		return "https://www.group-office.com/docs/latest/using/address-book.html";
	}
}