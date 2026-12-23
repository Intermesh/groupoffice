<?php

namespace go\modules\business\documenttemplates\controller;

use go\core\event\Listeners;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\model\Acl;
use go\core\model\Link;
use go\core\model\User;
use go\modules\business\documenttemplates\Module;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileNodeTestCase;
use go\modules\community\files\model\FileTemplate;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\NewDocument;
use go\modules\business\documenttemplates\service\DocumentFiller;
use go\modules\business\documenttemplates\service\TemplateData;
use ReflectionMethod;
use ZipArchive;

/**
 * There's no license in the tests, so the module isn't available and its controllers refuse every user
 */
class LicensedDocumentTemplate extends DocumentTemplate
{
	protected function authenticate()
	{
	}
}

/**
 * Making a document from a template with the data of items: which items the user can choose, who may use them, and what
 * ends up in the file
 */
class DocumentTemplateTest extends FileNodeTestCase
{
	private static AddressBook $shared;
	private static AddressBook $private;
	private static Contact $john;
	private static Contact $acme;
	/** A person and a company that the writer may not read, both linked to John */
	private static Contact $secret;
	private static Contact $secretCompany;

	/** @var string[] */
	private array $templateIds = [];

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::actAs(User::ID_SUPER_ADMIN);
		self::$shared = self::addressBook('Shared', [
			self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ
		]);
		self::$private = self::addressBook('Private', []);
		self::$secretCompany = self::contact(self::$private, ['isOrganization' => true, 'name' => 'Secret company']);
		self::$acme = self::contact(self::$shared, ['isOrganization' => true, 'name' => 'Acme & Sons']);
		self::$john = self::contact(self::$shared, ['firstName' => 'John', 'lastName' => 'Smith', 'jobTitle' => 'Boss']);
		self::$secret = self::contact(self::$private, ['firstName' => 'Secret', 'lastName' => 'Person']);
		foreach ([self::$secretCompany, self::$acme, self::$secret] as $item) {
			Link::create(self::$john, $item);
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		AddressBook::delete(['id' => [self::$shared->id, self::$private->id]]);
		parent::tearDownAfterClass();
	}

	protected function setUp(): void
	{
		parent::setUp();
		// the listener of the module does nothing without a license
		Listeners::get()->add(FileTemplate::class, FileTemplate::EVENT_FILL, self::class, 'fill');
	}

	public static function fill(NewDocument $document): void
	{
		DocumentFiller::fillDocument($document);
	}

	protected function tearDown(): void
	{
		Listeners::get()->init();
		self::actAs(User::ID_SUPER_ADMIN);
		if ($this->templateIds) {
			FileTemplate::delete(['id' => $this->templateIds]);
			$this->templateIds = [];
		}
		parent::tearDown();
	}

	private static function addressBook(string $name, array $acl): AddressBook
	{
		$book = new AddressBook();
		$book->name = $name . uniqid();
		$book->setAcl($acl);
		self::assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	private static function contact(AddressBook $book, array $props): Contact
	{
		$contact = new Contact();
		$contact->addressBookId = $book->id;
		$contact->setValues($props);
		self::assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		return $contact;
	}

	/**
	 * A Word template with a paragraph for every text
	 */
	private function template(array $texts, ?string $fileName = null): FileTemplate
	{
		$body = implode('', array_map(fn($t) => '<w:p><w:r><w:t>' . htmlspecialchars($t, ENT_NOQUOTES) . '</w:t></w:r></w:p>', $texts));
		$file = File::tempFile('docx');
		$zip = new ZipArchive();
		$zip->open($file->getPath(), ZipArchive::CREATE);
		$part = fn(string $root, string $content) => '<?xml version="1.0"?><w:' . $root . ' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' . $content . '</w:' . $root . '>';
		$zip->addFromString('[Content_Types].xml', '<Types/>');
		$zip->addFromString('word/document.xml', $part('document', '<w:body>' . $body . '</w:body>'));
		$zip->addFromString('word/header1.xml', $part('hdr', '<w:p><w:r><w:t>Header {{contact.name}}</w:t></w:r></w:p>'));
		$zip->close();
		$blob = Blob::fromFile($file);
		$blob->name = 'template.docx';
		$this->assertTrue($blob->save());

		$template = new FileTemplate();
		$template->setValues(['name' => 'Test template', 'fileName' => $fileName, 'blobId' => $blob->id]);
		$template->setAcl([self::$writer->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($template->save(), $template->getValidationErrorsAsString());
		$this->templateIds[] = $template->id;
		return $template;
	}

	private static function source(Contact $contact): array
	{
		return ['entity' => 'Contact', 'entityId' => (string) $contact->id];
	}

	private function make(FileTemplate $template, array $sources, array $args = []): array
	{
		return $this->callRaw(self::$writer->id, 'FileTemplate/createDocument',
			$args + ['id' => $template->id, 'parentId' => $this->root->id, 'sources' => $sources]);
	}

	/**
	 * Call a method of the controller as a user
	 */
	private function ask(User $user, string $method, array $args): array
	{
		self::actAs($user->id);
		try {
			return json_decode(json_encode((new LicensedDocumentTemplate())->$method($args)), true);
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}

	private function assertRefused(User $user, string $method, array $args): void
	{
		try {
			$response = $this->ask($user, $method, $args);
		} catch (Forbidden|NotFound) {
			$this->addToAssertionCount(1);
			return;
		}
		$this->fail(json_encode($response));
	}

	private function textOf(string $nodeId, string $part = 'word/document.xml'): string
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$zip = new ZipArchive();
		$zip->open(Blob::findById(FileNode::findById($nodeId)->blobId)->path());
		$text = html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $zip->getFromName($part))), ENT_QUOTES | ENT_XML1);
		$zip->close();
		return trim($text);
	}

