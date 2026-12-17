<?php
/*
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 */

/**
 * This class is used to parse and write RFC822 compliant recipient lists
 *
 * @package GO.modules.files
 * @version $Id: RFC822.class.inc 7536 2011-05-31 08:37:36Z mschering $
 * @author Merijn Schering <mschering@intermesh.nl>
 * @copyright Copyright Intermesh BV.
 */


namespace GO\Email;

use GO;
use go\core\App;
use go\core\mail\Mailer;
use go\core\model\User;
use go\core\Module;
use go\core\orm\Mapping;
use go\core\orm\Property;
use go\core\orm\Query;
use GO\Email\Model\Account;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\email\model\EmailAccount;

class EmailModule extends \GO\Base\Module{	

	public static function initListeners() {

		$c = new \GO\Core\Controller\ReminderController();
		$c->addListener('reminderdisplay', "GO\Email\EmailModule", "reminderDisplay");

		// $c = new \GO\Core\Controller\AuthController();
		// $c->addListener('head', 'GO\Email\EmailModule', 'head');

		\GO\Base\Model\User::model()->addListener('delete', "GO\Email\EmailModule", "deleteUser");

		return parent::initListeners();
	}

	public function getCategory(): string
	{
		return go()->t("E-mail", $this->getPackage(), $this->getName());
	}

	/**
	 * Default sort order when installing. If null it will be auto generated.
	 * @return int|null
	 */
	public static function getDefaultSortOrder() : ?int{
		return 10;
	}

	public function autoInstall() {
		return true;
	}
	
	public function defineListeners() {

		User::on(Property::EVENT_MAPPING, static::class, 'onMap');

		App::on(App::EVENT_USER_MAILER, static::class, 'getUserMailer');

		EmailAccount::on(EmailAccount::EVENT_BEFORE_DELETE, static::class, 'onEmailAccountBeforeDelete');

		// E-mail tools for AI assistants, only when the MCP server module is available. Only Module.php of a business
		// module is not encoded, so check its license before loading Server. Loading an encoded file without the
		// SourceGuardian loader ends the script.
		if (class_exists(\go\modules\business\mcp\Module::class) && \go\modules\business\mcp\Module::get()->isAvailable()) {
			\go\modules\business\mcp\Server::on(\go\modules\business\mcp\Server::EVENT_TOOL_PROVIDERS, static::class, 'onMcpToolProviders');
		}
	}

	/**
	 * Add the e-mail tools to the MCP server
	 *
	 * @param \go\core\util\ArrayObject $providers
	 */
	public static function onMcpToolProviders(\go\core\util\ArrayObject $providers): void
	{
		$providers[] = new \GO\Email\Mcp\EmailToolProvider();
	}

	/**
	 * community/email owns the tables of the accounts and identities
	 */
	public function depends()
	{
		return ['community/addressbook', 'community/email'];
	}

	/**
	 * mayManage only allows changing the module settings and permissions. The right to create e-mail accounts and change
	 * their server settings and aliases is "mayChangeAccounts" of community/email, which owns the accounts. Bit 2 was
	 * that right here: don't reuse it.
	 *
	 * @return int[]
	 */
	public function getRights()
	{
		return ['mayManage' => 1];
	}

	public static function getUserMailer(string $email): ?Mailer
	{
		$account = Account::model()->findByEmail($email);
		if(!$account) {
			return null;
		}

		$mailer = new Mailer();
		$mailer->setEmailAccount($account);

		return $mailer;

	}

	public static function onMap(Mapping $mapping) {
		$mapping->addHasOne('emailSettings', \GO\Email\Model\UserSettings::class, ['id' => 'id'], true);
	}

	// public static function head(){

	// 	$font_size = \GO::user() ? \GO::config()->get_setting('email_font_size', \GO::user()->id) : false;
	// 	if(!$font_size)
	// 		$font_size='14px';

	// 	echo "\n<!-- Inserted by EmailModule::head() -->\n<style>\n".
	// 	'.message-body,.message-body p, .message-body li, .go-html-formatted td, .em-composer .em-plaintext-body-field{'.
	// 		'font-size: '.$font_size.';!important'.
	// 	"}\n</style>\n<!-- End EmailModule::head() -->\n";
	// }


	/**
	 * Delete the data of this module when e-mail accounts are deleted through community/email
	 *
	 * @param Query $query Selects the accounts
	 */
	public static function onEmailAccountBeforeDelete(Query $query): void
	{
		$ids = (clone $query)->selectSingleValue($query->getTableAlias() . '.id')->all();
		if (empty($ids)) {
			return;
		}

		$db = go()->getDbConnection();
		foreach (['em_filters', 'em_folders', 'em_portlet_folders', 'em_accounts_collapsed', 'em_accounts_sort', 'em_messages_cache', 'email_default_email_account_templates'] as $table) {
			$db->delete($table, ['account_id' => $ids])->execute();
		}
	}

	public static function deleteUser($user) {
		Account::model()->deleteByAttribute('user_id', $user->id);
	}

	public static function reminderDisplay($controller, &$html, $params){
		if(!empty($params['unseenEmails']))
			$html .= '<p>'.str_replace('{new}', $params['unseenEmails'], GO::t("You have {new} new e-mail(s)", "email")).'</p>';
	}

	public function getDocumentationURL(): ?string
	{
		return "https://www.group-office.com/docs/latest/using/email.html";
	}
}
