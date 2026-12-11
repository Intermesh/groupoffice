<?php
namespace go\core\data\convert;

use Exception;
use go\core\db\DbException;
use go\core\ErrorHandler;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\jmap\EntityController;
use go\core\model\Acl;
use go\core\model\Alert;
use go\core\orm\Entity;
use go\core\orm\EntityType;
use go\core\orm\exception\SaveException;
use go\core\orm\Query;
use go\core\util\DateTime;
use go\modules\business\support\Module;
use JsonException;
use Throwable;

/**
 * Abstract converter class
 * 
 * Used for converting entities into other formats.
 * 
 * Converters must be put in a "convert" folder / namespace to work with the
 * \go\core\jmap\EntityController::export() function
 * 
 * 
 * @example Client javascript
 * 
 * ```
 * onExport: function () {
 * 		
 * 		var win = window.open("about:blank");
 * 		
 * 		var promise = go.Jmap.request({
 * 			method: "Contact/query",
 * 			params: Ext.apply(this.grid.store.baseParams, this.grid.store.lastOptions.params, {limit: 0, start: 0}),
 * 			callback: function (options, success, response) {
 * 			}
 * 		});
 * 		
 * 		go.Jmap.request({
 * 			method: "Contact/export",
 * 			params: {
 * 				converter: "JSON",
 * 				"#ids": {
 * 					resultOf: promise.callId,
 * 					path: "/ids"
 * 				}
 * 			},
 * 			callback: function (options, success, response) {
 * 				win.location = go.Jmap.downloadUrl(response.blobId);
 * 			}
 * 		});
 * 	}
 * ```
 * 
 * 
 * @see EntityController::export()
 */
abstract class AbstractConverter {




	/**
	 * The index number of the import
	 *
	 * @var int
	 */
	protected $index;

	/**
	 * Extra parameters sent by the client for importing.
	 *
	 * Typically, a 'values' property is sent which you can apply to each entity in {@see importEntity()}:
	 *
	 * ```
	 * if(isset($this->clientParams['values'])) {
	 *  $entity->setValues($this->clientParams['values']);
	 * }
	 * ```
	 *
	 * @var array
	 */
	protected $clientParams;

	/**
	 * The class name of the entity we're importing
	 * @var class-string<Entity>
	 */
	protected $entityClass;

	/**
	 * The extension provided by the client.
	 *
	 * @var string
	 */
	protected $extension;

	protected ?Alert $alert = null;
	private string $exportId;


	/**
	 * Total records to import or export. If not set progress can't be calculated.
	 * @var int
	 */
	public int $total = 0;

	/**
	 * AbstractConverter constructor.
	 * @param string $extension eg. "csv"
	 * @param string $entityClass The entity class model. eg. go\modules\community\addressbook\model\Contact
	 */
	public function __construct(string $extension, string $entityClass) {
		$this->extension = strtolower($extension);
		$this->entityClass = $entityClass;

		$this->exportId = uniqid();
		$this->init();
	}
	
	protected function init() {
		
	}

	/**
	 * Return list of supported file extensions in lower case!
	 * eg. ['csv'];
	 *
	 * @return string[]
	 */
	abstract public static function supportedExtensions(): array;

	/**
	 * Check if this converter supports the given extension
	 * @param string $extension eg. "csv"
	 * @return bool
	 */
	public static function supportsExtension(string $extension): bool
	{
		return in_array(strtolower($extension), static::supportedExtensions());
	}
	
	/**
	 * The name of the convertor
	 * 
	 * @return string eg, JSON or CSV
	 */
	public function getName(): string
	{
		$classParts = explode("\\", static::class);
		return array_pop($classParts);
	}
	
	/**
	 * Get the file name extention
	 * 
	 * @return string eg. "csv"
	 */
	public function getFileExtension(): string
	{
		return $this->extension;
	}

	protected function getAlert() {

		if(!$this->alert) {
			$this->alert = new Alert();

			$module = \go\core\model\Module::findByClass($this->entityClass, ['id', 'name', 'package']);

			$this->alert->setEntity($module);
			$this->alert->userId = go()->getUserId();
			$this->alert->triggerAt = new DateTime();
			$this->alert->tag = 'export-' . $this->exportId;
		}

	}

