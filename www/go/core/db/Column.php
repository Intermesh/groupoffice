<?php

namespace go\core\db;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use go\core\exception\InvalidPropertyValue;
use go\core\util\DateTime as GoDateTime;
use go\core\util\JSON;
use LogicException;

/**
 * Represents a Record database column attribute.
 * 
 * <p>Example:</p>
 * ```````````````````````````````````````````````````````````````````````````
 * $model = User::findByPk(1);
 * echo $model->getColumn('username')->length;
 * ```````````````````````````````````````````````````````````````````````````
 * 
 * If you want to override a column parameter then override Record::getColumns():
 * 
 * `````````````````````````````````````````````````````````````````````````````
 * public static function getTable() {
 * 		$table = parent::getTable();		
 * 		$table->getColumn('password')->trimInput = false;
 * 		
 * 		return $table;		
 * 	}
 * `````````````````````````````````````````````````````````````````````````````
 * 
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Column {

	/**
	 * @see Mapping::$dynamic;
	 * @var bool
	 */
	public $dynamic = false;

	/**
	 * false if non unique or an array of columns that should be unique in combination with this column.
	 * 
	 * @var bool|array 
	 */
	public $unique = false;


	/**
	 * Check if the value is unsigned
	 * @var bool
	 */
	public $unsigned = false;

	/**
	 * Is this part of the primary key
	 * 
	 * @var bool  
	 */
	public $primary = false;

	/**
	 * Name of the column
	 * 
	 * @var string 
	 */
	public $name;

	/**
	 * Length of the column
	 *
	 * @see Table::init()
	 * 
	 * @var int
	 */
	public $length;

	/**
	 * True if null is allowed
	 * 
	 * @var boolean 
	 */
	public $nullAllowed;

	/**
	 * True if this column auto increments
	 * 
	 * @var boolean
	 */
	public $autoIncrement = false;

	/**
	 * Field type in the database without length in lowercase.
	 * 
	 * eg. "varchar";
	 * 
	 * @var string 
	 */
	public $dbType;

	/**
	 * PDO Type
	 * 
	 * @var int 
	 */
	public $pdoType;

	/**
	 * True if field is required
	 * 
	 * @var boolean 
	 */
	public $required;

	/**
	 * Default value of the column
	 * 
	 * @var mixed 
	 */
	public $default;

	/**
	 * The column comment
	 * 
	 * @var string 
	 */
	public $comment;

	/**
	 * Trim white spaces on input
	 * 
	 * @var boolean 
	 */
	public $trimInput = false;
	
	/**
	 *
	 * @var Table
	 */
	public $table;


	/**
	 * MySQL Data type in uppercase with length
	 * 
	 * eg. VARCHAR(100)
	 * 
	 * @var string
	 */
	public $dataType = "";

	/**
	 * The MySQL database datetime format.
	 */
	const DATETIME_FORMAT = "Y-m-d H:i:s";

	/**
	 * The MySQL database date format.
	 */
	const DATE_FORMAT = "Y-m-d";

	/**
	 * Get the JSON type of the values of this column in the API.
	 *
	 * @return string|null "integer", "boolean", "number" or "string", or null for JSON columns that can hold any value
	 */
	public function getJsonType(): ?string
	{
		return match ($this->dbType) {
			'int', 'tinyint', 'smallint', 'mediumint', 'bigint' => $this->length === 1 ? 'boolean' : 'integer',
			'decimal', 'float', 'double' => 'number',
			'json' => null,
			default => 'string'
		};
	}

	/**
	 * Get the JSON schema (draft 2020-12) of the values of this column in the API.
	 *
	 * Dates are strings: "datetime" columns are in ISO 8601 with time zone (UTC), "localdatetime" columns have no time
	 * zone and "date" columns have no time.
	 *
	 * @return array
	 */
	public function toJsonSchema(): array
	{
		$type = $this->getJsonType();
		if (!isset($type)) {
			return [];
		}

		$schema = ['type' => $this->nullAllowed ? [$type, 'null'] : $type];

		switch ($this->dbType) {
			case 'datetime':
				$schema['format'] = 'date-time';
				break;
			case 'localdatetime':
				$schema['format'] = 'local-date-time';
				break;
			case 'date':
				$schema['format'] = 'date';
				break;
			case 'varchar':
			case 'char':
				if (!empty($this->length)) {
					$schema['maxLength'] = (int) $this->length;
				}
				break;
		}

		return $schema;
	}

	/**
	 * Get the SQL string to add / alter this field.
	 * 
	 * eg. "tinyint(1) NOT NULL DEFAULT '0'"
	 * 
	 * @return string
	 */
	public function getCreateSQL(): string
	{
		$sql = $this->dataType;

		if($this->unsigned) {
			$sql .= " UNSIGNED";
		}
		
		if(!$this->nullAllowed) {
			$sql .= ' NOT NULL';
		} else
		{
			$sql .= ' NULL';
		}
		
		if($this->autoIncrement) {
			$sql .= ' AUTO_INCREMENT';
		} else if(isset($this->default)) {
			
			if(is_bool($this->default)) {
				$default = $this->default ? "TRUE" : "FALSE";
			} else
			{
				$default = '\'' . str_replace('\'', '\\\'', $this->default). '\'';
			}
			
			$sql .= ' DEFAULT '.$default;
		}
		
		return $sql;
	}

  /**
   * Input formatting for the database.
   * Currently only used for date fields because we want ISO 8601 for I/O.
   *
   * @param mixed $value
   * @return mixed
   * @throws Exception
   */
	public function normalizeInput($value) {
		if (!isset($value)) {
			return null;
		}

		// The dbType can be overriden in the 'comment' of the table column
		// @see Table::createColumn() @dbType
		switch ($this->dbType) {
			case 'int':
			case 'tinyint':
			case 'smallint':
			case 'mediumint':
			case 'bigint':
				if ($this->length === 1) {
					//Boolean fields in mysql are listed at tinyint(1);
					return (bool) $value;
				}
				return (int) $value;

			case 'localdatetime':
			case 'datetime':
				if(empty($value)) {
					return null;
				}
				$isLocal = $this->dbType ==='localdatetime';
				if ($value instanceof DateTime || $value instanceof DateTimeImmutable) {
					if(!($value instanceof GoDateTime)) {
						// convert to GoDateTime with exact same time and timezone info. We need the isLocal property.
						$value = new GoDateTime($value->format("Y-m-d H:i:s"), $value->getTimezone());
					}
					return $value;
				} else {
					$dt = new GoDateTime($value);
					if(!$isLocal)
						$dt->setTimezone(new DateTimeZone("UTC")); //UTC
					else {
						$dt->isLocal = $isLocal;
					}
					return $dt;
				}

			case 'date':
				if(empty($value)) {
					return null;
				}

				//make sure date is formatted correctly
				if ($value instanceof DateTime || $value instanceof DateTimeImmutable) {
					if(!($value instanceof GoDateTime)) {
						// convert to GoDateTime with exact same time and timezone info. We need the isLocal property.
						$value = new GoDateTime($value->format("Y-m-d"), $value->getTimezone());
					}
					return $value;
				} else {
					$dt = new GoDateTime($value, new DateTimeZone("UTC"));
					$dt->hasTime = false;
					return $dt;
				}

			case 'json':
				return $value;
				
			default:
				if ($this->trimInput) {
					
					if(!is_string($value) && !is_numeric($value)) {	 //is_numeric should be gone but gave a problem with custom function fields
						throw new InvalidPropertyValue($this->name, static::class);						
					}
					
					$value = trim($value);
				}

				return $value;				
		}
	}
	
	/**
	 * Convert a value to the format the database stores
	 *
	 * A date time object for a "datetime" column is converted to UTC, whatever its time zone, so that it is read back
	 * as the same moment. A "localdatetime" column keeps the time as given.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function castToDb($value) {
		if (!isset($value)) {
			return null;
		}

		switch ($this->dbType) {
			case 'localdatetime':
				return is_scalar($value ) ? $value : $value->format(self::DATETIME_FORMAT);

			case 'datetime':
				if(is_scalar($value)) {
					return $value;
				}
				// a copy, so the time zone of the caller's object doesn't change
				return DateTimeImmutable::createFromInterface($value)
					->setTimezone(new DateTimeZone("UTC"))
					->format(self::DATETIME_FORMAT);

			case 'date':
				return is_scalar($value ) ? $value : $value->format(self::DATE_FORMAT);

			case 'json':
				return empty($value) ? null : JSON::encode($value);
				
			default:
				return $value;
		}
	}

  /**
   * Output formatting for the database.
   *
   * Currently only used for date fields because we want ISO 8601 for I/O.
   *
   * @param mixed $value
   * @return mixed
   */
	public function castFromDb($value) {

		if (!isset($value)) {
			return null;
		}
		switch ($this->dbType) {
			case 'int':
			case 'tinyint':
			case 'smallint':
			case 'mediumint':
			case 'bigint':
				if ($this->length === 1) {
					//Boolean fields in mysql are listed at tinyint(1);
					return (bool) $value;
				}
				return $value;


			case 'decimal':
				return doubleval($value);

			case 'date':
			case 'datetime':
			case 'localdatetime':
				if(strtolower(substr($value, 0, 3)) == "cur") {
					return new DateTime();
				}

				//Work around date problem
				if($value == "0000-00-00") {
					return null;
				}

				$isLocal = $this->dbType === 'localdatetime';
				if(!($value instanceof GoDateTime)) {
					try {
						$value = new GoDateTime($value, $isLocal ? null : new DateTimeZone("UTC"));
					}catch(Exception $e) {
						throw new LogicException("Could not read date from database: " . $e->getMessage());
					}
				}

				$value->isLocal = $isLocal; // for formatting
				$value->hasTime = $this->dbType != 'date';

				return $value;

			case 'json':
				return empty($value) ? null : JSON::decode($value, true);

			default:
				return $value;
		}
	}
	
	/**
	 * Get the table
	 * 
	 * @return Table
	 */
	public function getTable(): Table
	{
		return $this->table;
	}
}
