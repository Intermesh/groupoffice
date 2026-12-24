<?php

namespace go\modules\community\oauth2client\model;

use go\core\db\Query;
use go\core\orm\Mapping;
use go\core\orm\Property;

final class Oauth2Account extends Property
{

	/**
	 * @var int
	 */
	public $accountId;

	/**
	 * @var int
	 */
	public $oauth2ClientId;

	/**
	 * @var string|null
	 */
	public $token;

	/**
	 * @var string|null
	 */
	public $refreshToken;

	/**
	 * @var int Unix timestamp
	 */
	public $expires;

	/**
	 * The tokens are left out: everyone who may read the e-mail account would get access to the mailbox with them
	 */
	public function toArray(?array $properties = null): array
	{
		$arr = parent::toArray($properties);
		unset($arr['token'], $arr['refreshToken']);
		return $arr;
	}

	/**
	 * Remove the tokens of an e-mail account, so it must be authorized again
	 *
	 * For a changed mail server: it would get a token that gives access to the mailbox. The refresh token is removed too,
	 * because it's used to get a new access token.
	 *
	 * @return bool Whether the account had tokens
	 */
	public static function clearTokens(string|int $accountId): bool
	{
		$stmt = go()->getDbConnection()->update(
			'oauth2client_account',
			['token' => null, 'refreshToken' => null, 'expires' => 0],
			(new Query())->where('accountId', '=', $accountId)->andWhere('(token IS NOT NULL OR refreshToken IS NOT NULL)')
		);
		$stmt->execute();
		return $stmt->rowCount() > 0;
	}

	protected static function defineMapping() :Mapping
	{
		return parent::defineMapping()
			->addTable("oauth2client_account");
	}

}