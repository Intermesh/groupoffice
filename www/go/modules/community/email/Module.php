<?php

namespace go\modules\community\email;

use Exception;
use go\core;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\http\Request;
use go\core\http\Response;
use go\core\imap\SinglePart;
use go\core\imap\Streamer;
use go\core\Installer;
use go\core\model\Acl;
use go\core\model\CronJobSchedule;
use go\core\model\Group;
use go\core\model\Module as ModuleModel;
use go\core\model\Permission;
use go\core\model\User;
use go\core\orm\Mapping;
use go\core\orm\Property;
use go\core\orm\exception\SaveException;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\body\EmailParser;
use go\modules\community\email\body\NotParsable;
use go\modules\community\email\model;
use go\modules\community\email\model\EmailAccount;

/**
 * E-mail accounts and identities through JMAP, with an index of the mailboxes and messages on the IMAP servers
 *
 * The module owns the tables em_accounts, em_aliases, em_links and em_labels. The old e-mail module (legacy "email")
 * still uses them and depends on this module, so they are kept when the old module is uninstalled.
 *
 * "mayManage" only allows changing the module settings and permissions, "mayChangeAccounts" allows creating e-mail
 * accounts and changing their server settings and identities. The old module uses "mayChangeAccounts" of this module
 * too. When an upgrade installs this module, it gets the permissions of the old module once, see {@see beforeInstall()}.
 */
class Module extends core\Module
{
	/**
	 * The tables that this module shares with the old e-mail module
	 */
	const SHARED_TABLES = ['em_accounts', 'em_aliases', 'em_links', 'em_labels'];

	public function getAuthor(): string
	{
		return "Intermesh BV";
	}

	public function autoInstall(): bool
	{
		return true;
	}

	public static function getCategory(): string
	{
		return go()->t("E-mail", static::getPackage(), static::getName());
	}

	/**
	 * Only add new rights at the end. The bits are the same as the ones of the old module.
	 */
	protected function rights(): array
	{
		return ['mayManage', 'mayChangeAccounts'];
	}

	/**
	 * The model of the old e-mail module, or null when it isn't installed
	 */
	private static function findLegacyModule(): ?array
	{
		return go()->getDbConnection()
			->select('id, shadowAclId')
			->from('core_module')
			->where(['name' => 'email', 'package' => null])
			->single() ?: null;
	}

	/**
	 * Copy the permissions of a module to this module while it's installed
	 *
	 * @param int $fromModuleId
	 * @param ModuleModel $to The new model of this module
	 */
	private static function copyPermissions(int $fromModuleId, ModuleModel $to): void
	{
		$rights = go()->getDbConnection()
			->select('groupId, rights')
			->from('core_permission')
			->where(['moduleId' => $fromModuleId])
			->all();

		$to->permissions = [];
		foreach ($rights as $r) {
			$to->permissions[$r['groupId']] = self::createPermission($to, (int) $r['rights']);
		}
	}

	/**
	 * A permission with the same rights bits. The old module stored "mayManage" in bit 1 and "mayChangeAccounts" in
	 * bit 2 too.
	 */
	private static function createPermission(ModuleModel $module, int $bits): Permission
	{
		$names = [];
		foreach (static::get()->getRights() as $name => $bit) {
			$names[$name] = (bool) ($bits & $bit);
		}
		return (new Permission($module))->setRights($names);
	}

	protected function beforeInstall(ModuleModel $model): bool
	{
		$legacy = self::findLegacyModule();
		if ($legacy) {
			// installed by an upgrade: the same users get the same rights
			self::copyPermissions((int) $legacy['id'], $model);
		} else {
			// a new installation, where the old module will give the internal group access too
			$model->permissions[Group::ID_INTERNAL] = self::createPermission($model, 0);
		}

		return parent::beforeInstall($model);
	}

	public function defineListeners()
	{
		User::on(Property::EVENT_MAPPING, static::class, 'onMap');
		go()->getInstaller()->on(Installer::EVENT_UPGRADE, static::class, 'onUpgrade');

		// E-mail tools for AI assistants, only when the MCP server module is available
		if (\go\modules\community\mcp\Module::get()->isAvailable()) {
			\go\modules\community\mcp\Server::on(\go\modules\community\mcp\Server::EVENT_TOOL_PROVIDERS, static::class, 'onMcpToolProviders');
		}
	}

	/**
	 * Add the e-mail tools to the MCP server
	 */
	public static function onMcpToolProviders(\go\core\util\ArrayObject $providers): void
	{
		$providers[] = new mcp\EmailToolProvider();
	}

	/**
	 * The e-mail settings of a user, see {@see model\UserSettings}
	 */
	public static function onMap(Mapping $mapping): void
	{
		$mapping->addHasOne('mailSettings', model\UserSettings::class, ['id' => 'userId'], true);
	}

