<?php

namespace go\modules\community\files\model;

use go\core\acl\model\AclOwnerEntity;
use go\core\db\Criteria;
use go\core\exception\Forbidden;
use go\core\fs\FileSystemObject;
use go\core\http\PostResponseProcessor;
use go\core\model\Acl;
use go\core\orm\CustomFieldsTrait;
use go\core\orm\EntityType;
use go\core\orm\exception\SaveException;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\orm\SearchableTrait;
use go\core\util\DateTime;
use go\modules\community\files\service\FileLock;
use go\modules\community\files\service\FileExists;
use go\modules\community\files\service\FileLocked;
use go\modules\community\files\service\FileNodeFilesService;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\QuotaExceeded;
use Normalizer;

/**
 * A folder or file, as JMAP FileNode
 *
 * Folders are nodes of type "Directory", files of type "File". Every node has an ACL: a folder either has its own
 * ({@see getHasOwnAcl()}) or inherits the one of its parent, and a file always has the one of its folder. GroupOffice
 * extension: an own ACL replaces the inherited one, where the draft adds the rights of all ancestors together. aclId is
 * the ACL that applies, so queries and change tracking work as for other entities.
 *
 * The closure table files_node_tree holds every ancestor of a node, for queries on a subtree and the cycle check of a
 * move.
 *
 * @link https://datatracker.ietf.org/doc/draft-ietf-jmap-filenode/
 */
class FileNode extends AclOwnerEntity
{
	use SearchableTrait {
		deleteSearchAndLinks as private deleteOwnSearchAndLinks;
	}
	use CustomFieldsTrait;

	/**
	 * Fired before the content of a file is sent, with the node and the share link that was used, if any. A listener
	 * that returns false refuses the download.
	 */
	const EVENT_DOWNLOAD = 'download';

	/**
	 * Fired when the "text" filter searches, with the Criteria, the text and the Query. A module that also searches in the
	 * content adds its own criteria, with {@see addWordCriteria()} for the words in names, and returns false.
	 */
	const EVENT_TEXT_FILTER = 'textfilter';

	const TYPE_DIRECTORY = 'Directory';
	const TYPE_FILE = 'File';
	/** {@see isSystemFile()} */
	private const SYSTEM_FILE_SQL = "(node.type = 'File' AND (node.name = '.DS_Store' OR LEFT(node.name, 2) = '._'))";

	/**
	 * The role of the folder that deleted nodes go to, at the top level
	 */
	const ROLE_TRASH = 'trash';

	/**
	 * The role of the home folder of a user, at the user's home directory, like users/john
	 */
	const ROLE_HOME = 'home';

	/**
	 * The longest name in bytes, as in the old files module
	 */
	const MAX_NAME_BYTES = 255;

	/**
	 * Values of onExists, see {@see setOnExists()}
	 */
	const ON_EXISTS_REPLACE = 'replace';
	const ON_EXISTS_RENAME = 'rename';

	/**
	 * The key of the validation error of a name that a sibling has, with "setError" for the SetError type of JMAP
	 * FileNode and "existingId" when the user may see the sibling
	 */
	const EXISTS_ERROR = 'nameExists';

	/**
	 * The characters that a name can't have: "/" separates folders in a path
	 */
	const FORBIDDEN_NAME_CHARS = "/";

	public ?string $id;

	public ?string $parentId = null;

	/**
	 * "Directory" or "File". In the API it is "@type".
	 */
	protected string $type = self::TYPE_FILE;

	public string $name = '';

	/**
	 * The content of a file
	 */
	public ?string $blobId = null;

	protected int $size = 0;

	public ?string $mediaType = null;

	/**
	 * A folder with its own ACL. Others inherit the ACL of their parent.
	 */
	protected bool $hasOwnAcl = false;

	/**
	 * eg. "home" or "trash". Set by the server only.
	 */
	protected ?string $role = null;

	/**
	 * The user whose quota the content counts for: the owner of the home folder it is in
	 */
	protected ?int $quotaUserId = null;

	/**
	 * The entity that this folder is the folder of, like a contact or a project
	 */
	protected ?int $entityTypeId = null;

	protected ?int $entityId = null;

	public ?string $comment = null;

	/**
	 * Per user: whether the user gets an e-mail when something changes in this folder, see {@see FileNotification}
	 */
	protected ?bool $notify = null;

	/**
	 * Per user: whether the folder is in the favourites of the user, see {@see getIsFavorite()}
	 */
	protected ?bool $isFavorite = null;

	/**
	 * The name of the folder in the favourites of the user, or null for its name. GroupOffice extension, per user.
	 */
	protected ?string $favoriteName = null;

	/**
	 * GroupOffice extension: when the content needs attention, like a contract that ends
	 */
	public ?DateTime $expiresAt = null;

	public ?DateTime $created = null;

	public ?DateTime $modified = null;

	public ?DateTime $accessed = null;

	/**
	 * When a property that is the same for every user changed
	 */
	protected ?DateTime $changed = null;

	public ?string $createdBy = null;

	public ?string $modifiedBy = null;

	/**
	 * Whoever presents this ID holds the lock, so it's never sent to the client
	 */
	protected ?string $lockId = null;

	/**
	 * The user who locked the file, or who used the lock of an editor last
	 */
	protected ?int $lockedBy = null;

	/**
	 * Null for a lock that a user set, which stays until it's unlocked
	 */
	protected ?DateTime $lockExpiresAt = null;

	/**
	 * Goes up every time the content changes, also when versions aren't kept. A kept version has the number of the content
	 * it was.
	 */
	protected int $version = 1;

	/**
	 * The lock ID that the current request presents, see {@see useLock()}
	 */
	private ?string $presentedLockId = null;

	/**
	 * Whether the client set lockedBy, which needs other permissions than an editor taking its lock
	 */
	private bool $lockedByClient = false;

	/**
	 * Whether ACLs are of this entity type, by ACL ID, for {@see isEntityAcl()}
	 *
	 * @var array<int, bool>
	 */
	private static array $entityAcls = [];

	/**
	 * The ACL before the save, to copy the new one to the subtree
	 */
	private ?int $oldAclId = null;

	/**
	 * The validation error of content that doesn't fit in the quota. The controller reports it as "overQuota".
	 */
	const QUOTA_ERROR = 'quota';

	/**
	 * Where the node came from, when this save moves it to the trash
	 */
	private ?array $trashRecord = null;

	private static ?string $trashId = null;

	/**
	 * What to do with a sibling that has the name, see {@see setOnExists()}
	 */
	private ?string $onExists = null;

	private ?bool $replaceRemovesChildren = null;

	/**
	 * The sibling that this node replaces when it's saved
	 */
	private ?string $replaceId = null;

	/**
	 * @var string[]
	 */
	private array $replacedIds = [];

	/**
	 * The nodes that an update of the running FileNode/set renames or moves: they can't be replaced
	 *
	 * @var string[]
	 */
	public static array $movedInRequest = [];

	/**
	 * The onExists and onDestroyRemoveChildren of the running FileNode/set, for the nodes it creates and updates
	 */
	public static ?string $requestOnExists = null;
	public static bool $requestRemoveChildren = false;

	/**
	 * The nodes that were destroyed because a node replaced them, with what was in them, for "destroyed" of FileNode/set
	 *
	 * @var string[]
	 */
	public static array $destroyedByReplace = [];

