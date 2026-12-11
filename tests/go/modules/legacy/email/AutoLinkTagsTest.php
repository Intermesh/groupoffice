<?php

namespace go\modules\legacy\email;

use GO\Email\Util\AutoLinkTags;
use PHPUnit\Framework\TestCase;

/**
 * The composer keeps an autolink tag in the body for every link of the message. Tags of removed links must go, and tags
 * of a quoted message must stay, because they link the reply to the same items.
 */
class AutoLinkTagsTest extends TestCase
{
	private const ACCOUNT = 7;

	private static function link(string $entity, int $id): array
	{
		return ['toEntity' => $entity, 'toId' => $id];
	}

	private static function tag(string $entity, int $id, int $account = self::ACCOUNT): string
	{
		return AutoLinkTags::create($account, $entity, $id);
	}

	public function testAddsTagsHtml(): void
	{
		$body = AutoLinkTags::apply('<p>Hello</p>', true, self::ACCOUNT, [self::link('Contact', 1), self::link('Project', 2)]);

		$this->assertStringStartsWith('<p>Hello</p>', $body);
		$this->assertSame(1, substr_count($body, self::tag('Contact', 1)));
		$this->assertSame(1, substr_count($body, self::tag('Project', 2)));
	}

	public function testAddsTagsInsideBodyOfDocument(): void
	{
		$body = AutoLinkTags::apply('<html><body><p>Hello</p></body></html>', true, self::ACCOUNT, [self::link('Contact', 1)]);

		$this->assertStringEndsWith(self::tag('Contact', 1) . '</div></body></html>', $body);
	}

	public function testAddsTagsPlain(): void
	{
		$body = AutoLinkTags::apply("Hello\n", false, self::ACCOUNT, [self::link('Contact', 1)]);

		$this->assertSame("Hello\n\n" . self::tag('Contact', 1) . "\n", $body);
	}

	public function testNoDuplicateWhenDraftIsSaved(): void
	{
		$links = [self::link('Contact', 1)];
		foreach ([true, false] as $html) {
			$once = AutoLinkTags::apply('Hello', $html, self::ACCOUNT, $links);
			$twice = AutoLinkTags::apply($once, $html, self::ACCOUNT, $links);

			$this->assertSame($once, $twice);
			$this->assertSame(1, substr_count($twice, self::tag('Contact', 1)));
		}
	}

	public function testRemovesTagOfRemovedLinkHtml(): void
	{
		$body = AutoLinkTags::apply('<p>Hello</p>', true, self::ACCOUNT, [self::link('Contact', 1), self::link('Project', 2)]);
		$body = AutoLinkTags::apply($body, true, self::ACCOUNT, [self::link('Project', 2)]);

		$this->assertStringNotContainsString(self::tag('Contact', 1), $body);
		$this->assertStringContainsString(self::tag('Project', 2), $body);
		$this->assertSame(substr_count($body, '<div'), substr_count($body, '</div>'));
	}

	public function testRemovesTagOfRemovedLinkPlain(): void
	{
		$body = AutoLinkTags::apply("Hello", false, self::ACCOUNT, [self::link('Contact', 1), self::link('Project', 2)]);
		$body = AutoLinkTags::apply($body, false, self::ACCOUNT, []);

		$this->assertSame("Hello\n", $body);
	}

	public function testRemovesTagWhenEditorChangedTheWrapper(): void
	{
		$body = '<p>Hello</p><p><span>' . self::tag('Contact', 1) . '</span></p>';
		$body = AutoLinkTags::apply($body, true, self::ACCOUNT, []);

		$this->assertStringNotContainsString('[link:', $body);
	}

	public function testKeepsQuotedTagsHtml(): void
	{
		$quoted = '<blockquote><p>Earlier</p><div style="display:none">' . self::tag('Contact', 3) . '</div></blockquote>';
		$body = AutoLinkTags::apply('<p>Reply</p>' . $quoted, true, self::ACCOUNT, []);

		$this->assertSame('<p>Reply</p>' . $quoted, $body);
		$this->assertSame([], AutoLinkTags::find($body, true, self::ACCOUNT));
	}

	public function testKeepsQuotedTagsPlain(): void
	{
		$body = "Reply\n\n> Earlier\n> " . self::tag('Contact', 3) . "\n";

		$this->assertSame($body, AutoLinkTags::apply($body, false, self::ACCOUNT, []));
	}

	public function testKeepsTagsOfOtherAccount(): void
	{
		$body = "Hello\n\n" . self::tag('Contact', 1, 99) . "\n";

		$this->assertSame($body, AutoLinkTags::apply($body, false, self::ACCOUNT, []));
	}

	public function testFindReturnsLinksOfDraft(): void
	{
		$quoted = '<blockquote>' . self::tag('Contact', 3) . '</blockquote>';
		$body = AutoLinkTags::apply('<p>Hello</p>' . $quoted, true, self::ACCOUNT, [self::link('Project', 2)]);

		$this->assertSame([['entity' => 'Project', 'entityId' => 2]], AutoLinkTags::find($body, true, self::ACCOUNT));
	}

	public function testIgnoresInvalidLinks(): void
	{
		$body = AutoLinkTags::apply('Hello', false, self::ACCOUNT, ['nonsense', ['toEntity' => 'Contact'], self::link('Contact', 1)]);

		$this->assertSame("Hello\n\n" . self::tag('Contact', 1) . "\n", $body);
	}
}
