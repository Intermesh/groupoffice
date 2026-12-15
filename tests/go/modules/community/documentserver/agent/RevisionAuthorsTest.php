<?php
namespace go\modules\community\documentserver\agent;

use PHPUnit\Framework\TestCase;

/**
 * The Document Builder of Euro-Office makes tracked changes without an author. GroupOffice names the assistant as
 * author of those changes, and leaves the changes of people alone.
 */
class RevisionAuthorsTest extends TestCase
{
	private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';

	private ?string $path = null;

	protected function tearDown(): void
	{
		if ($this->path && is_file($this->path)) {
			unlink($this->path);
		}
	}

	/**
	 * A docx file with parts
	 *
	 * @param array<string, string> $parts name => body of the root element
	 */
	private function docx(array $parts): string
	{
		$this->path = tempnam(sys_get_temp_dir(), 'dsrev') . '.docx';
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
		$zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
		foreach ($parts as $name => $body) {
			$zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8"?><w:document ' . self::W . '><w:body>' . $body . '</w:body></w:document>');
		}
		$zip->close();
		return $this->path;
	}

	/**
	 * The authors of the elements of a part, by their w:id
	 *
	 * @return array<string, string>
	 */
	private function authors(string $part): array
	{
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($this->path));
		$xml = $zip->getFromName($part);
		$zip->close();

		$dom = new \DOMDocument();
		$this->assertTrue($dom->loadXML($xml), 'The part is no longer valid XML');
		$authors = [];
		foreach ((new \DOMXPath($dom))->query('//*[@w:id]') as $node) {
			/** @var \DOMElement $node */
			$authors[$node->getAttribute('w:id')] = $node->getAttribute('w:author');
		}
		return $authors;
	}

	public function testNamesTheAuthorOfNewChanges(): void
	{
		$now = gmdate('Y-m-d\TH:i:s\Z');
		$path = $this->docx([
			'word/document.xml' => '<w:p>'
				. '<w:ins w:id="1" w:date="' . $now . '"><w:r><w:t>new</w:t></w:r></w:ins>'
				. '<w:del w:id="2"><w:r><w:delText>old</w:delText></w:r></w:del>'
				. '<w:ins w:id="3" w:author="Alice" w:date="' . $now . '"><w:r><w:t>by Alice</w:t></w:r></w:ins>'
				. '<w:ins w:id="4" w:date="2020-01-01T00:00:00Z"><w:r><w:t>long ago</w:t></w:r></w:ins>'
				. '<w:r><w:rPr><w:b/><w:rPrChange w:id="5" w:date="' . $now . '"><w:rPr/></w:rPrChange></w:rPr><w:t>bold</w:t></w:r>'
				. '</w:p>',
			'word/header1.xml' => '<w:p><w:ins w:id="6"><w:r><w:t>header</w:t></w:r></w:ins></w:p>',
			// Not a part with tracked changes
			'word/settings.xml' => '<w:p><w:ins w:id="7"><w:r><w:t>x</w:t></w:r></w:ins></w:p>'
		]);

		$author = 'Claude & <Co> "AI" (for Max)';
		$this->assertSame(4, RevisionAuthors::stamp($path, $author, new \DateTimeImmutable('-1 minute')));

		$this->assertSame(['1' => $author, '2' => $author, '3' => 'Alice', '4' => '', '5' => $author], $this->authors('word/document.xml'));
		$this->assertSame(['6' => $author], $this->authors('word/header1.xml'));
		$this->assertSame(['7' => ''], $this->authors('word/settings.xml'));

		// Nothing left to name
		$this->assertSame(0, RevisionAuthors::stamp($path, 'Other', new \DateTimeImmutable('-1 minute')));
		$this->assertSame($author, $this->authors('word/document.xml')['1']);
	}

	public function testDocumentWithoutChangesIsLeftAlone(): void
	{
		$path = $this->docx(['word/document.xml' => '<w:p><w:r><w:t>Text</w:t></w:r></w:p>']);
		$before = md5_file($path);
		$this->assertSame(0, RevisionAuthors::stamp($path, 'Claude', new \DateTimeImmutable()));
		$this->assertSame($before, md5_file($path));
	}

	public function testNotADocxFile(): void
	{
		$this->path = tempnam(sys_get_temp_dir(), 'dsrev');
		file_put_contents($this->path, 'not a zip');
		$this->expectException(\RuntimeException::class);
		RevisionAuthors::stamp($this->path, 'Claude', new \DateTimeImmutable());
	}

	public function testInvalidXml(): void
	{
		$path = $this->docx(['word/document.xml' => '<w:p><w:ins w:id="1">']);
		$this->expectException(\RuntimeException::class);
		RevisionAuthors::stamp($path, 'Claude', new \DateTimeImmutable());
	}
}
