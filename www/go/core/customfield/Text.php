<?php

namespace go\core\customfield;

class Text extends Base {
	/**
	 * Get column definition for SQL.
	 *
	 * When false is returned no databaseName is required and no field will be created.
	 *
	 * @return string|boolean
	 * @throws Exception
	 */
	protected function getFieldSQL(): string
	{
		// The option comes from the client and is put in the SQL of the column, so it must be a number
		$maxLength = (int) ($this->field->getOption('maxLength') ?? 190);
		if($maxLength < 1) {
			$maxLength = 190;
		}

		$def = $this->field->getDefault();
		if(!empty($def)) {
			$def = go()->getDbConnection()->getPDO()->quote($def);
		} else{
			$def = "''";
		}
		return "VARCHAR(" . $maxLength . ") NOT NULL DEFAULT " . $def;
	}
	
}