	public function testADocumentIsFilledIn(): void
	{
		$template = $this->template(
			['{{contact.name}} / {contact:first_name} {contact:function}', '{{company.name}} / {company:name}', '{{entity.id}}', '{filename} {user:name}', '{note:name}{{note.name}}.'],
			'Letter {{contact.lastName}} {company:name}'
		);
		[$name, $response] = $this->make($template, [self::source(self::$john), self::source(self::$acme)]);
		$this->assertNotSame('error', $name, json_encode($response));
		$this->assertSame('Letter Smith Acme & Sons.docx', $response['name']);
		$this->assertSame(
			"John Smith / John Boss\nAcme & Sons / Acme & Sons\n" . self::$john->id . "\nLetter Smith Acme & Sons " . self::$writer->displayName . "\n.",
			$this->textOf($response['id'])
		);
		$this->assertSame('Header John Smith', $this->textOf($response['id'], 'word/header1.xml'));

		[, $response] = $this->make($template, [self::source(self::$john)], ['name' => 'My {{contact.name}}']);
		$this->assertSame('My {{contact.name}}.docx', $response['name'], 'The name of the user stays as it is');
		[, $response] = $this->make($template, []);
		$this->assertSame('Letter.docx', $response['name'], 'Tags without an item are removed');
	}

	public function testItemsThatTheUserMayNotReadAreNotUsed(): void
	{
		$template = $this->template(['{{contact.name}}']);
		[$name, $response] = $this->make($template, [self::source(self::$secret)]);
		$this->assertSame('error', $name, json_encode($response));

		// related items of an item that may be read
		$template = $this->template([
			'[each c in contact|links:Contact]{{c.name}};[/each]',
			'[each o in contact.organizations]{{o.name}};[/each]',
			'[assign x = ' . self::$secret->id . ' | entity:Contact]{{x.name}}',
			'{{contact|dump}}.'
		]);
		[$name, $response] = $this->make($template, [self::source(self::$john)]);
		$this->assertNotSame('error', $name, json_encode($response));
		$this->assertSame("Acme & Sons;\nAcme & Sons;\n\n.", $this->textOf($response['id']));

		// the first organization of the contact is one that the user may not read
		$template = $this->template(['{{company.name}} {company:name}']);
		[, $response] = $this->make($template, [self::source(self::$john)]);
		$this->assertSame('Acme & Sons Acme & Sons', $this->textOf($response['id']));
	}

	public function testAMistakeInATemplateIsExplained(): void
	{
		$template = $this->template(['[if {{contact.name}}]no end']);
		[$name, $response] = $this->make($template, [self::source(self::$john)]);
		$this->assertSame('error', $name);
		$this->assertStringContainsString('[if {{contact.name}}]', json_encode($response, JSON_UNESCAPED_SLASHES));

		$template = $this->template(['{{contact.name | nofilter}}']);
		[$name, $response] = $this->make($template, [self::source(self::$john)]);
		$this->assertSame('error', $name);
		$this->assertStringContainsString('nofilter', json_encode($response));
	}

