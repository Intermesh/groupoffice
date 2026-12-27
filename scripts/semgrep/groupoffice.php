<?php
// Test cases for groupoffice.yml. Run with: semgrep --test scripts/semgrep
// "ruleid: x" means the next line must match rule x, "ok: x" means it must not.

namespace go\modules\community\test\controller;

use go\core\Controller;
use go\core\exception\Forbidden;
use GO;

class Test extends Controller
{
	public function clientIp()
	{
		// ruleid: go-client-ip-from-forwarded-header
		$ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
		// ruleid: go-client-ip-from-forwarded-header
		$ip = $_SERVER['HTTP_X_REAL_IP'];
		// ruleid: go-client-ip-from-remote-addr
		$ip = $_SERVER['REMOTE_ADDR'];
		// ok: go-client-ip-from-remote-addr
		$ip = go()->getRequest()->getRemoteIpAddress();
	}

	public function code($params)
	{
		// ruleid: go-eval
		eval($params['code']);

		// ruleid: go-include-from-data-folder
		require go()->getDataFolder()->getPath() . '/language/en.php';
		$path = go()->getConfig()['file_storage_path'] . 'x.php';
		// ruleid: go-include-from-data-folder
		include $path;
		// ok: go-include-from-data-folder
		require __DIR__ . '/en.php';

		// ruleid: go-unserialize-objects
		$v = unserialize($params['v']);
		// ok: go-unserialize-objects
		$v = unserialize($params['v'], ['allowed_classes' => false]);
	}

	public function sql($params)
	{
		$db = go()->getDbConnection();
		// ruleid: go-sql-from-request
		$db->select('*')->from('core_user')->where("username = '" . $params['username'] . "'");
		// ruleid: go-sql-from-request
		$db->query("SELECT * FROM core_user WHERE id = " . $params['id']);
		// ruleid: go-sql-from-request
		$db->select('*')->from('core_user')->where($params['column'], '=', 1);
		// ok: go-sql-from-request
		$db->select('*')->from('core_user')->where('username', '=', $params['username']);
		// ok: go-sql-from-request
		$db->select('*')->from('core_user')->where(['username' => $params['username']]);
		// ok: go-sql-from-request
		$db->query("SELECT * FROM core_user WHERE id = " . (int) $params['id']);
		// ruleid: go-sql-from-request
		$criteria->addRawCondition($params['field'], '1');
		// Both values of addRawCondition() are put in the SQL
		// ruleid: go-sql-from-request
		$criteria->addRawCondition('FROM_UNIXTIME(t.btime, "%Y%m")', $params['year'] . $params['month']);
		// ok: go-sql-from-request
		$criteria->addRawCondition('FROM_UNIXTIME(t.btime, "%Y")', (int) $params['year']);
		// ok: go-sql-from-request
		$db->select('*')->from('core_user')->where((new Criteria)->where('email', 'LIKE', '%' . $params['q'] . '%')->orWhere('displayName', 'LIKE', '%' . $params['q'] . '%'));
	}

	public function classes($params)
	{
		$cls = $params['class'];
		// ruleid: go-class-from-request
		$o = new $cls();
		// ruleid: go-class-from-request
		$cls::create();
		$method = $params['method'];
		// ruleid: go-class-from-request
		$this->$method();
		// ruleid: go-class-from-request
		call_user_func($params['callback']);

		$entityType = \go\core\orm\EntityType::findByName($params['entity']);
		$entityCls = $entityType->getClassName();
		// ok: go-class-from-request
		$entityCls::find();

		// ruleid: go-entity-from-params-without-acl
		$user = \go\core\model\User::findById($params['id']);
		// ok: go-class-from-request
		$user->save();
	}

	public function shell($params)
	{
		// ruleid: go-shell-from-request
		exec('zip -r out.zip ' . $params['file']);
		// ok: go-shell-from-request
		exec('zip -r out.zip -- ' . escapeshellarg($params['file']));
	}

