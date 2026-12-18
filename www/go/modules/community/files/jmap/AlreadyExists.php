<?php

namespace go\modules\community\files\jmap;

use go\core\jmap\SetError;

/**
 * The SetError "alreadyExists" of JMAP FileNode: the folder has a node with the name already
 */
class AlreadyExists extends SetError
{
	/**
	 * The node that has the name
	 */
	public ?string $existingId;

	public function __construct(string $description, ?string $existingId)
	{
		parent::__construct('alreadyExists', $description);
		$this->existingId = $existingId;
	}
}
