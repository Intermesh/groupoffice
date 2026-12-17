<?php

namespace go\modules\community\documentserver\agent;

use go\modules\community\documentserver\model\Document;
use go\modules\community\documentserver\model\DocumentAgentJob;
use go\modules\community\documentserver\model\FileToken;
use go\modules\community\documentserver\model\VersionAuthor;
use go\modules\community\documentserver\Module;
use go\modules\community\documentserver\service\DocumentService;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FileLocked;
use go\modules\community\files\service\FilesService;

/**
 * Does a job of an AI assistant with the Document Builder of the document server, on a file that nobody has open
 *
 * The document server downloads a script from GroupOffice ({@see script()}): it opens the file, runs the same code as
 * the editor plugin (plugin/assistant/runner.js) and saves the file and the result. The job is in the script as data. Changes are saved
 * only when every operation succeeded, as a new version of the file with tracked changes by the assistant.
 *
 * The file is locked while the document server works on it, so other people's editors open it read-only. Before the
 * new version is saved, it's checked again that nobody opened or changed the file meanwhile.
 */
class BuilderJob
{
	/**
	 * The formats of text documents that the Document Builder changes. Other text documents can only be read.
	 */
	public const FORMATS = ['docx', 'odt'];

	/**
	 * Per editor type ({@see \go\modules\community\documentserver\model\Document::getDocumentType()}): the code
	 * that does the job and its function, the code that puts the result in the file, the format and name of the file
	 * that has the result, and the formats that the Document Builder changes
	 */
	private const EDITORS = [
		'word' => ['runner' => 'runner.js', 'function' => 'goAssistantRunJob', 'result' => 'builder-result.js', 'resultFormat' => 'txt', 'formats' => self::FORMATS],
		'cell' => ['runner' => 'runner-cell.js', 'function' => 'goAssistantRunCellJob', 'result' => 'builder-result-cell.js', 'resultFormat' => 'csv', 'formats' => ['xlsx']],
		'slide' => ['runner' => 'runner-slide.js', 'function' => 'goAssistantRunSlideJob', 'result' => 'builder-result-slide.js', 'resultFormat' => 'pptx', 'formats' => ['pptx']],
	];

	/**
	 * The formats of an editor type that the Document Builder changes
	 *
	 * @return string[]
	 */
	public static function formats(string $editor): array
	{
		return self::EDITORS[$editor]['formats'] ?? [];
	}

	/**
	 * Seconds that tracked changes may be older than the start of the job, for a document server clock that is behind
	 */
	private const CLOCK_MARGIN = 120;

	/**
	 * The script for the Document Builder
	 *
	 * Lines that start with "builder." are commands of the Document Builder, which it runs in order with the JavaScript
	 * between them, and can't be inside JavaScript blocks. The job is data on one line of JavaScript: JSON, in which
	 * a line break is always escaped. The changed file is always saved for the formats that can be changed, and only
	 * used when every operation succeeded.
	 *
	 * @param string $downloadUrl The URL of the file for the document server
	 * @param string $format The extension of the file
	 * @param array $job The job for the runner, see {@see jobData()}
	 * @param string $editor The editor type of the file: word, cell or slide
	 */
	public static function script(string $downloadUrl, string $format, array $job, string $editor = 'word'): string
	{
		if (!isset(self::EDITORS[$editor])) {
			throw new \InvalidArgumentException('The assistant doesn\'t work in ' . $editor . ' documents');
		}
		$type = self::EDITORS[$editor];
		$dir = dirname(__DIR__);
		$json = fn(mixed $value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);

		$script = 'builder.OpenFile(' . $json($downloadUrl) . ");\n"
			. 'var goAssistantJob = ' . $json($job) . ";\n"
			. file_get_contents($dir . '/plugin/assistant/' . $type['runner']) . "\n"
			. 'var goAssistantRunner = ' . $type['function'] . ";\n"
			. file_get_contents($dir . '/agent/builder-run.js') . "\n";
		if (in_array($format, $type['formats'], true)) {
			$script .= 'builder.SaveFile(' . $json($format) . ', ' . $json('output.' . $format) . ");\n";
		}
		return $script
			. file_get_contents($dir . '/agent/' . $type['result']) . "\n"
			. 'builder.SaveFile(' . $json($type['resultFormat']) . ', ' . $json(self::resultName($editor)) . ");\n"
			. "builder.CloseFile();\n";
	}