	public function shellFromHeader()
	{
		$cmd = 'php oninstall.php ' . explode(':', $_SERVER['HTTP_HOST'])[0];
		// ruleid: go-shell-from-request
		exec($cmd, $output, $ret);
		// ruleid: go-shell-from-request
		exec('php oninstall.php ' . $_SERVER['SERVER_NAME']);

		$safe = 'php oninstall.php ' . escapeshellarg(explode(':', $_SERVER['HTTP_HOST'])[0]);
		// ok: go-shell-from-request
		exec($safe, $output, $ret);
		// Set by the server, not by the client
		// ok: go-shell-from-request
		exec('ls ' . $_SERVER['DOCUMENT_ROOT']);
	}

	public function paths($params)
	{
		// ruleid: go-path-from-request
		file_put_contents('/tmp/' . $params['name'], 'x');
		// ruleid: go-path-from-request
		$file = go()->getTmpFolder()->getFile($params['name']);
		// ok: go-path-from-request
		file_put_contents('/tmp/' . basename($params['name']), 'x');
		// ok: go-path-from-request
		$file = fopen($_FILES['upload']['tmp_name'], 'r');
	}

	public function imap($params, $imap)
	{
		// ruleid: go-imap-command-from-request
		$imap->send_command('SEARCH TEXT "' . $params['query'] . '"' . "\r\n");
	}

	public function guards($params)
	{
		if (!go()->getAuthState()->isAdmin()) {
			// ruleid: go-exception-not-thrown
			new Forbidden("Only admins");
		}
		if (!go()->getAuthState()->isAdmin()) {
			// ok: go-exception-not-thrown
			throw new Forbidden("Only admins");
		}
		// ok: go-exception-not-thrown
		$e = new \Exception("x");
		// ok: go-exception-not-thrown
		$this->exceptionHandler(new ErrorException("x"));
		// ok: go-exception-not-thrown
		handle(new \Exception("x"));
	}

	public function aclBypassNotRestored()
	{
		// ruleid: go-acl-bypass-not-restored
		GO::$ignoreAclPermissions = true;
		$this->doSomething();
	}

	public function aclBypassRestored()
	{
		// ok: go-acl-bypass-not-restored
		$old = GO::setIgnoreAclPermissions(true);
		try {
			$this->doSomething();
		} finally {
			GO::setIgnoreAclPermissions($old);
		}
	}

	public function aclBypassRestoredInFinallyWithCatch($ignore)
	{
		$old = null;
		try {
			if ($ignore) {
				// ok: go-acl-bypass-not-restored
				$old = GO::setIgnoreAclPermissions(true);
			}
			$this->doSomething();
		} catch (\Exception $e) {
			$this->handle($e);
		} finally {
			if (isset($old))
				GO::setIgnoreAclPermissions($old);
		}
	}

	public function aclBypassFinallyWithoutRestore()
	{
		try {
			// ruleid: go-acl-bypass-not-restored
			$old = GO::setIgnoreAclPermissions(true);
			$this->doSomething();
		} finally {
			$this->cleanup();
		}
	}

	public function aclBypassPropertyRestored()
	{
		$old = GO::$ignoreAclPermissions;
		// ok: go-acl-bypass-not-restored
		GO::$ignoreAclPermissions = true;
		$this->doSomething();
		GO::$ignoreAclPermissions = $old;
	}
}

class SetterModel extends \go\core\orm\Entity
{
	private $pending;

	public function setDefaultGroups(array $groups)
	{
		// ruleid: go-setter-persists
		go()->getDbConnection()->exec("DELETE FROM core_group_default_group");
		foreach ($groups as $groupId) {
			// ruleid: go-setter-persists
			go()->getDbConnection()->insert("core_group_default_group", ['groupId' => $groupId])->execute();
		}
	}

	public function setEntities($entities)
	{
		// ruleid: go-setter-persists
		\go\core\model\Group::entityType()->setDefaultAcl($entities);
	}

	public function setTemplate($values)
	{
		// ruleid: go-setter-persists
		$this->getTemplate()->setValues($values)->save();
	}

	public function setStaged($values)
	{
		// ok: go-setter-persists
		$this->pending = $values;
	}

	protected function internalSave(): bool
	{
		// ok: go-setter-persists
		go()->getDbConnection()->exec("DELETE FROM core_group_default_group");
		return parent::internalSave();
	}
}


