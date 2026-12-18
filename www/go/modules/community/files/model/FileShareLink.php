<?php

namespace go\modules\community\files\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\model\Acl;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\util\DateTime;
use go\core\util\StringUtil;

/**
 * A link that gives anyone who has it a file or a folder, without logging in, until it expires
 *
 * A link of a folder shows what's in the folder when it's opened, also its subfolders. Making a link needs write
 * permission on the node, as it publishes the node; a link that deletes the node when it expires needs delete
 * permission too. Only those who may write the node see its links, as the token gives access.
 *
 * GroupOffice extension: the draft has no share links. Replaces random_code and expire_time of the old module, with
 * several links per node and links of folders.
 */
class FileShareLink extends AclItemEntity
{
	public ?string $id;

	public ?string $nodeId = null;

	/**
	 * The secret in the URL, made by the server
	 */
	protected string $token = '';

	public ?DateTime $expiresAt = null;

	/**
	 * Delete the node when the link expires, for a file that was only put there to be shared
	 */
	public bool $deleteWhenExpired = false;

	public ?DateTime $createdAt = null;

	public ?string $createdBy = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('files_share_link', 'link');
	}

	protected static function aclEntityClass(): string
	{
		return FileNode::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['nodeId' => 'id'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('nodeId', function (Criteria $criteria, $value) {
				$criteria->where('link.nodeId', '=', $value);
			});
	}

	protected static function defaultSort(): array
	{
		return ['expiresAt' => 'DESC'];
	}

	public function getToken(): string
	{
		return $this->token;
	}

	/**
	 * The public URL of the link
	 */
	public function getUrl(): string
	{
		return rtrim(go()->getSettings()->URL, '/') . '/api/page.php/community/files/shared/' . $this->token;
	}

	/**
	 * Only those who may write the node, see {@see self}
	 */
	protected function internalGetPermissionLevel(): int
	{
		$level = parent::internalGetPermissionLevel();
		return $level >= Acl::LEVEL_WRITE ? $level : 0;
	}

	public static function applyAclToQuery(\go\core\orm\Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): \go\core\orm\Query
	{
		return parent::applyAclToQuery($query, max($level, Acl::LEVEL_WRITE), $userId, $groups);
	}

	protected function internalValidate()
	{
		if (!$this->isNew() && $this->isModified(['nodeId'])) {
			$this->setValidationError('nodeId', \go\core\validate\ErrorCode::FORBIDDEN, 'A link stays with its node');
		}

		$node = $this->nodeId === null ? null : FileNode::findById($this->nodeId);
		if (!$node || $node->isInTrash() || $node->getRole() === FileNode::ROLE_TRASH) {
			$this->setValidationError('nodeId', \go\core\validate\ErrorCode::NOT_FOUND, 'Node not found');
		} else if ($this->deleteWhenExpired && $this->isModified(['deleteWhenExpired']) && (!$node->getMyRights()['mayDelete'] || $node->isProtected())) {
			// the cron job deletes it without asking
			$this->setValidationError('deleteWhenExpired', \go\core\validate\ErrorCode::FORBIDDEN, go()->t("Permission denied"));
		}

		if ($this->expiresAt === null) {
			$this->setValidationError('expiresAt', \go\core\validate\ErrorCode::REQUIRED, 'A link needs an expiry date');
		}

		parent::internalValidate();
	}

	protected function internalSave(): bool
	{
		if ($this->isNew()) {
			$this->token = StringUtil::random(24);
			$this->createdAt = new DateTime();
			$this->createdBy = (string) go()->getUserId() ?: null;
		}
		return parent::internalSave();
	}

	/**
	 * The link with this token that hasn't expired, of a node that isn't in the trash
	 */
	public static function findValid(string $token): ?self
	{
		if ($token === '' || !ctype_xdigit($token)) {
			return null;
		}
		$link = static::find()->where(['token' => $token])->andWhere('expiresAt', '>', new DateTime())->single();
		if (!$link) {
			return null;
		}
		$node = FileNode::findById($link->nodeId);
		return $node && !$node->isInTrash() ? $link : null;
	}
}
