<?php

namespace go\modules\community\webpush;

use go\core;
use go\core\model;
use go\modules\community\webpush\model\AlertDismissal;
use go\modules\community\webpush\model\PushSubscription;
use go\modules\community\webpush\model\Settings;
use go\modules\community\webpush\model\Vapid;

class Module extends core\Module
{

	public function getAuthor(): string
	{
		return "Intermesh BV";
	}

	public function getCapabilities(\go\core\model\Module $module): array
	{
		$settings = Settings::get();
		if (empty($settings->vapidPublicKey) || empty($settings->vapidPrivateKey)) {
			$newKeys = Vapid::createVapidKeys();
			$settings->vapidPublicKey = $newKeys['pub'];
			$settings->vapidPrivateKey = $newKeys['priv'];
			$settings->save();
		}
		return [
			'urn:ietf:params:jmap:webpush-vapid' => [
				'applicationServerKey' => $settings->vapidPublicKey // Expose public key to client
			]
		];
	}


	public function pagePush($sId)
	{ // for testing
		$sub = PushSubscription::findById($sId);
		$sub->sendVerificationCode();
	}

	/**
	 * Dismiss an alert when the user closes its push notification
	 *
	 * The service worker posts the JSON body {alertId, userId, token} that it got with the push message. Public,
	 * because the service worker has no access token: the token is checked in {@see AlertDismissal::dismiss()}.
	 *
	 * Responds 204 when the alert was dismissed or was already gone, 403 when the token is invalid.
	 */
	public function pageDismiss(): void
	{
		$response = core\http\Response::get();
		if (core\http\Request::get()->getMethod() !== 'POST') {
			$response->setStatus(405);
			$response->setHeader('Allow', 'POST');
			$response->sendHeaders();
			return;
		}

		try {
			$body = core\http\Request::get()->getBody();
		} catch (\JsonException $e) {
			$body = [];
		}

		$ok = isset($body['alertId'], $body['userId'], $body['token'])
			&& is_scalar($body['alertId']) && is_scalar($body['userId']) && is_string($body['token'])
			&& AlertDismissal::dismiss((string) $body['alertId'], (string) $body['userId'], $body['token']);

		$response->setStatus($ok ? 204 : 403);
		$response->sendHeaders();
	}

	protected function afterInstall(model\Module $model): bool
	{
		// Create VAPID keys once
		$settings = Settings::get();
		if (empty($settings->vapidPublicKey) || empty($settings->vapidPrivateKey)) {
			// todo: update everyones sessionState to publish new public key
			$newKeys = Vapid::createVapidKeys();
			$settings->vapidPublicKey = $newKeys['pub'];
			$settings->vapidPrivateKey = $newKeys['priv'];
			if (!$settings->save()) {
				return false;
			}
		}
		$this->createAlertDispatcherCron();

		return true;
	}

	private function createAlertDispatcherCron()
	{

		$module = model\Module::findByName("community", "webpush");

		$cron = new model\CronJobSchedule();
		$cron->moduleId = $module->id;
		$cron->name = "AlertDispatcher";
		$cron->expression = "* * * * *";
		$cron->description = "Web push alerts";

		if (!$cron->save()) {
			throw new \Exception("Failed to save cron job: " . var_export($cron->getValidationErrors(), true));
		}
	}

}