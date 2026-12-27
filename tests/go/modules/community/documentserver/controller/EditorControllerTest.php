<?php
namespace go\modules\community\documentserver\controller;

use go\core\fs\Blob;
use go\core\http\Exception;
use go\core\model\User;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use go\modules\community\documentserver\model\FileToken;
use go\modules\community\documentserver\Module;
use PHPUnit\Framework\TestCase;

/**
 * A blob, like an e-mail attachment, opens read-only in the editor, for a user who may read it. The document server
 * downloads it with a token that only works for that blob.
 */
class EditorControllerTest extends TestCase
{
	use DocumentServerFixtureTrait;

	private static ?User $stranger = null;
	private static ?Blob $blob = null;

	public static function setUpBeforeClass(): void
	{
		self::setUpDocumentServer();

		$state = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			$name = uniqid('dsstranger');
			$stranger = new User();
			$stranger->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			self::assertTrue($stranger->save(), var_export($stranger->getValidationErrors(), true));
			self::$stranger = $stranger;

			// The owner made the blob, so only the owner may read it
			self::actAs(self::$owner->id);
			$blob = Blob::fromString(uniqid('Attachment of the owner '));
			$blob->name = 'attachment.docx';
			$blob->type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
			self::assertTrue($blob->save());
			self::$blob = $blob;
		} catch (\Throwable $e) {
			// tearDownAfterClass() isn't called when setUpBeforeClass() fails
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($state);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$state = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		if (self::$blob) {
			go()->getDbConnection()->delete('core_blob_grant', ['blobId' => self::$blob->id])->execute();
			Blob::delete(['id' => self::$blob->id]);
			self::$blob = null;
		}
		if (self::$stranger) {
			User::delete(['id' => self::$stranger->id]);
			self::$stranger = null;
		}
		go()->setAuthState($state);

		self::tearDownDocumentServer();
	}

	private ?\go\core\auth\State $state = null;

	protected function setUp(): void
	{
		$this->state = go()->getAuthState();
		// The editor config depends on the device
		$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
	}

	protected function tearDown(): void
	{
		unset($_SERVER['HTTP_USER_AGENT']);
		go()->setAuthState($this->state);
		\GO::session()->setCurrentUser($this->state?->getUserId() ?? User::ID_SUPER_ADMIN);
	}

	/**
	 * A user who may only read a file gets nothing that changes the document: no comments, tracked changes or forms
	 */
	public function testReadOnlyUserOpensInViewMode(): void
	{
		$mode = EditorController::editorsMode(false, false);
		$this->assertSame('view', $mode);
		$permissions = EditorController::filePermissions(false, $mode);
		foreach (['edit', 'comment', 'review', 'fillForms'] as $name) {
			$this->assertFalse($permissions[$name], $name);
		}

		// Somebody else locked it
		$mode = EditorController::editorsMode(true, true);
		$this->assertSame('view', $mode);
		$permissions = EditorController::filePermissions(true, $mode);
		foreach (['comment', 'review', 'fillForms'] as $name) {
			$this->assertFalse($permissions[$name], $name);
		}

		$mode = EditorController::editorsMode(true, false);
		$this->assertSame('edit', $mode);
		$permissions = EditorController::filePermissions(true, $mode);
		foreach (['edit', 'comment', 'review', 'fillForms'] as $name) {
			$this->assertTrue($permissions[$name], $name);
		}
	}

	public function testBlobOpensInViewMode(): void
	{
		self::actAs(self::$owner->id);
		$config = EditorController::blobConfig(self::$blob->id);

		$this->assertNotNull($config);
		$this->assertSame('view', $config['editorConfig']['mode']);
		$this->assertFalse($config['document']['permissions']['edit']);
		$this->assertFalse($config['document']['permissions']['comment']);
		$this->assertFalse($config['document']['permissions']['review']);
		// Without a callback URL the document server can't save
		$this->assertArrayNotHasKey('callbackUrl', $config['editorConfig']);

		$this->assertSame('word', $config['documentType']);
		$this->assertSame('attachment.docx', $config['document']['title']);
		$this->assertSame('docx', $config['document']['fileType']);
		$this->assertStringContainsString('/community/documentserver/blobdownload/' . self::$blob->id . '?token=', $config['document']['url']);
	}

