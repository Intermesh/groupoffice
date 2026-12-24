<?php

namespace go\modules\business\filesearch;

use go\core\fs\Blob;
use go\core\model\Module as ModuleModel;
use go\core\orm\EntityType;
use go\modules\business\filesearch\model\Settings;
use go\modules\business\filesearch\service\Indexer;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileNodeTestCase;

require_once __DIR__ . '/FileSearchFixtureTrait.php';
require_once __DIR__ . '/../../community/files/model/FileNodeTestCase.php';

/**
 * Files are found by their content, but only those that the user may read
 */
class FileSearchTest extends FileNodeTestCase
{
	use FileSearchFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		try {
			self::installFileSearch();
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallFileSearch();
		parent::tearDownAfterClass();
	}

	private static function word(): string
	{
		return 'zq' . substr(str_shuffle(str_repeat('abcdefghijklmnopqrstuvwxy', 3)), 0, 12);
	}

	private function textFile(string $name, string $content, ?string $folderId = null): string
	{
		$node = new FileNode();
		$node->setValues(['@type' => FileNode::TYPE_FILE, 'name' => $name, 'parentId' => $folderId ?? $this->root->id, 'blobId' => $this->blobId($content)]);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		return $node->id;
	}

	private function find(array $filter, ?int $userId = null): array
	{
		$ids = $this->call($userId ?? self::$reader->id, 'FileNode/query', ['filter' => $filter])['ids'];
		sort($ids);
		return $ids;
	}

	private static function indexRow(string $nodeId): ?array
	{
		return Indexer::find(FileNode::findById($nodeId));
	}

	public function testFilesAreFoundByTheirContent(): void
	{
		$word = self::word();
		$id = $this->textFile('a.txt', "The $word of the Zürich office");
		$copy = $this->textFile('copy.txt', "The $word of the Zürich office");
		$other = $this->textFile('b.txt', "Only $word here");
		$this->assertSame([], $this->find(['body' => $word]), 'Not indexed yet');
		Indexer::run();

		$this->assertSame([$id, $copy, $other], $this->find(['body' => $word]));
		$this->assertSame([$id, $copy], $this->find(['body' => substr($word, 0, 9) . ' zurich']));
		$this->assertSame([$id, $copy], $this->find(['body' => "\"$word of the\""]));
		$this->assertSame([], $this->find(['body' => "\"$word the of\""]));
		$this->assertSame([$other], $this->find(['operator' => 'AND', 'conditions' => [
			['body' => $word], ['operator' => 'NOT', 'conditions' => [['body' => 'zurich']]]
		]]));
		$this->assertSame([], $this->find(['body' => '+-*']));
		$this->assertSame([], $this->find(['body' => $word], self::$stranger->id));
	}

	public function testTheTextFilterCombinesNameAndContent(): void
	{
		$name = self::word();
		$content = self::word();
		$both = $this->textFile("$name report.txt", "about $content");
		$this->textFile("$name.txt", 'nothing');
		$inContent = $this->textFile('x.txt', "$content alone");
		Indexer::run();

		$this->assertSame([$both], $this->find(['text' => "$name $content"]));
		$this->assertSame([$both, $inContent], $this->find(['text' => $content]));
		$this->assertCount(2, $this->find(['text' => $name]));
		$this->assertSame([], $this->find(['text' => $content], self::$stranger->id));
	}

