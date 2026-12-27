<?php

namespace go\modules\community\documentserver\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\util\ArrayObject;
use go\modules\community\documentserver\model;

/**
 * Jobs of the user's AI assistant, done in the user's own editor
 *
 * The editor page claims a job for its file ({@see claim()}), lets the editor plugin do it, and stores the result
 * ({@see complete()}). Jobs can't be created or changed otherwise through the API.
 *
 * @extends EntityController<\go\modules\community\documentserver\model\DocumentAgentJob>
 */
class DocumentAgentJob extends EntityController
{
	protected function entityClass(): string
	{
		return model\DocumentAgentJob::class;
	}

	/**
	 * Handles the DocumentAgentJob/get command. Only jobs of the current user are found.
	 *
	 * @see https://jmap.io/spec-core.html#/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles the DocumentAgentJob/changes command
	 *
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * Claim the next job of the current user for a file, for one editor tab
	 *
	 * @apiPermission Module access: only jobs of the current user are claimed, which the server made for files the user may use
	 * @apiParam string fileId Required. ID of the file that is open in the editor
	 * @apiParam string tabId Required. ID of the editor tab, so only one tab runs the job
	 * @param array{fileId: int|string, tabId: string} $params
	 * @return array{job: ?array} The job for the editor plugin, null when there is none
	 * @throws InvalidArguments
	 */
	public function claim(array $params): array
	{
		$fileId = $params['fileId'] ?? null;
		if (!is_scalar($fileId) || !ctype_digit((string) $fileId)) {
			throw new InvalidArguments("'fileId' is required");
		}

		$job = model\DocumentAgentJob::claim((int) $fileId, (int) go()->getUserId(), self::tabId($params));
		return ['job' => $job ? $job->toPluginJob() : null];
	}

	/**
	 * Store the result of a job that the tab claimed
	 *
	 * @apiPermission Module access: only a job of the current user that this tab claimed and that is still running is completed
	 * @apiParam string id Required. ID of the job
	 * @apiParam string tabId Required. ID of the editor tab that claimed the job
	 * @apiParam object result Required. The result of the job
	 * @param array{id: int|string, tabId: string, result: array} $params
	 * @return array{success: bool}
	 * @throws InvalidArguments
	 */
	public function complete(array $params): array
	{
		$id = $params['id'] ?? null;
		if (!is_scalar($id) || !ctype_digit((string) $id)) {
			throw new InvalidArguments("'id' is required");
		}
		if (!isset($params['result']) || !is_array($params['result'])) {
			throw new InvalidArguments("'result' must be an object");
		}

		return ['success' => model\DocumentAgentJob::complete((int) $id, (int) go()->getUserId(), self::tabId($params), $params['result'])];
	}

	/**
	 * @throws InvalidArguments
	 */
	private static function tabId(array $params): string
	{
		$tabId = $params['tabId'] ?? null;
		if (!is_string($tabId) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $tabId)) {
			throw new InvalidArguments("'tabId' must be 8 to 64 letters, digits, '-' or '_'");
		}
		return $tabId;
	}
}