// Base classes and exceptions written with their namespace must match too
class LegacyTest extends \GO\Base\Controller\AbstractModelController
{
	protected function actionRequest($params)
	{
		$db = go()->getDbConnection();
		// ruleid: go-sql-from-request
		$db->query("SELECT * FROM core_user WHERE id = " . $params['id']);

		$cls = $params['class'];
		// ruleid: go-class-from-request
		$o = new $cls();

		// ruleid: go-shell-from-request
		exec('zip -r out.zip ' . $params['file']);

		// ruleid: go-path-from-request
		file_put_contents('/tmp/' . $params['name'], 'x');

		// ruleid: go-imap-command-from-request
		$params['imap']->send_command('SEARCH TEXT "' . $params['query'] . '"' . "\r\n");

		if (!go()->getAuthState()->isAdmin()) {
			// ruleid: go-exception-not-thrown
			new \go\core\exception\Forbidden("Only admins");
		}
		if (!go()->getAuthState()->isAdmin()) {
			// ruleid: go-exception-not-thrown
			new \GO\Base\Exception\AccessDenied();
		}
	}
}


class EntityFromParamsTest extends \go\core\jmap\EntityController
{
	protected function entityClass(): string
	{
		return \go\modules\community\notes\model\Note::class;
	}

	public function unchecked($params)
	{
		// ruleid: go-entity-from-params-without-acl
		$note = \go\modules\community\notes\model\Note::findById($params['id']);
		// ruleid: go-entity-from-params-without-acl
		$notes = Note::findByIds($params['ids']);
		// ruleid: go-entity-from-params-without-acl
		$debtor = Debtor::findById($params['businessId'] . '-' . $params['contactId']);
		// ok: go-entity-from-params-without-acl
		$blob = \go\core\fs\Blob::findById($params['blobId']);
		// ok: go-entity-from-params-without-acl
		$note = $this->getEntity($params['id']);
	}

	public function copiedToVariable($params)
	{
		$id = $params['id'];
		// ruleid: go-entity-from-params-without-acl
		$note = Note::findById($id);
		return $note;
	}

	public function copiedWithCast($params)
	{
		$id = (int) ($params['id'] ?? 0);
		// ruleid: go-entity-from-params-without-acl
		return Note::findById($id);
	}

	public function derivedId($params)
	{
		$note = $this->getEntity($params['id']);
		// ok: go-entity-from-params-without-acl
		return User::findById($note->createdBy);
	}

	public function copiedToVariableAndChecked($params)
	{
		$id = $params['id'];
		// ok: go-entity-from-params-without-acl
		$note = Note::findById($id);
		if (!$note->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new Forbidden();
		}
		return $note;
	}

	public function checked($params)
	{
		// ok: go-entity-from-params-without-acl
		$note = Note::findById($params['id']);
		if (!$note || !$note->hasPermissionLevel(Acl::LEVEL_WRITE)) {
			throw new Forbidden();
		}
		return $note;
	}

	public function checkedWithCan($params)
	{
		// ok: go-entity-from-params-without-acl
		$note = Note::findById($params['id']);
		if (!$this->canUpdate($note)) {
			throw new Forbidden();
		}
	}

	public function adminOnly($params)
	{
		if (!go()->getAuthState()->isAdmin()) {
			throw new Forbidden();
		}
		// ok: go-entity-from-params-without-acl
		$user = User::findById($params['userId']);
	}

	public function lookAlikeAddress($email)
	{
		// ruleid: go-user-by-email-without-exact-match
		$user = User::find()->where(['email' => $email])->single();
		// ruleid: go-user-by-email-without-exact-match
		$user = User::find(['id'])->where('email', '=', $email)->single();
		// ok: go-user-by-email-without-exact-match
		$contact = Contact::find()->where(['email' => $email])->single();
		// ok: go-user-by-email-without-exact-match
		$user = User::find()->where(['id' => $email])->single();
	}

	public function lookAlikeRecoveryAddress($email)
	{
		// ruleid: go-user-by-email-without-exact-match
		User::find()->where(['username' => $email])->orWhere(['recoveryEmail' => $email])->single()->sendRecoveryMail($email);
	}

