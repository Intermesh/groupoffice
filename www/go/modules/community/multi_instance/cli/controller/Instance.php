<?php
namespace go\modules\community\multi_instance\cli\controller;

use go\core\Controller;
use go\core\exception\NotFound;
use go\core\fs\Folder;

class Instance extends Controller {
	/**
	 * docker compose exec --user www-data groupoffice php ./www/cli.php community/multi_instance/Instance/restore --name=test.example.com
	 *
	 * @param array $params
	 * @throws NotFound
	 */
	public function restore($params) {

		extract($this->checkParams($params, ['name', 'trashPath'=>null]));

		if(isset($trashPath)) {
			$trashFolder = new Folder($trashPath);
		} else {
			$trashFolder = \go\modules\community\multi_instance\model\Instance::getTrashFolder()->getFolder($name);
		}

		if(!$trashFolder->exists()) {
			throw new NotFound('Folder ' . $trashFolder->getName() .' wasn\'t found in the trash folder');
		}

		require($trashFolder->getFile('config.php'));

		$instance = new \go\modules\community\multi_instance\model\Instance();
		$instance->hostname = $name;
		$instance->setInstanceConfig($config);
		if(!$instance->save()) {
			throw new \Exception("Could not save instance");
		}

		$instance->restoreDump($trashFolder->getFile('database.sql'));

		$dest = new Folder($config['file_storage_path']);
		$dest->delete();
		$trashFolder->move($dest);

		echo "$name is restored!\n";
	}

	/**
	 * Replaces an instance with a new installation. All its data is removed! Use --demo to generate the demo data
	 * after the installation. --demo also disables the pwned module, so visitors don't have to change the demo
	 * passwords. The license key, URL, language and e-mail address of the administrator are kept.
	 *
	 * Reset the online demo every night with a cron job for www-data on the server manager:
	 *
	 * ```
	 * 0 4 * * * php /usr/share/groupoffice/cli.php community/multi_instance/Instance/reset --name=demo.example.com --demo --confirm=demo.example.com
	 * ```
	 *
	 * @param array $params name, confirm (the name again), demo
	 * @throws NotFound
	 * @throws \Exception
	 */
	public function reset(array $params): void
	{
		$params = $this->checkParams($params, ['name', 'confirm', 'demo' => false]);

		if ($params['confirm'] !== $params['name']) {
			throw new \InvalidArgumentException("Pass the hostname again with --confirm=" . $params['name'] . " to remove all its data");
		}

		$instance = \go\modules\community\multi_instance\model\Instance::find()->where('hostname', '=', $params['name'])->single();
		if (!$instance) {
			throw new NotFound("Instance " . $params['name'] . " wasn't found");
		}

		$demo = filter_var($params['demo'], FILTER_VALIDATE_BOOLEAN);

		echo "Resetting " . $instance->hostname . "\n";
		$instance->reset($demo);
		echo $instance->hostname . " is reset" . ($demo ? " with demo data" : "") . "\n";
	}

	/**
	 * docker compose exec --user www-data groupoffice php ./www/cli.php community/multi_instance/Instance/allowModuleForAll --package=community --name=pwned
	 *
	 * @param array $params
	 * @return void
	 * @throws \Exception
	 */
	public function allowModuleForAll(array $params): void
	{
		$this->checkParams($params, ['name', 'package']);

		foreach(\go\modules\community\multi_instance\model\Instance::find() as $instance) {
			echo "Allow for ". $instance->hostname ."\n";
			$instance->addAllowedModule($params['package'], $params['name']);
		}

		echo "All done\n";
	}
}