	public function testNameOfTheAttachmentDecidesTheEditor(): void
	{
		self::actAs(self::$owner->id);

		$config = EditorController::blobConfig(self::$blob->id, '../Budget 2026.XLSX');
		$this->assertSame('cell', $config['documentType']);
		$this->assertSame('Budget 2026.XLSX', $config['document']['title']);
		$this->assertSame('xlsx', $config['document']['fileType']);
		// The document server keeps the converted document per key
		$this->assertNotSame(EditorController::blobConfig(self::$blob->id)['document']['key'], $config['document']['key']);

		$this->assertNull(EditorController::blobConfig(self::$blob->id, 'archive.zip'));
	}

	/**
	 * The page takes IDs that a module may turn into a blob. One that no module knows opens nothing.
	 */
	public function testUnknownRoutedBlobIdGivesNoConfig(): void
	{
		$this->assertNull(EditorController::blobConfig('community-nomodule-part-1-2', 'letter.docx'));
		$this->assertNull(EditorController::blobConfig('core-core-user-1', 'letter.docx'));
		$this->assertNull(EditorController::blobConfig('not_a_blob', 'letter.docx'));
	}

	public function testBlobTheUserMayNotReadIsNotFound(): void
	{
		self::actAs(self::$stranger->id);

		$this->assertNull(EditorController::blobConfig(self::$blob->id));
		$this->assertNull(EditorController::blobConfig('nonsense'));
		$this->assertNull(EditorController::blobConfig(str_repeat('0', 40)));

		$controller = (new \ReflectionClass(EditorController::class))->newInstanceWithoutConstructor();
		try {
			$controller->openBlob(self::$blob->id);
			$this->fail('A user who may not read the blob opened it in the editor');
		} catch (Exception $e) {
			$this->assertSame(404, $e->getCode());
		}
	}

	/**
	 * The token in the download URL of the editor config, as the document server sends it
	 */
	private function downloadToken(): string
	{
		self::actAs(self::$owner->id);
		parse_str(parse_url(EditorController::blobConfig(self::$blob->id)['document']['url'], PHP_URL_QUERY), $query);
		return $query['token'];
	}

	public function testBlobTokenRunsAsItsUser(): void
	{
		$token = $this->downloadToken();

		$state = Module::authenticateDocumentServerForBlob(self::$blob->id, $token);
		$this->assertNotNull($state);
		$this->assertSame((int) self::$owner->id, (int) $state->getUserId());
		$this->assertSame(self::$blob->id, Module::fileToken()->blobId);
	}

	public function testBlobTokenOnlyWorksForItsBlob(): void
	{
		$token = $this->downloadToken();

		$this->assertNull(Module::authenticateDocumentServerForBlob(sha1('another blob'), $token));
		// Not for the pages of a file either, like the callback that saves
		foreach ([FileToken::PURPOSE_CALLBACK, FileToken::PURPOSE_DOWNLOAD] as $purpose) {
			$this->assertNull(Module::authenticateDocumentServer($purpose, 0, $token), $purpose);
			$this->assertNull(Module::authenticateDocumentServer($purpose, self::$file->id, $token), $purpose);
		}
		$this->assertNull(Module::fileToken());

		// and a token of a file doesn't download a blob
		$fileToken = FileToken::create(FileToken::PURPOSE_DOWNLOAD, self::$file->id, self::$owner->id);
		$this->assertNull(Module::authenticateDocumentServerForBlob(self::$blob->id, $fileToken));
	}

	/**
	 * The download checks the blob again as the user of the token: a token alone isn't enough
	 */
	public function testBlobTokenOfUserWithoutAccessCannotDownload(): void
	{
		$token = FileToken::createForBlob(self::$blob->id, self::$stranger->id);
		$state = Module::authenticateDocumentServerForBlob(self::$blob->id, $token);
		$this->assertNotNull($state);
		go()->setAuthState($state);

		$controller = (new \ReflectionClass(CallbackController::class))->newInstanceWithoutConstructor();
		try {
			$controller->downloadBlob(self::$blob->id);
			$this->fail('A user who may not read the blob downloaded it with a blob token');
		} catch (Exception $e) {
			$this->assertSame(404, $e->getCode());
		}
	}
}