	/**
	 * Without access to the module the content isn't searched
	 */
	public function testAccessToTheModule(): void
	{
		$name = self::word();
		$content = self::word();
		$id = $this->textFile("$name.txt", $content);
		Indexer::run();
		$module = ModuleModel::findByName('business', 'filesearch');
		$permissions = go()->getDbConnection()->select('*')->from('core_permission')->where('moduleId', '=', $module->id)->all();
		$forgetRights = function () {
			(new \ReflectionProperty(ModuleModel::class, 'userRightsCache'))->setValue(null, []);
			(new \ReflectionProperty(\go\core\auth\State::class, 'classRights'))->setValue(null, []);
		};
		go()->getDbConnection()->delete('core_permission', ['moduleId' => $module->id])->execute();
		$forgetRights();
		try {
			$this->assertSame([$id], $this->find(['text' => $name]));
			$this->assertSame([], $this->find(['text' => $content]));
			foreach (['body' => $content, 'author' => 'x'] as $filter => $value) {
				$this->assertSame('error', $this->callRaw(self::$reader->id, 'FileNode/query', ['filter' => [$filter => $value]])[0]);
			}
			$this->assertSame('error', $this->callRaw(self::$reader->id, 'business/filesearch/FileSearch/content', ['id' => $id])[0]);
		} finally {
			foreach ($permissions as $permission) {
				go()->getDbConnection()->insert('core_permission', $permission)->execute();
			}
			$forgetRights();
		}
	}

