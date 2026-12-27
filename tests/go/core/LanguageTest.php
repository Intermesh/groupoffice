<?php
namespace go\core;

use go\core\model\Link;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;

class LanguageTest extends \PHPUnit\Framework\TestCase
{
	public function testFormatAddress() {
		$address = go()->getLanguage()->formatAddress([
			'address' => 'Veemarktkade 8',
		], "nl", false);

		$this->assertEquals('Veemarktkade 8', $address);


		$address = go()->getLanguage()->formatAddress([
			'address' => 'Veemarktkade 8'
		], "gb", false);

		$this->assertEquals("Veemarktkade 8", $address);
	}

	/**
	 * Language overrides used to be loaded with require() from the admin's home folder in the data directory. Any user
	 * who could write there could run PHP code, so the feature was removed. This file must never be executed.
	 */
	public function testLanguageOverrideInDataFolderIsNotLoaded() {
		$admin = \go\core\model\User::findById(1, ['homeDir']);
		$file = go()->getDataFolder()->getFile($admin->homeDir . '/language/community/notes/en.php');
		$existed = $file->exists();
		$this->assertFalse($existed, 'A language override file already exists, not touching it: ' . $file->getPath());

		$cacheKey = 'en-community-notes';
		unset($GLOBALS['languageOverrideLoaded']);

		// Topmost folder inside the admin's home that doesn't exist yet, so it can be removed afterwards
		$homePath = go()->getDataFolder()->getFolder($admin->homeDir)->getPath();
		$createdFolder = null;
		for ($folder = $file->getFolder(); $folder->getPath() !== $homePath && !$folder->exists(); $folder = $folder->getParent()) {
			$createdFolder = $folder;
		}

		try {
			$file->getFolder()->create();
			$file->putContents('<?php $GLOBALS[\'languageOverrideLoaded\'] = true; return [\'Notes\' => \'OVERRIDDEN\'];');
			go()->getCache()->delete($cacheKey);

			$language = new Language();
			$language->setLanguage('en');

			$this->assertNotEquals('OVERRIDDEN', $language->t('Notes', 'community', 'notes'));
			$this->assertArrayNotHasKey('languageOverrideLoaded', $GLOBALS);
		} finally {
			$file->delete();
			$createdFolder?->delete();
			go()->getCache()->delete($cacheKey);
			unset($GLOBALS['languageOverrideLoaded']);
		}
	}

	/**
	 * getTranslation() returns the English text when a language file has no translation, so finding missing translations
	 * needs the language file itself
	 */
	public function testGetFileTranslationsLeavesOutEnglish() {
		$nl = new Language();
		$nl->setLanguage('nl');

		// The test module only has an English language file
		$this->assertSame('Unit testing', $nl->getTranslation('name', 'community', 'test'));
		$this->assertSame([], $nl->getFileTranslations('nl', 'community', 'test'));

		$this->assertSame('Opslaan', $nl->getFileTranslations('nl')['Save']);
	}

	public function testNormalizeIsoCode() {
		$this->assertSame('zh_cn', Language::normalizeIsoCode('cn'));
		$this->assertSame('zh_cn', Language::normalizeIsoCode('zh'));
		$this->assertSame('zh_cn', Language::normalizeIsoCode('zh_cn'));
		$this->assertSame('zh_tw', Language::normalizeIsoCode('zh_tw'));
		$this->assertSame('nl', Language::normalizeIsoCode('nl'));
	}

	/**
	 * Legacy code checks hasLanguage() before it calls setLanguage(), like \GO::language()->setLanguage()
	 */
	/**
	 * A cookie can be sent as an array, like GO_LANGUAGE[]=nl. That isn't a language and must not end in an error.
	 */
	public function testLanguageCookieThatIsNotAStringIsIgnored() {
		$cookie = $_COOKIE;
		$state = go()->getAuthState();
		go()->setAuthState(new \go\core\auth\TemporaryState());
		$_COOKIE['GO_LANGUAGE'] = ['nl'];
		try {
			$this->assertIsString((new \go\core\Language())->getIsoCode());
		} finally {
			$_COOKIE = $cookie;
			go()->setAuthState($state);
		}
	}

	public function testLegacySetLanguageAcceptsOldChineseCode() {
		$this->assertTrue(go()->getLanguage()->hasLanguage('cn'));

		$old = \GO::language()->setLanguage('cn');
		try {
			$this->assertSame('zh_cn', \GO::language()->getLanguage());
		} finally {
			\GO::language()->setLanguage($old);
		}
	}

	public function testOldChineseCodeLoadsSimplifiedChinese() {
		$lang = new Language();
		$lang->setLanguage('cn');
		$this->assertSame('zh_cn', $lang->getIsoCode());
		$this->assertSame('组', $lang->t('Group'));
	}

	/**
	 * Modules of other repositories may still have cn.php. A user with language "zh_cn" must get those translations.
	 */
	public function testOldChineseFileNameIsStillLoaded() {
		$folder = Environment::get()->getInstallFolder()->getFolder('go/modules/community/zzlanguagetest');
		$this->assertFalse($folder->exists(), 'Test module folder already exists: ' . $folder->getPath());
		try {
			$file = $folder->getFolder('language')->getFile('cn.php');
			$file->putContents("<?php\nreturn ['Test string' => '测试'];\n");

			$lang = new Language();
			$this->assertSame(['Test string' => '测试'], $lang->getFileTranslations('zh_cn', 'community', 'zzlanguagetest'));
		} finally {
			$folder->delete();
		}
	}
}
