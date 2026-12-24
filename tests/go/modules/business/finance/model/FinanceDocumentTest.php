<?php
namespace go\modules\business\finance\model;

use go\core\auth\TemporaryState;
use go\core\model\EmailTemplate;
use go\core\model\PdfTemplate;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\business\business\model\Business;
use go\modules\business\ModuleTablesTrait;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * The due date comes from the debtor profile, but a purchase invoice keeps the due date of the supplier. Calculated
 * properties, like the total, are right when only they are requested.
 */
class FinanceDocumentTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;

	private static ?Business $business = null;
	private static ?DebtorProfile $profile = null;
	/** @var FinanceBook[] By type */
	private static array $books = [];
	private static ?Contact $contact = null;
	private ?FinanceDocument $doc = null;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');

			$name = uniqid('findoc');
			self::$business = new Business();
			self::$business->name = $name;
			self::assertTrue(self::$business->save(), self::$business->getValidationErrorsAsString());

			self::$profile = DebtorProfile::find()->where(['businessId' => self::$business->id])->single();
			if (!self::$profile) {
				self::$profile = new DebtorProfile();
				self::$profile->businessId = self::$business->id;
				self::$profile->name = $name;
				self::assertTrue(self::$profile->save(), self::$profile->getValidationErrorsAsString());
			}

			foreach ([FinanceBook::TYPE_PURCHASE_INVOICE, FinanceBook::TYPE_SALES_INVOICE] as $type) {
				$book = new FinanceBook();
				$book->name = $name . $type;
				$book->businessId = self::$business->id;
				$book->type = $type;
				self::assertTrue($book->save(), $book->getValidationErrorsAsString());
				self::$books[$type] = $book;
			}

			self::$contact = new Contact();
			self::$contact->isOrganization = true;
			self::$contact->name = $name;
			self::$contact->addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
			// The seller of an e-invoice needs an address
			self::$contact->setValues(['addresses' => [['type' => \go\modules\community\addressbook\model\Address::TYPE_POSTAL, 'address' => 'Street 1', 'zipCode' => '1234 AB', 'city' => 'Den Bosch', 'countryCode' => 'NL']]]);
			self::assertTrue(self::$contact->save(), self::$contact->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (self::$books as $book) {
			PdfTemplate::delete(['key' => 'fb-def-' . $book->id]);
			EmailTemplate::delete(['key' => 'fb-def-' . $book->id]);
			FinanceBook::delete(['id' => $book->id]);
		}
		self::$books = [];
		if (isset(self::$business->id)) {
			// Also deletes the debtor and the debtor profile
			Business::delete(['id' => self::$business->id]);
		}
		if (isset(self::$contact->id)) {
			Contact::delete(['id' => self::$contact->id]);
		}

		self::uninstallModuleTables();
		go()->setAuthState($authState);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
	}

	protected function tearDown(): void
	{
		if (isset($this->doc->id)) {
			FinanceDocument::delete(['id' => $this->doc->id]);
		}
		go()->setAuthState($this->authState);
	}

	private function create(string $type, array $values): FinanceDocument
	{
		$this->doc = new FinanceDocument();
		$this->doc->bookId = self::$books[$type]->id;
		$this->doc->setCustomerId(self::$contact->id);
		$this->doc->setValues($values + [
			'itemGroups' => [['items' => [['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 0]]]]
		]);
		$this->assertTrue($this->doc->save(), $this->doc->getValidationErrorsAsString());
		return FinanceDocument::findById($this->doc->id);
	}

	/**
	 * The date plus the days of the debtor profile
	 */
	private static function profileDate(string $date): string
	{
		return (new DateTime($date))->modify('+' . self::$profile->expireDays . ' days')->format('Y-m-d');
	}

	/**
	 * The greeting and closing are HTML that other users see when they open the document
	 */
	public function testScriptsAreRemovedFromGreetingAndClosing(): void
	{
		$doc = $this->create(FinanceBook::TYPE_SALES_INVOICE, [
			'greeting' => '<p>Dear <b>customer</b>,</p><img src="x" onerror="alert(1)"><script>alert(2)</script>',
			'closing' => '<p onclick="alert(3)">Kind regards</p>'
		]);

		$this->assertStringContainsString('<b>customer</b>', $doc->greeting);
		$this->assertStringContainsString('Kind regards', $doc->closing);
		foreach ([$doc->greeting, $doc->closing] as $html) {
			$this->assertStringNotContainsStringIgnoringCase('onerror', $html);
			$this->assertStringNotContainsStringIgnoringCase('onclick', $html);
			$this->assertStringNotContainsStringIgnoringCase('<script', $html);
		}
	}

	public function testPurchaseInvoiceKeepsTheGivenDueDate(): void
	{
		$doc = $this->create(FinanceBook::TYPE_PURCHASE_INVOICE, ['date' => '2026-11-08', 'expiresAt' => '2026-11-15']);
		$this->assertSame('2026-11-15', $doc->expiresAt->format('Y-m-d'));
	}

	public function testPurchaseInvoiceWithoutDueDateGetsTheProfile(): void
	{
		$doc = $this->create(FinanceBook::TYPE_PURCHASE_INVOICE, ['date' => '2026-11-08']);
		$this->assertSame(self::profileDate('2026-11-08'), $doc->expiresAt->format('Y-m-d'));
	}

	public static function dateChanges(): array
	{
		return [
			// The dialog has no due date: it moves with the date. Null is the date of the profile.
			'only the date' => [['date' => '2026-11-10'], null],
			'date and due date' => [['date' => '2026-11-10', 'expiresAt' => '2026-12-01'], '2026-12-01'],
		];
	}

	#[DataProvider('dateChanges')]
	public function testPurchaseInvoiceDateChange(array $change, ?string $expected): void
	{
		$doc = $this->create(FinanceBook::TYPE_PURCHASE_INVOICE, ['date' => '2026-11-08', 'expiresAt' => '2026-11-15']);
		$doc->setValues($change);
		$this->assertTrue($doc->save(), $doc->getValidationErrorsAsString());

		$expected ??= self::profileDate($change['date']);
		$this->assertSame($expected, FinanceDocument::findById($doc->id)->expiresAt->format('Y-m-d'));
	}

	/**
	 * Unchanged: a sales invoice gets the due date of the profile of the customer
	 */
	public function testSalesInvoiceGetsTheProfile(): void
	{
		$doc = $this->create(FinanceBook::TYPE_SALES_INVOICE, ['date' => '2026-11-08', 'expiresAt' => '2026-11-15']);
		$this->assertSame(self::profileDate('2026-11-08'), $doc->expiresAt->format('Y-m-d'));
	}

	/**
	 * Like FinanceDocument/get with "properties": the getters load the items and dates they need, but those aren't
	 * returned
	 */
	/**
	 * Lines created through the API may have a rate without a vatRateId. They're grouped by rate, so each rate gets its
	 * own VAT total.
	 */
	public function testVatTotalsAreGroupedByRate(): void
	{
		$doc = $this->create(FinanceBook::TYPE_SALES_INVOICE, [
			'itemGroups' => [['items' => [
				['description' => 'Work', 'quantity' => 2, 'unitPrice' => 100, 'vatRate' => 21],
				['description' => 'Book', 'quantity' => 1, 'unitPrice' => 50, 'vatRate' => 9],
				['description' => 'More work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21],
			]]]
		]);

		$totals = [];
		foreach ($doc->getVatTotals() as $total) {
			$totals[(string) $total['rate']] = [$total['subTotal'], $total['price']];
		}
		ksort($totals);

		$this->assertEquals(['21' => [300, 63], '9' => [50, 4.5]], $totals);
	}

	public function testCalculatedPropertiesWithoutTheirSources(): void
	{
		$doc = $this->create(FinanceBook::TYPE_PURCHASE_INVOICE, ['date' => '2026-11-08', 'expiresAt' => '2026-11-15', 'completedAt' => '2026-11-11']);

		$result = (new \go\modules\business\finance\controller\FinanceDocument())->get([
			'ids' => [$doc->id],
			'properties' => ['totalPrice', 'subtotalPrice', 'vatTotals', 'status']
		]);
		$item = $result['list'][0];

		$this->assertEquals(100, $item['totalPrice']);
		$this->assertEquals(100, $item['subtotalPrice']);
		$this->assertCount(1, $item['vatTotals']);
		$this->assertSame('complete', $item['status']);
		$this->assertEqualsCanonicalizing(['id', 'totalPrice', 'subtotalPrice', 'vatTotals', 'status'], array_keys($item), 'Only what was requested');
	}

	/**
	 * The contact of the business is the seller of an e-invoice. Without it the XML was invalid, with an error about
	 * BuyerTradeParty that the user couldn't act on.
	 */
	public function testZUGFeRDNeedsTheContactOfTheBusiness(): void
	{
		$vatRate = Business::findById(self::$business->id)->vatRates[0];
		$doc = $this->create(FinanceBook::TYPE_SALES_INVOICE, ['date' => '2026-11-08',
			'itemGroups' => [['items' => [['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRateId' => $vatRate->id, 'vatRate' => $vatRate->rate]]]]
		]);

		try {
			(new ZUGFeRDInvoice($doc))->getXML();
			$this->fail('A business without contact must give a message');
		} catch (\go\core\exception\UserMessage $e) {
			$this->assertStringContainsString('contact of the business', $e->getMessage());
		}

		try {
			self::$business->contactId = self::$contact->id;
			$this->assertTrue(self::$business->save(), self::$business->getValidationErrorsAsString());

			$xml = (new ZUGFeRDInvoice($doc))->getXML();
			$this->assertStringContainsString('SellerTradeParty', $xml);
			$this->assertLessThan(strpos($xml, 'BuyerTradeParty'), strpos($xml, 'SellerTradeParty'));
		} finally {
			self::$business->contactId = null;
			self::$business->save();
		}
	}
}
