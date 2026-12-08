<?php
namespace go\modules\business\finance\model;

use DOMDocument;
use DOMXPath;
use go\core\auth\TemporaryState;
use go\core\exception\UserMessage;
use go\core\model\EmailTemplate;
use go\core\model\PdfTemplate;
use go\core\model\User;
use go\modules\business\business\model\Business;
use go\modules\business\ModuleTablesTrait;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\EmailAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * The UBL file must follow Peppol BIS Billing 3.0, so an access point like eConnect accepts it: the parties have a
 * Peppol endpoint, the totals add up and a credit note has positive amounts.
 */
class UblInvoiceTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;

	private static ?Business $business = null;
	private static ?FinanceBook $book = null;
	private static ?FinanceBook $creditNoteBook = null;
	private static ?Contact $seller = null;
	private static ?Contact $customer = null;
	private ?FinanceDocument $doc = null;
	private ?Contact $consumer = null;
	private ?FinanceDocument $invoice = null;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');

			$name = uniqid('ubl');
			self::$seller = self::createContact($name . 'seller', [
				'registrationNumber' => '1234 5678',
				'vatNo' => 'NL 0012.34.567.B01',
				'IBAN' => 'NL91 ABNA 0417 1643 00',
				'emailAddresses' => [['type' => EmailAddress::TYPE_BILLING, 'email' => $name . '@example.com']],
			]);
			self::$customer = self::createContact($name . 'customer', [
				'registrationNumber' => '87654321',
				'debtorNumber' => 'D-1001',
				'vatNo' => 'NL009876543B01',
			]);

			self::$business = new Business();
			self::$business->name = $name;
			self::$business->contactId = self::$seller->id;
			self::assertTrue(self::$business->save(), self::$business->getValidationErrorsAsString());

			self::$book = new FinanceBook();
			self::$book->name = $name;
			self::$book->businessId = self::$business->id;
			self::$book->type = FinanceBook::TYPE_SALES_INVOICE;
			self::$book->enableUbl = true;
			self::assertTrue(self::$book->save(), self::$book->getValidationErrorsAsString());

			self::$creditNoteBook = new FinanceBook();
			self::$creditNoteBook->name = $name . 'credit';
			self::$creditNoteBook->businessId = self::$business->id;
			self::$creditNoteBook->type = FinanceBook::TYPE_CREDIT_NOTE;
			self::assertTrue(self::$creditNoteBook->save(), self::$creditNoteBook->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	private static function createContact(string $name, array $values): Contact
	{
		$contact = new Contact();
		$contact->isOrganization = true;
		$contact->name = $name;
		$contact->addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
		$contact->setValues($values + [
			'addresses' => [[
				'type' => Address::TYPE_POSTAL,
				'address' => "Street 1",
				'zipCode' => '1234 AB',
				'city' => 'Den Bosch',
				'countryCode' => 'NL'
			]]
		]);
		self::assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		return $contact;
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach ([self::$book, self::$creditNoteBook] as $book) {
			if (isset($book->id)) {
				PdfTemplate::delete(['key' => 'fb-def-' . $book->id]);
				EmailTemplate::delete(['key' => 'fb-def-' . $book->id]);
				FinanceBook::delete(['id' => $book->id]);
			}
		}
		if (isset(self::$business->id)) {
			Business::delete(['id' => self::$business->id]);
		}
		foreach ([self::$seller, self::$customer] as $contact) {
			if (isset($contact->id)) {
				Contact::delete(['id' => $contact->id]);
			}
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
		if (isset($this->invoice->id)) {
			if (isset($this->doc->id)) {
				$type = FinanceDocument::entityType()->getId();
				\go\core\model\Link::deleteLinkWithIds($this->doc->id, $type, $this->invoice->id, $type);
			}
			FinanceDocument::delete(['id' => $this->invoice->id]);
		}
		if (isset($this->doc->id)) {
			FinanceDocument::delete(['id' => $this->doc->id]);
		}
		if (isset($this->consumer->id)) {
			Contact::delete(['id' => $this->consumer->id]);
		}
		go()->setAuthState($this->authState);
	}

	public static function endpoints(): array
	{
		return [
			'Dutch KvK number' => ['NL', '1234 5678', 'NL123456789B01', ['scheme' => '0106', 'id' => '12345678']],
			'Belgian company number' => ['BE', '0123.456.789', 'BE0123456789', ['scheme' => '0208', 'id' => '0123456789']],
			'Dutch VAT number without KvK number' => ['NL', '', 'nl 1234.56.789.b01', ['scheme' => '9944', 'id' => 'NL123456789B01']],
			'German VAT number, no scheme for the registration' => ['DE', 'HRB 1234', 'DE123456789', ['scheme' => '9930', 'id' => 'DE123456789']],
			'Greek VAT prefix' => ['GR', null, 'EL123456789', ['scheme' => '9933', 'id' => 'EL123456789']],
			'Unknown' => ['DE', 'HRB 1234', null, null],
			'Nothing' => [null, null, null, null],
		];
	}

	#[DataProvider('endpoints')]
	public function testEndpoint(?string $country, ?string $registrationNumber, ?string $vatNo, ?array $expected): void
	{
		$this->assertSame($expected, UblInvoice::endpointFor($country, $registrationNumber, $vatNo));
	}

	public static function currencies(): array
	{
		return [['€', 'EUR'], ['EUR', 'EUR'], ['usd', 'USD'], ['£', 'GBP'], ['', 'EUR'], ['?', 'EUR']];
	}

	#[DataProvider('currencies')]
	public function testCurrencyCode(string $currency, string $expected): void
	{
		$this->assertSame($expected, UblInvoice::currencyCode($currency)->value);
	}

	private function create(array $items, array $values = [], ?FinanceBook $book = null, ?Contact $customer = null): FinanceDocument
	{
		$this->doc = new FinanceDocument();
		$this->doc->bookId = ($book ?? self::$book)->id;
		$this->doc->setCustomerId(($customer ?? self::$customer)->id);
		$this->doc->setValues($values + [
			'date' => new \DateTime('2026-12-01'),
			'itemGroups' => [['items' => $items]]
		]);
		$this->doc->number = uniqid('UBL');
		$this->assertTrue($this->doc->save(), $this->doc->getValidationErrorsAsString());
		return FinanceDocument::findById($this->doc->id);
	}

	private function xpath(FinanceDocument $doc): DOMXPath
	{
		$dom = new DOMDocument();
		$this->assertTrue($dom->loadXML((new UblInvoice($doc))->getXML()));
		$xpath = new DOMXPath($dom);
		$xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
		$xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
		return $xpath;
	}

	private function value(DOMXPath $xpath, string $query): ?string
	{
		$nodes = $xpath->query($query);
		return $nodes->length ? $nodes->item(0)->textContent : null;
	}

	private function attribute(DOMXPath $xpath, string $query): ?string
	{
		$nodes = $xpath->query($query);
		return $nodes->length ? $nodes->item(0)->nodeValue : null;
	}

	public function testInvoice(): void
	{
		$doc = $this->create([
			['description' => 'Work', 'quantity' => 3, 'unitPrice' => 33.333, 'vatRate' => 21],
			['description' => 'Book', 'quantity' => 1, 'unitPrice' => 10, 'vatRate' => 9],
			['description' => 'Discount', 'quantity' => 1, 'unitPrice' => -5, 'vatRate' => 21],
			['description' => 'Only text', 'quantity' => 1, 'unitPrice' => 0, 'vatRate' => 0],
		]);
		$x = $this->xpath($doc);

		$this->assertSame('Invoice', $x->document->documentElement->localName);
		$this->assertSame(UblInvoice::CUSTOMIZATION_ID, $this->value($x, '/*/cbc:CustomizationID'));
		$this->assertSame(UblInvoice::PROFILE_ID, $this->value($x, '/*/cbc:ProfileID'));
		$this->assertSame('380', $this->value($x, '/*/cbc:InvoiceTypeCode'));
		$this->assertSame($doc->number, $this->value($x, '/*/cbc:ID'));
		$this->assertSame('EUR', $this->value($x, '/*/cbc:DocumentCurrencyCode'));
		// Peppol requires a buyer reference when there's no order reference
		$this->assertSame($doc->number, $this->value($x, '/*/cbc:BuyerReference'));

		$seller = '/*/cac:AccountingSupplierParty/cac:Party';
		$this->assertSame('12345678', $this->value($x, $seller . '/cbc:EndpointID'));
		$this->assertSame('0106', $this->attribute($x, $seller . '/cbc:EndpointID/@schemeID'));
		$this->assertSame('NL001234567B01', $this->value($x, $seller . '/cac:PartyTaxScheme/cbc:CompanyID'));
		$this->assertSame('12345678', $this->value($x, $seller . '/cac:PartyLegalEntity/cbc:CompanyID'));
		$this->assertSame('NL91ABNA0417164300', $this->value($x, '/*/cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID'));

		$buyer = '/*/cac:AccountingCustomerParty/cac:Party';
		$this->assertSame('87654321', $this->value($x, $buyer . '/cbc:EndpointID'));
		$this->assertSame('0106', $this->attribute($x, $buyer . '/cbc:EndpointID/@schemeID'));
		$this->assertSame('87654321', $this->value($x, $buyer . '/cac:PartyLegalEntity/cbc:CompanyID'));
		$this->assertSame('D-1001', $this->value($x, $buyer . '/cac:PartyIdentification/cbc:ID'));

		// The line amounts are rounded to 2 decimals and the totals are made from them: 3 * 33.333 = 100.00
		$this->assertSame('100.00', $this->value($x, '/*/cac:InvoiceLine[1]/cbc:LineExtensionAmount'));
		// A discount has a negative quantity, because the price can't be negative
		$this->assertSame('-1', $this->value($x, '/*/cac:InvoiceLine[3]/cbc:InvoicedQuantity'));
		$this->assertSame('5.00', $this->value($x, '/*/cac:InvoiceLine[3]/cac:Price/cbc:PriceAmount'));

		$total = '/*/cac:LegalMonetaryTotal';
		$this->assertSame('105.00', $this->value($x, $total . '/cbc:LineExtensionAmount'));
		$this->assertSame('105.00', $this->value($x, $total . '/cbc:TaxExclusiveAmount'));
		// 95.00 * 21% = 19.95 and 10.00 * 9% = 0.90
		$this->assertSame('20.85', $this->value($x, '/*/cac:TaxTotal/cbc:TaxAmount'));
		$this->assertSame('125.85', $this->value($x, $total . '/cbc:TaxInclusiveAmount'));
		$this->assertSame('125.85', $this->value($x, $total . '/cbc:PayableAmount'));

		// The line with only text is left out, so it doesn't add a 0% breakdown
		$this->assertSame(3, $x->query('/*/cac:InvoiceLine')->length);
		$this->assertSame(2, $x->query('/*/cac:TaxTotal/cac:TaxSubtotal')->length);
		$this->assertSame('95.00', $this->value($x, "/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:Percent='21.00']/cbc:TaxableAmount"));
		$this->assertSame('S', $this->value($x, "/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:Percent='21.00']/cac:TaxCategory/cbc:ID"));
	}

	public function testZeroRate(): void
	{
		$x = $this->xpath($this->create([['description' => 'Export', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 0]]));

		$this->assertSame('Z', $this->value($x, '/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:ID'));
		$this->assertSame('0.00', $this->value($x, '/*/cac:TaxTotal/cbc:TaxAmount'));
	}

	public function testReverseCharge(): void
	{
		$x = $this->xpath($this->create(
			[['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21]],
			['vatReverseCharge' => true]
		));

		$subtotal = '/*/cac:TaxTotal/cac:TaxSubtotal';
		$this->assertSame('AE', $this->value($x, $subtotal . '/cac:TaxCategory/cbc:ID'));
		$this->assertSame('VATEX-EU-AE', $this->value($x, $subtotal . '/cac:TaxCategory/cbc:TaxExemptionReasonCode'));
		$this->assertSame('0.00', $this->value($x, $subtotal . '/cbc:TaxAmount'));
		$this->assertSame('AE', $this->value($x, '/*/cac:InvoiceLine/cac:Item/cac:ClassifiedTaxCategory/cbc:ID'));
		$this->assertSame('100.00', $this->value($x, '/*/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount'));
	}

	public function testCreditNote(): void
	{
		$x = $this->xpath($this->create([['description' => 'Refund', 'quantity' => 2, 'unitPrice' => -50, 'vatRate' => 21]]));

		$this->assertSame('CreditNote', $x->document->documentElement->localName);
		$this->assertSame('381', $this->value($x, '/*/cbc:CreditNoteTypeCode'));
		$this->assertSame('2', $this->value($x, '/*/cac:CreditNoteLine/cbc:CreditedQuantity'));
		$this->assertSame('50.00', $this->value($x, '/*/cac:CreditNoteLine/cac:Price/cbc:PriceAmount'));
		$this->assertSame('100.00', $this->value($x, '/*/cac:CreditNoteLine/cbc:LineExtensionAmount'));
		$this->assertSame('21.00', $this->value($x, '/*/cac:TaxTotal/cbc:TaxAmount'));
		$this->assertSame('121.00', $this->value($x, '/*/cac:LegalMonetaryTotal/cbc:PayableAmount'));
		// Without a linked invoice there's nothing to refer to
		$this->assertSame(0, $x->query('/*/cac:BillingReference')->length);
	}

	/**
	 * A credit note made from an invoice is linked to it. Dutch rule NL-R-001 requires the reference to that invoice.
	 */
	public function testCreditNoteRefersToLinkedInvoice(): void
	{
		$this->invoice = $this->create(
			[['description' => 'Work', 'quantity' => 2, 'unitPrice' => 50, 'vatRate' => 21]],
			['date' => new \DateTime('2026-11-15')]
		);
		$this->doc = null;
		$creditNote = $this->create([['description' => 'Work', 'quantity' => 2, 'unitPrice' => -50, 'vatRate' => 21]]);
		\go\core\model\Link::create($creditNote, $this->invoice);

		$x = $this->xpath($creditNote);

		$reference = '/*/cac:BillingReference/cac:InvoiceDocumentReference';
		$this->assertSame($this->invoice->number, $this->value($x, $reference . '/cbc:ID'));
		$this->assertSame('2026-11-15', $this->value($x, $reference . '/cbc:IssueDate'));
	}

	public function testCreditNoteBookWithPositiveAmounts(): void
	{
		$x = $this->xpath($this->create(
			[['description' => 'Refund', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21]],
			[],
			self::$creditNoteBook
		));

		$this->assertSame('CreditNote', $x->document->documentElement->localName);
		$this->assertSame('1', $this->value($x, '/*/cac:CreditNoteLine/cbc:CreditedQuantity'));
		$this->assertSame('121.00', $this->value($x, '/*/cac:LegalMonetaryTotal/cbc:PayableAmount'));
	}

	/**
	 * The buyer identification is the debtor number. An internal ID means nothing to the receiver, so it's left out.
	 */
	public function testNoIdentificationWithoutDebtorNumber(): void
	{
		$this->consumer = self::createContact(uniqid('nodebtor'), ['registrationNumber' => '11223344']);
		$x = $this->xpath($this->create([['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21]], [], null, $this->consumer));

		$this->assertSame(0, $x->query('/*/cac:AccountingCustomerParty/cac:Party/cac:PartyIdentification')->length);
		$this->assertSame('11223344', $this->value($x, '/*/cac:AccountingCustomerParty/cac:Party/cbc:EndpointID'));
	}

	public function testNeedsNumber(): void
	{
		$doc = $this->create([['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21]]);
		$doc->number = null;

		$this->expectException(UserMessage::class);
		(new UblInvoice($doc))->getXML();
	}

	/**
	 * The controller checks access to the finance module in its constructor. Without a license only administrators
	 * have access, so it's skipped as if the user may use the module.
	 */
	private function email(): array
	{
		$controller = (new \ReflectionClass(\go\modules\business\finance\controller\FinanceDocument::class))->newInstanceWithoutConstructor();
		return $controller->email(['id' => $this->doc->id]);
	}

	private static function ublBlobs(array $response): array
	{
		return array_values(array_filter($response['blobs'], fn($blob) => str_ends_with($blob['name'], '-ubl.xml')));
	}

	public function testEmailAttachesUblForBusinesses(): void
	{
		$this->create([['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21]]);

		$response = $this->email();

		$this->assertCount(1, self::ublBlobs($response));
		$this->assertArrayNotHasKey('warnings', $response);
	}

	public function testEmailHasNoUblForConsumers(): void
	{
		$this->create(
			[['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21]],
			['businessModel' => FinanceBook::B2C]
		);

		$response = $this->email();

		$this->assertCount(0, self::ublBlobs($response));
		$this->assertArrayNotHasKey('warnings', $response);
	}

	/**
	 * The UBL is an extra in an e-mail, so a customer without company details doesn't stop the e-mail
	 */
	public function testEmailWithoutUblWhenItCantBeMade(): void
	{
		$this->consumer = self::createContact(uniqid('nodetails'), []);
		$this->create([['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 21]], [], null, $this->consumer);

		$response = $this->email();

		$this->assertCount(0, self::ublBlobs($response));
		$this->assertNotEmpty($response['blobs'], 'The PDF is still attached');
		$this->assertCount(1, $response['warnings']);
		$this->assertStringContainsString('e-mail address for e-invoices', $response['warnings'][0]);
	}
}