	/**
	 * The name of the file with the result of the script
	 */
	private static function resultName(string $editor): string
	{
		return 'result.' . self::EDITORS[$editor]['resultFormat'];
	}

	/**
	 * The job for runner.js in the script
	 */
	public static function jobData(DocumentAgentJob $job): array
	{
		return [
			'kind' => $job->getKind(),
			'label' => $job->label,
			'authorId' => $job->authorId,
			'operations' => $job->getOperations(),
			'viewMode' => false,
			// GroupOffice names the author in a docx file when the document server can't, see RevisionAuthors
			'allowPlainTracking' => true
		];
	}

	/**
	 * Do a job
	 *
	 * @param FileInfo $file
	 * @param DocumentAgentJob $job The saved job, with its kind, operations and the assistant. The script page serves
	 *   it while it runs.
	 * @param callable(): bool $isClosed Whether nobody has the file open in the editor. Checked again before the changes
	 *   are saved.
	 * @return array The result of the script: {ok, data} for reading, {ok, applied, changed, error} for changes
	 * @throws AgentError When the job can't be done
	 */
	public function run(FileInfo $file, DocumentAgentJob $job, callable $isClosed): array
	{
		$fileId = (int) $file->id;
		$userId = (int) $job->userId;
		$edit = $job->getKind() === DocumentAgentJob::KIND_EDIT;
		$format = $file->extension();
		$editor = Document::getDocumentType($file);
		$formats = self::formats($editor);

		if ($edit && !in_array($format, $formats, true)) {
			throw new AgentError('The assistant can only change ' . implode(' and ', $formats) . ' files that nobody has open. Open "' . $file->name . '" in the editor of GroupOffice, then try again.');
		}

		$since = (new \DateTimeImmutable())->modify('-' . self::CLOCK_MARGIN . ' seconds');
		$mtime = $file->modifiedAt->getTimestamp();
		$version = $file->version;

		if ($edit) {
			$this->lock($file, $userId);
		}
		try {
			if ($edit && !$isClosed()) {
				throw new AgentError('Someone opened "' . $file->name . '" in the editor. Try again: the assistant then works in their editor if it\'s you.');
			}

			$urls = $this->buildJob(
				$edit,
				Module::pageUrl(FileToken::PURPOSE_BUILDER, $fileId, FileToken::create(FileToken::PURPOSE_BUILDER, $fileId, $userId, null, null, null, (int) $job->id))
			);

			$result = $this->result($urls, $editor);
			if (!$edit || empty($result['ok']) || empty($result['applied'])) {
				return $result;
			}

			if (!isset($urls['output.' . $format])) {
				throw new AgentError('The document server didn\'t save the changes. Nothing was changed.');
			}
			$output = $this->fetch($urls['output.' . $format]);
			$outputPath = $output->path();
			try {
				if (!empty($result['plainTracking'])) {
					// Only in a docx file can the author be added
					if ($format !== 'docx') {
						throw new AgentError('This document server can\'t mark changes in ' . $format . ' files as the assistant\'s. Open "' . $file->name . '" in the editor of GroupOffice, then try again. Nothing was changed.');
					}
					try {
						RevisionAuthors::stamp($output->path(), $job->label, $since);
					} catch (\RuntimeException $e) {
						throw new AgentError('The changed document couldn\'t be read: ' . $e->getMessage() . ' Nothing was changed.');
					}
				}

				// The version goes up when the content is replaced, also within the same second
				$now = FilesService::system()->getFile($fileId);
				if ($now->modifiedAt->getTimestamp() !== $mtime || $now->version !== $version || !$isClosed()) {
					throw new AgentError('Someone changed or opened "' . $file->name . '" while the assistant worked. Nothing was changed. Read the document again before you try again.');
				}

				try {
					// The assistant checked the permission of the user. The old content is kept as a version.
					$file = FilesService::system()->replace($fileId, new \go\core\fs\File($outputPath), Module::AGENT_LOCK_ID);
				} catch (FileLocked) {
					throw new AgentError('Someone locked "' . $file->name . '" while the assistant worked. Nothing was changed.');
				}
			} finally {
				if (is_file($outputPath)) {
					unlink($outputPath);
				}
			}

			VersionAuthor::record($fileId, $file->modifiedAt->getTimestamp(), [$job->authorId => $job->label]);
			$result['saved'] = true;
			return $result;
		} finally {
			if ($edit) {
				$this->unlock($fileId);
			}
		}
	}