	/**
	 * Each user makes templates of their own, which they may share, like in the old module
	 */
	public function emailTemplatesHaveAcl(): bool
	{
		return true;
	}

	protected function afterInstall(ModuleModel $model): bool
	{
		self::createSyncCronJob($model->id);
		model\UserSettings::copyLegacyChoice();
		model\UserSettings::copyLegacyNotify();
		install\CopyLegacyAccountOrder::run();
		model\UserSettings::copyLegacySkipUnknown();
		// An upgrade from an older version installs this module in an update of the old e-mail module, before the core
		// update that lets e-mail templates have permissions: then the templates are copied after the upgrade.
		if (self::templatesHaveAcl()) {
			install\MigrateLegacyTemplates::run();
		}
		return parent::afterInstall($model);
	}

	/**
	 * Copy the templates of the old module after an upgrade that installed this module, see {@see afterInstall()}
	 *
	 * Only while nothing was copied, so a default template that a user changed later isn't set again on every upgrade.
	 *
	 * @throws SaveException
	 */
	public static function onUpgrade(): void
	{
		if (!self::templatesHaveAcl() || !go()->getDatabase()->hasTable('email_legacy_template')
			|| go()->getDbConnection()->selectSingleValue('legacyTemplateId')->from('email_legacy_template')->single() !== null) {
			return;
		}
		$count = install\MigrateLegacyTemplates::run();
		if ($count) {
			echo "Copied " . $count . " e-mail templates of the old e-mail module\n";
		}
	}

	private static function templatesHaveAcl(): bool
	{
		return go()->getDatabase()->getTable('core_email_template')->hasColumn('aclId');
	}

	/**
	 * Schedule {@see cron\Sync} every minute, unless it's scheduled already
	 *
	 * @throws Exception
	 */
	public static function createSyncCronJob(int $moduleId): void
	{
		if (CronJobSchedule::find()->where(['moduleId' => $moduleId, 'name' => 'Sync'])->single()) {
			return;
		}

		$cron = new CronJobSchedule();
		$cron->moduleId = (string) $moduleId;
		$cron->name = "Sync";
		$cron->expression = "* * * * *";
		$cron->description = "Sync e-mail accounts";
		if (!$cron->save()) {
			throw new SaveException($cron);
		}
	}

	/**
	 * Download a part of a message, like an attachment or an inline image
	 *
	 * The blob ID is "community-email-part-<emailId>-<section>", see {@see EmailBodyReader::partBlobId()}. Parts
	 * that the browser could run, like HTML and SVG, are always downloaded as a file and sent as text/plain, unless an
	 * image element loads them; see {@see Response::downloadContentType()}.
	 *
	 * @param string $emailId
	 * @param string $partId The IMAP section with "_" for ".", eg. "2_1". The GET parameter "inline" shows it in the browser when that is safe.
	 * @apiPermission Read permission on the e-mail account of the message, checked here
	 */
	public function downloadPart(string $emailId = '', string $partId = ''): void
	{
		$section = EmailBodyReader::sectionOf($partId);
		$email = isset($section) ? self::findReadableEmail($emailId) : null;
		$reader = new EmailBodyReader();
		$message = $email ? $reader->findMessage($email) : null;
		$structure = $message?->getStructure();
		$part = $structure ? $structure->getPart($section) : false;
		if (!$part instanceof SinglePart) {
			self::notFound();
			return;
		}

		self::sendHeaders(self::partHeaders($part, !empty($_GET['inline']), Request::get()->getHeader('Sec-Fetch-Dest')));
		$part->getData(true, new Streamer(fopen('php://output', 'w'), $part->encoding));
		$reader->close();
	}

	/**
	 * The HTTP headers of a part download
	 *
	 * @param bool $inline Show it in the browser, when that is safe
	 * @param string|null $fetchDest The Sec-Fetch-Dest header of the request
	 * @return array<string, string>
	 */
	public static function partHeaders(SinglePart $part, bool $inline, ?string $fetchDest): array
	{
		$type = $part->getContentType();
		$safe = Response::isSafeInlineContentType($type);
		$contentType = Response::downloadContentType($type, $fetchDest);
		if (str_starts_with($contentType, 'text/') && !empty($part->params['charset'])) {
			$contentType .= '; charset=' . preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $part->params['charset']);
		}

