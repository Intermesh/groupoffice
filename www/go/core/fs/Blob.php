<?php

namespace go\core\fs;

use Exception;
use go\core\db\Table;
use go\core\http\Request;
use go\core\http\Response;
use go\core\orm;
use go\core\orm\exception\SaveException;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;
use go\core\webclient\Extjs3;
use InvalidArgumentException;
use function GO;

/**
 * Blob entity
 * 
 * Group Office has a BLOB system to store files. When uploading a file a unique 
 * hash is calculated for the file to identify it. So when the same file is 
 * stored more than once in Group Office it will only be saved to disk once. You 
 * don’t have to worry about uploading or downloading the data. Because this has 
 * already been implemented for you.
 * 
 * In the database you must store the BLOB id in a BINARY (40) type column.
 * 
 * Warning
 * It’s very important that a foreign key constraint is defined for the BLOB id 
 * when it’s used in a table. Because the garbage collection mechanism uses 
 * these keys to determine if a BLOB is stale and to be cleaned up. In other 
 * words if you don’t do this your BLOB data will be removed automatically.
 * 
 * A blob can be downloaded with download.php?blob=HASH. It can be uploaded via
 * upload.php with HTTP.
 * 
 * @link https://groupoffice-developer.readthedocs.io/en/latest/blob.html
 */
class Blob extends orm\Entity {

	/**
	 * The 20 character blob hash
	 * 
	 * @var string 
	 */
	public $id;
	
	/**
	 * Content type
	 * 
	 * @var string eg. text/plain
	 */
	public $type;

	/**
	 * File name of the hash (first upload)
	 * 
	 * @var string 
	 */
	public $name;
	
	/**
	 * Blob size in bytes
	 * @var int
	 */
	public $size;
	
	/**
	 * Modified at
	 * 
	 * @var ?DateTime
	 */
	public $modifiedAt;
	
	/**
	 * Creation time
	 * 
	 * blob is created when uploaded for the first time
	 * 
	 * @var DateTime
	 */
	public $createdAt; 
	
	/**
	 * Blob can be deleted after this date
	 * 
	 * @var ?DateTime
	 */
	public $staleAt;
	
	private $tmpFile;
	private $removeFile = false;

	private $hardLink = false;

	private $strContent;

	/**
	 * Set when a factory like fromFile() found an existing blob with the same content. It may be someone else's
	 * attachment, so saving must not rename it.
	 */
	private bool $keepStoredMetaData = false;


	protected function init()
	{
		parent::init();

		if($this->isNew()) {
			$this->staleAt = new DateTime("+1 hour");
		}
	}


	/**
	 * Get all table columns referencing the core_blob.id column.
	 *
	 * It uses the 'information_schema' to read all foreign key relations.
	 * So it's important that every blob is saved in a column with a 'RESTRICT'
	 * foreign key relation to core_blob.id. For example:
	 *
	 * ```
	 * ALTER TABLE `addressbook_contact`
	 *    ADD CONSTRAINT `addressbook_contact_ibfk_2` FOREIGN KEY (`photoBlobId`) REFERENCES `core_blob` (`id`);
	 * ```
	 * @link https://groupoffice-developer.readthedocs.io/en/latest/blob.html
	 * @return array [['table'=>'foo', 'column' => 'blobId']]
	 */
	public static function getReferences(): array
	{
		return Table::getInstance("core_blob")->getReferences();
	}

	/**
	 * Check if this blob is used in a database table
	 *
	 * It uses foreign key relations to check this.
	 *
	 * @return boolean
	 */
	public function isUsed(): bool
	{
		//TODO: logo must be referenced somewhere. maybe core_settings was a bad idea because it's not relational.
		$settings = go()->getSettings();
		if($this->id == $settings->logoId || $this->id == $settings->logoIdDark) {
			return true;
		}

		$refs = $this->getReferences();	

		foreach($refs as $ref) {
			$exists = (new Query)
							->selectSingleValue($ref['column'])
							->from($ref['table'])
							->where($ref['column'], '=', $this->id)
							->single();
			
			if($exists) {
				return true;
			}
		}
		
		return false;
	}