	/**
	 * Run the script, and tell after a failed change that nothing was changed
	 *
	 * @return array<string, string> The files the script saved: name => URL
	 * @throws AgentError
	 */
	private function buildJob(bool $edit, string $scriptUrl): array
	{
		try {
			return $this->build($scriptUrl);
		} catch (AgentError $e) {
			throw $edit ? new AgentError($e->getMessage() . ' Nothing was changed.', 0, $e) : $e;
		}
	}

	/**
	 * Run the script with the Document Builder
	 *
	 * @return array<string, string> The files the script saved: name => URL
	 * @throws AgentError
	 */
	protected function build(string $scriptUrl): array
	{
		try {
			return (new DocumentService())->build($scriptUrl);
		} catch (\Exception $e) {
			\go\core\ErrorHandler::logException($e);
			throw new AgentError('The document server couldn\'t do the job: ' . $e->getMessage() . '.');
		}
	}

	/**
	 * Download a file that the script saved
	 *
	 * @throws AgentError
	 */
	protected function fetch(string $url): \GO\Base\Fs\File
	{
		$file = \GO\Base\Fs\File::tempFile();
		try {
			DocumentService::download($url, new \go\core\fs\File($file->path()));
		} catch (\Exception $e) {
			if ($file->exists()) {
				$file->delete();
			}
			throw new AgentError('The result couldn\'t be downloaded from the document server: ' . $e->getMessage());
		}
		return $file;
	}

	/**
	 * The result that the script saved
	 *
	 * @param array<string, string> $urls
	 * @throws AgentError
	 */
	private function result(array $urls, string $editor): array
	{
		$name = self::resultName($editor);
		if (!isset($urls[$name])) {
			throw new AgentError('The document server returned no result.');
		}

		$file = $this->fetch($urls[$name]);
		try {
			$text = match ($editor) {
				'cell' => self::resultFromCsv($file->path()),
				'slide' => self::resultFromPresentation($file->path()),
				default => (string) file_get_contents($file->path()),
			};
		} finally {
			$file->delete();
		}

		// A text file of the document server starts with a byte order mark
		$text = trim(preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? '');
		$result = json_decode($text, true);
		if (!is_array($result)) {
			throw new AgentError('The document server returned an invalid result.');
		}
		return $result;
	}

	/**
	 * The JSON that builder-result-cell.js put in the first column of a sheet, which the script saved as CSV
	 */
	public static function resultFromCsv(string $path): string
	{
		$csv = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path)) ?? '';
		$handle = fopen('php://memory', 'r+');
		fwrite($handle, $csv);
		rewind($handle);
		$json = '';
		while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
			$part = (string) ($row[0] ?? '');
			if (!str_starts_with($part, '#')) {
				break;
			}
			$json .= substr($part, 1);
		}
		fclose($handle);
		return $json;
	}

	/**
	 * The JSON that builder-result-slide.js put in the only slide of a presentation
	 */
	public static function resultFromPresentation(string $path): string
	{
		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			return '';
		}
		try {
			$xml = $zip->getFromName('ppt/slides/slide1.xml');
		} finally {
			$zip->close();
		}
		if (!is_string($xml) || $xml === '') {
			return '';
		}

		$dom = new \DOMDocument();
		if (!$dom->loadXML($xml, LIBXML_NONET)) {
			return '';
		}
		$text = '';
		foreach ($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main', 't') as $node) {
			$text .= $node->textContent;
		}
		return $text;
	}

	/**
	 * Lock the file for the user, so the editor opens it read-only for others
	 *
	 * A lock that the user set with "Lock" in the menu does that already, and stays as it is: it has no expiry time and
	 * stays after the job. {@see unlock()} only removes the lock of the job.
	 */
	private function lock(FileInfo $file, int $userId): void
	{
		if ($file->lock && $file->lock->isUserLock() && $file->lock->userId === $userId) {
			return;
		}

		try {
			FilesService::system()->lock($file->id, Module::AGENT_LOCK_ID, null, $userId);
		} catch (FileLocked) {
			throw new AgentError('"' . $file->name . '" couldn\'t be locked, so it can\'t be changed now.');
		}
	}

	/**
	 * Remove the lock of this job, unless someone else locked the file
	 */
	private function unlock(int $fileId): void
	{
		try {
			FilesService::system()->unlock($fileId, Module::AGENT_LOCK_ID);
		} catch (FileLocked|\go\core\exception\NotFound) {
			// Someone else locked it, or it's gone
		}
	}
}
