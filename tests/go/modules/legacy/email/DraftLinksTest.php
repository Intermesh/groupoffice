<?php

namespace go\modules\legacy\email;

use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use GO\Email\Controller\MessageController;
use go\modules\community\email\write\AutoLinkTags;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/SharedAccountTrait.php';

/**
 * A draft shows the links of its autolink tags in the message panel. Someone else may have written the draft in a
 * shared account, so only items the viewer may read are shown.
 */
class DraftLinksTest extends TestCase
{
	use SharedAccountTrait;

	protected function setUp(): void
	{
		$this->setUpSharedAccount(Acl::LEVEL_READ);
	}

	protected function tearDown(): void
	{
		if (isset($this->authState)) {
			$this->tearDownSharedAccount();
		}
	}

	private function draftLinks(string $html, array $existing = []): array
	{
		$method = new \ReflectionMethod(MessageController::class, 'draftLinks');
		return $method->invoke(new MessageController(), $html, $this->account, $existing);
	}

	public function testOnlyReadableItemsAreShown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$readable = new AddressBook();
		$readable->name = uniqid('draftlinks');
		$readable->setAcl([$this->other->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($readable->save());
		$hidden = new AddressBook();
		$hidden->name = uniqid('draftlinks');
		$hidden->setAcl([]);
		$this->assertTrue($hidden->save());

		try {
			$contacts = [];
			foreach ([$readable, $hidden] as $book) {
				$contact = new Contact();
				$contact->addressBookId = $book->id;
				$contact->firstName = 'Draft link ' . $book->name;
				$this->assertTrue($contact->save());
				$contacts[] = $contact;
			}
			$html = AutoLinkTags::apply('<p>Hi</p>', true, $this->account->id, [
				['toEntity' => 'Contact', 'toId' => $contacts[0]->id],
				['toEntity' => 'Contact', 'toId' => $contacts[1]->id]
			]);

			$this->actAs($this->other->id);
			$links = $this->draftLinks($html);
			$this->assertSame([(string) $contacts[0]->id], array_map('strval', array_column($links, 'model_id')));
			$this->assertTrue($links[0]['pending']);
			$this->assertArrayNotHasKey('link_id', $links[0]);

			// A link that the message already has isn't repeated
			$this->assertSame([], $this->draftLinks($html, [['entity' => 'Contact', 'model_id' => $contacts[0]->id]]));
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
			AddressBook::delete(['id' => [$readable->id, $hidden->id]]);
		}
	}

	public function testUnknownEntityIsSkipped(): void
	{
		$this->actAs($this->other->id);
		$html = AutoLinkTags::apply('<p>Hi</p>', true, $this->account->id, [['toEntity' => 'NoSuchEntity', 'toId' => 1]]);
		$this->assertSame([], $this->draftLinks($html));
	}
}
