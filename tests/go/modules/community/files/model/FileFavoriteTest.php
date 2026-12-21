<?php

namespace go\modules\community\files\model;

/**
 * Favourite folders per user, which the files module lists in its tree: who may set them, and what the isFavorite
 * filter finds
 */
class FileFavoriteTest extends FileNodeTestCase
{
	private function favorite(int $userId, string $folderId, array $props = ['isFavorite' => true]): array
	{
		return $this->call($userId, 'FileNode/set', ['update' => [$folderId => $props]]);
	}

	/**
	 * Which of the given folders the filter finds for a user
	 */
	private function favorites(int $userId, array $ids): array
	{
		$query = $this->call($userId, 'FileNode/query', ['filter' => ['isFavorite' => true]]);
		$found = array_values(array_intersect($ids, $query['ids']));
		sort($found);
		return $found;
	}

	public function testReadersMayAddFoldersToTheirFavorites(): void
	{
		$folder = $this->folder('favourite');
		$changed = go()->getDbConnection()->selectSingleValue('changed')->from('files_node')->where('id', '=', $folder)->single();

		$set = $this->favorite(self::$reader->id, $folder, ['isFavorite' => true, 'favoriteName' => '  Mine  ']);
		$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));
		$get = $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$folder], 'properties' => ['isFavorite', 'favoriteName']]);
		$this->assertTrue($get['list'][0]['isFavorite']);
		$this->assertSame('Mine', $get['list'][0]['favoriteName']);
		$get = $this->call(self::$writer->id, 'FileNode/get', ['ids' => [$folder], 'properties' => ['isFavorite', 'favoriteName']]);
		$this->assertFalse($get['list'][0]['isFavorite'], 'Per user');
		$this->assertNull($get['list'][0]['favoriteName']);
		$this->assertSame($changed, go()->getDbConnection()->selectSingleValue('changed')->from('files_node')->where('id', '=', $folder)->single(),
			'Not a change of the folder');

		$this->favorite(self::$reader->id, $folder, ['favoriteName' => 'favourite']);
		$get = $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$folder], 'properties' => ['favoriteName']]);
		$this->assertNull($get['list'][0]['favoriteName'], 'The name of the folder is no other name');

		$set = $this->favorite(self::$stranger->id, $folder);
		$this->assertArrayNotHasKey($folder, $set['updated'] ?? [], json_encode($set));
	}

	public function testOnlyFoldersOutsideTheTrash(): void
	{
		$file = $this->file('a.txt', $this->root->id);
		$set = $this->favorite(self::$reader->id, $file);
		$this->assertArrayHasKey($file, $set['notUpdated'] ?? [], json_encode($set));

		$trash = FileNode::trash();
		$set = $this->favorite(self::$reader->id, $trash->id);
		$this->assertArrayHasKey($trash->id, $set['notUpdated'] ?? [], 'Everyone may read the trash: ' . json_encode($set));

		$folder = $this->folder('trashed');
		FileNode::findById($folder)->moveToTrash();
		$set = $this->favorite(self::$manager->id, $folder);
		$this->assertArrayHasKey($folder, $set['notUpdated'] ?? [], json_encode($set));
	}

	public function testTheFilterFindsTheFavoritesOfTheUser(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$c = $this->folder('c');
		$all = [$a, $b, $c];
		$this->favorite(self::$reader->id, $a);
		$this->favorite(self::$reader->id, $b);
		$this->favorite(self::$writer->id, $a);

		$expected = [$a, $b];
		sort($expected);
		$this->assertSame($expected, $this->favorites(self::$reader->id, $all), 'Also a folder in a favourite');
		$this->assertSame([$a], $this->favorites(self::$writer->id, $all));
		$this->assertSame([], $this->favorites(self::$manager->id, $all));

		$query = $this->call(self::$reader->id, 'FileNode/query', ['filter' => ['isFavorite' => false, 'parentId' => $this->root->id]]);
		$this->assertNotContains($a, $query['ids']);
		$this->assertContains($this->file('d.txt', $this->root->id), $this->call(self::$reader->id, 'FileNode/query',
			['filter' => ['isFavorite' => false, 'parentId' => $this->root->id]])['ids']);
	}

	public function testAFavoriteInTheTrashOrThatTheUserMayNotReadIsNotListed(): void
	{
		$trashed = $this->folder('trashed');
		$hidden = $this->folder('hidden');
		$this->favorite(self::$reader->id, $trashed);
		$this->favorite(self::$reader->id, $hidden);
		$this->assertCount(2, $this->favorites(self::$reader->id, [$trashed, $hidden]));

		FileNode::findById($trashed)->moveToTrash();
		$node = FileNode::findById($hidden);
		$node->setAcl([self::$reader->getPersonalGroup()->id => null]);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());

		$this->assertSame([], $this->favorites(self::$reader->id, [$trashed, $hidden]));
		$this->assertSame(1, (int) go()->getDbConnection()->selectSingleValue('isFavorite')->from('files_node_user')
			->where(['nodeId' => $trashed, 'userId' => self::$reader->id])->single(), 'Kept, for when it is restored');
	}
}
