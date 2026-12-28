<?php

namespace go\core\jmap;

use go\core\model\Alert;
use go\core\model\AppPassword;
use go\core\model\AuthAllowGroup;
use go\core\model\CronJobSchedule;
use go\core\model\EmailTemplate;
use go\core\model\EntityFilter;
use go\core\model\Field;
use go\core\model\FieldSet;
use go\core\model\Group;
use go\core\model\ImportMapping;
use go\core\model\Link;
use go\core\model\Module;
use go\core\model\OauthClient;
use go\core\model\PdfTemplate;
use go\core\model\SmtpAccount;
use go\core\model\SpreadSheetExport;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\util\DateTime;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\Group as AddressBookGroup;
use go\modules\community\bookmarks\model\Bookmark;
use go\modules\community\bookmarks\model\Category as BookmarksCategory;
use go\modules\community\calendar\model\Calendar;
use go\modules\community\calendar\model\CalendarEvent;
use go\modules\community\calendar\model\CalendarView;
use go\modules\community\calendar\model\Category as CalendarCategory;
use go\modules\community\calendar\model\ResourceGroup;
use go\modules\community\comments\model\Comment;
use go\modules\community\comments\model\Label;
use go\modules\community\davclient\model\DavAccount;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\notes\model\Category as NoteCategory;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use go\modules\community\tasks\model\Category as TaskCategory;
use go\modules\community\tasks\model\Task;
use go\modules\community\tasks\model\TaskList;
use go\modules\community\tasks\model\TaskListGrouping;
use go\modules\community\wopi\model\Service;

/**
 * The entities of the core and the free modules
 */
class EntityIsolationTest extends EntityIsolationTestCase
{
	protected static function covers(EntityType $type): bool
	{
		// Types are cached, so a module that another test installed can be gone
		$module = Module::findById($type->getModuleId());
		return $module && in_array($module->package, ['core', 'community']) && $module->name !== 'test';
	}

	protected static function intended(): array
	{
		return [
			'Alert: read: query' => 'Only gives IDs, the alert itself can only be read by its user',
			'Comment: container: read: created' => 'Users can comment on everything they can read',
		];
	}

	protected static function grantAccess(User $user): void
	{
		$groupId = $user->getPersonalGroup()->id;
		foreach (Module::find()->where(['enabled' => true]) as $module) {
			go()->getDbConnection()->insertIgnore('core_permission', ['moduleId' => $module->id, 'groupId' => $groupId, 'rights' => 0])->execute();
		}
		(new \ReflectionProperty(Module::class, 'userRightsCache'))->setValue(null, []);
	}

	private static function unique(): string
	{
		return uniqid('isolation');
	}

	private static function moduleId(string $package, string $name): int
	{
		return Module::findByName($package, $name)->id;
	}

	/** Inserted directly, because saving a service connects to its URL */
	private static function wopiService(): Service
	{
		$aclId = self::item('NoteBook')->findAclId();
		go()->getDbConnection()->insert('wopi_service', ['name' => self::unique(), 'url' => 'https://example.com', 'type' => 'test', 'aclId' => $aclId])->execute();
		return Service::findById(go()->getDbConnection()->getPDO()->lastInsertId());
	}

