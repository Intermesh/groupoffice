<?php
namespace go\modules\community\bookmarks\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\ArrayObject;
use go\modules\community\bookmarks\controller\Bookmark as GoBookmark;

/**
 * Bookmark model
 *
 * @copyright (c) 2019, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */

class Bookmark extends AclItemEntity {

	public ?string $id;
	public string $categoryId;
	public ?string $createdBy;
	public string $name;
	public string $content;
	public ?string $description;
	public ?string $logo;
	public bool $openExtern = true;
	public bool $behaveAsModule = false;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
						->addTable("bookmarks_bookmark", "bookmarks");
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()->add('categoryId', function(Criteria $criteria, $value, Query $query, array $filter){
			$criteria->andWhere('categoryId', '=', $value);
		})->add('behaveAsModule', function(
			Criteria $criteria, $value
		){
			$criteria->andWhere('behaveAsModule', '=', !empty($value));
		});
	}

	/**
	 * Check if the address is a web address. Others, like "javascript:" links, would run in GroupOffice when the
	 * bookmark is opened.
	 *
	 * @param string $url
	 * @return bool
	 */
	public static function isWebUrl(string $url): bool
	{
		return preg_match('/^https?:\/\/[^\s]+$/i', $url) === 1;
	}

	protected function internalValidate()
	{
		if($this->isModified(['content']) && !self::isWebUrl($this->content)) {
			$this->setValidationError('content', \go\core\validate\ErrorCode::MALFORMED, go()->t("The address must start with http:// or https://", "community", "bookmarks"));
		}

		parent::internalValidate();
	}

	protected static function textFilterColumns(): array
	{
		return ['name', 'description'];
	}

	public function loadMetaData() {
		$c = new GoBookmark();
		$response = $c->description(['url' => $this->content]);

		if(!empty($response['title'])) {
			$this->description = $response['description'];
		}

		if(!empty($response['logo'])) {
			$this->logo = $response['logo'];
		}
	}

	protected static function aclEntityClass(): string
	{
		return Category::class;
	}

	/**
	 * Get the keys for joining the aclEntityClass table.
	 * 
	 * @return array eg. ['folderId' => 'id']
	 */
	protected static function aclEntityKeys(): array
	{
		return ['categoryId' => 'id'];
	}

	public static function sort(Query $query, ArrayObject $sort): Query
	{
		if(isset($sort['category'])) {
			$query->join("bookmarks_category", 'category', 'category.id = bookmarks.categoryId', 'INNER');
			$sort->renameKey('category', 'category.name');
		}
		return parent::sort($query, $sort);
	}
}