	/**
	 * Finds blobs that have no references anymore and are older than one hour
	 *
	 * @return self[]|Query
	 */
	public static function findStale() {
		$refs = Blob::getReferences();

		foreach($refs as $ref) {
			$q = 	(new Query())
				->select($ref['column'].' as blobId')
				->from($ref['table'])
				->where($ref['column'], '!=', null);

			if(!isset($refsQuery)) {
				$refsQuery = $q;
			} else {
				$refsQuery->union($q);
			}
		}

		return static::find()
			->join($refsQuery, 'refs', 'b.id = refs.blobId', 'left')
			->where('refs.blobId is null')
			->andWhere('staleAt < now()');
	}



	/**
	 * Create from file.
	 *
	 * The Blob needs to be save after calling this function.
	 *
	 * @param File $file
	 * @param bool $removeFile
	 * @return self
	 * @throws Exception
	 */
	public static function fromFile(File $file, bool $hardLink = false): Blob
	{
		$hash = sha1_file($file->getPath());
		$blob = self::findById($hash);
		if (empty($blob)) {
			$blob = new self();
			$blob->id = $hash;
			$blob->size = $file->getSize();

		} else {
			$blob->keepStoredMetaData = true;
		}
		$blob->name = $file->getName();
		$blob->tmpFile = $file->getPath();
		$blob->type = $file->getContentType();

		if(strlen($blob->type) > 127) {
			go()->warn("Invalid content type given: " . $blob->type);

			$blob->type = 'application/octet-stream';
		}

		$blob->modifiedAt = $file->getModifiedAt();
		$blob->hardLink = $hardLink;
		$blob->removeFile = false;

		return $blob;
	}

	/**
	 * Create from temporary file.
	 *
	 * The Blob needs to be save after calling this function. This will remove the temporary file!
	 *
	 * @param File $file
	 * @return self
	 * @throws Exception
	 */
	public static function fromTmp(File $file): Blob
	{
		$blob = self::fromFile($file);
		$blob->removeFile = true;
		return $blob;
	}

	/**
	 * Store an uploaded file
	 *
	 * A blob with the same content may exist already, like someone else's attachment. It keeps its name, type and date:
	 * the returned blob has the name and type of this upload, but they're only saved for a new blob. The temporary file is
	 * removed.
	 *
	 * @param File $tmpFile The uploaded temporary file
	 * @param string $name File name given by the client
	 * @param DateTime $modifiedAt Modification time given by the client
	 * @return self
	 * @throws Exception
	 */
	public static function fromUpload(File $tmpFile, string $name, DateTime $modifiedAt): Blob
	{
		$blob = self::fromTmp($tmpFile);
		$blob->name = $name;
		$blob->modifiedAt = $modifiedAt;

		if ($blob->isNew()) {
			if (!$blob->save()) {
				throw new Exception("Could not save file: " . $blob->getValidationErrorsAsString());
			}
		} else {
			if (!file_exists($blob->path())) {
				// Restore the missing file of the existing blob
				if (!is_dir(dirname($blob->path()))) {
					mkdir(dirname($blob->path()), 0775, true);
				}
				$tmpFile->move(new File($blob->path()));
			} else {
				$tmpFile->delete();
			}
			// Someone else may have uploaded the same content. The uploader may read it now too.
			$blob->grantCurrentUser();
		}

		return $blob;
	}

	/**
	 * Create from string
	 *
	 * @example
	 * ```
	 * $blob = Blob::fromString(json_encode($jsonArray, JSON_PRETTY_PRINT));
	 * $blob->name = $params['entity'] . '.json';
	 * $blob->type = 'json';
	 * $success = $blob->save();
	 * ```
	 *
	 * @param string $string
	 * @return self
	 */
	public static function fromString(string $string): Blob
	{
		$hash = bin2hex(sha1($string, true));
		$blob = self::findById($hash);
		if (empty($blob)) {
			$blob = new self();
			$blob->id = $hash;
			$blob->size = mb_strlen($string, '8bit');
			$blob->strContent = $string;
		} else {
			$blob->keepStoredMetaData = true;
		}
		return $blob;
	}
	
	/**
	 * How long the user who created or uploaded a blob may read it without another reason, like {@see $staleAt}.
	 */
	const GRANT_LIFETIME = '+1 hour';

	/**
	 * At most this many referencing entities are checked for read access, per table, in {@see mayRead()}.
	 */
	const MAX_ENTITIES_CHECKED = 20;

