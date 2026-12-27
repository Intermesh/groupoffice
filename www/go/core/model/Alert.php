<?php

namespace go\core\model;

use BadMethodCallException;
use Exception;
use GO\Base\Cron\EmailReminders;
use GO\Base\Db\ActiveRecord;
use GO\Base\Exception\AccessDenied;
use go\core\acl\model\SingleOwnerEntity;

use go\core\db\Criteria;
use go\core\jmap\Entity;
use go\core\orm\EntityType;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\orm\SearchableTrait;
use go\core\util\DateTime;
use go\core\util\JSON;
use go\modules\community\comments\model\Comment;
use JsonException;
use stdClass;

/**
 * Alert model
 *
 * {@see Entity::createAlert()}
 */
class Alert extends SingleOwnerEntity
{
	public static bool $enabled = true;

	public ?string $id;

	protected ?int $entityTypeId;

	public ?string $entityId;

	public ?\DateTimeInterface $triggerAt;
	public ?\DateTimeInterface $staleAt;

	public $recurrenceId;
	public ?string $tag;

	protected ?string $data;

	/**
	 * Set to true if user has mail reminders enabled
	 * The cron  job sends them
	 *
	 * @see EmailReminders
	 * @var bool
	 */
	public $sendMail = false;

	/**
	 * If the User has Email alerts turn on this keeps track of the alert already being sent
	 * @var bool
	 */
	public $isSent = false;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable("core_alert", "alert");
	}

	/**
	 * Alerts are made by the server. A client may dismiss and delay them, but not point them to another item: the
	 * e-mail of an alert holds the name and text of its item.
	 */
	public static function readOnlyProps(): array
	{
		return array_merge(parent::readOnlyProps(), ['entityId', 'tag', 'createdBy', 'sendMail', 'isSent']);
	}

	/**
	 * @throws Exception
	 */
	public function getEntity(): string
	{
		return EntityType::findById($this->entityTypeId)->getName();
	}


	/**
	 * Set the entity type
	 *
	 * @param Entity|ActiveRecord|EntityType|string $entity "note", Entity $note or Entitytype instance
	 * @throws Exception
	 *
	 * @return self
	 */
	public function setEntity($entity) {

		if($entity instanceof Entity || $entity instanceof ActiveRecord) {
			$this->entityTypeId = $entity->entityType()->getId();
			$this->entityId = $entity->id;
			return $this;
		}

		if(!($entity instanceof EntityType)) {
			$entity = EntityType::findByName($entity);
		}
		$this->entity = $entity->getName();
		$this->entityTypeId = $entity->getId();

		return $this;
	}


	/**
	 * Delete alerts by entity tag and user ID
	 *
	 * @param Entity|ActiveRecord $entity
	 * @param string|null $tag
	 * @param int|null $userId
	 * @return bool
	 * @throws Exception
	 */
	public static function deleteByEntity($entity, ?string $tag = null, ?int $userId = null) {
		$entityTypeId = $entity->entityType()->getId();
		$entityId = $entity->id;

		//skip dismiss action below in internal delete
		$query = Query::normalize([
			'entityTypeId' => $entityTypeId,
			'entityId' => $entityId
		]);


		if(isset($tag)) {
			$query->andWhere('tag', '=', $tag);
		}

		if(isset($userId)) {
			$query->andWhere('userId', '=', $userId);
		}
//			// Skip dismiss update in internalDelete below
//			->setData(['preventDismiss' => true]);

		return static::delete($query);
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('userId', function(Criteria $criteria, $value) {
				$criteria->where('userId', '=', $value);
			})->add('toBeEmailed', function(Criteria $crit, $value) {
				$now = new DateTime();
				$now->setTimezone(new \DateTimeZone("UTC"));
				$crit->where('triggerAt', '<=', $now->format('Y-m-d H:i'))
					->andWhere('staleAt', '>', $now->format('Y-m-d H:i')) // it must be stale at some point
					->andWhere('isSent','=',0);
				// join user and see if mail_reminders is on
			});
	}

	/**
	 * E-mail the alert to its user, when the user has e-mail reminders turned on and may read the item
	 *
	 * @throws Exception
	 */
	public function sendMail(): void {
		if($this->isSent) return;
		$this->isSent = true;

		$user = User::find(['displayName', 'email', 'mail_reminders'])->where(['id'=> $this->userId])->single();
		if(!$user || !$user->mail_reminders) {
			return;
		}

		$this->save(); // isSent was set

		$searchRecord = $this->findSearchRecordForUser();
		if(!$searchRecord) {
			go()->debug("No e-mail for alert " . $this->id . ": the item is not found or the user may not read it");
			return;
		}

		go()->getMailer()->compose()
			->setTo($user->email)
			->setSubject('⏰ ' . $searchRecord->name)
			->setBody($searchRecord->description)
			->send();
	}

	/**
	 * Find the search record of the item, when the user of the alert may read it.
	 *
	 * The cron job that sends the e-mail runs as the system, so the permission is checked for the user of the alert.
	 *
	 * @return Search|null
	 * @throws Exception
	 */
	private function findSearchRecordForUser(): ?Search
	{
		if(!isset($this->entityTypeId) || !isset($this->entityId)) {
			return null;
		}

		$query = Search::find()->where(['entityTypeId'=>$this->entityTypeId, 'entityId'=>$this->entityId]);
		Search::applyAclToQuery($query, Acl::LEVEL_READ, $this->userId);

		return $query->single() ?: null;
	}

	/**
	 * Get arbitrary notification data
	 *
	 * @return StdClass
	 * @throws JsonException
	 */
	public function getData() {
		return empty($this->data) ? (Object) [] : JSON::decode($this->data, false);
	}


	private $relatedEntity;

	/**
	 * Find the entity this alert belongs to.
	 *
	 * @return Entity|ActiveRecord
	 * @throws AccessDenied
	 * @throws Exception
	 */
	public function findEntity() {

		if(!isset($this->relatedEntity)) {
			$e = EntityType::findById($this->entityTypeId);
			$cls = $e->getClassName();
			if (is_a($cls, ActiveRecord::class, true)) {
				$this->relatedEntity = $cls::model()->findByPk($this->entityId);
			} else {
				$this->relatedEntity = $cls::findById($this->entityId);
			}
		}

		return $this->relatedEntity;
	}

	static function findStale() {
		return static::find()->select('id')
			->where('staleAt < now()');
	}

	/**
	 * Set arbitrary notification data
	 *
	 * If this data contains a "title" and "description" property, then this will be
	 * used as such.
	 *
	 * @param array $data
	 * @return Alert
	 * @throws JsonException
	 */
	public function setData(array $data): Alert
	{
		$this->data = JSON::encode(array_merge((array) $this->getData(), $data));

		return $this;
	}


	protected function internalSave(): bool
	{
		if(!self::$enabled) {
			throw new BadMethodCallException("Alerts are disabled. Please check this before creating alerts");
		}

		if($this->isNew()) {

			$this->sendMail = User::findById($this->userId, ['mail_reminders'])->mail_reminders;

			if(isset($this->tag)) {
				//skip dismiss action below in internal delete
				$query = Query::normalize([
					'entityTypeId' => $this->entityTypeId,
					'entityId' => $this->entityId,
					'tag' => $this->tag,
					'userId' => $this->userId
				])
					// Skip dismiss update in internalDelete below
					->setData(['preventDismiss' => true]);

				if (!static::delete($query)) {
					return false;
				}
			}
		}
		if(!parent::internalSave()) {
			return false;
		}

		return true;
	}

	protected static function internalDelete(Query $query): bool
	{
		if(empty($query->getData()['preventDismiss'])) {
			$alerts = Alert::find()->mergeWith($query);

			$grouped = [];
			foreach ($alerts as $alert) {
				$entityName = $alert->getEntity();
				if (!isset($grouped[$entityName])) {
					$grouped[$entityName] = [];
				}

				$grouped[$entityName][] = $alert;
			}

			foreach ($grouped as $entityName => $alerts) {
				$cls = EntityType::findByName($entityName)->getClassName();
				$cls::dismissAlerts($alerts);
			}
		}

		return parent::internalDelete($query);
	}

//	private $props;

//	/**
//	 * @throws AccessDenied
//	 * @throws JsonException
//	 */
//	private function getProps(): array
//	{
//		if(!isset($this->props)) {
//
//			$data = $this->getData();
//
//			if(!empty($data->title) && !empty($data->body)) {
//				$this->props = ['title' => $data->title, 'body' => $data->body];
//			} else {
//
//				$e = $this->findEntity();
//				if (!$e) {
//					$this->props = ['title' => null, 'body' => null];
//				} else {
//					$this->props = $e->alertProps($this);
//				}
//			}
//		}
//
//		return $this->props;
//	}
//
//	public function getTitle() {
//		return $this->getProps()['title'];
//	}
//
//	public function getBody() {
//		return $this->getProps()['body'];
//	}

}