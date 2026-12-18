<?php

namespace go\modules\community\documentserver\controller;

use go\core\http\Exception;
use go\core\http\Response;
use go\modules\community\documentserver\agent\BuilderJob;
use go\modules\community\documentserver\model\Document;
use go\modules\community\documentserver\model\DocumentAgentJob;
use go\modules\community\documentserver\model\FileToken;
use go\modules\community\documentserver\Module as DocumentServerModule;
use go\core\Controller;

/**
 * The script that the Document Builder of the document server runs for an AI assistant, see {@see BuilderJob}
 */
class BuilderController extends Controller
{
	/**
	 * The script for a job of an AI assistant on a file. It opens the file with a short-lived download URL and contains
	 * the job as data.
	 *
	 * @apiPermission Checked in FilesService::getFile(): a builder file token for the file and a running Document Builder job of the user of the token on
	 *   that file, and read permission on the file for that user
	 * @param string|int $fileId
	 * @throws Exception
	 */
	public function script($fileId): void
	{
		$token = DocumentServerModule::fileToken();
		if (!$token || $token->purpose !== FileToken::PURPOSE_BUILDER || $token->fileId !== (int) $fileId || !isset($token->jobId)) {
			throw new Exception(403);
		}

		$job = DocumentAgentJob::findById($token->jobId);
		if (!$job || (int) $job->fileId !== $token->fileId || (int) $job->userId !== $token->userId
			|| $job->path !== DocumentAgentJob::PATH_BUILDER || $job->status !== DocumentAgentJob::STATUS_RUNNING) {
			throw new Exception(403);
		}

		try {
			$file = \go\modules\community\files\service\FilesService::get()->getFile((int) $fileId);
		} catch (\go\core\exception\NotFound) {
			throw new Exception(404);
		} catch (\go\core\exception\Forbidden) {
			throw new Exception(403);
		}

		$response = Response::get();
		$response->setHeader('Content-Type', 'text/javascript; charset=utf-8');
		$response->setHeader('Cache-Control', 'no-store');
		$response->output(BuilderJob::script(DocumentServerModule::pageUrl(FileToken::PURPOSE_DOWNLOAD, (int) $file->id,
			FileToken::create(FileToken::PURPOSE_DOWNLOAD, (int) $file->id, $token->userId, null, null, FileToken::BUILDER_LIFETIME)),
			$file->extension(), BuilderJob::jobData($job), Document::getDocumentType($file)));
	}
}