	/**
	 * References that every user may read: avatars are shown everywhere.
	 */
	const PUBLIC_REFERENCES = ['core_user.avatarId', 'core_principal.avatarId'];

	/**
	 * Lets the current user read this blob for {@see GRANT_LIFETIME}. Saving a blob does this, also when deduplication
	 * gave the user an existing blob.
	 *
	 * @return void
	 */
	public function grantCurrentUser(): void
	{
		// Administrators may read every blob. Skipping them also keeps upgrades, which run as an administrator or without a
		// user, from writing to core_blob_grant before the update that creates it.
		$userId = go()->getUserId();
		if (empty($userId) || !self::isValidId($this->id) || go()->getAuthState()->isAdmin()) {
			return;
		}

		$expiresAt = new DateTime(self::GRANT_LIFETIME);
		go()->getDbConnection()->insert(
			'core_blob_grant',
			['blobId' => $this->id, 'userId' => $userId, 'expiresAt' => $expiresAt],
			[],
			['expiresAt' => $expiresAt]
		)->execute();
	}

	/**
	 * Check if the current user may read this blob
	 *
	 * Knowing the ID isn't enough: it would stay readable after access to the entity that holds it was revoked. The user
	 * may read the blob when:
	 *
	 * - there's no user, like in a CLI script or cron job,
	 * - the user is an administrator,
	 * - the user created or uploaded it in the last {@see GRANT_LIFETIME},
	 * - it's the logo or an avatar,
	 * - the user may read an entity that references it in a foreign key column, see {@see getReferences()}.
	 *
	 * @return bool
	 */
	public function mayRead(): bool
	{
		$authState = go()->getAuthState();
		$userId = go()->getUserId();
		if (!$authState || empty($userId) || $authState->isAdmin()) {
			return true;
		}

		if ($this->hasGrant((int) $userId)) {
			return true;
		}

		$settings = go()->getSettings();
		if ($this->id === $settings->logoId || $this->id === $settings->logoIdDark) {
			return true;
		}

		foreach ($this->findReferencingColumns() as $ref) {
			if (in_array($ref['table'] . '.' . $ref['column'], self::PUBLIC_REFERENCES)) {
				return true;
			}
			if ($this->mayReadReferencingEntity($ref['table'], $ref['column'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find a blob by an ID from the client, only when the current user may read it
	 *
	 * Use this instead of {@see findById()} in controllers, tools and other code that loads a blob ID given by the client.
	 *
	 * A routed ID, like "community-email-part-8421-2_1", is found through {@see findById()}: the method of the module
	 * checks the permission, and the blob it stores may be one that already existed, without a grant for the user.
	 *
	 * @param mixed $id The blob ID
	 * @return self|null Null when the blob doesn't exist or the user may not read it
	 */
	public static function findReadable(mixed $id): ?self
	{
		if (is_string($id) && !self::isValidId($id) && self::routeSegments($id) !== null) {
			$blob = self::findById($id);
			return $blob instanceof self ? $blob : null;
		}

		if (!self::isValidId($id)) {
			return null;
		}

		$blob = self::findById($id);
		if (!$blob || !$blob->mayRead()) {
			return null;
		}

		return $blob;
	}

	private function hasGrant(int $userId): bool
	{
		return (bool) (new \go\core\db\Query())
			->selectSingleValue('userId')
			->from('core_blob_grant')
			->where(['blobId' => $this->id, 'userId' => $userId])
			->andWhere('expiresAt', '>', new DateTime())
			->single();
	}

	/**
	 * The columns that reference this blob, out of {@see getReferences()}
	 *
	 * @return array[] [['table' => 'foo', 'column' => 'blobId']]
	 */
	private function findReferencingColumns(): array
	{
		$query = null;
		foreach (self::getReferences() as $ref) {
			$q = (new \go\core\db\Query())
				->select(go()->getDbConnection()->getPDO()->quote($ref['table']) . ' AS `table`, ' .
					go()->getDbConnection()->getPDO()->quote($ref['column']) . ' AS `column`')
				->from($ref['table'])
				->where($ref['column'], '=', $this->id);

			if (!isset($query)) {
				$query = $q;
			} else {
				$query->union($q);
			}
		}

		if (!isset($query)) {
			return [];
		}

		return $query->fetchMode(\PDO::FETCH_ASSOC)->all();
	}

	/**
	 * Check if the current user may read an entity that references this blob in the given table and column
	 */
	private function mayReadReferencingEntity(string $table, string $column): bool
	{
		if (preg_match('/^core_customfields_attachments_(\d+)$/', $table, $matches)) {
			return $this->mayReadCustomFieldEntity((int) $matches[1], $table);
		}

		foreach (\go\core\jmap\Entity::findEntitiesByTable($table) as $entity) {
			/** @var class-string<\go\core\jmap\Entity> $cls */
			$cls = $entity['cls'];
			foreach ($entity['paths'] as $path) {
				$query = $cls::find();
				if (empty($path)) {
					$alias = $cls::getMapping()->getTable($table)->getAlias();
				} else {
					$query->joinRelation($path);
					$alias = end($path);
				}
				$query->where($alias . '.' . $column, '=', $this->id)
					->limit(self::MAX_ENTITIES_CHECKED);

				foreach ($query as $model) {
					if ($model->hasPermissionLevel(\go\core\model\Acl::LEVEL_READ)) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Attachments custom fields store blobs in a table per field, with the ID of the entity in "modelId"
	 */
	private function mayReadCustomFieldEntity(int $fieldId, string $table): bool
	{
		$field = \go\core\model\Field::findById($fieldId);
		$fieldSet = $field ? \go\core\model\FieldSet::findById($field->fieldSetId) : null;
		$entityType = $fieldSet ? orm\EntityType::findByName($fieldSet->getEntity()) : null;
		if (!$entityType) {
			return false;
		}

		/** @var class-string<orm\Entity> $cls */
		$cls = $entityType->getClassName();

		$ids = (new \go\core\db\Query())
			->selectSingleValue('modelId')
			->from($table)
			->where('blobId', '=', $this->id)
			->limit(self::MAX_ENTITIES_CHECKED)
			->all();

		foreach ($ids as $id) {
			$model = $cls::findById($id);
			if ($model && $model->hasPermissionLevel(\go\core\model\Acl::LEVEL_READ)) {
				return true;
			}
		}

		return false;
	}

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('core_blob', 'b');
	}

	/**
	 * @return MetaData
	 */
	public function getMetaData(): MetaData
	{
		return new MetaData($this);
	}

	protected function insertTableRecord(Table $table, array $record): void
	{
		$stmt = go()->getDbConnection()->insertIgnore($table->getName(), $record);
		if (!$stmt->execute()) {
			throw new Exception("Could not execute insert query");
		}
	}

	protected function internalSave(): bool
	{
		// Also for an existing blob: deduplication gives every creator of the same content the same blob
		$this->grantCurrentUser();

		$path = $this->path();
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0775, true);
		}
		$created = false;
		$movedFrom = null;
		if (!file_exists($path)) {
			if (!empty($this->tmpFile)) {

				$tempFile = new File($this->tmpFile);

				if($this->removeFile) {
					$tempFile->move(new File($path));
					$movedFrom = $this->tmpFile;
				} else if($this->hardLink) {
					try {
						$tempFile->link(new File($path));
					} catch(Exception $e) {
						//ignore
						$tempFile->copy(new File($path));
					}
				} else {
					$tempFile->copy(new File($path));
				}
			} else if (!empty($this->strContent)) {
				file_put_contents($path, $this->strContent);
			}
			$created = is_file($path);
		}

		if (!$created) {
			if (!$this->isNew()) {
				return $this->saveRecord();
			}
			// The file was already there without a committed row: another request may have created it in a transaction
			// that is still open. When that transaction rolls back, it removes the file, also when this save commits a
			// row for it. Once this transaction has ended, write the file again if the row is committed but the file is gone.
			return $this->saveRecordThen(self::restoreMissingFile($this->id, $path, $this->tmpFile, $this->tmpFile ? null : $this->strContent));
		}

		// The row may still be rolled back, by this save or by an outer transaction. Once the outermost
		// transaction has ended, remove the file again if no row was committed for it.
		return $this->saveRecordThen(self::discardCreatedFile($this->id, $path, $movedFrom));
	}

	/**
	 * Saves the row and runs $after once the outermost transaction has ended, or right away without a transaction.
	 */
	private function saveRecordThen(\Closure $after): bool
	{
		$conn = go()->getDbConnection();
		if ($conn->inTransaction()) {
			$conn->afterTransaction($after);
			return $this->saveRecord();
		}

		try {
			return $this->saveRecord();
		} finally {
			$after();
		}
	}

	/**
	 * Removes a file that a save created, unless a blob row references it. A file that was moved from a temporary file
	 * is moved back, so the caller can retry. Runs after the transaction has ended, so it sees every committed row.
	 *
	 * Static, so that a queued callback does not keep the blob and its content in memory.
	 */
	private static function discardCreatedFile(string $id, string $path, ?string $movedFrom): \Closure
	{
		return static function() use ($id, $path, $movedFrom) {
			self::withFileLock($id, static function() use ($id, $path, $movedFrom) {
				if (!is_file($path)) {
					return;
				}
				// Another request may have saved the same content (same sha1) and committed meanwhile.
				if (self::hasCommittedRow($id)) {
					return;
				}
				if (isset($movedFrom) && !file_exists($movedFrom) && rename($path, $movedFrom)) {
					return;
				}
				unlink($path);
			});
		};
	}

	/**
	 * Writes the file of a committed row again when it is missing, because the request that created the file
	 * removed it after its own transaction rolled back. See internalSave().
	 *
	 * Takes the content from the temporary file, or from the string when there is no temporary file.
	 */
	private static function restoreMissingFile(string $id, string $path, ?string $tmpFile, ?string $strContent): \Closure
	{
		return static function() use ($id, $path, $tmpFile, $strContent) {
			self::withFileLock($id, static function() use ($id, $path, $tmpFile, $strContent) {
				if (is_file($path) || !self::hasCommittedRow($id)) {
					return;
				}
				if (!is_dir(dirname($path))) {
					mkdir(dirname($path), 0775, true);
				}
				if (isset($tmpFile) && is_file($tmpFile)) {
					copy($tmpFile, $path);
				} else if (isset($strContent)) {
					file_put_contents($path, $strContent);
				} else {
					throw new Exception("The file of blob " . $id . " is missing and its content is no longer available");
				}
			});
		};
	}

	private static function hasCommittedRow(string $id): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('core_blob')->where('id', '=', $id)->single();
	}

	/**
	 * Runs $fn while holding a database lock on the blob id, so that removing a file in discardCreatedFile() and
	 * writing it again in restoreMissingFile() don't interleave. A database lock, because the requests may run on
	 * different web servers that share the data folder.
	 *
	 * @throws Exception when the lock is not acquired within 10 seconds
	 */
	private static function withFileLock(string $id, \Closure $fn): void
	{
		$pdo = go()->getDbConnection()->getPDO();
		$name = 'go_blob_' . $id;
		$lock = $pdo->prepare("SELECT GET_LOCK(?, 10)");
		$lock->execute([$name]);
		if ((int) $lock->fetchColumn() !== 1) {
			throw new Exception("Could not lock the file of blob " . $id);
		}
		try {
			$fn();
		} finally {
			$pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$name]);
		}
	}

	private function saveRecord(): bool
	{
		if (!$this->keepStoredMetaData || $this->isNew()) {
			return parent::internalSave();
		}

		// An existing blob found by its content keeps its stored name, type and date. The caller still sees its own.
		$own = [];
		foreach (['name', 'type', 'modifiedAt'] as $prop) {
			if ($this->isModified($prop)) {
				$own[$prop] = $this->$prop;
				$this->$prop = $this->getOldValue($prop);
			}
		}
		$success = parent::internalSave();
		foreach ($own as $prop => $value) {
			$this->$prop = $value;
		}
		return $success;
	}

	/**
	 * Checks if blob is in use. If it's used it will not delete but return true.
	 * It will remove the file on disk.
	 *
	 * @param Query $query
	 * @return boolean
	 * @throws SaveException
	 * @throws Exception
	 */
	protected static function internalDelete(Query $query): bool
	{
		$ids = [];
		$paths = [];

		$blobs = Blob::find()->mergeWith($query);

		foreach($blobs as $blob) {
			if($blob->id != go()->getSettings()->logoId && $blob->id != go()->getSettings()->logoIdDark) {
				$ids[] = $blob->id;
				$paths[] = $blob->path();
			}
		}

		if(empty($ids)) {
			go()->debug("No blobs to delete");
			return true;
		}

		//for performance use Id's gathered above
		$justIds = (new Query)->where(['id' => $ids]);
		if(parent::internalDelete($justIds)) {

			foreach($paths as $path) {
				if(is_file($path)) {
					unlink($path);

					go()->debug("GC unlink blob: " . $path);
				}
			}
			return true;
		}	
		
		return false;
	}

	/**
	 * Return file system path of blob data
	 *
	 * @return string
	 * @throws Exception
	 */
	public function path(): string
	{
		return self::buildPath($this->id);
	}

	/**
	 * Find a blob by its ID, or by an ID that routes to a module
	 *
	 * A routed ID ({@see routeSegments()}), like "community-email-part-8421-2_1", calls the method "blob" + method of the
	 * module with the other segments as arguments: Module::blobPart("8421", "2_1"). It returns a stored blob, so code that
	 * takes a blob ID, like attachments and imports, also takes the parts of an e-mail. The method checks the permissions:
	 * it can be called by every user with any arguments.
	 *
	 * @param string|int|null $id
	 * @param string[] $properties
	 * @param bool $readOnly
	 * @return ?static
	 * @throws Exception
	 */
	public static function findById(string|int|null $id, array $properties = [], bool $readOnly = false): ?orm\Entity
	{
		if (is_string($id) && ($segments = self::routeSegments($id)) !== null) {
			$blob = self::fromRoute($segments);
			if (!isset($blob)) {
				return null;
			}
			$id = $blob->id;
		}
		return parent::findById($id, $properties, $readOnly);
	}

	/**
	 * The blob of a route: "package-module-method-arg..."
	 *
	 * @param string[] $segments
	 * @throws Exception
	 */
	private static function fromRoute(array $segments): ?Blob
	{
		[$package, $module, $method] = array_pad(array_splice($segments, 0, 3), 3, '');
		// the slash form allows any characters
		if (!preg_match('/^\w+$/', $method)) {
			return null;
		}
		$cls = \go\core\Module::findClassForRequest($package, $module);
		// an encoded business module without a license stops PHP when its other classes load
		$instance = isset($cls) ? $cls::get() : null;
		$method = 'blob' . $method;
		if (!isset($instance) || !$instance->isAvailable() || !is_callable([$instance, $method])) {
			return null;
		}

		try {
			// package and module are identifiers of an installed module, and the method starts with "blob"
			// nosemgrep: tainted-callable, go-class-from-request
			$blob = call_user_func_array([$instance, $method], array_values($segments));
		} catch (\ArgumentCountError|\TypeError $e) {
			// clients can give any number and kind of arguments
			return null;
		}
		return $blob instanceof self && !$blob->isNew() ? $blob : null;
	}

	/**
	 * The segments of a blob ID that routes to a download method of a module, see api/download.php
	 *
	 * A route is "package/module/method/arg..." or, in the characters JMAP allows in an ID (RFC 8620), the same with
	 * "-" as divider: "community-email-part-8421-2_1" calls Module::downloadPart("8421", "2_1"). In that form the
	 * arguments can't hold a "-"; callers that need one use the slash form.
	 *
	 * @return string[]|null Null when the ID is no route, like the SHA-1 of a stored blob
	 */
	public static function routeSegments(string $id): ?array
	{
		if (str_contains($id, '/')) {
			return explode('/', $id);
		}
		if (self::isValidId($id) || !str_contains($id, '-') || !preg_match('/^[A-Za-z0-9_-]+\z/', $id)) {
			return null;
		}
		return explode('-', $id);
	}

	/**
	 * Check if the value has the format of a blob ID, a SHA-1 hash in lowercase hex.
	 *
	 * @param mixed $id
	 * @return bool
	 */
	public static function isValidId(mixed $id): bool
	{
		return is_string($id) && preg_match('/^[a-f0-9]{40}\z/', $id) === 1;
	}

	/**
	 * Get the path of a blob in the data folder.
	 *
	 * Blob IDs are SHA-1 hashes. Other values are refused because callers may pass IDs from the client and something
	 * like "../../etc/passwd" would point outside the blob folder.
	 *
	 * @param string $id
	 * @return string
	 * @throws InvalidArgumentException When the ID is not a SHA-1 hash
	 * @throws Exception
	 */
	static function buildPath(string $id): string
	{
		if (!self::isValidId($id)) {
			throw new InvalidArgumentException("Invalid blob ID");
		}

		$dir = substr($id,0,2) . DIRECTORY_SEPARATOR .substr($id,2,2). DIRECTORY_SEPARATOR;
		return go()->getDataFolder()->getPath() . DIRECTORY_SEPARATOR . 'data'. DIRECTORY_SEPARATOR . $dir . $id;
	}

	/**
	 * Get blob data as file system file object
	 *
	 * @return File
	 * @throws Exception
	 */
	public function getFile(): File
	{
		return new File($this->path());
	}
	
	/**
	 * Get a blob URL
	 * 
	 * @param string $blobId
	 * @return string
	 */
	public static function url(string $blobId, $relative = false): string
	{
		return ($relative ? Extjs3::get()->getRelativeUrl() : go()->getSettings()->URL) . 'api/download.php?blob=' . $blobId;
	}

	/**
	 * Parse blob id's inserted as images or links in HTML or Markdown content.
	 *
	 * Finds blob download URL's and data-blob-id attributes. eg.
	 *
	 * ```
	 * <img src="https://example.com/api/download.php?blob=<blobId>">
	 * <img data-blob-id="<blobId>" src="...">
	 * ![image.png](https://example.com/api/download.php?blob=<blobId>)
	 * ```
	 *
	 * @param ?string $content HTML or Markdown
	 * @param bool $checkIfExists Verify if the blob exists in the database
	 * @return string[] Array of blob ID's
	 */
	public static function parse(?string $content, bool $checkIfExists = false): array
	{
		if(empty($content)) {
			return [];
		}

		// blob ID's are SHA1 hashes. The ";" is for HTML encoded URL's with "&amp;blob=".
		if(!preg_match_all('/(?:[?&;]blob=|data-blob-id=")([a-f0-9]{40})(?![a-f0-9])/i', $content, $matches)) {
			return [];
		}

		$blobIds = array_values(array_unique(array_map('strtolower', $matches[1])));

		if($checkIfExists) {
			$blobIds = array_values(array_filter($blobIds, function($blobId) {
				return Blob::exists($blobId);
			}));
		}
		return $blobIds;
	}

	/**
	 * @deprecated Use {@see parse()}
	 */
	public static function parseFromHtml(?string $html, bool $checkIfExists = false): array
	{
		return self::parse($html, $checkIfExists);
	}

	public static function parseTmpFilesFromHtml(?string &$html) {
		if(empty($html)) {
			return [];
		}

		$blobs = [];

		if(preg_match_all('/<img [^>]*src="(.*core\/downloadTempFile[^>]+path=([^"&]+)[^"]*)"/', $html, $matches)) {
			for($i = 0; $i < count($matches[0]); $i ++) {
				$file =go()->getTmpFolder()->getFile(go()->getUserId().'/'.urldecode($matches[2][$i]));
				if($file->exists()) {
					$blob = self::fromFile($file, true);
					$blob->save();
					$html = str_replace($matches[1][$i], self::url($blob->id), $html);
					$blobs[] = $blob->id;
				}
			}
		}

		return $blobs;

	}

	/**
	 * Find image tags with a blobId download URL in "src" and replace them with a
	 * new "src" attribute.
	 *
	 * Useful when attaching inline images for example:
	 *
	 * ````
	 * $blobIds = \go\core\fs\Blob::parse($body);
	 * foreach($blobIds as $blobId) {
	 *  $blob = \go\core\fs\Blob::findById($blobId);
	 *
	 *  $img = Attachment::fromPath($blob->getFile()->getPath());
	 *  $img->setContentType($blob->type);
	 *  $contentId = $this->embed($img);
	 *  $body = \go\core\fs\Blob::replaceSrcInHtml($body, $blobId, $contentId);
	 * }
	 *
	 * @param string $html The HTML subject
	 * @param string $blobId The blob ID to find and replace
	 * @param string $src
	 * @return string Replaced HTML
	 */
	public static function replaceSrcInHtml(string $html, string $blobId, string $src): string
	{
//		$replaced =  preg_replace('/(<img [^>]*src=")[^>]*blob='.$blobId.'("[^>]*>)/i', '$1'.$src.'$2', $html);

		return preg_replace_callback('/<img [^>]*' . $blobId . '[^>]*>/i', function($matches) use ($src) {
			return preg_replace('/src="[^"]*"/i', 'src="' .$src .'"', $matches[0]);
		}, $html);
	}

	/**
	 * Output for download
	 *
	 * HTML, SVG and XML are always downloaded and sent as text/plain, unless the browser loads them as an image. See
	 * {@see Response::downloadContentType()}.
	 *
	 * @param bool $inline Show the file inside the browser
	 * @param string|null $fetchDest Destination the file is loaded for, like "image". Defaults to the
	 *   "Sec-Fetch-Dest" request header. Pass "image" for a file that is only used as an image, like the logo, so it
	 *   also shows in browsers that don't send the header.
	 * @throws Exception
	 */
	public function output(bool $inline = false, ?string $fetchDest = null): void
	{
		$this->getFile()->output(true, true, $this->getOutputHeaders($inline, $fetchDest));
	}

	/**
	 * HTTP headers that {@see output()} sends
	 *
	 * @param bool $inline Show the file inside the browser
	 * @param string|null $fetchDest Destination the file is loaded for, see {@see output()}
	 * @return array<string, string> header name => value
	 */
	public function getOutputHeaders(bool $inline = false, ?string $fetchDest = null): array
	{
		// prevent html to render on same domain having access to all global JS stuff.
		// Decide this on the real type: the type that is sent can be text/plain, which looks safe.
		$safe = Response::isSafeInlineContentType($this->type);
		$disp = $inline && $safe ? 'inline' : 'attachment';

		$headers = [
			'ETag' => $this->id,
			'Content-Type' => Response::downloadContentType($this->type, $fetchDest ?? Request::get()->getHeader('Sec-Fetch-Dest')),
			"Expires" => (new DateTime("1 year"))->format("D, j M Y H:i:s"),
			'Content-Disposition' => Response::contentDisposition($disp, (string) $this->name)
		];

		if(!$safe) {
			$headers['Vary'] = 'Sec-Fetch-Dest';
		}

		return $headers;
	}

	public static function atypicalApiProperties(): array
	{
		return array_merge(parent::atypicalApiProperties(), ['file']);
	}


	/**
	 * Iterates all blobs on disk and checks if they are in the database. Meant to run by hand (core/System/checkBlobs),
	 * not by the garbage collection: it walks every file in the data folder.
	 *
	 * @param bool $delete Delete the files without a row
	 * @param int $minAgeHours Only delete files older than this, so that a file whose row is still being written is kept
	 * @return void
	 * @throws Exception
	 */
	public static function removeMissingFromFilesystem(bool $delete = false, int $minAgeHours = 24): void
	{
		$folder = go()->getDataFolder()->getFolder("data");
		$cutoff = time() - $minAgeHours * 3600;

		$batch = [];
		foreach($folder->getFolders() as $level1) {
			foreach($level1->getFolders() as $level2) {
				foreach($level2->getFiles() as $file) {
					$batch[$file->getName()] = $file;
					if(count($batch) == 500) {
						self::checkFilesOnDisk($batch, $delete, $cutoff);
						$batch = [];
					}
				}
			}
		}
		self::checkFilesOnDisk($batch, $delete, $cutoff);
	}

	/**
	 * @param File[] $files indexed by file name
	 */
	private static function checkFilesOnDisk(array $files, bool $delete, int $cutoff): void
	{
		$ids = array_values(array_filter(array_map('strval', array_keys($files)), [self::class, 'isValidId']));
		// One query for the batch instead of loading an entity for every file
		$found = empty($ids) ? [] : array_flip(go()->getDbConnection()
			->selectSingleValue('id')
			->from('core_blob')
			->where('id', 'IN', $ids)
			->all());

		foreach($files as $name => $file) {
			$name = (string) $name;
			if(!self::isValidId($name)) {
				// Not a blob file. Leave it alone.
				echo $name . ": not a blob\n";
				continue;
			}

			$blobExists = isset($found[$name]);
			echo $name . ": " . ($blobExists ? "found" : "NOT FOUND");

			// Skip young files: a request may be between writing the file and committing the row.
			// ctime, not mtime: a moved or hard-linked file keeps the mtime of its source.
			// The file may be gone by now: a transaction that just ended can remove its own file.
			$ctime = @filectime($file->getPath());
			if(!$blobExists && $delete && $ctime !== false && $ctime <= $cutoff) {
				$file->delete();
			}

			echo "\n";
		}
	}
}
