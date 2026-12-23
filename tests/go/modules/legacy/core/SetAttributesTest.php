<?php

namespace go\modules\legacy\core;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use GO\Base\Controller\AbstractModelController;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Template;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SetAttributesTestController extends AbstractModelController
{
	protected $model = Template::class;
}

class SetAttributesTestModel extends Template
{
	public $publicProperty;
	protected $protectedProperty;
	public $isJoinedAclField = false;
	private $viaSetter;

	public function setWithSetter($value)
	{
		$this->viaSetter = $value;
	}

	public function values(): array
	{
		return [$this->publicProperty, $this->protectedProperty, $this->viaSetter, $this->overwriteAcl];
	}
}

/**
 * The legacy submit action sets all posted attributes on the model. They may not change the internal properties of
 * ActiveRecord, because the user could raise their own permission level with them.
 */
class SetAttributesTest extends TestCase
{
	private static $authState;
	private static bool $disableModelCache;
	private static User $user;
	private static Template $template;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		self::actAs(User::ID_SUPER_ADMIN);
		$name = uniqid('setattr');
		self::$user = new User();
		self::$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com']);
		self::assertTrue(self::$user->save(), var_export(self::$user->getValidationErrors(), true));

		self::$template = new Template();
		self::$template->setAttributes(['user_id' => User::ID_SUPER_ADMIN, 'name' => 'Original', 'type' => 0, 'content' => 'Subject: Template'], false);
		self::assertTrue(self::$template->save(true), var_export(self::$template->getValidationErrors(), true));
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$template = Template::model()->findByPk(self::$template->id, false, true);
		$template->acl_id = self::$template->acl_id;
		$template->delete(true);
		User::delete(['id' => self::$user->id]);
		go()->setAuthState(self::$authState);
		\GO::$disableModelCache = self::$disableModelCache;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function submitAsUser(int $level, array $params): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$acl = Acl::findById(self::$template->acl_id);
		$acl->addGroup(self::$user->getPersonalGroup()->id, $level);
		$this->assertTrue($acl->save());

		self::actAs(self::$user->id);
		$method = new \ReflectionMethod(AbstractModelController::class, 'actionSubmit');
		$method->invoke(new SetAttributesTestController(), ['id' => self::$template->id] + $params);
	}

	private function reload(): Template
	{
		return Template::model()->findByPk(self::$template->id, false, true);
	}

	public static function raisedPermissions(): array
	{
		return [
			'permission level' => [['_permissionLevel' => Acl::LEVEL_MANAGE]],
			'nested attributes' => [['attributes' => ['_permissionLevel' => Acl::LEVEL_MANAGE]]],
			'new' => [['isNew' => true]],
			'new ACL' => [['newAcl' => 1]],
			'nothing' => [[]],
		];
	}

	#[DataProvider('raisedPermissions')]
	public function testReaderCannotSave(array $params): void
	{
		try {
			$this->submitAsUser(Acl::LEVEL_READ, ['name' => 'Hacked'] + $params);
			$this->fail('A user with read permission saved the template');
		} catch (AccessDenied $e) {
		}
		$this->assertSame('Original', $this->reload()->name);
	}

	public function testWriterCannotReplaceAcl(): void
	{
		$this->submitAsUser(Acl::LEVEL_WRITE, ['newAcl' => self::$user->id, 'attributes' => ['acl_id' => 1]]);
		$this->assertEquals(self::$template->acl_id, $this->reload()->acl_id);
	}

	public static function internalNames(): array
	{
		$names = ['_attributes', '_modifiedAttributes', '_new', 'columns', '_acl_id', 'loadingFromDatabase', 'overwriteAcl',
			'isNew', 'ISNEW', 'newAcl', 'dbConnection', 'attributes', 'validationRule', 'isJoinedAclField'];
		return array_combine($names, array_map(fn($name) => [$name], $names));
	}

	#[DataProvider('internalNames')]
	public function testInternalPropertiesAreIgnored(string $name): void
	{
		$model = new SetAttributesTestModel();
		$expected = var_export([$model->values(), $model->getAttributes('raw'), $model->isNew, $model->isJoinedAclField], true);
		$model->setAttributes([$name => ['name' => 'x']], false);
		$model->setAttributes([$name => 5], false);
		$this->assertSame($expected, var_export([$model->values(), $model->getAttributes('raw'), $model->isNew, $model->isJoinedAclField], true));
	}

	public function testPropertiesOfTheModelAreSet(): void
	{
		$model = new SetAttributesTestModel();
		$model->setAttributes(['name' => 'Name', 'publicProperty' => 1, 'protectedProperty' => 2, 'withSetter' => 3, 'acl_overwritten' => true], false);
		$this->assertSame('Name', $model->name);
		$this->assertSame([1, 2, 3, true], $model->values());
	}
}
