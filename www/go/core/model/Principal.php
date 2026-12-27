<?php

namespace go\core\model;

use Exception;
use go\core\acl\model\AclOwnerEntity;
use go\core\db\Criteria;
use go\core\db\Expression;
use go\core\orm\EntityType;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;

/**
 * A Principal represents an individual, group, location (e.g. a room), resource (e.g. a projector) or other entity in a collaborative environment.
 */
class Principal extends AclOwnerEntity
{
	const Individual = 'individual'; // This represents a single person.
	const Group = 'group'; // This represents a group of people.
	const Resource = 'resource'; // This represents some resource, e.g. a projector.
	const Location = 'location'; // This represents a location (that needs scheduling).
	const Other = 'other'; // This represents some other undefined principal.

	protected $entityId;
	protected $entityTypeId;

	/** @var string The user ID for a user, like "12". Other principals have the entity name and ID, like "Contact:34" or "Calendar:5". */
	public string $id;

	/** @var string "individual" for a person, "group", "resource" like a projector, "location" like a meeting room, or "other" */
	public string $type;

	/** @var string The name of the principal, e.g. “Jane Doe”, or “Room 4B”. */
	public string $name;

	/** @var ?string 40char hex hash of file */
	public ?string $avatarId;

	/** @var ?string A longer description of the principal, for example details about the facilities of a resource, or null if no description available. */
	public ?string $description;

	/** @var ?string An email address for the principal, or null if no email is available */
	public ?string $email;

	/** @var ?string The time zone for this principal, if known. If not null, the value MUST be a time zone id from the IANA Time Zone Database */
	public ?string $timeZone;

	protected $clientName;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('core_principal', 'principal');
	}

	/**
	 * @param string $email
	 * @param bool $preferUser
	 * @return (string|int)[]
	 * @throws Exception
	 */
	static function findIdsByEmail(string $email, bool $preferUser = true) : array {
		$ids = User::findIdsByEmailAliases($email);

		$stmt = self::find()->selectSingleValue('principal.id')
			->where('email','=',$email);
		if($preferUser) {
			$stmt->join("core_entity", "e", "e.id=principal.entityTypeId")
				->orderBy([new Expression("(e.name='User') DESC")]);
		}
		return array_unique(array_merge($ids , $stmt->all()));
	}

	static function currentUser() {
		return self::find()->where('id','=',go()->getUserId())->single();
	}

//	public function getCapabilities() {
//		return [
//			'mayGetAvailability' => true, // met the user call Prinicpal/getAvailability
//			'mayShareWith' => true, // may the principal be added to the shareWith of a calendar.
//		];
//	}

	protected static function textFilterColumns(): array
	{
		return ['name', 'description', 'email'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('type', function(Criteria $criteria, $value) {
				$criteria->andWhere('type', '=', $value);
			})->add('entity', function(Criteria $criteria, $value, $query) {
				$query->join('core_entity', 'ett', 'ett.id = principal.entityTypeId');
				$criteria->andWhere('ett.clientName', '=', $value);
			})->add('permissionLevel', function(Criteria $criteria, $value, Query $query) {
				Acl::applyToQuery($query, 'principal.aclId', $value);
			}, Acl::LEVEL_READ)
			->add('showDisabledUsers', function (Criteria $criteria, $value, Query $query){
				if($value === false) {
					$query->join("core_user", "u", "u.id = principal.id", "left");
					$criteria->andWhere('(u.enabled IS NULL or u.enabled = 1)');
				}
			}, false)
			->add('email', function (Criteria $criteria, $value, Query $query){
				$criteria->where('email', '=', $value);
			})
			->add('username', function (Criteria $criteria, $value, Query $query){
				$query->filter(['entity'=>'User']);
				$criteria->where('description', '=', $value);
			})
			->add('isEmployee', function (Criteria $criteria, $value, Query $query){

				//$criteria->where('description', '=', $value);

				// left join to make sure it exists, maybe check if businessId is not empty too?
				$query->join('business_employee', 'e', 'e.id = '.$query->getTableAlias().'.id');
				$criteria->andWhere(
					(new Criteria())
						->andWhere('e.quitAt', 'IS', NULL)
						->orWhere('e.quitAt','>',new DateTime())
				);
			})
			->add("preferUser", function (Criteria $criteria, $value, Query $query){
				$query
					//->orderby([new Expression("max(entityTypeId=".User::entityType()->getId().") DESC, name ASC")]);
					->orderby([new Expression("CASE WHEN entityTypeId = ".User::entityType()->getId()." THEN 0 ELSE 1 END, name ASC")]);
			})
			->add('groupId', function (Criteria $criteria, $value, Query $query){
				$query->join('core_user_group', 'ug', 'ug.userId = principal.id')->andWhere(['ug.groupId' => $value]);
			})
			->add('groupMember',function (Criteria $criteria, $value, Query $query){
				//this filter doesn't actually filter but sorts the selected members on top
				$query->join('core_user_group', 'ug_sort', 'ug_sort.userId = principal.id AND ug_sort.groupId = ' . (int) $value, 'LEFT');
				$query->orderBy(array_merge([new Expression('ISNULL(ug_sort.userId) ASC')], $query->getOrderBy()));
				$query->groupBy(['principal.id']);
			})
			->add('aclId',  function (Criteria $criteria, $value, Query $query) {

				$query->join('core_user_group', 'aclIdUg', 'aclIdUg.userId = principal.id')
					->join('core_acl_group', 'aclIdAg', 'aclIdAg.groupId = aclIdUg.groupId')
					->groupBy(['principal.id'], true);

				$criteria->where('aclIdAg.aclId', '=', $value);
			})
			->add('aclPermissionLevel',  function (Criteria $criteria, $value, Query $query) {

				// can be used in conjunction with the aclId filter.

				$criteria->where('aclIdAg.level', '>=', $value);
			});
	}

	public static function loggable(): bool
	{
		return false;
	}

	public static function check()
	{
		//remove principal cache with invalid aclId's. Can happen in old framework.
		go()->getDbConnection()->exec("delete p from core_principal p left join core_acl a on a.id = p.aclId where a.id is null");
		parent::check();
	}

	public static function checkAcls()
	{
		// do nothing for Principals
	}


	public function setAclId($aclId) { // nosemgrep: go-ownership-setter - Principal/set throws Forbidden, only the server sets this
		$this->aclId = $aclId;
	}

	public function setEntityType($entityType, $id) {

		if(!($entityType instanceof EntityType)) {
			$entityType = EntityType::findByName($entityType);
		}
		if($entityType->getName() === 'User')
			$this->id = $id;
		else {
			$this->id = $entityType->getName() . ':' . $id;
		}
		$this->entityId = $id;
		$this->entityTypeId = $entityType->getId();
	}


	public function getEmailAliases() {
		switch($this->entityTypeId) {
			case User::entityType()->getId():
					return User::findEmailAliases($this->id);
				break;
		}
		return [];
	}


	protected static function defaultSort(): array
	{
		return ['name' => 'ASC'];
	}
}