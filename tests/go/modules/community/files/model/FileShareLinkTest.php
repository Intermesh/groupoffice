<?php

namespace go\modules\community\files\model;

use go\core\model\CronJobSchedule;
use go\core\util\DateTime;
use go\modules\community\files\cron\DeleteExpiredShareLinks;
use go\modules\community\files\http\SharedPage;

/**
 * Share links: who may make and see them, what the public page gives, and the cron job that removes expired links
 */
class FileShareLinkTest extends FileNodeTestCase
{
	private function makeLink(int $userId, string $nodeId, array $props = []): array
	{
		return $this->call($userId, 'FileShareLink/set', ['create' => ['l' => [
				'nodeId' => $nodeId,
				'expiresAt' => (new DateTime('+1 day'))->format(DATE_ATOM),
			] + $props]]);
	}

	private function linkId(int $userId, string $nodeId, array $props = []): string
	{
		$set = $this->makeLink($userId, $nodeId, $props);
		$this->assertArrayHasKey('l', $set['created'] ?? [], json_encode($set));
		return $set['created']['l']['id'];
	}

	private function expire(string $linkId): void
	{
		go()->getDbConnection()->update('files_share_link', ['expiresAt' => new DateTime('-1 minute')], ['id' => $linkId])->execute();
	}

	private function token(string $linkId): string
	{
		return FileShareLink::findById($linkId)->getToken();
	}

	public function testWritersMakeLinksAndOnlyTheySeeThem(): void
	{
		$id = $this->file('a.txt', $this->root->id);

		$set = $this->makeLink(self::$reader->id, $id);
		$this->assertArrayHasKey('l', $set['notCreated'] ?? [], 'Reading is not enough to publish: ' . json_encode($set));
		$set = $this->makeLink(self::$stranger->id, $id);
		$this->assertArrayHasKey('l', $set['notCreated'] ?? [], json_encode($set));

		$linkId = $this->linkId(self::$writer->id, $id);
		$get = $this->call(self::$writer->id, 'FileShareLink/get', ['ids' => [$linkId]]);
		$link = $get['list'][0];
		$this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $link['token']);
		$this->assertStringEndsWith('/api/page.php/community/files/shared/' . $link['token'], $link['url']);

		foreach ([self::$reader, self::$stranger] as $user) {
			$get = $this->call($user->id, 'FileShareLink/get', ['ids' => [$linkId]]);
			$this->assertSame([$linkId], $get['notFound'], 'The token gives access: ' . json_encode($get));
			$query = $this->call($user->id, 'FileShareLink/query', ['filter' => ['nodeId' => $id]]);
			$this->assertSame([], $query['ids']);
		}