	protected static function recipes(): array
	{
		return [
			'AddressBook' => ['create' => fn() => self::save(new AddressBook(), ['name' => self::unique()])],
			'Contact' => [
				'create' => fn() => self::save(new Contact(), ['addressBookId' => self::item('AddressBook')->id, 'firstName' => 'Iso', 'lastName' => self::unique()]),
				'container' => ['addressBookId', 'AddressBook']
			],
			'AddressBookGroup' => [
				'create' => fn() => self::save(new AddressBookGroup(), ['addressBookId' => self::item('AddressBook')->id, 'name' => self::unique()]),
				'container' => ['addressBookId', 'AddressBook']
			],
			'NoteBook' => ['create' => fn() => self::save(new NoteBook(), ['name' => self::unique()])],
			'Note' => [
				'create' => fn() => self::save(new Note(), ['noteBookId' => self::item('NoteBook')->id, 'name' => self::unique(), 'content' => 'secret']),
				'container' => ['noteBookId', 'NoteBook']
			],
			'NoteCategory' => ['create' => fn() => self::save(new NoteCategory(), ['name' => self::unique()])],
			'McpKey' => ['create' => fn(User $user) => self::save(new McpKey(), ['userId' => $user->id, 'name' => self::unique()])],
			'BookmarksCategory' => ['create' => fn() => self::save(new BookmarksCategory(), ['name' => self::unique()])],
			'Bookmark' => [
				'create' => fn() => self::save(new Bookmark(), ['categoryId' => self::item('BookmarksCategory')->id, 'name' => self::unique(), 'content' => 'https://example.com']),
				'container' => ['categoryId', 'BookmarksCategory']
			],
			'TaskList' => ['create' => fn() => self::save(new TaskList(), ['name' => self::unique(), 'role' => 'list'])],
			'Task' => [
				'create' => fn() => self::save(new Task(), ['tasklistId' => self::item('TaskList')->id, 'title' => self::unique()]),
				'container' => ['tasklistId', 'TaskList']
			],
			'TaskCategory' => ['create' => fn(User $user) => self::save(new TaskCategory(), ['name' => self::unique(), 'ownerId' => $user->id])],
			'TaskListGrouping' => [
				'create' => fn() => self::save(new TaskListGrouping(), ['name' => self::unique()]),
				'admin' => true,
				'public' => 'Headings to group lists by, the same for all users'
			],
			'Calendar' => ['create' => fn(User $user) => self::save(new Calendar(), ['name' => self::unique(), 'color' => '69554F', 'ownerId' => $user->id])],
			'CalendarEvent' => [
				'create' => fn() => self::save(new CalendarEvent(), [
					'calendarId' => self::item('Calendar')->id, 'title' => self::unique(), 'start' => '2030-01-02T10:00:00', 'duration' => 'PT1H', 'timeZone' => 'Europe/Amsterdam'
				]),
				'container' => ['calendarId', 'Calendar']
			],
			'CalendarView' => ['create' => fn(User $user) => self::save(new CalendarView(), ['name' => self::unique(), 'ownerId' => $user->id, 'calendarIds' => [self::item('Calendar')->id]])],
			'CalendarCategory' => ['create' => fn(User $user) => self::save(new CalendarCategory(), ['name' => self::unique(), 'color' => '69554F', 'ownerId' => $user->id])],
			'ResourceGroup' => [
				'create' => fn() => self::save(new ResourceGroup(), ['name' => self::unique(), 'defaultOwnerId' => User::ID_SUPER_ADMIN]),
				'admin' => true,
				'public' => 'Groups of rooms and equipment that every user can book'
			],
			'Comment' => [
				'create' => fn() => self::save((new Comment())->setEntity(self::item('Note')), ['text' => 'secret']),
				'container' => ['entityId', 'Note']
			],
			'CommentLabel' => [
				'create' => fn() => self::save(new Label(), ['name' => self::unique(), 'color' => 'FF0000']),
				'admin' => true,
				'public' => 'Labels are shared by all users'
			],
			'DavAccount' => [
				'create' => fn() => self::save(new DavAccount(), ['name' => self::unique(), 'host' => 'localhost', 'username' => 'x', 'active' => false, 'refreshInterval' => 60, 'lastSync' => new DateTime()]),
				'admin' => true
			],
			'WopiService' => ['create' => fn() => self::wopiService(), 'admin' => true],
			'LogEntry' => ['skip' => 'Only the server writes it, and it has the ACL of the logged item'],
			'Alert' => ['create' => fn(User $user) => self::save((new Alert())->setEntity(self::item('Task')), ['userId' => $user->id, 'triggerAt' => new DateTime('2030-01-01')])],
			'AppPassword' => ['create' => fn(User $user) => self::save(new AppPassword(), ['userId' => $user->id, 'label' => self::unique(), 'scopes' => [['protocol' => 'dav']]])],
			'AuthAllowGroup' => ['create' => fn() => self::save(new AuthAllowGroup(), ['groupId' => Group::ID_INTERNAL, 'ipPattern' => '*']), 'admin' => true],
			'CronJobSchedule' => ['create' => fn() => CronJobSchedule::find()->single(), 'admin' => true, 'keep' => true],
			'EmailTemplate' => [
				'create' => fn() => self::save(new EmailTemplate(), ['moduleId' => self::moduleId('community', 'addressbook'), 'name' => self::unique(), 'subject' => 'x', 'body' => 'x']),
				'admin' => true,
				'public' => 'Users of the module choose from its templates'
			],
			'PdfTemplate' => [
				'create' => fn() => self::save(new PdfTemplate(), ['moduleId' => self::moduleId('community', 'addressbook'), 'name' => self::unique()]),
				'admin' => true,
				'public' => 'Users of the module choose from its templates'
			],
			'EntityFilter' => ['create' => fn() => self::save(new EntityFilter(), ['entity' => 'Note', 'name' => self::unique(), 'type' => 'fixed'])],
			'FieldSet' => ['create' => fn() => self::save(new FieldSet(), ['entity' => 'Note', 'name' => self::unique()]), 'admin' => true],
			'Field' => [
				'create' => fn() => self::save(new Field(), ['fieldSetId' => self::item('FieldSet')->id, 'name' => self::unique(), 'databaseName' => self::unique(), 'type' => 'Text']),
				'admin' => true,
				'container' => ['fieldSetId', 'FieldSet']
			],
			'Group' => ['create' => fn() => self::save(new Group(), ['name' => self::unique()]), 'admin' => true],
			'ImportMapping' => ['create' => fn() => self::save(new ImportMapping(), ['entityTypeId' => Note::entityType()->getId(), 'name' => self::unique(), 'checksum' => md5(self::unique())]), 'public' => 'How the columns of a CSV file are imported. It has no owner, all users choose from the same list'],
			'Link' => ['create' => fn() => Link::create(self::item('Note'), self::item('Contact'))],
			'Module' => ['skip' => 'Only administrators change modules, see tests/go/core/controller/ModuleTest.php'],
			'OauthClient' => [
				'create' => fn() => self::save(new OauthClient(), ['identifier' => self::unique(), 'name' => self::unique(), 'redirectUri' => 'https://example.com', 'isConfidential' => false]),
				'admin' => true
			],
			'Principal' => ['skip' => 'Made by the server for users and calendars. Principal/set always refuses'],
			'Search' => ['skip' => 'Made by the server. It has the ACL of its item and no Search/set'],
			'SmtpAccount' => [
				'create' => fn() => self::save(new SmtpAccount(), ['module' => ['package' => 'core', 'name' => 'core'], 'hostname' => 'localhost', 'port' => 25, 'fromName' => 'x', 'fromEmail' => 'x@example.com']),
				'admin' => true
			],
			'SpreadSheetExport' => ['create' => fn(User $user) => self::save(new SpreadSheetExport(), ['userId' => $user->id, 'entity' => 'Note', 'name' => self::unique(), 'columns' => ['name']])],
			'User' => ['create' => fn(User $user) => User::findById($user->id), 'public' => 'Users can find each other, with a limited set of properties'],
		];
	}
}
