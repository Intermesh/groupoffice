<?php

namespace go\modules\community\bookmarks\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A bookmark is opened in the browser of everybody who may read it. Only web addresses are accepted: a "javascript:"
 * link would run in GroupOffice.
 */
class BookmarkTest extends TestCase
{
	public static function urls(): array
	{
		return [
			['https://www.example.com/page?a=1&b=2#top', true],
			['http://intranet/', true],
			['HTTPS://EXAMPLE.COM', true],
			['javascript:alert(1)', false],
			['JavaScript:alert("http://")', false],
			[' javascript:alert(1)', false],
			["java\tscript:alert(1)", false],
			['data:text/html,<script>alert(1)</script>', false],
			['vbscript:msgbox(1)', false],
			['www.example.com', false],
			['https://example.com/ onclick=alert(1)', false],
			['', false],
		];
	}

	#[DataProvider('urls')]
	public function testOnlyWebUrls(string $url, bool $expected): void
	{
		$this->assertSame($expected, Bookmark::isWebUrl($url));
	}

	public function testBookmarkWithScriptIsNotSaved(): void
	{
		if (!\go\core\model\Module::isInstalled('community', 'bookmarks')) {
			$this->markTestSkipped('The bookmarks module is required');
		}

		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$category = new Category();
		$category->name = uniqid('bookmarktest');
		try {
			$this->assertTrue($category->save(), $category->getValidationErrorsAsString());

			$bookmark = new Bookmark();
			$bookmark->categoryId = $category->id;
			$bookmark->name = 'Script';
			$bookmark->content = 'javascript:alert(document.domain)';
			$this->assertFalse($bookmark->save());
			$this->assertNotNull($bookmark->getValidationError('content'));

			$bookmark->content = 'https://www.example.com/';
			$this->assertTrue($bookmark->save(), $bookmark->getValidationErrorsAsString());
		} finally {
			if (!$category->isNew()) {
				Category::delete(['id' => $category->id]);
			}
			go()->setAuthState($authState);
		}
	}
}
