<?php

namespace go\modules\community\webpush\controller;

use go\core\jmap\EntityController;
use go\modules\community\webpush\model;

class PushSubscription extends EntityController {

	protected function entityClass(): string
	{
		return model\PushSubscription::class;
	}

	// TODO: this function should not exist but GOUI JMAP datasource does not know how to handle a /get without ids
	public function query($params)
	{
		return $this->defaultQuery($params);
	}
	public function get($params)
	{
		return $this->defaultGet($params);
	}

	public function set($params)
	{
		$response = $this->defaultSet($params);

		// After they are committed, because the browser confirms the code right away, often before this response arrives
		foreach ($response['created'] ?? [] as $created) {
			model\PushSubscription::findById($created['id'])?->sendVerificationCode();
		}

		return $response;
	}

	public function changes($params)
	{
		return $this->defaultChanges($params);
	}
}