	protected function notifyStart(bool $import = true) {
		$this->alert = new Alert();

		$module = \go\core\model\Module::findByClass($this->entityClass, ['id', 'name', 'package']);

		$this->alert->setEntity($module);
		$this->alert->userId = go()->getUserId();
		$this->alert->triggerAt = new DateTime();
		$this->alert->setData([
				'title' => $import ? go()->t("Importing") : go()->t("Exporting"),
				'body' => $import ?  go()->t("The import has started in the background") : go()->t("The export has started in the background"),
				'persistent' => true,
				'progress' => 0
			]
		);

		if (!$this->alert->save()) {
			throw new SaveException($this->alert);
		}
	}

	protected function notifyEnd(bool $import, int $count, int $errorCount, Blob|null $blob = null) {

		if($import) {
			$this->alert->setData([
					'title' => go()->t("Import finished"),
					'body' => go()->t("Imported") . ': ' . $count . "\n" . go()->t("Errors") . ": " . $errorCount,
					'persistent' => false
				]
			);
		}else {
			$url = go()->getAuthState()->getDownloadUrl($blob->id);

			$this->alert->setData([
					'title' =>  go()->t("Export finished"),
					'body' =>   "<a class=\"normal-link\" href=\"" . $url . "\">" . go()->t("Download ") . $blob->name . "</a>",
					'persistent' => false
				]
			);
			$this->alert->sendMail = true;
		}
		if (!$this->alert->save()) {
			throw new SaveException($this->alert);
		}
	}

	protected function notifyCount(bool $import, int $count, int $errorCount) {
		$this->alert->setData([
				'title' => $import ? go()->t("Import in progress") : go()->t("Export in progress"),
				'body' =>  ($import ? go()->t("Imported") : go()->t("Exported")) . ": ". $count ."\n". go()->t("Errors"). ": ".$errorCount,
				'persistent' => true,
				'progress' => $this->total ? ceil($count * 100 / $this->total) : 0 ,
			]
		);
		if (!$this->alert->save()) {
			throw new SaveException($this->alert);
		}
		EntityType::push();
	}

	/**
	 * @param string $error
	 * @return void
	 * @throws SaveException
	 * @throws JsonException
	 * @throws Exception
	 */
	protected function notifyError(bool $import, string $error)
	{
		if(!isset($this->alert)) {
			//notify is off
			return;
		}
		$this->alert->setData([
				'title' => $import ? go()->t("Import error") : go()->t("Export error"),
				'body' => $error,
				'persistent' => false,
			]
		);
		if (!$this->alert->save()) {
			throw new SaveException($this->alert);
		}
		EntityType::push();
	}


  /**
   * Read file and import them into Group-Office
   *
   * The flow:
   *
   * {@see initImport()}
   *
   * For each record:
   *
   * {@see nextImportRecord()}
   * {@see importEntity()}
   * {@see afterSave()}
   *
   * And finally
   *
   * {@see finishImport()}
   *
   * @param File $file the source file
   * @param array $params Extra import parameters. By default this can only hold 'values' which is a key value array that will be set on each model.
   * @return array ['count', 'errors', 'success']
   * @throws Exception
   */
	public final function importFile(File $file, array $params = array()): array
	{
		$response = ['count' => 0, 'errors' => [], 'success' => true];

		$this->clientParams = $params;

		$this->notifyStart();

		try {

			$this->initImport($file);

			$this->index = 0;

			while ($this->nextImportRecord()) {

				try {

					$entity = $this->importEntity();

					//ignore when false is returned. This is not an error. But intentional. Like CSV skipping a blank line for example.
					if (is_null($entity)) {
						$this->index++;
						continue;
					}

					// Updating an existing item requires write permission. If it's moved to another container then write
					// permission is required on both.
					if ($entity->hasPermissionLevel($entity->isNew() ? Acl::LEVEL_CREATE : Acl::LEVEL_WRITE)) {
						$entity->save();
					} else {
						$msg = "Item " . $this->index . ": access denied";
						$this->notifyError(true, $msg);

						$response['errors'][] = $msg;
						continue;
					}

					//push changes after each 100 imports
					EntityType::push(100);

					if ($entity->hasValidationErrors()) {
						foreach ($entity->getValidationErrors() as $key => $validationError) {
							$msg = "Validation error in item " . $this->index . ": " . $key . " - " . $validationError['description'];
							$this->notifyError(true, $msg);

							$response['errors'][] = $msg;

						}
					} elseif ($this->afterSave($entity)) {
						$response['count']++;
					} else {
						$msg = "Item " . $this->index . ": Import afterSave returned false";
						$response['errors'][] = $msg;

						$this->notifyError(true, $msg);
					}

					EntityType::push();

					$this->notifyCount(true, $response['count'], count($response['errors']));
				} catch (Throwable $e) {
					// Also catch errors (e.g. a TypeError from invalid data) so one bad item doesn't end the import
					ErrorHandler::logException($e);
					$response['errors'][] = "Item " . $this->index . ": " . $e->getMessage();
				}

				$this->index++;
			}

			$this->finishImport();

			$this->notifyEnd(true, $response['count'], count($response['errors']));

		}catch(\Throwable $e) {

			ErrorHandler::logException($e, "Failed to import file");

			$response['success'] = false;
			$response['errors'][] = $e->getMessage();

			$this->notifyError(true, $e->getMessage());
		}

		return $response;
	}