	public function testSources(): void
	{
		$template = $this->template(['{{contact.name}} {company:name} [each task in contact|links:Task]{{task.title}}[/each] {{note.name}}']);
		self::actAs(User::ID_SUPER_ADMIN);
		$folder = FilesService::system()->entityFolder(self::$john);
		$sub = $this->folder('Sub', (string) $folder->id);

		$types = $this->ask(self::$writer, 'sources',
			['templateId' => $template->id, 'folderId' => $sub])['types'];
		$this->assertSame(['Contact', 'Contact', 'Note'], array_column($types, 'entity'), json_encode($types));
		$this->assertSame([false, true, false], array_column($types, 'isOrganization'));
		$this->assertSame([(string) self::$john->id, (string) self::$acme->id, null], array_column($types, 'entityId'));
		$this->assertSame([['entityId' => (string) self::$acme->id, 'name' => 'Acme & Sons']], $types[1]['items'], 'Not the company that the user may not read');
		$this->assertCount(1, $types[0]['items'], 'Not the contact that the user may not read');

		// another folder has no item
		$types = $this->ask(self::$writer, 'sources',
			['templateId' => $template->id, 'folderId' => $this->root->id])['types'];
		$this->assertSame([null, null, null], array_column($types, 'entityId'));
	}

	public function testMethodsCheckPermissions(): void
	{
		$template = $this->template(['{{contact.name}}'], '{{contact.name}}');
		$id = ['templateId' => $template->id];
		$this->assertSame(['name' => 'John Smith'], $this->ask(self::$writer, 'fileName', $id + ['sources' => [self::source(self::$john)]]));
		$this->assertRefused(self::$writer, 'fileName', $id + ['sources' => [self::source(self::$secret)]]);
		$this->assertRefused(self::$writer, 'sources', $id + ['source' => self::source(self::$secret)]);
		// may read John, but not the template
		$this->assertRefused(self::$reader, 'fileName', $id + ['sources' => [self::source(self::$john)]]);
		$this->assertRefused(self::$reader, 'sources', $id + ['source' => self::source(self::$john)]);
	}

	public function testNothingIsFilledInWithoutALicense(): void
	{
		if (Module::get()->isAvailable()) {
			$this->markTestSkipped('There is a license');
		}
		$template = $this->template(['{{contact.name}}'], '{{contact.name}}');
		$document = new NewDocument($template, (int) $this->root->id, []);
		Module::onFill($document);
		$this->assertInstanceOf(Blob::class, $document->content);
		$this->assertNull($document->name);
	}

	/**
	 * The photo of the contact takes the place of a picture with its name, in the format of the picture
	 */
	public function testThePhotoOfAContact(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$png = function (int $width, int $height, int $red): string {
			$image = imagecreatetruecolor($width, $height);
			imagefill($image, 0, 0, imagecolorallocate($image, $red, 0, 0));
			ob_start();
			imagepng($image);
			return ob_get_clean();
		};
		$photo = Blob::fromString($png(60, 60, 255));
		$photo->name = 'photo.png';
		$photo->type = 'image/png';
		$this->assertTrue($photo->save());
		self::$john->photoBlobId = $photo->id;
		$this->assertTrue(self::$john->save());

		$file = File::tempFile('odt');
		$zip = new ZipArchive();
		$zip->open($file->getPath(), ZipArchive::CREATE);
		$zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
		$zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
		$zip->addFromString('Pictures/a.png', $png(10, 5, 0));
		$zip->addFromString('content.xml', '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0" xmlns:xlink="http://www.w3.org/1999/xlink">'
			. '<text:p>{contact:first_name}<draw:frame draw:name="{contact:photo}" svg:width="4cm" svg:height="2cm"><draw:image xlink:href="Pictures/a.png"/></draw:frame></text:p></office:document-content>');
		$zip->close();

		$content = (new DocumentFiller(new TemplateData([self::source(self::$john)])))->fill($file);
		$this->assertSame('mimetypeapplication/vnd.oasis.opendocument.text', substr($content, 30, 47), 'The type stays the first, not compressed');
		$result = File::tempFile('odt');
		$result->putContents($content);
		$zip->open($result->getPath());
		$this->assertStringContainsString('John', $zip->getFromName('content.xml'));
		$image = imagecreatefromstring($zip->getFromName('Pictures/a.png'));
		$this->assertSame(2.0, imagesx($image) / imagesy($image) * 1.0);
		$this->assertSame(255, (imagecolorat($image, 5, 5) >> 16) & 0xFF);
		$zip->close();
	}

	public function testTheLetterIsAddedOnce(): void
	{
		$find = fn() => FileTemplate::find()->where('name', '=', 'Letter')->all();
		$this->assertCount(0, $find());
		$add = new ReflectionMethod(Module::class, 'addLetter');
		$add->invoke(null);
		$add->invoke(null);
		$letters = $find();
		$this->templateIds = array_column($letters, 'id');
		$this->assertCount(1, $letters);
		$this->assertTrue($letters[0]->getHasTags());

		[, $response] = $this->make($letters[0], [self::source(self::$john), self::source(self::$acme)], ['name' => 'Offer']);
		$text = $this->textOf($response['id']);
		$this->assertStringContainsString('Acme & Sons', $text);
		$this->assertStringContainsString('Offer', $text);
		$this->assertStringNotContainsString('{', $text);
	}
}