	/**
	 * What to do when the parent has a node with the name already, as the argument onExists of JMAP FileNode/set
	 *
	 * Null fails, "rename" gives the node a name with a number, and "replace" destroys the sibling with what's in it,
	 * when the user may delete it. A folder with nodes in it is only replaced with $removeChildren.
	 */
	public function setOnExists(?string $onExists, bool $removeChildren = false): static
	{
		$this->onExists = $onExists;
		$this->replaceRemovesChildren = $removeChildren;
		return $this;
	}

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('files_node', 'node')
			->addUserTable('files_node_user', 'nodeUser', ['id' => 'nodeId'], ['notify', 'isFavorite', 'favoriteName']);
	}

	/**
	 * Core leaves "modified" out, as getModified() gives the changed properties of a model. Here it's the date of the
	 * content.
	 */
	public static function atypicalApiProperties(): array
	{
		return array_values(array_diff(parent::atypicalApiProperties(), ['modified']));
	}

	/**
	 * Whether macOS made the file for itself: how Finder shows a folder, or what doesn't fit in the file next to it. The
	 * web interface and the search don't show them, but WebDAV does as macOS needs them.
	 */
	public static function isSystemFile(string $name): bool
	{
		return strcasecmp($name, '.DS_Store') === 0 || str_starts_with($name, '._');
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			// a folder whose parent the user can't read is at the top level for that user, see getParentId()
			->add('parentId', function (Criteria $criteria, $value) {
				if ($value === null) {
					$criteria->where(self::topLevelSql());
					return;
				}
				$criteria->where('node.parentId', '=', $value);
				if (($hidden = self::hiddenParentSql()) !== null) {
					$criteria->andWhere('NOT ' . $hidden);
				}
			})
			// the favourites of the user, outside the trash
			->add('isFavorite', function (Criteria $criteria, $value) {
				// without a row of the user, isFavorite is NULL
				$favorite = 'COALESCE(nodeUser.isFavorite, 0) = 1';
				$trash = self::findTrashId();
				if ($trash !== null) {
					$favorite .= " AND NOT EXISTS (SELECT 1 FROM files_node_tree ft WHERE ft.nodeId = node.id AND ft.ancestorId = " . (int) $trash . ")";
				}
				$criteria->where(($value ? '' : 'NOT ') . "($favorite)");
			})
			->add('isTopLevel', function (Criteria $criteria, $value) {
				$criteria->where(($value ? '' : 'NOT ') . self::topLevelSql());
			})
			->add('ancestorId', function (Criteria $criteria, $value, Query $query) {
				$query->join('files_node_tree', 'anc', 'anc.nodeId = node.id AND anc.depth > 0');
				$criteria->where('anc.ancestorId', '=', $value);
				if (($readable = self::readableAclsSql()) !== null) {
					// not through a folder the user can't read: the ancestor or one between it and the node
					$criteria->andWhere("NOT EXISTS (SELECT 1 FROM files_node_tree hpath JOIN files_node_tree hfrom ON hfrom.nodeId = hpath.ancestorId "
						. "JOIN files_node hm ON hm.id = hpath.ancestorId WHERE hpath.nodeId = node.id AND hpath.depth > 0 "
						. "AND hfrom.ancestorId = anc.ancestorId AND hm.aclId NOT IN ($readable))");
				}
			})
			->add('descendantId', function (Criteria $criteria, $value, Query $query) {
				$query->join('files_node_tree', 'desc', 'desc.ancestorId = node.id AND desc.depth > 0');
				$criteria->where('desc.nodeId', '=', $value);
				if (($readable = self::readableAclsSql()) !== null) {
					// up to the first folder the user can't read
					$criteria->andWhere("NOT EXISTS (SELECT 1 FROM files_node_tree hpath JOIN files_node_tree hfrom ON hfrom.nodeId = hpath.ancestorId "
						. "AND hfrom.ancestorId = node.id JOIN files_node hm ON hm.id = hpath.ancestorId "
						. "WHERE hpath.nodeId = desc.nodeId AND hm.aclId NOT IN ($readable))");
				}
			})
			->add('nodeType', function (Criteria $criteria, $value) {
				$criteria->where('node.type', '=', $value);
			})
			->add('role', function (Criteria $criteria, $value) {
				$criteria->where('node.role', '=', $value);
				if ($value === self::ROLE_HOME) {
					$criteria->andWhere('node.quotaUserId', '=', (int) go()->getUserId());
				}
			})
			->add('hasAnyRole', function (Criteria $criteria, $value) {
				// the home folder of another user has no role for this user, see roleFor()
				$hasRole = (new Criteria())->where('node.role', 'IS NOT', null)
					->andWhere((new Criteria())->where('node.role', '!=', self::ROLE_HOME)
						->orWhere('node.quotaUserId', '=', (int) go()->getUserId()));
				$value ? $criteria->where($hasRole) : $criteria->andWhereNot($hasRole);
			})
			->add('name', function (Criteria $criteria, $value) {
				$criteria->where('node.name', '=', $value);
			})
			// "*" is any text and "?" one character. Upper and lower case are the same.
			->add('nameMatch', function (Criteria $criteria, $value) {
				$tag = ':' . $criteria->bindTag();
				$criteria->where("node.name COLLATE utf8mb4_unicode_ci LIKE $tag")->bind($tag, self::globToLike((string) $value));
			})
			->add('typeMatch', function (Criteria $criteria, $value) {
				$criteria->where('node.type', '=', self::TYPE_FILE)->andWhere('node.mediaType', 'LIKE', self::globToLike((string) $value));
			})
			->add('blobId', function (Criteria $criteria, $value) {
				$criteria->where('node.blobId', '=', $value);
			})
			->add('minSize', function (Criteria $criteria, $value) {
				$criteria->where('node.type', '=', self::TYPE_FILE)->andWhere('node.size', '>=', (int) $value);
			})
			->add('maxSize', function (Criteria $criteria, $value) {
				$criteria->where('node.type', '=', self::TYPE_FILE)->andWhere('node.size', '<', (int) $value);
			})
			->add('mediaType', function (Criteria $criteria, $value) {
				$criteria->where('node.type', '=', self::TYPE_FILE)->andWhere('node.mediaType', '=', $value);
			})
			// files with content that must be checked, outside the trash
			->add('isExpired', function (Criteria $criteria, $value) {
				$expired = (new Criteria())->where('node.type', '=', self::TYPE_FILE)->andWhere('node.expiresAt', '<=', new DateTime());
				$trash = self::findTrashId();
				if ($trash !== null) {
					$expired->andWhere("NOT EXISTS (SELECT 1 FROM files_node_tree et WHERE et.nodeId = node.id AND et.ancestorId = " . (int) $trash . ")");
				}
				$value ? $criteria->where($expired) : $criteria->where((new Criteria())->where('node.expiresAt', 'IS', null)->orWhereNot($expired));
			})
			// the files that macOS makes for itself, which lists leave out
			->add('isSystemFile', function (Criteria $criteria, $value) {
				$criteria->where(($value ? '' : 'NOT ') . self::SYSTEM_FILE_SQL);
			})
			->addDateTime('expiresAt', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('node.expiresAt', $comparator, $value);
			})
			->addDateTime('created', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('node.created', $comparator, $value);
			})
			->addDateTime('modified', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('node.modified', $comparator, $value);
			});
	}

	/**
	 * A pattern with "*" and "?" as pattern for LIKE
	 */
	private static function globToLike(string $pattern): string
	{
		return strtr($pattern, ['\\' => '\\\\', '%' => '\%', '_' => '\_', '*' => '%', '?' => '_']);
	}

	protected static function defaultSort(): array
	{
		return ['type' => 'ASC', 'name' => 'ASC'];
	}

	public function title(): string
	{
		return $this->name;
	}

	/**
	 * Properties that only one type has
	 */
	/**
	 * The ACLs the current user may read, as SQL, or null for an admin, who may read all
	 */
	private static function readableAclsSql(): ?string
	{
		$auth = go()->getAuthState();
		// admins are in every ACL; this spares them the subqueries
		if (!$auth || $auth->isAdmin()) {
			return null;
		}
		return "SELECT hag.aclId FROM core_acl_group hag JOIN core_user_group hug ON hug.groupId = hag.groupId "
			. "WHERE hug.userId = " . (int) $auth->getUserId() . " AND hag.level >= " . Acl::LEVEL_READ;
	}

	/**
	 * SQL that is true when the current user can't read the parent of the node, or null for an admin
	 */
	private static function hiddenParentSql(string $alias = 'node'): ?string
	{
		$readable = self::readableAclsSql();
		return $readable === null ? null : "($alias.parentId IS NOT NULL AND NOT EXISTS "
			. "(SELECT 1 FROM files_node hp WHERE hp.id = $alias.parentId AND hp.aclId IN ($readable)))";
	}

	/**
	 * A folder of an entity, like a contact, is never at the top level: users reach it through its entity, as in the old
	 * module, or through the navigation of its module
	 */
	private static function topLevelSql(): string
	{
		$hidden = self::hiddenParentSql();
		return $hidden === null ? '(node.parentId IS NULL)' : "(node.parentId IS NULL OR (node.entityTypeId IS NULL AND $hidden))";
	}

	/**
	 * Whether the current user may read the parent of this node. A folder that is shared with a user who can't read its
	 * parent is at the top level for that user, as the shared folders of the old module were.
	 */
	public function isParentReadable(): bool
	{
		if ($this->parentId === null || $this->isNew() || go()->getAuthState()?->isAdmin()) {
			return true;
		}
		$parentId = $this->isModified(['parentId']) ? (string) $this->getOldValue('parentId') : (string) $this->parentId;
		if (!array_key_exists($parentId, self::$parentAclIds)) {
			$aclId = go()->getDbConnection()->selectSingleValue('aclId')->from('files_node')->where('id', '=', $parentId)->single();
			self::$parentAclIds[$parentId] = $aclId === null || $aclId === false ? null : (int) $aclId;
		}
		$aclId = self::$parentAclIds[$parentId];
		return $aclId !== null && Acl::getUserPermissionLevel($aclId, go()->getUserId()) >= Acl::LEVEL_READ;
	}

	/**
	 * @var array<string, ?int>
	 */
	private static array $parentAclIds = [];

	const DIRECTORY_PROPERTIES = ['role', 'myRights', 'hasOwnAcl', 'acl', 'isShared', 'shareWith', 'notify', 'isFavorite', 'favoriteName'];

	/**
	 * The levels that shareWith can give, from high to low, see {@see rightsForLevel()}
	 */
	const SHARE_LEVELS = [Acl::LEVEL_MANAGE, Acl::LEVEL_DELETE, Acl::LEVEL_WRITE, Acl::LEVEL_READ];
	const FILE_PROPERTIES = ['blobId', 'size', 'mediaType', 'lockedBy', 'lockExpiresAt'];

	/**
	 * Changes that a lock of another user blocks
	 */
	const LOCKED_PROPERTIES = ['name', 'parentId', 'blobId', 'mediaType', 'comment', 'expiresAt', 'customFields'];

	/**
	 * "type" is "@type" in the API, and a node only has the properties of its type
	 */
	public function toArray(?array $properties = null): array
	{
		$arr = parent::toArray($properties);
		if (array_key_exists('parentId', $arr) && !$this->isParentReadable()) {
			$arr['parentId'] = null;
		}
		if (array_key_exists('type', $arr)) {
			$arr = ['@type' => $arr['type']] + $arr;
			unset($arr['type']);
		}
		foreach ($this->isDirectory() ? self::FILE_PROPERTIES : self::DIRECTORY_PROPERTIES as $name) {
			unset($arr[$name]);
		}
		if (!isset($arr['trashedFrom'])) {
			unset($arr['trashedFrom']);
		}
		if (array_key_exists('role', $arr)) {
			$arr['role'] = $this->roleFor((int) go()->getUserId());
		}
		return $arr;
	}

	/**
	 * The role as a user sees it. GroupOffice has one JMAP account for everyone, and the draft allows one folder per
	 * role in an account, so "home" is only the user's own home folder. Others, like an administrator, see no role.
	 */
	public function roleFor(int $userId): ?string
	{
		if ($this->role === self::ROLE_HOME && $this->quotaUserId !== $userId) {
			return null;
		}
		return $this->role;
	}

	public function setValue(string $propName, mixed $value, bool $checkAPIRights = true): \go\core\data\Model
	{
		// the parent as the user sees it, so it's not a move to the top level
		if ($propName === 'parentId' && $value === null && !$this->isNew() && $this->parentId !== null && !$this->isParentReadable()) {
			return $this;
		}
		return parent::setValue($propName, $value, $checkAPIRights);
	}

	public function setValues(array $values, bool $checkAPIRights = true): static
	{
		if (array_key_exists('@type', $values)) {
			$values = ['type' => $values['@type']] + $values;
			unset($values['@type']);
		}
		// set the type first, so the other properties can depend on it
		if (array_key_exists('type', $values)) {
			$this->setType($values['type']);
			unset($values['type']);
		}
		return parent::setValues($values, $checkAPIRights);
	}

	/**
	 * "Directory" or "File"
	 */
	/**
	 * The number of the content, which goes up every time it changes, like for the key of a document in an editor
	 */
	public function contentVersion(): int
	{
		return $this->version;
	}

	public function getType(): string
	{
		return $this->type;
	}

	/**
	 * The type of a new node. It can't change.
	 */
	public function setType(string $type): void
	{
		if (!$this->isNew()) {
			if ($type !== $this->type) {
				$this->setValidationError('@type', \go\core\validate\ErrorCode::FORBIDDEN, 'The type of a node can\'t change');
			}
			return;
		}
		$this->type = $type;
	}

	public function isDirectory(): bool
	{
		return $this->type === self::TYPE_DIRECTORY;
	}

	/**
	 * The size of the content in bytes, set from the blob
	 */
	public function getSize(): int
	{
		return $this->size;
	}

	public function getNotify(): bool
	{
		return (bool) $this->notify;
	}

	public function setNotify(bool $notify): void
	{
		$this->notify = $notify;
	}

	/**
	 * Whether the folder is in the favourites of the user, which the files module lists in its tree. GroupOffice
	 * extension, per user: a user who may read the folder may change it.
	 */
	public function getIsFavorite(): bool
	{
		return (bool) $this->isFavorite;
	}

	public function setIsFavorite(bool $isFavorite): void
	{
		$this->isFavorite = $isFavorite;
	}

	public function getFavoriteName(): ?string
	{
		return $this->favoriteName;
	}

	/**
	 * The name in the favourites. An empty name, or the name of the folder, is null: the folder's name.
	 */
	public function setFavoriteName(?string $favoriteName): void
	{
		$favoriteName = $favoriteName === null ? '' : trim($favoriteName);
		$this->favoriteName = $favoriteName === '' || $favoriteName === $this->name ? null : $favoriteName;
	}

	public function getRole(): ?string
	{
		return $this->role;
	}

	/**
	 * Server side only: set the role of a folder, like "home" or "trash"
	 */
	public function setRoleInternal(?string $role): void
	{
		$this->role = $role;
	}

	public function getHasOwnAcl(): bool
	{
		return $this->hasOwnAcl;
	}

	/**
	 * Give a folder its own ACL, a copy of the one it has now, or let it inherit the one of its parent again
	 *
	 * Changing it needs manage permission, like changing the ACL.
	 */
	public function setHasOwnAcl(bool $value): void
	{
		$this->hasOwnAcl = $value;
	}

	public function getChanged(): ?DateTime
	{
		return $this->changed;
	}

	public function getQuotaUserId(): ?int
	{
		return $this->quotaUserId;
	}

	public function setQuotaUserIdInternal(?int $userId): void
	{
		$this->quotaUserId = $userId;
	}

	/**
	 * Link this folder to an entity, like the folder of a contact. Server side only.
	 */
	/**
	 * Give the folder an ACL that exists, like the ACL of its entity, without a copy. Server side only: the folder shares
	 * the ACL, and changes go through the entity.
	 */
	public function setAclIdInternal(int $aclId): void
	{
		$this->aclId = $aclId;
		$this->hasOwnAcl = true;
		$this->aclIdSetInternally = true;
	}

	private bool $aclIdSetInternally = false;

	public function setEntityInternal(?int $entityTypeId, ?int $entityId): void
	{
		$this->entityTypeId = $entityTypeId;
		$this->entityId = $entityId;
	}

	public function getEntityTypeId(): ?int
	{
		return $this->entityTypeId;
	}

	public function getEntityId(): ?int
	{
		return $this->entityId;
	}

	/**
	 * Folders that users can't rename, move or destroy: folders with a role, like home folders, and folders of entities
	 */
	public function isProtected(): bool
	{
		return $this->role !== null || $this->entityTypeId !== null;
	}

	public function isAclModified(): bool
	{
		return parent::isAclModified() || $this->isModified(['hasOwnAcl']);
	}

	/**
	 * Setting the ACL of a folder that inherits one gives it its own ACL, so the parent's ACL doesn't change
	 */
	public function setAcl(array|\go\core\util\ArrayObject|null $acl): void
	{
		$this->aclSetDirectly = $acl !== null;
		$this->applyAcl($acl);
	}

	private function applyAcl(array|\go\core\util\ArrayObject|null $acl): void
	{
		parent::setAcl($acl);
		if ($acl !== null) {
			$this->hasOwnAcl = true;
		}
	}

	private bool $aclSetDirectly = false;

	private bool $shareWithSet = false;

	/**
	 * @var array<string, array<string, bool>>|null
	 */
	private ?array $pendingShareWith = null;

	/**
	 * Why the last shareWith could not be set, for the validation
	 */
	private ?string $shareWithError = null;

	/**
	 * Who the folder is shared with, as JMAP FileNode shareWith: principal ids of users with their FileNodeRights
	 *
	 * Only users: a group has no principal, so it's left out here, and stays as it is when shareWith is set. It's null
	 * for files, for folders that have the ACL of their parent, and for users who may not share the folder.
	 *
	 * @return array<string, array<string, bool>>|null
	 */
	public function getShareWith(): ?array
	{
		// a patch of several entries sets them one by one
		if ($this->shareWithSet) {
			return $this->pendingShareWith;
		}
		if (!$this->isDirectory() || $this->isNew() || $this->getPermissionLevel() < Acl::LEVEL_MANAGE) {
			return null;
		}
		$shareWith = [];
		foreach ($this->userLevels() as $userId => $level) {
			$shareWith[$userId] = static::rightsForLevel($level, $this->isEntityAcl());
		}
		return $shareWith ?: null;
	}

	/**
	 * GroupOffice extension: whether the folder itself is shared, so its own ACL gives access to others than its owner and
	 * the administrators. It's false for a folder in a shared folder that inherits, for the trash and for the folder of an
	 * entity.
	 */
	public function getIsShared(): bool
	{
		if (!$this->hasOwnAcl || !isset($this->aclId) || $this->role === self::ROLE_TRASH || $this->isEntityAcl()) {
			return false;
		}
		return (bool) go()->getDbConnection()->selectSingleValue('ag.groupId')->from('core_acl_group', 'ag')
			->join('core_acl', 'a', 'a.id = ag.aclId')
			->join('core_group', 'g', 'g.id = ag.groupId')
			->where('ag.aclId', '=', $this->aclId)
			->andWhere('ag.groupId', '!=', \go\core\model\Group::ID_ADMINS)
			->andWhere('(g.isUserGroupFor IS NULL OR a.ownedBy IS NULL OR g.isUserGroupFor != a.ownedBy)')
			->limit(1)->single();
	}

	/**
	 * The levels of the users in the own ACL, by user id
	 *
	 * @return array<string, int>
	 */
	private function userLevels(): array
	{
		if (!$this->hasOwnAcl || !isset($this->aclId)) {
			return [];
		}
		$rows = go()->getDbConnection()->select('g.isUserGroupFor, ag.level')->from('core_acl_group', 'ag')
			->join('core_group', 'g', 'g.id = ag.groupId')
			->where('ag.aclId', '=', $this->aclId)->andWhere('g.isUserGroupFor', 'IS NOT', null)->all();
		$levels = [];
		foreach ($rows as $row) {
			$levels[(string) $row['isUserGroupFor']] = (int) $row['level'];
		}
		return $levels;
	}

	/**
	 * Share the folder with users, as JMAP FileNode shareWith. It replaces the entries of users: users that it leaves out
	 * lose their entry. A folder that has the ACL of its parent gets its own, a copy, so nobody else loses access.
	 *
	 * Each value has to be the rights of one level, as {@see rightsForLevel()} gives them, because the ACL keeps one level
	 * per user. Rights that are all false remove the entry.
	 *
	 * @param array<string, array<string, bool>>|null $shareWith
	 */
	public function setShareWith(?array $shareWith): void
	{
		$this->shareWithSet = true;
		$this->pendingShareWith = $shareWith;
		$this->shareWithError = null;
		$current = $this->getPermissionLevel() >= Acl::LEVEL_MANAGE || $this->isNew() ? $this->userLevels() : [];
		$changes = [];
		foreach ($shareWith ?? [] as $principalId => $rights) {
			$principalId = (string) $principalId;
			$groupId = ctype_digit($principalId) ? go()->getDbConnection()->selectSingleValue('id')->from('core_group')
				->where('isUserGroupFor', '=', $principalId)->single() : null;
			if (!$groupId) {
				$this->shareWithError = sprintf(go()->t("Principal %s is not a user", "community", "files"), $principalId);
				return;
			}
			$level = $this->levelForRights(is_array($rights) ? $rights : [], $current[$principalId] ?? null);
			if ($level === false) {
				$this->shareWithError = sprintf(go()->t("The rights for %s are not the rights of one permission level", "community", "files"), $principalId);
				return;
			}
			if (($current[$principalId] ?? null) !== $level) {
				$changes[(int) $groupId] = $level;
			}
		}
		foreach ($current as $userId => $level) {
			if (!isset($shareWith[$userId])) {
				$changes[(int) go()->getDbConnection()->selectSingleValue('id')->from('core_group')
					->where('isUserGroupFor', '=', $userId)->single()] = null;
			}
		}
		if ($changes) {
			$this->applyAcl($changes);
		}
	}

	/**
	 * The level that gives these rights, the current one when it does, null when they're all false, false when no level
	 * gives them
	 */
	private function levelForRights(array $rights, ?int $current): int|false|null
	{
		$entityAcl = $this->isEntityAcl();
		$keys = array_keys(static::rightsForLevel(Acl::LEVEL_READ));
		// an unknown right matches no level
		if (array_filter($rights, fn($v) => !is_bool($v))) {
			return false;
		}
		$rights = array_merge(array_fill_keys($keys, false), $rights);
		if (!in_array(true, $rights, true)) {
			return null;
		}
		// a level that reads back as the same rights, like create as read, stays
		if ($current !== null && static::rightsForLevel($current, $entityAcl) === $rights) {
			return $current;
		}
		foreach (self::SHARE_LEVELS as $level) {
			if (static::rightsForLevel($level, $entityAcl) === $rights) {
				return $level;
			}
		}
		return false;
	}

	/**
	 * What the current user may do with the node, as FileNodeRights
	 *
	 * GO levels map to rights: read to mayRead; write to mayAddChildren, mayRename and mayModifyContent; delete to
	 * mayDelete; manage to mayShare. In the folder of an entity, write counts as delete, as for the entity,
	 * and nobody may share: its permissions are changed at the entity.
	 *
	 * @return array<string, bool>
	 */
	public function getMyRights(): array
	{
		return static::rightsForLevel($this->getPermissionLevel(), $this->isEntityAcl());
	}

	/**
	 * @return array<string, bool>
	 */
	public static function rightsForLevel(int $level, bool $isEntityAcl = false): array
	{
		$write = $level >= Acl::LEVEL_WRITE;
		return [
			'mayRead' => $level >= Acl::LEVEL_READ,
			'mayAddChildren' => $write,
			'mayRename' => $write,
			'mayDelete' => $level >= Acl::LEVEL_DELETE || ($isEntityAcl && $write),
			'mayModifyContent' => $write,
			'mayShare' => $level >= Acl::LEVEL_MANAGE && !$isEntityAcl,
		];
	}

	/**
	 * Whether the ACL is the one of another entity, like the address book of a contact folder
	 */
	public function isEntityAcl(): bool
	{
		if (!isset($this->aclId)) {
			return false;
		}
		if (!isset(self::$entityAcls[$this->aclId])) {
			$typeId = go()->getDbConnection()->selectSingleValue('entityTypeId')
				->from('core_acl')->where('id', '=', $this->aclId)->single();
			self::$entityAcls[$this->aclId] = $typeId && (int) $typeId !== static::entityType()->getId();
		}
		return self::$entityAcls[$this->aclId];
	}

	/**
	 * Whether the current user may add nodes to this folder, or at the top level when $parentId is null
	 */
	public static function mayAddChildrenTo(?string $parentId): bool
	{
		if ($parentId === null) {
			return go()->getAuthState() && go()->getAuthState()->isAdmin();
		}
		$parent = static::findById($parentId, ['id', 'type', 'aclId']);
		return $parent && $parent->isDirectory() && $parent->getMyRights()['mayAddChildren'];
	}

	/**
	 * A new node has the rights of the folder it is created in
	 */
	protected function internalGetPermissionLevel(): int
	{
		if ($this->isNew() && !isset($this->aclId)) {
			if (go()->getAuthState() && go()->getAuthState()->isAdmin()) {
				return Acl::LEVEL_MANAGE;
			}
			if ($this->parentId === null) {
				return 0;
			}
			$parent = static::findById($this->parentId, ['id', 'aclId']);
			return $parent ? $parent->getPermissionLevel() : 0;
		}

		return parent::internalGetPermissionLevel();
	}

	/**
	 * Whether the node or one of its descendants has the given ID
	 */
	public function isAncestorOf(string $nodeId): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('nodeId')
			->from('files_node_tree')
			->where(['ancestorId' => $this->id, 'nodeId' => $nodeId])
			->single();
	}

	/**
	 * Whether the folder has nodes in it
	 */
	public function hasChildren(): bool
	{
		return $this->isDirectory() && (bool) go()->getDbConnection()->selectSingleValue('id')
			->from('files_node')->where('parentId', '=', $this->id)->single();
	}

	/**
	 * Which of the folders have folders in them that the current user may read, with one query for all of them
	 *
	 * @param array<int|string> $ids The IDs of folders
	 * @return string[]
	 */
	public static function findWithSubfolders(array $ids): array
	{
		if (!$ids) {
			return [];
		}
		$query = go()->getDbConnection()->selectSingleValue('DISTINCT sub.parentId')->from('files_node', 'sub')
			->where('sub.type', '=', self::TYPE_DIRECTORY)
			->andWhere('sub.parentId', 'IN', array_map('intval', $ids));
		if (($readable = self::readableAclsSql()) !== null) {
			// what's in a folder that the user can't read is at the top level for the user
			$query->andWhere("sub.aclId IN ($readable)")->andWhere('NOT ' . self::hiddenParentSql('sub'));
		}
		return array_map('strval', $query->all());
	}

	/**
	 * The lock of the file, or null when it isn't locked or the lock expired
	 */
	public function activeLock(): ?FileLock
	{
		return self::lockOf($this->lockId, $this->lockedBy, $this->lockExpiresAt);
	}

	private static function lockOf(?string $lockId, null|int|string $lockedBy, ?\DateTimeInterface $expiresAt): ?FileLock
	{
		if ($lockedBy === null || ($expiresAt !== null && $expiresAt <= new DateTime())) {
			return null;
		}
		return new FileLock((string) $lockId, (int) $lockedBy, $expiresAt === null ? null : new DateTime($expiresAt->format(DATE_ATOM)));
	}

	/**
	 * The lock as it was before the changes of this save
	 */
	private function oldLock(): ?FileLock
	{
		return self::lockOf($this->getOldValue('lockId'), $this->getOldValue('lockedBy'), $this->getOldValue('lockExpiresAt'));
	}

	/**
	 * Whether another user holds the lock, so the current user may not change the file without the lock ID
	 *
	 * @param string|null $lockId The lock ID the current user presents
	 */
	public function isLockedFor(?string $lockId = null): bool
	{
		return self::blocks($this->activeLock(), $lockId);
	}

	private static function blocks(?FileLock $lock, ?string $lockId): bool
	{
		return $lock !== null && $lock->userId !== (int) go()->getUserId() && ($lockId === null || $lockId === '' || !hash_equals($lock->id, $lockId));
	}

	/**
	 * Present a lock ID for the next save, like an editor that shares the lock of another user
	 */
	public function useLock(?string $lockId): static
	{
		$this->presentedLockId = $lockId;
		return $this;
	}

	/**
	 * The user who holds the lock, null when the file isn't locked
	 */
	public function getLockedBy(): ?string
	{
		$userId = $this->activeLock()?->userId;
		return $userId === null ? null : (string) $userId;
	}

	/**
	 * Lock or unlock the file as the current user: the user's own lock, which stays until it's unlocked. Only the user who
	 * locked it, or an admin, may unlock it. Both need permission to modify the content.
	 */
	public function setLockedBy(null|int|string $userId): void
	{
		$userId = $userId === null ? null : (int) $userId;
		$this->lockedByClient = true;
		$this->lockedBy = $userId;
		if ($userId === null) {
			$this->lockId = null;
			$this->lockExpiresAt = null;
		} else if ($userId === (int) go()->getUserId()) {
			$this->lockId = FileLock::newUserLockId($userId);
			$this->lockExpiresAt = null;
		}
	}

	/**
	 * When the lock of an editor expires, null for a lock that a user set or when the file isn't locked
	 */
	public function getLockExpiresAt(): ?DateTime
	{
		return $this->activeLock()?->expiresAt;
	}

	/**
	 * Lock the file for an editor, or refresh the lock of the editor, for {@see FileLock::LENGTH} seconds
	 *
	 * Everyone who edits the document together shares the lock: whoever presents its ID holds it. A lock that the current
	 * user set stays without expiry time and gets the lock ID. The user must be able to read the file; the editor checks
	 * whether the user may edit.
	 *
	 * @param string $lockId The ID of the lock of the editor
	 * @param string|null $oldLockId A lock with this ID is replaced, like the WOPI "UnlockAndRelock"
	 * @param int|null $userId The user who uses the lock, the current user by default
	 * @throws FileLocked When the file has a lock with another ID
	 * @throws SaveException
	 */
	public function lock(string $lockId, ?string $oldLockId = null, ?int $userId = null): void
	{
		if ($this->isDirectory() || $lockId === '' || strlen($lockId) > 192) {
			throw new \InvalidArgumentException("Invalid lock ID");
		}
		$userId ??= (int) go()->getUserId();
		if (!$userId) {
			throw new \LogicException("A lock needs a user");
		}

		// with the row locked, so two editors that lock at the same time don't both get the lock
		$db = go()->getDbConnection();
		$db->beginTransaction();
		try {
			$this->loadLock();
			$this->lockLoaded($lockId, $oldLockId, $userId);
			$db->commit();
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * The lock and content as they are in the database now, not as they were when the node was loaded. The row stays
	 * locked until the transaction ends.
	 *
	 * @return string|null The blob ID of the content
	 */
	private function loadLock(): ?string
	{
		$current = go()->getDbConnection()->select('blobId, lockId, lockedBy, lockExpiresAt')->from('files_node')
			->where('id', '=', $this->id)->forUpdate()->single();
		$this->lockId = $current['lockId'];
		$this->lockedBy = $current['lockedBy'] === null ? null : (int) $current['lockedBy'];
		$this->lockExpiresAt = $current['lockExpiresAt'] === null ? null : new DateTime($current['lockExpiresAt'], new \DateTimeZone('UTC'));
		return $current['blobId'];
	}

	/** The part of {@see lock()} that needs the lock as it is now */
	private function lockLoaded(string $lockId, ?string $oldLockId, int $userId): void
	{
		$lock = $this->activeLock();
		$isOwnUserLock = $lock && $lock->isUserLock() && $lock->userId === (int) go()->getUserId();
		if ($lock && $lock->id !== $lockId && $lock->id !== $oldLockId && !$isOwnUserLock) {
			throw new FileLocked($this->name);
		}

		$this->lockId = $lockId;
		if (!$lock || !$lock->isUserLock()) {
			// the lock that a user set stays theirs and without expiry time
			$this->lockedBy = $userId;
			$this->lockExpiresAt = new DateTime('+' . FileLock::LENGTH . ' seconds');
		}
		$this->useLock($lockId);
		if (!$this->save()) {
			throw new SaveException($this);
		}
	}

	/**
	 * Remove the lock of an editor. A lock that a user set stays, without the lock ID of the editor. Nothing happens when
	 * the file isn't locked.
	 *
	 * @throws FileLocked When the file has a lock with another ID
	 * @throws SaveException
	 */
	public function unlock(string $lockId): void
	{
		$lock = $this->activeLock();
		if (!$lock) {
			return;
		}
		if ($lock->id !== $lockId) {
			throw new FileLocked($this->name);
		}

		if ($lock->isUserLock()) {
			$this->lockId = FileLock::newUserLockId($lock->userId);
		} else {
			$this->lockId = null;
			$this->lockedBy = null;
			$this->lockExpiresAt = null;
		}
		$this->useLock($lockId);
		if (!$this->save()) {
			throw new SaveException($this);
		}
	}

	private function validateLock(): void
	{
		if ($this->isNew()) {
			return;
		}

		$oldLock = $this->oldLock();
		if ($this->isModified(self::LOCKED_PROPERTIES) && self::blocks($oldLock, $this->presentedLockId)) {
			$this->setValidationError('lockedBy', \go\core\validate\ErrorCode::FORBIDDEN, go()->t("The file {name} is locked by another user", "community", "files"));
			return;
		}

		if (!$this->lockedByClient || !$this->isModified(['lockedBy'])) {
			return;
		}

		if ($this->isDirectory() || !$this->getMyRights()['mayModifyContent']) {
			$this->setValidationError('lockedBy', \go\core\validate\ErrorCode::FORBIDDEN, go()->t("Permission denied"));
			return;
		}

		$me = (int) go()->getUserId();
		if ($this->lockedBy !== null && $this->lockedBy !== $me) {
			$this->setValidationError('lockedBy', \go\core\validate\ErrorCode::INVALID_INPUT, 'A user can only lock a file for themselves');
		} else if ($oldLock && $oldLock->userId !== $me && !go()->getAuthState()->isAdmin()) {
			// locking over or unlocking the lock of another user
			$this->setValidationError('lockedBy', \go\core\validate\ErrorCode::FORBIDDEN, go()->t("The file {name} is locked by another user", "community", "files"));
		}
	}

	/**
	 * The disk space that a user uses, in bytes: the files and their versions in the folders that count for the user's
	 * quota. Content that's stored once counts for every user who has it, so the quota stays predictable.
	 */
	public static function usage(int $userId): int
	{
		$files = go()->getDbConnection()->selectSingleValue('COALESCE(SUM(size), 0)')->from('files_node')
			->where('quotaUserId', '=', $userId)->andWhere('type', '=', self::TYPE_FILE)->single();
		$versions = go()->getDbConnection()->selectSingleValue('COALESCE(SUM(v.size), 0)')->from('files_version', 'v')
			->join('files_node', 'n', 'n.id = v.nodeId')
			->where('n.quotaUserId', '=', $userId)->single();
		return (int) $files + (int) $versions;
	}

	/**
	 * Whether there's room for more bytes: in the quota of the user, and in the storage of the installation when the
	 * config sets a quota for it
	 *
	 * @param int|null $userId The user whose quota counts, null for none
	 * @param bool $onDisk False for bytes that are on disk already, like those of a move, which only count for the user
	 */
	public static function hasRoomFor(?int $userId, int $bytes, bool $onDisk = true): bool
	{
		if ($bytes <= 0) {
			return true;
		}
		if ($onDisk && (int) (go()->getConfig()['quota'] ?? 0) > 0 && go()->getStorageFreeSpace() < $bytes) {
			return false;
		}
		if ($userId === null) {
			return true;
		}
		$diskQuota = go()->getDbConnection()->selectSingleValue('disk_quota')->from('core_user')
			->where('id', '=', $userId)->single();
		// disk_quota is in MB, as in the old module
		return empty($diskQuota) || static::usage($userId) + $bytes <= $diskQuota * 1024 * 1024;
	}

	/**
	 * The bytes that this save adds to the usage of the quota user
	 */
	private function addedBytes(): int
	{
		if (!$this->isNew() && $this->isModified(['quotaUserId'])) {
			// the node and everything in it now counts for another user
			$files = (new Query())->selectSingleValue('COALESCE(SUM(n.size), 0)')->from('files_node', 'n')
				->join('files_node_tree', 't', 't.nodeId = n.id')
				->where('t.ancestorId', '=', $this->id)->andWhere('n.type', '=', self::TYPE_FILE)->single();
			$versions = (new Query())->selectSingleValue('COALESCE(SUM(v.size), 0)')->from('files_version', 'v')
				->join('files_node_tree', 't', 't.nodeId = v.nodeId')
				->where('t.ancestorId', '=', $this->id)->single();
			return (int) $files + (int) $versions;
		}

		if ($this->isDirectory() || (!$this->isNew() && !$this->isModified(['blobId']))) {
			return 0;
		}
		if ($this->isNew()) {
			return $this->size;
		}
		// the old content stays as a version, unless no versions are kept
		return static::maxVersions() === 0 ? $this->size - (int) $this->getOldValue('size') : $this->size;
	}

	/**
	 * Checked in the save before the old content becomes a version, which usage() would count already
	 */
	private function checkQuota(): bool
	{
		$isMove = !$this->isNew() && $this->isModified(['quotaUserId']);
		if (!static::hasRoomFor($this->quotaUserId, $this->addedBytes(), !$isMove)) {
			$this->setValidationError(self::QUOTA_ERROR, \go\core\validate\ErrorCode::FORBIDDEN, (new QuotaExceeded())->getMessage());
			return false;
		}
		return true;
	}

	/**
	 * No protected folder in the subtree, and delete permission on every ACL in it
	 */
	public function subtreeMayBeDeleted(): bool
	{
		$subtree = (new Query())->from('files_node', 'n')
			->join('files_node_tree', 't', 't.nodeId = n.id AND t.depth > 0')
			->where('t.ancestorId', '=', $this->id);

		$protected = (clone $subtree)->selectSingleValue('n.id')
			->andWhere('(n.role IS NOT NULL OR n.entityTypeId IS NOT NULL)')
			->single();
		if ($protected) {
			return false;
		}

		$aclIds = (clone $subtree)->selectSingleValue('DISTINCT n.aclId')->all();
		foreach ($aclIds as $aclId) {
			if ((int) $aclId === (int) $this->findAclId()) {
				continue;
			}
			$other = static::find(['id', 'aclId', 'type'])->where('aclId', '=', $aclId)->single();
			if (!$other || !$other->getMyRights()['mayDelete']) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The ID of the trash folder, null when it doesn't exist yet
	 */
	public static function findTrashId(): ?string
	{
		if (self::$trashId === null) {
			$id = go()->getDbConnection()->selectSingleValue('id')->from('files_node')
				->where('role', '=', self::ROLE_TRASH)->andWhere('parentId', 'IS', null)->single();
			self::$trashId = $id ? (string) $id : null;
		}
		return self::$trashId;
	}

	/**
	 * The trash folder, created when it doesn't exist. Everyone may read it, but a node in it keeps the ACL of the folder it
	 * was deleted from, so only those who had access there find it.
	 *
	 * @throws SaveException
	 */
	public static function trash(): self
	{
		$id = static::findTrashId();
		if ($id !== null) {
			return static::findById($id);
		}
		$trash = new self();
		$trash->setValues(['@type' => self::TYPE_DIRECTORY, 'name' => self::ROLE_TRASH]);
		$trash->setRoleInternal(self::ROLE_TRASH);
		$trash->setAcl([\go\core\model\Group::ID_EVERYONE => Acl::LEVEL_READ]);
		if (!$trash->save()) {
			throw new SaveException($trash);
		}
		self::$trashId = $trash->id;
		return $trash;
	}

	/**
	 * Whether the node is in the trash, also when it's in a folder there
	 */
	public function isInTrash(): bool
	{
		$trashId = static::findTrashId();
		return $trashId !== null && !$this->isNew() && $this->id !== $trashId && $this->isDescendantOf($trashId);
	}

	private function isDescendantOf(string $ancestorId): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('nodeId')->from('files_node_tree')
			->where('ancestorId', '=', $ancestorId)->andWhere('nodeId', '=', $this->id)->andWhere('depth', '>', 0)->single();
	}

	/**
	 * Whether the current user may move the node to the trash: as deleting it, with everything in it
	 */
	public function mayMoveToTrash(?string $lockId = null): bool
	{
		if ($this->isProtected() || $this->isInTrash() || !$this->getMyRights()['mayDelete']) {
			return false;
		}
		if ($this->isDirectory() && !$this->subtreeMayBeDeleted()) {
			return false;
		}
		return !$this->isLockedInside($lockId);
	}

	/**
	 * Whether a file, or a file in the folder, is locked by another user. The lock ID opens the lock of the file itself.
	 */
	private function isLockedInside(?string $lockId): bool
	{
		if (!$this->isDirectory()) {
			return $this->isLockedFor($lockId);
		}
		return !go()->getAuthState()?->isAdmin() && static::findLockedIn([(int) $this->id]) !== null;
	}

	/**
	 * Move the node to the trash. It keeps its ACL, so only those who had access where it was find it, and it still counts
	 * for the same quota. A node with the same name in the trash gets a number.
	 *
	 * @param string|null $lockId The ID of the lock of the file, like an editor that shares the lock of another user
	 * @throws Forbidden
	 * @throws SaveException
	 */
	public function moveToTrash(?string $lockId = null): void
	{
		if (!$this->mayMoveToTrash($lockId)) {
			throw new Forbidden();
		}
		$this->moveToTrashInternal($lockId);
	}

	/**
	 * Move the node to the trash without checking the permissions of the current user, for the server itself. A locked
	 * file still needs the ID of its lock.
	 *
	 * @internal
	 * @throws Forbidden
	 * @throws SaveException
	 */
	public function moveToTrashInternal(?string $lockId = null): void
	{
		if ($this->isProtected() || $this->isInTrash() || $this->isLockedInside($lockId)) {
			throw new Forbidden();
		}
		$this->parentId = static::trash()->id;
		$this->useLock($lockId);
		if (!$this->save()) {
			throw new SaveException($this);
		}
	}

	/**
	 * Where a node in the trash came from, null when it isn't in the trash itself
	 *
	 * @return array{originalParentId: ?string, originalName: string, originalPath: array<array{id: string, name: string}>, deletedBy: ?string, deletedAt: string}|null
	 */
	public function findTrashRecord(): ?array
	{
		$row = go()->getDbConnection()->select('originalParentId, originalName, originalPath, deletedBy, deletedAt')
			->from('files_trash')->where('nodeId', '=', $this->id)->single();
		if (!$row) {
			return null;
		}
		$row['originalPath'] = json_decode((string) $row['originalPath'], true) ?: [];
		return $row;
	}

	/**
	 * GroupOffice extension: where a node in the trash was deleted from, by whom and when. Only for a node in the trash
	 * itself, so not for what's in a folder there.
	 *
	 * The path has the folders from the top down, as far as the user may read them, starting at the home folder of the
	 * user when it's in there. "role" is "home" for that one. A folder that's gone is in it with the name it had, when the
	 * user may read the folder that it was in: restoring creates it there again.
	 *
	 * @return array{path: array<array{name: string, role: ?string}>, deletedBy: ?string, deletedAt: string}|null
	 */
	public function getTrashedFrom(): ?array
	{
		if ($this->parentId === null || (string) $this->parentId !== static::findTrashId() || ($record = $this->findTrashRecord()) === null) {
			return null;
		}
		$path = $gone = [];
		foreach (array_reverse($record['originalPath']) as $folder) {
			$existing = static::findById($folder['id']);
			if (!$existing) {
				$gone[] = ['name' => $folder['name'], 'role' => null];
				continue;
			}
			if (!$existing->getMyRights()['mayRead']) {
				$gone = [];
				break;
			}
			$role = $existing->roleFor((int) go()->getUserId());
			array_push($path, ...$gone, ...[['name' => $existing->name, 'role' => $role]]);
			$gone = [];
			if ($role === self::ROLE_HOME) {
				break;
			}
		}
		if (go()->getAuthState()?->isAdmin()) {
			array_push($path, ...$gone);
		}
		$path = array_reverse($path);
		return [
			'path' => $path,
			'deletedBy' => $record['deletedBy'] === null ? null : (string) $record['deletedBy'],
			'deletedAt' => (new DateTime($record['deletedAt'], new \DateTimeZone('UTC')))->format(DateTime::FORMAT_API)
		];
	}

	/**
	 * Move a node from the trash back to the folder it came from, with its old name. Missing folders on the way are
	 * created again; they inherit the ACL of their parent, so a folder that had its own ACL doesn't get it back.
	 *
	 * The user needs permission to add to the folder it goes back to, or to the nearest folder that's still there.
	 *
	 * @param bool $rename Add a number to the name when that folder has a node with the name already
	 * @throws Forbidden
	 * @throws FileExists When that folder has a node with the name already
	 * @throws SaveException
	 */
	public function restore(bool $rename = false): void
	{
		$record = $this->findTrashRecord();
		if ($record === null) {
			throw new Forbidden("Only a node in the trash itself can be restored");
		}

		// the deepest folder of the old path that's still there, outside the trash
		$missing = [];
		$targetId = null;
		foreach (array_reverse($record['originalPath']) as $folder) {
			$existing = static::findById($folder['id'], ['id', 'type']);
			if ($existing && $existing->isDirectory() && !$existing->isInTrash() && $existing->id !== static::findTrashId()) {
				$targetId = $existing->id;
				break;
			}
			array_unshift($missing, $folder['name']);
		}

		if (!static::mayAddChildrenTo($targetId)) {
			throw new Forbidden();
		}

		$db = go()->getDbConnection();
		$db->beginTransaction();
		try {
			foreach ($missing as $name) {
				$targetId = $this->ensureFolderIn($targetId, $name);
			}
			$this->parentId = $targetId;
			$this->name = $record['originalName'];
			if ($rename) {
				$this->name = $this->uniqueName($this->name);
			} else if ($this->findSibling($this->name) !== null) {
				throw new FileExists($this->name);
			}
			if (!$this->save()) {
				throw new SaveException($this);
			}
			$db->commit();
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * Copy the node to a folder. A folder is copied with what's in it that the current user may read.
	 *
	 * The copies have the ACL and count for the quota of the folder they go to, also when a folder in it had its own ACL.
	 * They have no versions, lock, share links or links. A file has the same content, which is stored once.
	 *
	 * The caller checks that the user may read the node and may add to the folder.
	 *
	 * @param string|null $parentId The folder, or null for the top level
	 * @param string|null $name The name of the copy, the same name by default
	 * @param bool $rename Add a number to the name when the folder has a node with the name already
	 * @throws FileExists When the folder has a node with the name already
	 * @throws QuotaExceeded
	 * @throws SaveException
	 * @throws \InvalidArgumentException When a folder would be copied into itself
	 */
	public function copyTo(?string $parentId, ?string $name = null, bool $rename = false): static
	{
		if ($this->isDirectory() && $parentId !== null && ($parentId === $this->id || $this->isAncestorOf($parentId))) {
			throw new \InvalidArgumentException(go()->t("A folder can't be copied into itself", "community", "files"));
		}

		// before anything is made, as the copy can be in the same folder
		$children = $this->isDirectory() ? $this->readableTree() : [];

		$parent = $parentId === null ? null : static::findById($parentId);
		$bytes = $this->size + self::treeSize($children);
		if (!static::hasRoomFor($parent?->quotaUserId, $bytes)) {
			throw new QuotaExceeded();
		}

		$db = go()->getDbConnection();
		$db->beginTransaction();
		try {
			$copy = $this->newCopyIn($parentId);
			$copy->name = $name ?? $this->name;
			if ($rename) {
				$copy->name = $copy->uniqueName($copy->name);
			} else if ($copy->findSibling($copy->name) !== null) {
				throw new FileExists($copy->name);
			}
			if (!$copy->save()) {
				throw new SaveException($copy);
			}
			self::copyTree($children, $copy->id);
			$db->commit();
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
		return $copy;
	}

	/**
	 * A new node like this one in a folder, not saved
	 */
	private function newCopyIn(?string $parentId): static
	{
		$copy = new static();
		$copy->setValues([
			'@type' => $this->type,
			'parentId' => $parentId,
			'name' => $this->name,
			'comment' => $this->comment
		]);
		if (!$this->isDirectory()) {
			$copy->blobId = $this->blobId;
			$copy->mediaType = $this->mediaType;
			// the content is as old as it was
			$copy->modified = $this->modified;
		}
		// a value that must be unique stays with the original
		$fields = array_filter(static::getCustomFieldModels(), fn($field) => !$field->getUnique());
		if ($fields) {
			$copy->setCustomFields(array_intersect_key($this->getCustomFields(false)->toArray(), $fields));
		}
		return $copy;
	}

	/**
	 * What's in the folder that the current user may read
	 *
	 * @return array<array{node: static, children: array}>
	 */
	private function readableTree(): array
	{
		$tree = [];
		$query = static::applyAclToQuery(static::find()->where('node.parentId', '=', $this->id));
		foreach ($query->all() as $node) {
			$tree[] = ['node' => $node, 'children' => $node->isDirectory() ? $node->readableTree() : []];
		}
		return $tree;
	}

	private static function treeSize(array $tree): int
	{
		return array_sum(array_map(fn($item) => $item['node']->size + self::treeSize($item['children']), $tree));
	}

	private static function copyTree(array $tree, string $parentId): void
	{
		foreach ($tree as ['node' => $node, 'children' => $children]) {
			$copy = $node->newCopyIn($parentId);
			if (!$copy->save()) {
				throw new SaveException($copy);
			}
			self::copyTree($children, $copy->id);
		}
	}

	private function ensureFolderIn(?string $parentId, string $name): string
	{
		$id = go()->getDbConnection()->selectSingleValue('id')->from('files_node')
			->where('parentId', $parentId === null ? 'IS' : '=', $parentId)
			->andWhere('name', '=', $name)->andWhere('type', '=', self::TYPE_DIRECTORY)->single();
		if ($id) {
			return (string) $id;
		}
		$folder = new self();
		$folder->setValues(['@type' => self::TYPE_DIRECTORY, 'name' => $name, 'parentId' => $parentId]);
		if (!$folder->save()) {
			throw new SaveException($folder);
		}
		return $folder->id;
	}

	/**
	 * The name, or the name with a number like "report (1).pdf" when the folder has a node with that name, as
	 * {@see \go\core\fs\File::appendNumberToNameIfExists()} does on disk
	 */
	public function uniqueName(string $name): string
	{
		$dot = $this->isDirectory() ? false : strrpos($name, '.');
		$base = $dot === false || $dot === 0 ? $name : substr($name, 0, $dot);
		$extension = $dot === false || $dot === 0 ? '' : substr($name, $dot);
		$unique = $name;
		for ($x = 1; $this->findSibling($unique) !== null; $x++) {
			$suffix = ' (' . $x . ')' . $extension;
			// shorter, so it still fits, without cutting a character in half
			$unique = mb_strcut($base, 0, max(0, self::MAX_NAME_BYTES - strlen($suffix)), 'UTF-8') . $suffix;
		}
		return $unique;
	}

	private function isMovedIntoTrash(): bool
	{
		return !$this->isNew() && $this->isModified(['parentId']) && $this->parentId !== null && (string) $this->parentId === static::findTrashId();
	}

	private function isMovedOutOfTrash(): bool
	{
		return !$this->isNew() && $this->isModified(['parentId']) && (string) $this->getOldValue('parentId') === static::findTrashId();
	}

	/**
	 * Remember where the node came from and give it a name that's free in the trash
	 */
	private function prepareTrashRecord(): void
	{
		$oldParentId = $this->getOldValue('parentId');
		$path = $oldParentId === null ? [] : go()->getDbConnection()->select('n.id, n.name')->from('files_node_tree', 't')
			->join('files_node', 'n', 'n.id = t.ancestorId')
			->where('t.nodeId', '=', $oldParentId)->orderBy(['t.depth' => 'DESC'])->all();
		$this->trashRecord = [
			'nodeId' => $this->id,
			'originalParentId' => $oldParentId,
			'originalName' => $this->isModified(['name']) ? $this->getOldValue('name') : $this->name,
			'originalPath' => json_encode(array_map(fn($f) => ['id' => (string) $f['id'], 'name' => $f['name']], $path)),
			'deletedBy' => go()->getUserId() ?: null,
			'deletedAt' => new DateTime(),
		];
		$this->name = $this->uniqueName($this->trashRecord['originalName']);
	}

	protected function internalValidate()
	{
		if ($this->shareWithError !== null) {
			$this->setValidationError('shareWith', \go\core\validate\ErrorCode::INVALID_INPUT, $this->shareWithError);
		}
		if ($this->shareWithSet && $this->aclSetDirectly) {
			$this->setValidationError('shareWith', \go\core\validate\ErrorCode::INVALID_INPUT, go()->t("Set acl or shareWith, not both", "community", "files"));
		}
		if ($this->isAclModified() && $this->hasOwnAcl && $this->isEntityAcl() && !$this->aclIdSetInternally) {
			// it's the ACL of the entity, like the address book of a contact
			$this->setValidationError('acl', \go\core\validate\ErrorCode::FORBIDDEN, go()->t("The permissions of this folder are changed at its item", "community", "files"));
		}
		$this->validateName();
		$this->validateLock();
		if ($this->notify && $this->isModified(['notify']) && (!$this->isDirectory() || $this->role === self::ROLE_TRASH || $this->isInTrash())) {
			// the trash can be read by everyone, and has what everyone deleted
			$this->setValidationError('notify', \go\core\validate\ErrorCode::FORBIDDEN, 'Only folders outside the trash notify');
		}
		if ($this->isFavorite && $this->isModified(['isFavorite']) && (!$this->isDirectory() || $this->role === self::ROLE_TRASH || $this->isInTrash())) {
			$this->setValidationError('isFavorite', \go\core\validate\ErrorCode::FORBIDDEN, 'Only folders outside the trash can be favorites');
		}

		if (!in_array($this->type, [self::TYPE_DIRECTORY, self::TYPE_FILE], true)) {
			$this->setValidationError('@type', \go\core\validate\ErrorCode::INVALID_INPUT, 'Unsupported type');
		}

		if ($this->isDirectory()) {
			if ($this->blobId !== null) {
				$this->setValidationError('blobId', \go\core\validate\ErrorCode::INVALID_INPUT, 'A directory has no content');
			}
		} else if ($this->blobId === null) {
			$this->setValidationError('blobId', \go\core\validate\ErrorCode::REQUIRED, 'A file needs content');
		}

		if ($this->isModified(['parentId']) && $this->parentId !== null) {
			$parent = static::findById($this->parentId, ['id', 'type']);
			if (!$parent || !$parent->isDirectory()) {
				$this->setValidationError('parentId', \go\core\validate\ErrorCode::INVALID_INPUT, 'The parent must be a directory');
			} else if (!$this->isNew() && $this->isAncestorOf($this->parentId)) {
				$this->setValidationError('parentId', \go\core\validate\ErrorCode::INVALID_INPUT, go()->t("A folder can't move into itself", "community", "files"));
			}
		}

		if ($this->isModified(['parentId']) && $this->parentId !== null && ($this->isNew() || (string) $this->parentId !== static::findTrashId())) {
			$parent = static::findById($this->parentId, ['id']);
			if ($parent && ($parent->id === static::findTrashId() || $parent->isInTrash())) {
				$this->setValidationError('parentId', \go\core\validate\ErrorCode::INVALID_INPUT, 'Nodes only go to the trash by moving them there');
			}
		}


		if (!$this->isDirectory() && $this->isModified(['mediaType']) && $this->mediaType !== null) {
			$type = static::normalizeMediaType($this->mediaType);
			if ($type === null) {
				$this->setValidationError('mediaType', \go\core\validate\ErrorCode::INVALID_INPUT, 'Invalid media type');
			} else {
				$this->mediaType = $type;
			}
		}

		if ($this->hasOwnAcl && !$this->isDirectory()) {
			$this->setValidationError('hasOwnAcl', \go\core\validate\ErrorCode::INVALID_INPUT, 'Only a folder can have its own ACL');
		}

		parent::internalValidate();
	}

	/**
	 * The ID of the node in the same folder with this name, other than this one. Names are compared byte for byte.
	 */
	/**
	 * The parent has a node with the name: rename this one, replace that one or fail, see {@see setOnExists()}. The
	 * checks of a replace are in the order of JMAP FileNode.
	 */
	private function validateExisting(string $existingId): void
	{
		$onExists = $this->onExists ?? self::$requestOnExists;
		if ($onExists === self::ON_EXISTS_RENAME) {
			$this->name = $this->uniqueName($this->name);
			return;
		}

		$existing = static::findById($existingId);
		if (!$existing || !$existing->getMyRights()['mayRead']) {
			// doesn't tell that the name is taken, nor by what
			$this->existsError('forbidden', go()->t("Permission denied"));
			return;
		}
		if ($onExists !== self::ON_EXISTS_REPLACE || in_array($existingId, self::$movedInRequest, true)) {
			$this->existsError('alreadyExists', go()->t("A node with this name already exists", "community", "files"), $existingId);
			return;
		}
		if (!$this->isNew() && $existing->isAncestorOf($this->id)) {
			$this->setValidationError('parentId', \go\core\validate\ErrorCode::INVALID_INPUT, go()->t("A node can't replace a folder that it is in", "community", "files"));
			return;
		}
		$protected = go()->getDbConnection()->selectSingleValue('n.id')->from('files_node', 'n')
			->join('files_node_tree', 't', 't.nodeId = n.id')->where('t.ancestorId', '=', $existingId)
			->andWhere((new Criteria())->where('n.role', 'IS NOT', null)->orWhere('n.entityTypeId', 'IS NOT', null))->single();
		if ($protected || !$existing->getMyRights()['mayDelete']) {
			$this->existsError('forbidden', go()->t("Permission denied"));
			return;
		}
		if ($existing->hasChildren()) {
			if (!($this->replaceRemovesChildren ?? self::$requestRemoveChildren)) {
				$this->existsError('nodeHasChildren', go()->t("The folder isn't empty", "community", "files"));
				return;
			}
			if (!$existing->subtreeMayBeDeleted()) {
				$this->existsError('forbidden', go()->t("Permission denied"));
				return;
			}
		}
		$locked = go()->getAuthState()?->isAdmin() ? null : static::findLockedIn([(int) $existingId]);
		if ($locked !== null) {
			$this->existsError('forbidden', (new FileLocked($locked))->getMessage());
			return;
		}
		$this->replaceId = $existingId;
	}

	private function existsError(string $setError, string $description, ?string $existingId = null): void
	{
		$data = ['setError' => $setError];
		if ($existingId !== null) {
			$data['existingId'] = $existingId;
		}
		$this->setValidationError(self::EXISTS_ERROR, \go\core\validate\ErrorCode::UNIQUE, $description, $data);
	}

	/**
	 * Destroy the sibling that this node replaces, with what's in it, before the node takes its name
	 */
	private function destroyReplaced(): void
	{
		$ids = go()->getDbConnection()->selectSingleValue('nodeId')->from('files_node_tree')
			->where('ancestorId', '=', $this->replaceId)->all();
		if (!static::delete(['id' => $this->replaceId])) {
			throw new SaveException($this);
		}
		// reported once the node is saved
		$this->replacedIds = array_map('strval', $ids);
		$this->replaceId = null;
	}

	/**
	 * The ID of the node in a folder, or at the top level, with this name
	 */
	public static function findIdByName(?string $parentId, string $name): ?string
	{
		$id = go()->getDbConnection()->selectSingleValue('id')->from('files_node')
			->where('name', '=', $name)->andWhere('parentId', $parentId === null ? 'IS' : '=', $parentId)->single();
		return $id ? (string) $id : null;
	}

	public function findSibling(string $name): ?string
	{
		$query = go()->getDbConnection()->selectSingleValue('id')->from('files_node')
			->where('name', '=', $name)
			->andWhere('parentId', $this->parentId === null ? 'IS' : '=', $this->parentId);
		if (!$this->isNew()) {
			$query->andWhere('id', '!=', $this->id);
		}
		$id = $query->single();
		return $id ? (string) $id : null;
	}

	/**
	 * Whether a name is valid: not empty, not "." or "..", NFC normalised, no forbidden characters or control characters,
	 * and at most {@see MAX_NAME_BYTES} bytes
	 */
	public static function isValidName(string $name): bool
	{
		return FileSystemObject::isValidName($name)
			&& strlen($name) <= self::MAX_NAME_BYTES
			&& strpbrk($name, self::FORBIDDEN_NAME_CHARS) === false
			&& !preg_match('/[\x00-\x1f\x7f]/', $name)
			&& Normalizer::isNormalized($name, Normalizer::FORM_C);
	}

	private function validateName(): void
	{
		if ($this->isModified(['name']) && !static::isValidName($this->name)) {
			$this->setValidationError('name', \go\core\validate\ErrorCode::INVALID_INPUT, go()->t("This name can't be used for a file or folder", "community", "files"));
		}
	}

	protected function internalSave(): bool
	{
		$now = new DateTime();
		$this->created ??= $now;
		$this->modified ??= $now;
		$this->accessed ??= $now;
		if ($this->isNew() || $this->isModified(['name', 'parentId', 'blobId', 'mediaType', 'aclId', 'hasOwnAcl', 'comment', 'expiresAt', 'customFields'])) {
			$this->changed = $now;
		}

		$this->oldAclId = $this->isNew() ? null : $this->getOldValue('aclId');

		$intoTrash = $this->isMovedIntoTrash();
		$outOfTrash = $this->isMovedOutOfTrash();
		if ($intoTrash) {
			$this->prepareTrashRecord();
		}

		$oldQuotaUserId = $this->isNew() ? null : $this->getOldValue('quotaUserId');
		// in the trash, a node keeps its ACL and still counts for the same quota
		if (!$intoTrash && $this->parentId !== null && ($this->isNew() || $this->isModified(['parentId'])) && !$this->isModified(['quotaUserId'])) {
			// the files in a home folder count for the quota of its owner, also in its subfolders
			$parentQuotaUserId = go()->getDbConnection()->selectSingleValue('quotaUserId')->from('files_node')
				->where('id', '=', $this->parentId)->single();
			$this->quotaUserId = $parentQuotaUserId === null ? null : (int) $parentQuotaUserId;
		}

		if (!$this->hasOwnAcl) {
			// files and inheriting folders have the ACL of their parent
			if (!$intoTrash && ($this->isNew() || $this->isModified(['parentId', 'hasOwnAcl']))) {
				$this->inheritAcl();
			}
		} else if (!$this->isNew() && $this->isModified(['hasOwnAcl']) && !$this->aclIdSetInternally) {
			// a copy of the ACL it had, so nobody loses or gains access
			$this->aclId = null;
		}

		$isNewOrMoved = $this->isNew() || $this->isModified(['parentId']);
		$oldParentId = $this->isNew() ? null : $this->getOldValue('parentId');
		$wasSearchable = $this->isNew() ? null : $this->isSearchableIn($oldParentId);
		$oldName = $this->isNew() ? null : $this->getOldValue('name');
		$renamed = !$this->isNew() && $this->isModified(['name']);
		$contentChanged = !$this->isNew() && !$this->isDirectory() && $this->isModified(['blobId']);
		$this->subtreeSearchWas = $wasSearchable;

		$oldContent = null;
		if (!$this->isDirectory() && ($this->isNew() || $this->isModified(['blobId']))) {
			if (!$this->isNew()) {
				$oldContent = [
					'blobId' => $this->getOldValue('blobId'),
					'size' => $this->getOldValue('size'),
					'mediaType' => $this->getOldValue('mediaType'),
					'createdAt' => $this->getOldValue('modified'),
					'createdBy' => $this->getOldValue('modifiedBy'),
				];
				if (!$this->isModified(['modified'])) {
					$this->modified = $now;
				}
				$oldContent['version'] = $this->version;
				$this->version++;
			}
			$this->takeContentFromBlob();
		}

		// the core validates in the save below, but the sibling has to go first, and the content of the node it
		// replaces doesn't count for the quota then
		$this->replaceId = null;
		if (($this->isNew() || $this->isModified(['name', 'parentId'])) && isset($this->name) && static::isValidName($this->name)
			&& ($existingId = $this->findSibling($this->name)) !== null) {
			$this->validateExisting($existingId);
			if ($this->hasValidationErrors()) {
				return false;
			}
		}
		if ($this->replaceId !== null) {
			$this->destroyReplaced();
		}

		if (!$this->checkQuota()) {
			return false;
		}

		// before the node gets the new content, while the old one is still the node's to reference
		if (isset($oldContent)) {
			$this->keepVersion($oldContent);
		}

		$aclChanged = $this->isAclModified() || $this->isModified(['aclId']);
		$usageChanged = (!$this->isDirectory() && ($this->isNew() || $this->isModified(['blobId'])))
			|| (!$this->isNew() && $oldQuotaUserId !== $this->quotaUserId);
		if (!parent::internalSave()) {
			return false;
		}
		if (isset($oldContent)) {
			// not sooner: the new content can be that of the oldest version, which the user may read because of that version
			$this->removeOldVersions();
		}
		$this->presentedLockId = null;
		$this->lockedByClient = false;

		if ($this->isNew()) {
			$this->insertIntoTree();
		} else if ($isNewOrMoved && $oldParentId !== $this->parentId) {
			$this->moveInTree();
		}

		if ($this->oldAclId !== null && $this->oldAclId !== $this->aclId) {
			$this->copyAclToSubtree($this->oldAclId);
		}
		if ($aclChanged && $this->isDirectory()) {
			$this->changeSharedChildren();
		}

		if (!$this->isNew() && $this->isDirectory()) {
			$this->updateSubtreeSearch($isNewOrMoved && $oldParentId !== $this->parentId);
		}

		if ($intoTrash) {
			go()->getDbConnection()->insert('files_trash', $this->trashRecord)->execute();
			$this->trashRecord = null;
		} else if ($outOfTrash) {
			go()->getDbConnection()->delete('files_trash', ['nodeId' => $this->id])->execute();
		}

		if ($this->replacedIds) {
			array_push(self::$destroyedByReplace, ...$this->replacedIds);
			$this->replacedIds = [];
		}

		$this->queueNotifications($intoTrash, $outOfTrash, $isNewOrMoved && $oldParentId !== $this->parentId, $oldParentId, $oldName, $renamed, $contentChanged);
		$this->aclIdSetInternally = false;

		if (!$this->isNew() && $oldQuotaUserId !== $this->quotaUserId) {
			go()->getDbConnection()->update('files_node', ['quotaUserId' => $this->quotaUserId],
				(new Query())->where('id', 'IN', (new Query())->selectSingleValue('nodeId')->from('files_node_tree')
					->where('ancestorId', '=', $this->id)->andWhere('depth', '>', 0)))->execute();
		}
		if ($usageChanged) {
			self::quotaChanged([$oldQuotaUserId, $this->quotaUserId]);
		}

		return true;
	}

	/**
	 * The users whose usage changed in this request
	 *
	 * @var array<int, true>
	 */
	private static array $quotaChangedFor = [];

	/**
	 * The usage of users changed: their JMAP Quota is refreshed after the response, once per user. Only when the new
	 * module is in use, as the quota counts the files of the module in use.
	 *
	 * @param array<int|string|null> $userIds
	 */
	private static function quotaChanged(array $userIds): void
	{
		if (!(FilesService::system() instanceof FileNodeFilesService)) {
			return;
		}
		foreach ($userIds as $userId) {
			if ($userId === null) {
				continue;
			}
			if (empty(self::$quotaChangedFor)) {
				PostResponseProcessor::get()->addTask([static::class, 'refreshQuotas']);
			}
			self::$quotaChangedFor[(int) $userId] = true;
		}
	}

	/**
	 * Refresh the JMAP Quota of the users whose usage changed, see {@see quotaChanged()}
	 *
	 * @throws \Exception
	 */
	public static function refreshQuotas(): void
	{
		$userIds = array_keys(self::$quotaChangedFor);
		self::$quotaChangedFor = [];
		foreach ($userIds as $userId) {
			\go\modules\community\files\Module::onQuotaRefresh($userId);
		}
		// changes are otherwise written at the end of a /set or of the request, which is over
		EntityType::push();
	}

	/**
	 * Replace the content of a file, keeping the old content as a version
	 *
	 * Checking $ifMatch and saving happen in one transaction, with the row locked, so two writers that both expect the
	 * same content can't both win.
	 *
	 * @param string $blobId The new content
	 * @param string|null $mediaType The new media type, or null to keep the one it has
	 * @param string|null $ifMatch The blob ID that the content must still have, or null to replace it anyway
	 * @param string|null $lockId The ID of the lock that another user holds, for an editor that shares it
	 * @return bool False when the content isn't $ifMatch anymore
	 * @throws FileLocked When another user holds the lock and $lockId isn't its ID
	 * @throws QuotaExceeded
	 * @throws SaveException
	 */
	public function replaceContent(string $blobId, ?string $mediaType = null, ?string $ifMatch = null, ?string $lockId = null): bool
	{
		$db = go()->getDbConnection();
		$db->beginTransaction();
		try {
			$currentBlobId = $this->loadLock();
			if ($ifMatch !== null && $currentBlobId !== $ifMatch) {
				$db->rollBack();
				return false;
			}
			if ($this->isLockedFor($lockId)) {
				$db->rollBack();
				throw new FileLocked($this->name);
			}
			$this->useLock($lockId);
			$this->blobId = $blobId;
			if ($mediaType !== null) {
				$this->mediaType = $mediaType;
			}
			if (!$this->save()) {
				if ($this->getValidationError(self::QUOTA_ERROR)) {
					throw new QuotaExceeded();
				}
				throw new SaveException($this);
			}
			$db->commit();
			return true;
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * Size and media type of new content. The media type stays when the client gives one or the content is replaced.
	 */
	private function takeContentFromBlob(): void
	{
		// a missing blob, or one the user may not read, fails the validation, which runs later in the save
		$blob = $this->blobId === null ? null : \go\core\fs\Blob::findReadable($this->blobId);
		if (!$blob) {
			return;
		}
		$this->size = (int) $blob->size;
		if ($this->isNew() && $this->mediaType === null) {
			$this->mediaType = static::normalizeMediaType($blob->type) ?? 'application/octet-stream';
		}
	}

	/**
	 * The type/subtype part of a media type in lower case, without parameters, or null when it isn't valid
	 */
	public static function normalizeMediaType(?string $type): ?string
	{
		if ($type === null) {
			return null;
		}
		$type = strtolower(trim(explode(';', $type, 2)[0]));
		$token = "[a-z0-9!#$&^_.+-]+";
		return preg_match('~^' . $token . '/' . $token . '$~', $type) ? $type : null;
	}

	/**
	 * How many earlier versions of a file are kept: the config option max_file_versions of the old files module, 3 by
	 * default. 0 keeps none and -1 all of them.
	 */
	public static function maxVersions(): int
	{
		return (int) (go()->getConfig()['max_file_versions'] ?? 3);
	}

	/**
	 * Keep the replaced content as a version
	 *
	 * @param array{blobId: ?string, size: ?int, mediaType: ?string, createdAt: mixed, createdBy: mixed, version: int} $old
	 */
	private function keepVersion(array $old): void
	{
		if (static::maxVersions() === 0 || $old['blobId'] === null || $old['blobId'] === $this->blobId) {
			return;
		}
		if ((int) $old['size'] === 0) {
			// Many programs make an empty file first and then upload the content. On macOS they also empty a file before they
			// save it, so half of the versions would be empty.
			return;
		}

		$version = new FileVersion();
		$version->nodeId = $this->id;
		$version->version = $old['version'];
		$version->blobId = $old['blobId'];
		$version->size = (int) $old['size'];
		$version->mediaType = $old['mediaType'];
		$version->createdAt = $old['createdAt'] instanceof DateTime ? $old['createdAt'] : new DateTime();
		$version->createdBy = isset($old['createdBy']) ? (string) $old['createdBy'] : null;
		if (!$version->save()) {
			throw new SaveException($version);
		}
	}

	/**
	 * Remove the oldest versions above {@see maxVersions()}
	 */
	private function removeOldVersions(): void
	{
		$max = static::maxVersions();
		if ($max > 0) {
			$keep = go()->getDbConnection()->selectSingleValue('id')->from('files_version')
				->where('nodeId', '=', $this->id)
				->orderBy(['version' => 'DESC'])
				->limit($max)
				->all();
			if (!$keep) {
				// an empty first content isn't kept
				return;
			}
			FileVersion::delete(
				(new Query())->where('nodeId', '=', $this->id)->andWhere('id', 'NOT IN', $keep)
			);
		}
	}

	/**
	 * Set the ACL of the parent. A node at the top level without its own ACL gets one.
	 *
	 * @throws \Exception
	 */
	private function inheritAcl(): void
	{
		if ($this->parentId === null) {
			if ($this->isDirectory()) {
				$this->hasOwnAcl = true;
				if (!$this->isNew()) {
					$this->aclId = null;
				}
				return;
			}
			throw new Forbidden("A file can't be at the top level");
		}

		$this->aclId = (int) go()->getDbConnection()->selectSingleValue('aclId')
			->from('files_node')->where('id', '=', $this->parentId)->single();
	}

	/**
	 * A new own ACL is a copy of the ACL that applied, so nobody loses access. A new folder at the top level gets the
	 * default ACL.
	 *
	 * @throws \Exception
	 */
	protected function createAcl(): void
	{
		$fromId = $this->oldAclId;
		if ($fromId === null && $this->parentId !== null) {
			$fromId = (int) go()->getDbConnection()->selectSingleValue('aclId')
				->from('files_node')->where('id', '=', $this->parentId)->single();
		}

		if (!$fromId) {
			parent::createAcl();
			return;
		}

		$from = Acl::findById($fromId);
		$acl = $from->copy();
		$acl->usedIn = 'files_node.aclId';
		$acl->entityTypeId = static::entityType()->getId();
		$acl->ownedBy = $this->createdBy ?? go()->getUserId() ?? 1;
		if (!$acl->save()) {
			throw new SaveException($acl);
		}
		$this->aclId = $acl->id;
		$this->currentAcl = $acl;
	}

	/**
	 * The ACL that {@see $aclId} is now, see {@see findAcl()}
	 */
	private ?Acl $currentAcl = null;

	/**
	 * The ACL that aclId is now. The core keeps the first one it loaded, but aclId changes when a folder gets its own
	 * ACL or moves: changes for the new ACL must not go to the one the node inherited.
	 */
	public function findAcl(): ?Acl
	{
		if (empty($this->aclId)) {
			return null;
		}
		if ((int) $this->currentAcl?->id !== (int) $this->aclId) {
			$acl = parent::findAcl();
			$this->currentAcl = $acl && (int) $acl->id === (int) $this->aclId ? $acl
				: Acl::internalFind()->where(['id' => $this->aclId])->single();
		}
		return $this->currentAcl;
	}

	/**
	 * Only an own ACL is the node's to change
	 */
	protected function saveAcl(): void
	{
		if ($this->hasOwnAcl) {
			parent::saveAcl();
		}
	}

	private function insertIntoTree(): void
	{
		go()->getDbConnection()->exec(
			"INSERT INTO files_node_tree (ancestorId, nodeId, depth) "
			. "SELECT ancestorId, " . (int) $this->id . ", depth + 1 FROM files_node_tree WHERE nodeId = " . (int) $this->parentId
			. " UNION ALL SELECT " . (int) $this->id . ", " . (int) $this->id . ", 0"
		);
	}

	/**
	 * Detach the subtree from its old ancestors and attach it to the ancestors of the new parent
	 */
	private function moveInTree(): void
	{
		$id = (int) $this->id;
		$db = go()->getDbConnection();
		$db->exec(
			"DELETE t FROM files_node_tree t "
			. "JOIN files_node_tree sub ON sub.nodeId = t.nodeId AND sub.ancestorId = $id "
			. "LEFT JOIN files_node_tree inside ON inside.ancestorId = $id AND inside.nodeId = t.ancestorId "
			. "WHERE inside.nodeId IS NULL"
		);

		if ($this->parentId !== null) {
			$db->exec(
				"INSERT INTO files_node_tree (ancestorId, nodeId, depth) "
				. "SELECT p.ancestorId, sub.nodeId, p.depth + sub.depth + 1 FROM files_node_tree p "
				. "JOIN files_node_tree sub ON sub.ancestorId = $id "
				. "WHERE p.nodeId = " . (int) $this->parentId
			);
		}
	}

	/**
	 * Give the descendants that inherited the old ACL the new one. Descendants with their own ACL, and the nodes below
	 * them, have another ACL, so they keep theirs.
	 */
	/**
	 * Who may read the parent of a folder with its own ACL may have changed, and with it the parentId that they see, but
	 * changes are logged by ACL. So these folders are logged as changed: the ones in a folder with this ACL.
	 */
	private function changeSharedChildren(): void
	{
		self::$parentAclIds = [];
		static::entityType()->changes((new Query())
			->select('n.id AS entityId, n.aclId, "0" AS destroyed')
			->from('files_node', 'n')
			->join('files_node', 'p', 'p.id = n.parentId')
			->where('n.hasOwnAcl', '=', 1)
			->andWhere('p.aclId', '=', $this->aclId));
	}

	private function copyAclToSubtree(int $oldAclId): void
	{
		$subtree = (new Query())
			->select('n.id AS entityId, ' . (int) $this->aclId . ' AS aclId, "0" AS destroyed')
			->from('files_node', 'n')
			->join('files_node_tree', 't', 't.nodeId = n.id AND t.depth > 0')
			->where('t.ancestorId', '=', $this->id)
			->andWhere('n.aclId', '=', $oldAclId);

		static::entityType()->changes(clone $subtree);

		go()->getDbConnection()->exec(
			"UPDATE files_node n JOIN files_node_tree t ON t.nodeId = n.id AND t.depth > 0 "
			. "SET n.aclId = " . (int) $this->aclId . " "
			. "WHERE t.ancestorId = " . (int) $this->id . " AND n.aclId = " . $oldAclId
		);
	}

	/**
	 * Whether the nodes in the subtree were searchable before this save, see {@see updateSubtreeSearch()}
	 */
	private ?bool $subtreeSearchWas = null;

	/**
	 * Entities whose files folder must not be searched: their ACL gives more than the entity, like the ticket type
	 * that every agent and customer of a ticket can read, as in the old module. The file of a template is only there to
	 * edit the template.
	 */
	const SEARCH_EXCLUDED_ENTITIES = ['Ticket', 'FileTemplate'];

	protected function getSearchDescription(): string
	{
		return $this->parentId === null ? '' : (string) go()->getDbConnection()->getPDO()
			->query('SELECT ' . self::pathSql((string) (int) $this->parentId))->fetchColumn();
	}

	/**
	 * The path of the folder with this ID, by name from the top, as SQL
	 */
	public static function pathSql(string $folderIdSql, ?int $maxLength = 190): string
	{
		$path = "GROUP_CONCAT(pa.name ORDER BY pt.depth DESC SEPARATOR '/')";
		if ($maxLength !== null) {
			$path = "LEFT($path, $maxLength)";
		}
		return "(SELECT $path FROM files_node_tree pt JOIN files_node pa ON pa.id = pt.ancestorId WHERE pt.nodeId = $folderIdSql)";
	}

	/**
	 * When the admin left files out of the search, they have no words, so the text filter falls back to the name
	 */
	protected static function useSearchableTraitForSearch(Query $query): bool
	{
		return !\go\core\model\Search::isExcluded(static::entityType()) && parent::useSearchableTraitForSearch($query);
	}

	protected static function textFilterColumns(): array
	{
		return ['name'];
	}

	protected static function search(Criteria $criteria, string $expression, \go\core\db\Query $query): Criteria
	{
		if (static::fireEvent(self::EVENT_TEXT_FILTER, $criteria, $expression, $query) === false) {
			return $criteria;
		}
		return parent::search($criteria, $expression, $query);
	}

	/**
	 * Nodes with a word in their name, comment or custom fields, as the "text" filter finds them, but without a join, so
	 * other criteria can be added with OR
	 *
	 * @param string $word One of {@see \go\core\util\StringUtil::splitTextKeywords()}
	 */
	public static function addWordCriteria(Criteria $criteria, string $word): void
	{
		$tag = ':' . $criteria->bindTag();
		$like = strtr($word, ['\\' => '\\\\', '%' => '\%', '_' => '\_']);
		if (\go\core\model\Search::isExcluded(static::entityType())) {
			$criteria->where("node.name COLLATE utf8mb4_unicode_ci LIKE $tag")->bind($tag, "%$like%");
			return;
		}
		$criteria->where('node.id IN (SELECT ws.entityId FROM core_search ws JOIN core_search_word ww ON ww.searchId = ws.id '
			. 'WHERE ws.entityTypeId = ' . (int) static::entityType()->getId() . " AND ww.word LIKE $tag)")->bind($tag, "$like%");
	}

	/**
	 * SQL that is true for files whose content may be searched: not what's in the trash or in the folder of an excluded
	 * entity, see {@see SEARCH_EXCLUDED_ENTITIES}
	 */
	public static function searchableContentSql(): string
	{
		$excluded = "xa.role = '" . self::ROLE_TRASH . "'";
		$typeIds = self::searchExcludedEntityTypeIds();
		if ($typeIds) {
			$excluded .= ' OR xa.entityTypeId IN (' . implode(',', $typeIds) . ')';
		}
		return "(node.type = 'File' AND NOT " . self::SYSTEM_FILE_SQL . " AND NOT EXISTS (SELECT 1 FROM files_node_tree xt "
			. "JOIN files_node xa ON xa.id = xt.ancestorId WHERE xt.nodeId = node.id AND ($excluded)))";
	}

	/**
	 * The name, comment and custom fields: the path is in the description, but the words of a whole subtree would change with a rename
	 */
	protected function getSearchKeywords(): ?array
	{
		return array_merge(array_filter([$this->name, $this->comment]), $this->getCustomFieldsSearchKeywords());
	}

	/**
	 * "File" or "Directory", for the entities filter of a search
	 */
	protected function getSearchFilter(): ?string
	{
		return $this->type;
	}

	protected function getSearchModifiedAt(): \DateTimeInterface
	{
		return $this->modified ?? new DateTime();
	}

	/**
	 * Not top-level folders, which would show too much, and not what's in the trash or in an excluded entity folder.
	 * Their search entry stays, without words, for the links of the node.
	 */
	protected function includeInSearch(): bool
	{
		if (!$this->isDirectory() && self::isSystemFile($this->name)) {
			return false;
		}
		// the search entry is saved before the tree, so the node itself is checked here and its parent in the tree
		return $this->parentId !== null && !in_array($this->entityTypeId, self::searchExcludedEntityTypeIds())
			&& $this->isSearchableIn($this->parentId);
	}

	/**
	 * Whether what's in this folder is searchable
	 */
	private function isSearchableIn(?string $folderId): bool
	{
		if ($folderId === null) {
			return true;
		}
		$query = go()->getDbConnection()->selectSingleValue('a.id')->from('files_node_tree', 't')
			->join('files_node', 'a', 'a.id = t.ancestorId')
			->where('t.nodeId', '=', $folderId);
		$excluded = (new Criteria())->where('a.role', '=', self::ROLE_TRASH);
		$typeIds = self::searchExcludedEntityTypeIds();
		if ($typeIds) {
			$excluded->orWhere('a.entityTypeId', 'IN', $typeIds);
		}
		return !$query->andWhere($excluded)->single();
	}

	private static ?array $searchExcludedEntityTypeIds = null;

	/**
	 * The IDs of {@see SEARCH_EXCLUDED_ENTITIES} that are installed
	 */
	private static function searchExcludedEntityTypeIds(): array
	{
		return self::$searchExcludedEntityTypeIds ??= array_map('intval', go()->getDbConnection()->selectSingleValue('id')
			->from('core_entity')->where('name', 'IN', self::SEARCH_EXCLUDED_ENTITIES)->all());
	}

	/**
	 * Saving a folder saves its own search entry, and this updates those of the nodes in it with SQL: the ACL that a
	 * new own ACL or a move copied down, and the path after a rename or a move. Moved into the trash or an excluded
	 * folder, they lose their words; moved out, they get them back.
	 */
	private function updateSubtreeSearch(bool $moved): void
	{
		$id = (int) $this->id;
		$typeId = (int) static::entityType()->getId();
		$subtree = "JOIN files_node_tree sub ON sub.nodeId = s.entityId AND sub.ancestorId = $id AND sub.depth > 0 "
			. "JOIN files_node n ON n.id = s.entityId";
		$where = "WHERE s.entityTypeId = $typeId";

		if ($this->oldAclId !== null && $this->oldAclId !== $this->aclId) {
			go()->getDbConnection()->exec("UPDATE core_search s $subtree SET s.aclId = n.aclId $where AND s.aclId != n.aclId");
		}
		if ($moved || $this->isModified(['name'])) {
			go()->getDbConnection()->exec("UPDATE core_search s $subtree SET s.description = COALESCE(" . self::pathSql('n.parentId') . ", '') $where");
		}
		if (!$moved) {
			return;
		}
		$searchable = $this->isSearchableIn($this->parentId);
		if ($this->subtreeSearchWas && !$searchable) {
			go()->getDbConnection()->exec("DELETE w FROM core_search_word w JOIN core_search s ON s.id = w.searchId $subtree $where");
		} else if (!$this->subtreeSearchWas && $searchable) {
			$nodes = static::find()->join('files_node_tree', 'sub', 'sub.nodeId = node.id')
				->where('sub.ancestorId', '=', $id)->andWhere('sub.depth', '>', 0);
			foreach ($nodes as $node) {
				$node->saveSearch();
			}
		}
	}

	/**
	 * Deleting a folder deletes its subtree through the foreign key, so the search entries and links of the subtree
	 * go too
	 */
	public static function deleteSearchAndLinks(Query $query): bool
	{
		$ids = clone $query;
		$ids->selectSingleValue($query->getTableAlias() . '.id');
		return self::deleteOwnSearchAndLinks((new Query())->selectSingleValue('t.nodeId')->from('files_node_tree', 't')
			->where('t.ancestorId', 'IN', $ids));
	}

	/**
	 * Tell the users who are notified of the folders the node left and came in, see {@see FileNotification}
	 */
	private function queueNotifications(bool $intoTrash, bool $outOfTrash, bool $moved, ?string $oldParentId, ?string $oldName, bool $renamed, bool $contentChanged): void
	{
		if ($this->isNew() || $outOfTrash) {
			if ($this->parentId !== null) {
				FileNotification::queue(FileNotification::TYPE_ADDED, $this->parentId, $this->name, $this->aclId);
			}
			return;
		}
		if ($intoTrash) {
			if ($oldParentId !== null) {
				FileNotification::queue(FileNotification::TYPE_DELETED, $oldParentId, $oldName ?? $this->name, $this->aclId);
			}
			return;
		}
		if ($moved) {
			if ($oldParentId !== null) {
				FileNotification::queue(FileNotification::TYPE_MOVED, $oldParentId, $this->name, (int) ($this->oldAclId ?? $this->aclId), null, $this->parentId);
			}
			if ($this->parentId !== null) {
				FileNotification::queue(FileNotification::TYPE_ADDED, $this->parentId, $this->name, $this->aclId);
			}
			return;
		}
		if ($this->parentId === null) {
			return;
		}
		if ($renamed) {
			FileNotification::queue(FileNotification::TYPE_RENAMED, $this->parentId, $this->name, $this->aclId, $oldName);
		}
		if ($contentChanged) {
			FileNotification::queue(FileNotification::TYPE_UPDATED, $this->parentId, $this->name, $this->aclId);
		}
	}

	/**
	 * A file that another user locked can't be deleted, also not with its folder, except by an admin
	 *
	 * @throws FileLocked
	 */
	protected static function internalDelete(Query $query): bool
	{
		if (!self::$ignoreLocks && !go()->getAuthState()?->isAdmin()) {
			$ids = clone $query;
			$ids->selectSingleValue($query->getTableAlias() . '.id');
			$locked = static::findLockedIn($ids);
			if ($locked !== null) {
				throw new FileLocked($locked);
			}
		}

		// one change for each node that is deleted with what's in it, in the folder it was in
		$ids = clone $query;
		$ids->selectSingleValue($query->getTableAlias() . '.id');
		$deleted = go()->getDbConnection()->select('n.parentId, n.name, n.aclId')->from('files_node', 'n')
			->where('n.id', 'IN', $ids)->andWhere('n.parentId', 'IS NOT', null)
			->andWhere('n.parentId', 'NOT IN', (clone $ids))->all();
		foreach ($deleted as $node) {
			FileNotification::queue(FileNotification::TYPE_DELETED, (string) $node['parentId'], $node['name'], (int) $node['aclId']);
		}

		// the users whose files go, with what's in the folders
		$quotaUserIds = go()->getDbConnection()->selectSingleValue('DISTINCT n.quotaUserId')->from('files_node', 'n')
			->join('files_node_tree', 't', 't.nodeId = n.id')
			->where('t.ancestorId', 'IN', (clone $ids))->andWhere('n.type', '=', self::TYPE_FILE)
			->andWhere('n.quotaUserId', 'IS NOT', null)->all();

		if (!parent::internalDelete($query)) {
			return false;
		}
		self::quotaChanged($quotaUserIds);
		return true;
	}

	/**
	 * Whether {@see deleteInternal()} is deleting
	 */
	private static bool $ignoreLocks = false;

	/**
	 * Delete nodes with what's in them, also files that other users locked, for the server itself, like when the entity
	 * of a folder or a user is deleted. It doesn't check permissions, as delete() doesn't either.
	 *
	 * @internal
	 * @param Query|array $query The nodes, as for delete()
	 * @throws \Exception
	 */
	public static function deleteInternal(Query|array $query): bool
	{
		$ignoreLocks = self::$ignoreLocks;
		self::$ignoreLocks = true;
		try {
			return static::delete($query);
		} finally {
			self::$ignoreLocks = $ignoreLocks;
		}
	}

	/**
	 * The name of a file that another user holds a lock on, in these nodes or below them
	 *
	 * @param Query|array $ids The IDs of the nodes
	 */
	public static function findLockedIn(Query|array $ids): ?string
	{
		$name = (new Query())->selectSingleValue('n.name')
			->from('files_node', 'n')
			->join('files_node_tree', 't', 't.nodeId = n.id')
			->where('t.ancestorId', 'IN', $ids)
			->andWhere(self::isLockedCriteria('n'))
			->andWhere('n.lockedBy', '!=', (int) go()->getUserId())
			->single();
		return $name === null || $name === false ? null : (string) $name;
	}

	/** Files with a lock that didn't expire */
	private static function isLockedCriteria(string $alias): Criteria
	{
		return (new Criteria())->where($alias . '.lockedBy', 'IS NOT', null)
			->andWhere((new Criteria())->where($alias . '.lockExpiresAt', 'IS', null)->orWhere($alias . '.lockExpiresAt', '>', new DateTime()));
	}

	/**
	 * The locked files in a folder and the folders below it, also those that the current user locked or may not read
	 *
	 * @return static[]
	 */
	public function findLockedFiles(): array
	{
		return static::find()->join('files_node_tree', 'locktree', 'locktree.nodeId = node.id')
			->where('locktree.ancestorId', '=', $this->id)
			->andWhere(self::isLockedCriteria('node'))
			->all();
	}

	/**
	 * Deleting a folder deletes its subtree through the foreign key, so the subtree is logged too
	 */
	protected static function logDeleteChanges(Query $query): bool
	{
		$ids = clone $query;
		$ids->selectSingleValue($query->getTableAlias() . '.id');

		$records = (new Query())
			->select('n.id AS entityId, n.aclId, "1" AS destroyed')
			->from('files_node', 'n')
			->join('files_node_tree', 't', 't.nodeId = n.id')
			->where('t.ancestorId', 'IN', $ids);

		return static::entityType()->changes($records);
	}
}