		$headers = [
			'Content-Type' => $contentType,
			'Content-Disposition' => Response::contentDisposition($inline && $safe ? 'inline' : 'attachment',
				$part->getFilename() ?? ('part-' . $part->partNumber)),
			'X-Content-Type-Options' => 'nosniff',
			// the parts of a message never change
			'Cache-Control' => 'private, max-age=86400',
		];
		if (!$safe) {
			$headers['Vary'] = 'Sec-Fetch-Dest';
		}
		return $headers;
	}

	/**
	 * @param array<string, string> $headers
	 */
	private static function sendHeaders(array $headers): void
	{
		// on the command line, like in the tests, output has started already
		if (headers_sent()) {
			return;
		}
		foreach ($headers as $name => $value) {
			header($name . ': ' . $value);
		}
	}

	/**
	 * Download a whole message as an .eml file
	 *
	 * The blob ID is "community-email-message-<emailId>", see {@see model\Email::getBlobId()}.
	 *
	 * @apiPermission Read permission on the e-mail account of the message, checked here
	 */
	public function downloadMessage(string $emailId = ''): void
	{
		$email = self::findReadableEmail($emailId);
		$reader = new EmailBodyReader();
		$message = $email ? $reader->findMessage($email) : null;
		if (!$message) {
			self::notFound();
			return;
		}

		self::sendHeaders([
			'Content-Type' => 'message/rfc822',
			'Content-Disposition' => Response::contentDisposition('attachment', ($email->subject ?: 'message') . '.eml'),
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control' => 'private, max-age=86400',
		]);

		$message->getSource(fopen('php://output', 'w'));
		$reader->close();
	}

	/**
	 * Download a part of a message in a blob, as Email/parse gives it, like an attachment of a linked e-mail
	 *
	 * The blob ID is "community-email-parsed-<blobId>-<section>", see {@see EmailParser::partBlobId()}. Parts are sent
	 * as by {@see downloadPart()}.
	 *
	 * @param string $blobId The blob of the message
	 * @param string $partId The IMAP section with "_" for ".", eg. "2_1". The GET parameter "inline" shows it in the browser when that is safe.
	 * @apiPermission Read permission on the blob of the message (Blob::findReadable()), checked here
	 */
	public function downloadParsed(string $blobId = '', string $partId = ''): void
	{
		$part = self::findParsedPart($blobId, $partId);
		if (!$part) {
			self::notFound();
			return;
		}
		self::sendHeaders(self::partHeaders($part, !empty($_GET['inline']), Request::get()->getHeader('Sec-Fetch-Dest')));
		$part->getData(true, new Streamer(fopen('php://output', 'w'), $part->encoding));
	}

	/**
	 * Store a part of a message in a blob as a blob of its own
	 *
	 * Called by {@see Blob::findById()} for the blob ID "community-email-parsed-<blobId>-<section>", so an attachment
	 * of a linked e-mail can be forwarded or saved like any other blob.
	 *
	 * @param string $partId The IMAP section with "_" for ".", eg. "2_1"
	 * @apiPermission Read permission on the blob of the message (Blob::findReadable()), checked here
	 * @throws Exception
	 */
	public function blobParsed(string $blobId, string $partId): ?Blob
	{
		$part = self::findParsedPart($blobId, $partId);
		if (!$part) {
			return null;
		}
		return self::storeBlob(
			fn($fp) => $part->getData(true, new Streamer($fp, $part->encoding)),
			$part->getFilename() ?? ('part-' . $part->partNumber),
			$part->getContentType()
		);
	}

	/**
	 * A part of a message in a blob that the user may read
	 *
	 * Only a stored blob, not a route: the parts of a parsed message have the ID of the blob that Email/parse read.
	 */
	private static function findParsedPart(string $blobId, string $partId): ?SinglePart
	{
		$section = EmailBodyReader::sectionOf($partId);
		if (!isset($section) || !Blob::isValidId($blobId)) {
			return null;
		}
		try {
			$found = EmailParser::findMessage($blobId);
		} catch (NotParsable) {
			return null;
		}
		$structure = $found ? $found[1]->getStructure() : false;
		$part = $structure ? $structure->getPart($section) : false;
		return $part instanceof SinglePart ? $part : null;
	}

	/**
	 * Store a part of a message, like an attachment, as a blob
	 *
	 * Called by {@see Blob::findById()} for the blob ID "community-email-part-<emailId>-<section>", so a part can be
	 * forwarded, imported or saved like any other blob.
	 *
	 * @param string $partId The IMAP section with "_" for ".", eg. "2_1"
	 * @apiPermission Read permission on the e-mail account of the message, checked here
	 * @throws Exception
	 */
	public function blobPart(string $emailId, string $partId): ?Blob
	{
		$section = EmailBodyReader::sectionOf($partId);
		$email = isset($section) ? self::findReadableEmail($emailId) : null;
		if (!$email) {
			return null;
		}

		$reader = new EmailBodyReader();
		try {
			$part = $reader->findMessage($email)?->getStructure()?->getPart($section);
			if (!$part instanceof SinglePart) {
				return null;
			}
			return self::storeBlob(
				fn($fp) => $part->getData(true, new Streamer($fp, $part->encoding)),
				$part->getFilename() ?? ('part-' . $part->partNumber),
				$part->getContentType()
			);
		} finally {
			$reader->close();
		}
	}

	/**
	 * Store a whole message as a blob
	 *
	 * Called by {@see Blob::findById()} for the blob ID "community-email-message-<emailId>" ({@see model\Email::getBlobId()}).
	 *
	 * @apiPermission Read permission on the e-mail account of the message, checked here
	 * @throws Exception
	 */
	public function blobMessage(string $emailId): ?Blob
	{
		$email = self::findReadableEmail($emailId);
		if (!$email) {
			return null;
		}

		$reader = new EmailBodyReader();
		try {
			$message = $reader->findMessage($email);
			if (!$message) {
				return null;
			}
			return self::storeBlob(fn($fp) => $message->getSource($fp), ($email->subject ?: 'message') . '.eml', 'message/rfc822');
		} finally {
			$reader->close();
		}
	}

	/**
	 * Store data as a blob, by way of a temporary file so a large attachment isn't held in memory
	 *
	 * A blob with the same content keeps its name and type: it may be someone else's.
	 *
	 * @param \Closure(resource): mixed $write Writes the data to the file pointer
	 * @throws Exception
	 */
	private static function storeBlob(\Closure $write, string $name, string $type): ?Blob
	{
		$file = File::tempFile('tmp');
		$fp = fopen($file->getPath(), 'w');
		try {
			$write($fp);
		} finally {
			fclose($fp);
		}

		try {
			$blob = Blob::fromTmp($file);
			$blob->name = mb_substr($name, 0, 255);
			$blob->type = strlen($type) > 127 ? 'application/octet-stream' : $type;
			return $blob->save() ? $blob : null;
		} finally {
			// an existing blob doesn't take the file
			if ($file->exists()) {
				$file->delete();
			}
		}
	}

	/**
	 * The message, when the user may read its account. Download methods can be called by every user with any arguments.
	 */
	private static function findReadableEmail(string $emailId): ?model\Email
	{
		if (!ctype_digit($emailId)) {
			return null;
		}
		$email = model\Email::findById($emailId);
		return $email && $email->hasPermissionLevel(Acl::LEVEL_READ) ? $email : null;
	}

	/**
	 * The same answer for a message that doesn't exist and one the user may not read
	 */
	private static function notFound(): void
	{
		if (!headers_sent()) {
			http_response_code(404);
		}
		echo "Not found";
	}

	/**
	 * Takes over the entity type of the e-mail accounts of the old module
	 *
	 * The old module registered the accounts as entity "Account". Its ID is kept, so the ACLs, links and the JMAP
	 * change log of the accounts stay valid. Only the module, name and client name change. This must happen before
	 * the entities of this module are registered, otherwise a new "EmailAccount" entity type would be created.
	 *
	 * @throws Exception
	 */
	public function registerEntities(): bool
	{
		self::adoptLegacyAccountEntityType($this->getModel(['id'])->id);

		return parent::registerEntities();
	}

	/**
	 * Move the entity type "Account" of the old e-mail module to this module as "EmailAccount"
	 *
	 * @param int $moduleId The ID of this module
	 * @throws Exception
	 */
	public static function adoptLegacyAccountEntityType(int $moduleId): void
	{
		$db = go()->getDbConnection();

		if ($db->selectSingleValue('id')->from('core_entity')->where(['clientName' => EmailAccount::getClientName()])->single()) {
			return;
		}

		$legacyAccountTypeId = $db->selectSingleValue('e.id')
			->from('core_entity', 'e')
			->join('core_module', 'm', 'm.id = e.moduleId')
			->where(['e.clientName' => 'Account', 'm.name' => 'email', 'm.package' => null])
			->single();

		if (!$legacyAccountTypeId) {
			return;
		}

		$db->update('core_entity', [
			'moduleId' => $moduleId,
			'name' => 'EmailAccount',
			'clientName' => EmailAccount::getClientName()
		], ['id' => $legacyAccountTypeId])->execute();

		go()->getCache()->delete('entity-types');
	}

	/**
	 * Drops the shared tables
	 *
	 * Not in install/uninstall.sql, because {@see install()} runs that file when the installation fails. On an
	 * existing installation, where the tables were created by the old module, that would delete all accounts. This
	 * module can only be uninstalled after the old module, which depends on it.
	 */
	protected function beforeUninstall(): bool
	{
		$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);
		try {
			foreach (self::SHARED_TABLES as $table) {
				go()->getDbConnection()->exec("DROP TABLE IF EXISTS `" . $table . "`");
			}
		} finally {
			if ($oldFKchecks) {
				go()->getDbConnection()->foreignKeyChecks(true);
			}
		}
		return parent::beforeUninstall();
	}
}
