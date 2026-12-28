<?php

namespace go\core\model;

use Cron\CronExpression;
use DateTime as CoreDateTime;
use DateTimeInterface;
use go\core\acl\model\AdminOnlyTrait;
use go\core\ErrorHandler;
use go\core\jmap\Entity;
use go\core\model\Module as ModuleModel;
use go\core\orm\exception\SaveException;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;
use go\core\validate\ErrorCode;
use Exception;
use go\core\db\Criteria;
use Throwable;

class CronJobSchedule extends Entity
{
	use AdminOnlyTrait;

	/**
	 * The Entity ID
	 */
	public ?string $id;

	public string $moduleId;
	/**
	 * @var string
	 */
	public ?string $description;
	/**
	 * @var string
	 */
	public string $name;
	/**
	 * @var string
	 */
	public string $expression;
	/**
	 * @var bool
	 */
	public bool $enabled = true;

	public ?DateTimeInterface $nextRunAt;
	public ?DateTimeInterface $lastRunAt;
	public ?DateTimeInterface $runningSince;

	public ?string $lastError;
	
	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('core_cron_job');
	}

	public static function loggable(): bool
	{
		return false;
	}


	/**
	 * @throws Exception
	 */
	protected function internalValidate()
	{

		if (isset($this->expression) && !CronExpression::isValidExpression($this->expression)) {
			$this->setValidationError('expression', ErrorCode::MALFORMED);
			return;
		}
		
		if($this->isModified('name')) {
			$cls = $this->getCronClass();
			if(!class_exists($cls)) {
				$this->setValidationError('name', ErrorCode::NOT_FOUND);
			}
			
			if(!is_a($cls, CronJob::class, true)) {
				$this->setValidationError('name', ErrorCode::INVALID_INPUT, "The given name is not a CronJob class.");
			}
		}
		
		if ($this->isModified('nextRunAt') && isset($this->nextRunAt)) {
			//round up to the next minute, a time on the minute stays as it is
			$seconds = (int) $this->nextRunAt->format('s');
			if ($seconds > 0 && !go()->getDebugger()->enabled) {
				$this->nextRunAt->modify("+" . (60 - $seconds) . " second");
			}
		} else if (($this->isModified('expression') || (!isset($this->nextRunAt)) && $this->enabled)) {
			$this->nextRunAt = $this->getNextRunDate();
		}

		if (!$this->enabled) {
			$this->nextRunAt = null;
		}

		parent::internalValidate();
	}

	/**
	 * Try to determine when to run the current job next
	 *
	 * @return CoreDateTime|null
	 */
	private function getNextRunDate(): ?CoreDateTime
	{

		if (!isset($this->expression)) {
			return null;
		}
		
		$now = $this->getLocalDateTime();
		$cronExpression = CronExpression::factory($this->expression);
		return $cronExpression->getNextRunDate($now);
	}

	/**
	 * @return string
	 * @throws Exception
	 */
	public function getCronClass(): string
	{
		$module = Module::findById($this->moduleId);
		// As per 26.1 the old ActiveRecard based cron system is gone. Therefore, we need to support the old namespacing
		if (is_null($module->package)) {
			return "GO\\".ucfirst($module->name) . "\\Cron\\" .$this->name;
		} elseif($module->package == "core" && $module->name == "core") {
			return "go\\core\\cron\\" . $this->name;
		}
		
		return "go\\modules\\" . $module->package . "\\" . $module->name . "\\cron\\" . $this->name;
	}


	/**
	 * Run the job or schedule it if it has not been scheduled yet.
	 * @throws Exception
	 */
	public function run(): void
	{
		//set runningSince to now
		$this->runningSince = $this->getLocalDateTime();
		$this->lastError = null;

		if (!$this->save()) {
			throw new SaveException($this);
		}
		
		$cls = $this->getCronClass();

		go()->debug("Running CRON method: " . $cls);
		try {
			$cron = new $cls;			
			$cron->run($this);
		} catch (Throwable $ex) {
			ErrorHandler::logException($ex);
			$this->lastError = $ex->getMessage();
		}

		$this->lastRunAt = $this->getLocalDateTime();
		$this->runningSince = null;
		$this->nextRunAt = $this->getNextRunDate();

		if (!$this->save()) {
			throw new Exception("Could not save CRON job");
		}
	}

	/**
	 * Finds all cronjobs that should be executed.
	 *
	 * It also finds cron jobs that are not scheduled yet and it will calculate the
	 * scheduled date for the jobs.
	 *
	 * @return bool true if a job was ran
	 * @throws Exception
	 */
	public static function runNext(): bool
	{
		$jobs = static::findDue()->all();

		if(count($jobs) === 0) {
			return false;
		}

		foreach($jobs as $job) {
			go()->debug("Running " . $job->name);
			$job->run();
		}
		return true;
	}

	/**
	 * Find the enabled jobs that are due or not scheduled yet, the first due first.
	 *
	 * A job of a disabled module isn't due. It keeps its own enabled state, so it runs again when the module is enabled.
	 *
	 * @return Query<static>
	 */
	public static function findDue(): Query
	{
		$now = (new self)->getLocalDateTime();
		$query = static::find();
		$alias = $query->getTableAlias();
		return $query->join('core_module', 'module', 'module.id = ' . $alias . '.moduleId')
			->where($alias . '.enabled', '=', true)
			->andWhere('module.enabled', '=', true)
			->andWhere((new Criteria())
				->andWhere($alias . '.nextRunAt', '<=', $now)
				->orWhere($alias . '.nextRunAt', 'IS', null)
			)
			->orderBy([$alias . '.nextRunAt' => 'ASC']);
	}

	/**
	 * Find crob job by name
	 *
	 * @param string $name
	 * @param string $package
	 * @param string $module
	 * @return ?CronJobSchedule
	 */
	public static function findByName(string $name, string $package = "core", string $module = "core"): ?CronJobSchedule
	{
		$module = ModuleModel::findByName($package, $module);

		if(!$module) {
			return null;
		}

		return static::find()
			->where('moduleId','=', $module->id)
			->andWhere('name', '=', $name)
			->single();
	}

	/**
	 * Get current time in the default time zone.
	 *
	 * By default, the timezone in newer code is set to UTC. This makes perfect sense, except for cron jobs, which should
	 * adhere to local time.
	 *
	 * @todo: if there are more use cases for localized DateTimes, move to go\core\util\Datetime ?
	 *
	 * @return CoreDateTime
	 */
	private function getLocalDateTime(): CoreDateTime
	{
		$now = new CoreDateTime();
		$now->setTimeZone(new \DateTimeZone(go()->getSettings()->defaultTimezone));
		return $now;
	}
}