		$set = $this->call(self::$reader->id, 'FileShareLink/set', ['destroy' => [$linkId]]);
		$this->assertNotContains($linkId, $set['destroyed'] ?? []);
		$set = $this->call(self::$writer->id, 'FileShareLink/set', ['destroy' => [$linkId]]);
		$this->assertContains($linkId, $set['destroyed'] ?? [], json_encode($set));
	}

	public function testTheServerMakesTheToken(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$set = $this->makeLink(self::$writer->id, $id, ['token' => 'aaaa']);
		$linkId = $set['created']['l']['id'] ?? null;
		if ($linkId !== null) {
			$this->assertNotSame('aaaa', $this->token($linkId));
		} else {
			$this->assertArrayHasKey('l', $set['notCreated'], json_encode($set));
		}
		$this->assertNull(SharedPage::resolve('aaaa'));
	}

	public function testALinkThatDeletesNeedsDeletePermission(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$set = $this->makeLink(self::$writer->id, $id, ['deleteWhenExpired' => true]);
		$this->assertArrayHasKey('l', $set['notCreated'] ?? [], json_encode($set));

		$linkId = $this->linkId(self::$writer->id, $id);
		$set = $this->call(self::$writer->id, 'FileShareLink/set', ['update' => [$linkId => ['deleteWhenExpired' => true]]]);
		$this->assertArrayHasKey($linkId, $set['notUpdated'] ?? [], 'Not by changing it either: ' . json_encode($set));

		$this->linkId(self::$manager->id, $id, ['deleteWhenExpired' => true]);
	}

	public function testALinkStaysWithItsNode(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$other = $this->file('b.txt', $this->root->id);
		$linkId = $this->linkId(self::$writer->id, $id);
		$set = $this->call(self::$writer->id, 'FileShareLink/set', ['update' => [$linkId => ['nodeId' => $other]]]);
		$this->assertArrayHasKey($linkId, $set['notUpdated'] ?? [], json_encode($set));

		$trashed = $this->file('c.txt', $this->root->id);
		FileNode::findById($trashed)->moveToTrash();
		$set = $this->makeLink(self::$manager->id, $trashed);
		$this->assertArrayHasKey('l', $set['notCreated'] ?? [], 'Not of a node in the trash: ' . json_encode($set));
	}

	public function testTheLinkGivesItsNodeAndWhatsInIt(): void
	{
		$folder = $this->folder('shared');
		$sub = $this->folder('sub', $folder);
		$inside = $this->file('in.txt', $sub);
		$outside = $this->file('out.txt', $this->root->id);
		$token = $this->token($this->linkId(self::$writer->id, $folder));

		$this->assertSame($folder, SharedPage::resolve($token)?->id);
		$this->assertSame($inside, SharedPage::resolve($token, $inside)?->id);
		$this->assertNull(SharedPage::resolve($token, $outside), 'Not what is outside the folder');
		$this->assertNull(SharedPage::resolve($token, $this->root->id), 'Not its parent');
		$this->assertNull(SharedPage::resolve($token, '1 OR 1=1'));
		$this->assertNull(SharedPage::resolve(str_repeat('0', 48)));

		FileNode::findById($inside)->moveToTrash();
		$this->assertNull(SharedPage::resolve($token, $inside), 'Not when it went to the trash');

		$fileToken = $this->token($this->linkId(self::$writer->id, $outside));
		$this->assertNull(SharedPage::resolve($fileToken, $inside), 'A file has nothing in it');
	}

	public function testAnExpiredLinkGivesNothing(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$linkId = $this->linkId(self::$writer->id, $id);
		$token = $this->token($linkId);
		$this->assertNotNull(SharedPage::resolve($token));
		$this->expire($linkId);
		$this->assertNull(SharedPage::resolve($token));
	}

	public function testALinkOfANodeInTheTrashGivesNothing(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$token = $this->token($this->linkId(self::$manager->id, $id));
		FileNode::findById($id)->moveToTrash();
		$this->assertNull(SharedPage::resolve($token));
	}

	public function testTheFolderPageEscapesNames(): void
	{
		$folder = $this->folder('<i>shared');
		$this->file('<img src=x onerror=alert(1)>.txt', $folder);
		$html = SharedPage::listing(FileNode::findById($folder), 'abc');
		$this->assertStringNotContainsString('<img', $html);
		$this->assertStringNotContainsString('<i>', $html);
		$this->assertStringContainsString('&lt;img', $html);
	}

	public function testTheCronJobRemovesExpiredLinks(): void
	{
		$keep = $this->file('keep.txt', $this->root->id);
		$delete = $this->file('delete.txt', $this->root->id);
		$valid = $this->file('valid.txt', $this->root->id);
		$keepLink = $this->linkId(self::$manager->id, $keep);
		$deleteLink = $this->linkId(self::$manager->id, $delete, ['deleteWhenExpired' => true]);
		$validLink = $this->linkId(self::$manager->id, $valid, ['deleteWhenExpired' => true]);
		$this->expire($keepLink);
		$this->expire($deleteLink);

		(new DeleteExpiredShareLinks())->run(new CronJobSchedule());

		$this->assertNull(FileShareLink::findById($keepLink));
		$this->assertNotNull(FileNode::findById($keep), 'Only the link goes');
		$this->assertNull(FileNode::findById($delete), 'The link was made to delete it');
		$this->assertNotNull(FileShareLink::findById($validLink));
		$this->assertNotNull(FileNode::findById($valid));
	}
}