	/**
	 * The folder of a ticket has wider permissions than the ticket, so its files aren't in any search
	 */
	public function testFilesInTheTrashOrOfExcludedEntitiesAreNotFound(): void
	{
		$word = self::word();
		$folder = new FileNode();
		$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => 'entity', 'parentId' => $this->root->id]);
		$folder->setEntityInternal(EntityType::findByName('FileTemplate')->getId(), 1);
		$this->assertTrue($folder->save());
		$this->textFile('hidden.txt', "$word ticket", $this->folder('sub', $folder->id));
		$trashed = $this->textFile('trash.txt', "$word trash");
		$visible = $this->textFile('visible.txt', "$word visible");
		$this->textFile('._visible.txt', "$word of macOS");
		Indexer::run();

		$this->assertContains($trashed, $this->find(['body' => $word]));
		FileNode::findById($trashed)->moveToTrash();
		$this->assertSame([$visible], $this->find(['body' => $word]));
		$this->assertSame([$visible], $this->find(['text' => $word]));
	}

	public function testSnippetsAndContent(): void
	{
		$word = self::word();
		$id = $this->textFile('a.txt', "<b>before</b> $word after");
		$without = $this->textFile('b.txt', 'nothing here');
		Indexer::run();
		$method = 'business/filesearch/FileSearch/';

		$args = ['ids' => [$id, $without, $this->root->id, '999999999'], 'text' => $word];
		$this->assertSame([$id => "&lt;b&gt;before&lt;/b&gt; <mark>$word</mark> after"], $this->call(self::$reader->id, $method . 'snippets', $args)['snippets']);
		$this->assertSame([], $this->call(self::$stranger->id, $method . 'snippets', $args)['snippets']);

		$content = $this->call(self::$reader->id, $method . 'content', ['id' => $id, 'text' => $word]);
		$this->assertSame('indexed', $content['status']);
		$this->assertStringContainsString("<mark>$word</mark>", $content['html']);
		$this->assertSame('error', $this->callRaw(self::$stranger->id, $method . 'content', ['id' => $id])[0]);
	}

	public function testOnlyManagersSeeTheStatusAndRebuild(): void
	{
		foreach (['status', 'rebuild'] as $name) {
			$this->assertSame('error', $this->callRaw(self::$reader->id, "business/filesearch/FileSearch/$name", [])[0], $name);
		}
		$id = $this->textFile('a.txt', self::word());
		Indexer::run();
		$this->assertSame(0, $this->call(1, 'business/filesearch/FileSearch/status', [])['pending']);
		$this->assertGreaterThan(0, $this->call(1, 'business/filesearch/FileSearch/rebuild', ['all' => true])['pending']);
		$this->assertNull(self::indexRow($id));
	}

	public function testTheIndexFollowsTheContent(): void
	{
		$old = self::word();
		$new = self::word();
		$id = $this->textFile('a.txt', $old);
		Indexer::run();
		$oldBlob = FileNode::findById($id)->blobId;

		$file = FileNode::findById($id);
		$file->blobId = $this->blobId($new);
		$this->assertTrue($file->save());
		$this->assertSame([], $this->find(['body' => $old]), 'The old version is not the content');
		Indexer::run();
		$this->assertSame([$id], $this->find(['body' => $new]));
		$this->assertEmpty(go()->getDbConnection()->selectSingleValue('status')->from('filesearch_content')->where('blobId', '=', $oldBlob)->all());
	}

	/**
	 * The index doesn't keep content that nobody uses
	 */
	public function testTheIndexDoesNotKeepBlobs(): void
	{
		$this->assertNotContains('filesearch_content', array_column(Blob::getReferences(), 'table'));
	}

	public function testFilesThatCantBeReadAreNotTriedAgainUntilTheSettingsChange(): void
	{
		$damaged = $this->textFile('damaged.pdf', '%PDF-1.4 ' . self::word());
		$large = $this->textFile('large.txt', str_repeat('large ', 200000) . self::word());
		$settings = Settings::get();
		$maxFileSize = $settings->maxFileSize;
		$settings->maxFileSize = 1;
		$settings->save();
		try {
			$seen = [];
			$onFile = function (string $name, string $status) use (&$seen) {
				$seen[$name] = $status;
			};
			Indexer::run(onFile: $onFile);
			$this->assertSame(Indexer::FAILED, $seen['damaged.pdf']);
			$this->assertSame(Indexer::TOO_LARGE, $seen['large.txt']);
			$settings->save();
			$this->assertSame(0, Indexer::run(), 'Saved without changes');
			$this->assertNull(self::indexRow($damaged)['text']);
		} finally {
			$settings->maxFileSize = $maxFileSize;
			$settings->save();
		}
		$this->assertNull(self::indexRow($large));
		Indexer::run();
		$this->assertSame(Indexer::INDEXED, self::indexRow($large)['status']);
	}

	public function testNameAndTypeMatch(): void
	{
		$folder = $this->folder('Docs');
		$pdf = $this->textFile('Offerte_2026.PDF', 'The first text', $folder);
		$txt = $this->textFile('Offerte-2026.txt', 'The second text', $folder);
		$in = ['parentId' => $folder];
		$this->assertSame([$pdf], $this->find($in + ['nameMatch' => '*.pdf']));
		$this->assertSame([$pdf, $txt], $this->find($in + ['nameMatch' => 'offerte?2026*']));
		$this->assertSame([$pdf], $this->find($in + ['nameMatch' => 'offerte_2026*']), 'Only * and ? are wildcards');
		$this->assertSame([], $this->find($in + ['nameMatch' => 'offerte']));
		$this->assertSame([$pdf, $txt], $this->find($in + ['typeMatch' => 'TEXT/*']));
		$this->assertSame([], $this->find($in + ['typeMatch' => 'image/*']));
	}

	/**
	 * The tool for AI assistants gives the indexed text of files that the user may read
	 */
	public function testMcpTool(): void
	{
		if (!class_exists(\go\modules\community\mcp\model\McpKey::class)) {
			$this->markTestSkipped('The MCP module is required');
		}
		$id = $this->textFile('a.txt', 'Zürich is the text');
		Indexer::run();

		$key = new \go\modules\community\mcp\model\McpKey();
		$entity = new \go\modules\community\mcp\model\McpKeyEntity($key);
		$entity->entityTypeId = (string) FileNode::entityType()->getId();
		$entity->entityId = \go\modules\community\files\mcp\FilesToolProvider::ALL;
		$entity->mayWrite = false;
		$key->entities = [$entity];

		$tools = new \go\core\util\ArrayObject();
		self::actAs(self::$reader->id);
		Module::onMcpTools($tools, $key);
		$this->assertCount(1, $tools);
		$result = $tools[0]->call(['fileId' => $id, 'offset' => 1, 'length' => 5]);
		$this->assertSame(['ürich', 18, true], [$result['text'], $result['total'], $result['hasMore']]);

		self::actAs(self::$stranger->id);
		$this->expectException(\go\modules\community\mcp\tool\ToolError::class);
		$tools[0]->call(['fileId' => $id]);
	}
}
