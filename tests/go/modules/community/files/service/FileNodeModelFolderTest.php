<?php

namespace go\modules\community\files\service;

use go\core\model\User;
use go\modules\community\files\model\FileNode;
use GO\Tickets\Model\Ticket;
use GO\Tickets\Model\Type;

require_once __DIR__ . '/ModelFolderTest.php';

/**
 * The folders of models of the old framework on the new files module
 */
class FileNodeModelFolderTest extends ModelFolderTest
{
	protected static function implementation(): string
	{
		return FileNodeFilesService::class;
	}

	/**
	 * The folder knows its model. A new model gets its folder before it has an ID, so the ID follows when it's saved again.
	 */
	public function testTheFolderKnowsItsModel(): void
	{
		$ticket = $this->newTicket(self::$shared);
		$folder = FileNode::findById((string) FilesService::system()->entityFolder($ticket)->id);
		$this->assertSame(Ticket::entityType()->getId(), $folder->getEntityTypeId());
		$this->assertSame((int) $ticket->id, $folder->getEntityId());

		self::actAs(User::ID_SUPER_ADMIN);
		$type = self::newType([]);
		try {
			$typeFolder = FileNode::findById((string) $type->files_folder_id);
			$this->assertSame(Type::entityType()->getId(), $typeFolder->getEntityTypeId());
			$this->assertNull($typeFolder->getEntityId(), 'no ID yet when the folder was made');

			$type = Type::model()->findByPk($type->id, false, true, true);
			$type->description = 'saved again';
			$this->assertTrue($type->save(), implode(', ', $type->getValidationErrors()));
			$this->assertSame((int) $type->id, FileNode::findById($typeFolder->id)->getEntityId());
			$this->assertSame($typeFolder->id, (string) Type::model()->findByPk($type->id, false, true, true)->files_folder_id);
		} finally {
			$type->delete(true);
		}
	}
}