	public function lookAlikeAddressInSteps($username, $email)
	{
		$query = User::find(['id'])->where(['username' => $username]);
		if (!empty($email)) {
			// ruleid: go-user-by-email-without-exact-match
			$query->orWhere(['email' => $email]);
		}
		return $query->single();
	}

	public function exactAddress($email)
	{
		// ok: go-user-by-email-without-exact-match
		$user = User::find()->where(['email' => $email])->single();
		if (!$user || !Util::isSameAddress($user->email, $email)) {
			throw new Forbidden();
		}
	}

	public static function onTaskDelete(\go\core\orm\Query $query)
	{
		// ruleid: go-delete-query-single
		$task = Task::find()->mergeWith(clone $query)->single();
		// ruleid: go-delete-query-single
		$id = Task::find()->mergeWith(clone $query)->selectSingleValue('id')->single();

		$tasks = Task::find()->mergeWith(clone $query);
		// ruleid: go-delete-query-single
		$task = $tasks->single();

		// ok: go-delete-query-single
		$ids = Task::find()->mergeWith(clone $query)->selectSingleValue('id')->all();
		// ok: go-delete-query-single
		$count = Task::find()->mergeWith(clone $query)->selectSingleValue('count(*)')->single();
		// ok: go-delete-query-single
		foreach (Task::find()->mergeWith(clone $query) as $task) {
		}
	}
}


// Stored XSS: the tree shows the text of a node as HTML
class XssTreeTest extends \GO\Base\Controller\AbstractController
{
	protected function actionTree($params)
	{
		$folder = \GO\Files\Model\Folder::model()->findByPk(1);

		// ruleid: go-xss-tree-node-text
		$node = array(
			'text' => $folder->name,
			'id' => $folder->id
		);

		// ruleid: go-xss-tree-node-text
		$node = ['id' => $folder->id, 'text' => $folder->name, 'leaf' => true];

		// ruleid: go-xss-tree-node-text
		$node['text'] = $folder->name;

		// ok: go-xss-tree-node-text
		$node = ['id' => $folder->id, 'text' => htmlspecialchars($folder->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')];

		// ok: go-xss-tree-node-text
		$node['text'] = \GO::t("Shared", "files");

		// ok: go-xss-tree-node-text
		$column = new \GO\Base\Util\PdfTableColumn(array('text' => $folder->name));

		return $node;
	}

	protected function formatColumns(\GO\Base\Data\ColumnModel $columnModel)
	{
		// ruleid: go-xss-format-column-closure
		$columnModel->formatColumn('comments', function($model) { return $model->comments; });

		// ruleid: go-xss-format-column-closure
		$columnModel->formatColumn('user', function($model) { return $model->user->name; });

		// ok: go-xss-format-column-closure
		$columnModel->formatColumn('comments', function($model) { return \GO\Base\Util\StringHelper::encodeHtml($model->comments); });

		// ok: go-xss-format-column-closure
		$columnModel->formatColumn('comments', '$model->comments');
	}
}

class OwnedThing extends \go\core\acl\model\AclOwnerEntity
{
	protected $ownerId;
	protected $userId;
	protected $color;

	// ruleid: go-ownership-setter
	public function setOwnerId($id)
	{
		$this->ownerId = $id;
	}

	// ok: go-ownership-setter
	public function setUserId($id)
	{
		if (go()->getAuthState()->isAdmin()) {
			$this->userId = $id;
		}
	}

	// ok: go-ownership-setter
	public function setCreatedBy($id)
	{
		if (!$this->hasPermissionLevel(\go\core\model\Acl::LEVEL_MANAGE)) {
			throw new Forbidden();
		}
		$this->createdBy = $id;
	}

	// ok: go-ownership-setter
	public function setColor($color)
	{
		$this->color = $color;
	}
}

class AuditLog extends \go\core\jmap\EntityController
{
	// ruleid: go-set-on-server-entity
	public function set($params)
	{
		return $this->defaultSet($params);
	}
}

class Principal extends \go\core\jmap\EntityController
{
	// ok: go-set-on-server-entity
	public function set($params)
	{
		throw new Forbidden();
	}
}

class Note extends \go\core\jmap\EntityController
{
	// ok: go-set-on-server-entity
	public function set($params)
	{
		return $this->defaultSet($params);
	}
}