	/**
	 * Setup file reader
	 *
	 * @param File $file
	 */
	abstract protected function initImport(File $file): void;

	/**
	 * Reads next record from file. Returns true on success or false when done.
	 *
	 * This method must store the record inside this convertor so that {@see importEntity()} can use
	 * ot for importing.
	 *
	 * @return bool
	 */
	abstract protected function nextImportRecord(): bool;

	/**
	 * Import's a single entity
	 * 
	 * It uses the data stored in {@see nextImportRecord()} to create an entity and stores it.
	 * 
	 * When null is returned the result will be ignored. For example when you want to skip a CSV line because it's empty.
	 *
	 * @return ?Entity
	 */
	abstract protected function importEntity();


	/**
	 * Called after the entity has been imported.
	 *
	 * When you return false the import of the single entity will be rolled back.
	 *
	 * @param Entity $entity
	 * @return bool
	 */
	protected function afterSave(Entity $entity): bool
	{
		return true;
	}


	/**
	 * This method is called after all entities have been imported. Useful to clean things up.
	 *
	 * @return void
	 */
	protected function finishImport(): void
	{

	}


	/**
	 * Maximum number of items to export
	 *
	 * @var int
	 */
	public int $exportMaxItems = 100000;


	/** start of export */


	/**
	 * Export entities to a blob
	 *
	 * @param string[] $entityIds
	 * @param array $params
	 * @param bool $notify
	 * @return Blob|null
	 * @throws JsonException
	 * @throws SaveException
	 */
	public function exportToBlob(array $entityIds, array $params = [], bool $notify = true): ?Blob
	{
		$this->total = count($entityIds);

		if($notify) {
			$this->notifyStart(false);
		}

		$this->clientParams = $params;
		$this->exportEntityIds = $entityIds;

		try {
			$this->initExport();

			$errorCount = 0;
			$this->index = 0;
			foreach ($entityIds as $entityId) {

				try {
					$entity = $this->entityClass::findById($entityId);

					// One answer for missing and unreadable ids, so an export doesn't reveal which ids exist
					if(!$entity || !$entity->hasPermissionLevel(Acl::LEVEL_READ)) {
						throw new NotFound();
					}

					$this->exportEntity($entity);

				} catch (Throwable $e) {
					$errorCount++;
					ErrorHandler::logException($e);
					$this->writeExportError($e);
				}

				$this->index++;

				if($notify) {
					$this->notifyCount(false, $this->index, $errorCount);
				}
			}

			$blob = $this->finishExport();

			if($notify) {
				$this->notifyEnd(false, $this->index, 0, $blob);
			}

			return $blob;
		} catch (Throwable $e) {
			ErrorHandler::logException($e);

			if($notify) {
				$this->notifyError(false, $e->getMessage());
			}
		}

		return null;
	}

	protected function writeExportError(Throwable $e) : void {

	}

  /**
   * @var string[]
   */
  protected array $exportEntityIds;

	/**
	 * Initialize the import. For example create temporary file and open it.
	 *
	 * @return void
	 */
	abstract protected function initExport(): void;



	/**
	 * Export the given entity
	 *
	 * @param Entity $entity
	 * @return void
	 */
	abstract protected function exportEntity(Entity $entity): void;

	/**
	 * Finish the export retuning a Blob with the data
	 *
	 * @return Blob
	 */
	abstract protected function finishExport(): Blob;

}