<?php

namespace go\modules\community\notes\model;

use go\core\db\Criteria;
use go\core\model\User;
use go\core\orm\exception\SaveException;
use go\core\orm\Mapping;
use go\core\orm\Property;
use go\core\model;
use go\core\util\JSON;
use go\core\validate\ErrorCode;

class UserSettings extends Property {
	use \go\core\orm\DeferredSettersTrait;

	/** Values of {@see $listView} */
	const VIEW_COMPACT = 'compact';
	const VIEW_TABLE = 'table';

	/**
	 * Primary key to User id
	 * 
	 * @var int
	 */
	public int $userId;
	
	/**
	 * Default Note book ID
	 */
	protected ?int $defaultNoteBookId;

	/**
	 * @var bool
	 */
	public bool $rememberLastItems = true;

	protected ?string $lastNoteBookIds;

	/**
	 * Default content type for new notes. "html" or "markdown".
	 */
	public string $defaultType = Note::TYPE_HTML;

	/**
	 * How the list of notes looks on a large screen: "compact" for two lines per note or "table" for columns.
	 * On a phone it's always compact.
	 */
	public string $listView = self::VIEW_COMPACT;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable("notes_user_settings", "abs");
	}

	protected function internalValidate()
	{
		if(!in_array($this->defaultType, [Note::TYPE_HTML, Note::TYPE_MARKDOWN], true)) {
			$this->setValidationError('defaultType', ErrorCode::INVALID_INPUT, "Default type must be 'html' or 'markdown'");
		}

		if(!in_array($this->listView, [self::VIEW_COMPACT, self::VIEW_TABLE], true)) {
			$this->setValidationError('listView', ErrorCode::INVALID_INPUT, "List view must be 'compact' or 'table'");
		}

		parent::internalValidate();
	}

	public function getDefaultNoteBookId() {
		if(isset($this->defaultNoteBookId)) {
			return $this->defaultNoteBookId;
		}

		if(!model\Module::isAvailableFor('community', 'notes', $this->userId)) {
			return null;
		}

		$noteBook = NoteBook::find()->where('createdBy', '=', $this->userId)->single();
		if(!$noteBook) {
			$user = User::findById($this->userId, ['displayName', 'enabled']);
			if(!$user || !$user->enabled) {
				return null;
			}
			$noteBook = new NoteBook();
			$noteBook->createdBy = $this->userId;
			$noteBook->name = $user->displayName;
			if(!$noteBook->save()) {
				throw new SaveException($noteBook);
			}
		}

		if($noteBook) {
			$this->defaultNoteBookId = $noteBook->id;
			go()->getDbConnection()->update("notes_user_settings", ['defaultNoteBookId' => $this->defaultNoteBookId], ['userId' => $this->userId])->execute();
		}

		return $this->defaultNoteBookId;
		
	}

	public function setDefaultNoteBookId($id) {
		$this->defaultNoteBookId = $id;
	}



	/**
	 * @return array
	 */
	public function getLastNoteBookIds(): array
	{
		if (!empty($this->lastNoteBookIds)) {
			return JSON::decode($this->lastNoteBookIds);
		}
		return [$this->getDefaultNoteBookId()]; // The default notebook id makes sense in this case
	}

	/**
	 * @param array|null $ids
	 */
	public function setLastNoteBookIds(?array $ids = null)
	{
		$this->lastNoteBookIds = JSON::encode($ids);

	}


	public function getSyncNoteBookIds() {
		return NoteBook::findFor($this->userId)
			->where('syncToDevice', '=', true)
			->selectSingleValue('CAST(nb.id as CHAR)');
	}

	public function setSyncNoteBookIds(array $noteBookIds) {
		// Not here: the setter runs before the permission check of the update. See DeferredSettersTrait.
		$this->defer('syncNoteBookIds', fn() => $this->saveSyncNoteBookIds($noteBookIds));
	}

	private function saveSyncNoteBookIds(array $noteBookIds): void {

		$notebooks = NoteBook::findFor($this->userId)
			->where('syncToDevice', '=', true);

		if(!empty($noteBookIds)) {
			$notebooks->andWhere('nb.id', 'NOT IN', $noteBookIds);
		}

		foreach($notebooks as $notebook) {
			$notebook->syncToDevice = false;
			if(!$notebook->save()) {
				throw new SaveException($notebook);
			}
		}

		if(!empty($noteBookIds)) {
			$notebooks = NoteBook::findFor($this->userId)
				->where(
					(new Criteria())
						->where('syncToDevice', '=', false)
						->orWhere('syncToDevice', '=', null)
				)
				->andWhere('nb.id', 'IN', $noteBookIds);

			foreach ($notebooks as $notebook) {
				$notebook->syncToDevice = true;
				if (!$notebook->save()) {
					throw new SaveException($notebook);
				}
			}
		}

	}
}
