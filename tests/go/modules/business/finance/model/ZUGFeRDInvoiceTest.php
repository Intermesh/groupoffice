<?php
namespace go\modules\business\finance\model;

use DOMDocument;
use DOMXPath;
use easybill\eInvoicingTests\Validators\SchemaValidator;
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
use go\modules\community\addressbook\model\PhoneNumber;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * The ZUGFeRD XML must follow EN 16931 and have the fields that German public authorities (XRechnung) read: the
 * address and contact of the seller, the electronic addresses, the delivery date and the payment reference.
 */
class ZUGFeRDInvoiceTest extends TestCase
{
	use ModuleTablesTrait;

	private const RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
	private const RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';

	private $authState;

	private static ?Business $business = null;
	private static ?FinanceBook $book = null;
	private static ?FinanceBook $creditNoteBook = null;
	private static ?Contact $seller = null;
	private static ?Contact $customer = null;
	private ?FinanceDocument $doc = null;
	private ?Contact $otherSeller = null;
	private ?FinanceDocument $invoice = null;
	private ?FinanceBook $dollarBook = null;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');

			$name = uniqid('zugferd');
			self::$seller = self::createContact($name . 'seller', [
				'vatNo' => 'DE123456789',
				'IBAN' => 'DE02120300000000202051',
				'emailAddresses' => [['type' => EmailAddress::TYPE_BILLING, 'email' => $name . '@example.com']],
				'phoneNumbers' => [['type' => PhoneNumber::TYPE_WORK, 'number' => '+49 6722 123456']],
			]);
			self::$customer = self::createContact($name . 'customer', [
				'debtorNumber' => 'D-1001',
				'emailAddresses' => [['type' => EmailAddress::TYPE_BILLING, 'email' => $name . '.customer@example.com']],
			]);

			self::$business = new Business();
			self::$business->name = $name;
			self::$business->contactId = self::$seller->id;
			self::assertTrue(self::$business->save(), self::$business->getValidationErrorsAsString());

			self::$book = new FinanceBook();
			self::$book->name = $name;
			self::$book->businessId = self::$business->id;
			self::$book->type = FinanceBook::TYPE_SALES_INVOICE;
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

	private static function createContact(string $name, array $values, ?array $addresses = null): Contact
	{
		$contact = new Contact();
		$contact->isOrganization = true;
		$contact->name = $name;
		$contact->addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
		$contact->setValues($values + [
			'addresses' => $addresses ?? [[
				'type' => Address::TYPE_POSTAL,
				'address' => "Hauptstraße 1",
				'zipCode' => '65366',
				'city' => 'Geisenheim',
				'countryCode' => 'DE'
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
		if (isset($this->dollarBook->id)) {
			PdfTemplate::delete(['key' => 'fb-def-' . $this->dollarBook->id]);
			EmailTemplate::delete(['key' => 'fb-def-' . $this->dollarBook->id]);
			FinanceBook::delete(['id' => $this->dollarBook->id]);
		}
		if (isset($this->otherSeller->id)) {
			self::$business->contactId = self::$seller->id;
			self::$business->save();
			Contact::delete(['id' => $this->otherSeller->id]);
		}
		go()->setAuthState($this->authState);
	}

	private function create(array $values = [], ?FinanceBook $book = null): FinanceDocument
	{
		$this->doc = new FinanceDocument();
		$this->doc->bookId = ($book ?? self::$book)->id;
		$this->doc->setCustomerId(self::$customer->id);
		$this->doc->setValues($values + [
			'date' => new \DateTime('2026-11-03'),
			'customerTo' => self::$customer->name,
			'customerStreet' => "Amtsstraße 5\nZimmer 12",
			'customerZipCode' => '65185',
			'customerCity' => 'Wiesbaden',
			'customerCountryCode' => 'DE',
			'itemGroups' => [['items' => [['description' => 'Repair', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 19]]]]
		]);
		$this->doc->number = uniqid('R');
		$this->assertTrue($this->doc->save(), $this->doc->getValidationErrorsAsString());
		return FinanceDocument::findById($this->doc->id);
	}

	/**
	 * Use another seller, with the given addresses
	 */
	private function useSeller(array $addresses): void
	{
		$this->otherSeller = self::createContact(uniqid('seller'), [], $addresses);
		self::$business->contactId = $this->otherSeller->id;
		$this->assertTrue(self::$business->save(), self::$business->getValidationErrorsAsString());
	}

	private function xpath(FinanceDocument $doc): DOMXPath
	{
		$xml = (new ZUGFeRDInvoice($doc))->getXML();

		require_once go()->getEnvironment()->getInstallPath() . '/go/modules/business/finance/vendor/easybill/e-invoicing/tests/Validators/SchemaValidator.php';
		$this->assertNull((new SchemaValidator())->validateAgainstXsd($xml, SchemaValidator::SCHEMA_EN16931));

		$dom = new DOMDocument();
		$this->assertTrue($dom->loadXML($xml));
		$xpath = new DOMXPath($dom);
		$xpath->registerNamespace('rsm', self::RSM);
		$xpath->registerNamespace('ram', self::RAM);
		return $xpath;
	}

	private function value(DOMXPath $xpath, string $query): ?string
	{
		$nodes = $xpath->query($query);
		return $nodes->length ? $nodes->item(0)->textContent : null;
	}

	public function testInvoice(): void
	{
		$doc = $this->create(['reference' => '04011000-12345-67']);
		$doc->setContactId(self::$customer->id);
		$x = $this->xpath($doc);

		$agreement = '//ram:ApplicableHeaderTradeAgreement';
		$this->assertSame('04011000-12345-67', $this->value($x, $agreement . '/ram:BuyerReference'));

		$seller = $agreement . '/ram:SellerTradeParty';
		$this->assertSame('Hauptstraße 1', $this->value($x, $seller . '/ram:PostalTradeAddress/ram:LineOne'));
		$this->assertSame('65366', $this->value($x, $seller . '/ram:PostalTradeAddress/ram:PostcodeCode'));
		$this->assertSame('Geisenheim', $this->value($x, $seller . '/ram:PostalTradeAddress/ram:CityName'));
		$this->assertSame(self::$seller->name, $this->value($x, $seller . '/ram:DefinedTradeContact/ram:PersonName'));
		$this->assertSame('+49 6722 123456', $this->value($x, $seller . '/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber'));
		$this->assertSame(self::$seller->emailAddresses[0]->email, $this->value($x, $seller . '/ram:DefinedTradeContact/ram:EmailURIUniversalCommunication/ram:URIID'));
		$this->assertSame(self::$seller->emailAddresses[0]->email, $this->value($x, $seller . '/ram:URIUniversalCommunication/ram:URIID'));
		$this->assertSame('EM', $this->value($x, $seller . '/ram:URIUniversalCommunication/ram:URIID/@schemeID'));

		$buyer = $agreement . '/ram:BuyerTradeParty';
		$this->assertSame('D-1001', $this->value($x, $buyer . '/ram:ID'));
		$this->assertSame(self::$customer->name, $this->value($x, $buyer . '/ram:DefinedTradeContact/ram:PersonName'));
		$this->assertSame('Amtsstraße 5', $this->value($x, $buyer . '/ram:PostalTradeAddress/ram:LineOne'));
		$this->assertSame('Zimmer 12', $this->value($x, $buyer . '/ram:PostalTradeAddress/ram:LineTwo'));
		$this->assertSame(self::$customer->emailAddresses[0]->email, $this->value($x, $buyer . '/ram:URIUniversalCommunication/ram:URIID'));
		$this->assertSame('EM', $this->value($x, $buyer . '/ram:URIUniversalCommunication/ram:URIID/@schemeID'));

		// Without a delivery date the invoice date is the delivery date
		$this->assertSame('20261103', $this->value($x, '//ram:ApplicableHeaderTradeDelivery/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/*'));

		$settlement = '//ram:ApplicableHeaderTradeSettlement';
		$this->assertSame($doc->number, $this->value($x, $settlement . '/ram:PaymentReference'));
		$this->assertSame('58', $this->value($x, $settlement . '/ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode'));
		$this->assertSame('DE02120300000000202051', $this->value($x, $settlement . '/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount/ram:IBANID'));
	}

	/**
	 * The Leitweg-ID is stored as buyer reference of the customer. A new document gets it as reference, and a document
	 * without reference gets it in the e-invoice.
	 */
	public function testBuyerReferenceOfCustomer(): void
	{
		self::$customer->buyerReference = '991-01234-56';
		$this->assertTrue(self::$customer->save(), self::$customer->getValidationErrorsAsString());
		try {
			$doc = $this->create();
			$this->assertSame('991-01234-56', $doc->reference);

			// A document made before the customer had a buyer reference
			$doc->reference = null;
			$x = $this->xpath($doc);
			$this->assertSame('991-01234-56', $this->value($x, '//ram:ApplicableHeaderTradeAgreement/ram:BuyerReference'));
			$ubl = new DOMDocument();
			$ubl->loadXML((new UblInvoice($doc))->getXML());
			$this->assertSame('991-01234-56', $ubl->getElementsByTagNameNS('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2', 'BuyerReference')->item(0)->textContent);

			// The reference of the document comes first
			$doc->reference = 'Order 12';
			$x = $this->xpath($doc);
			$this->assertSame('Order 12', $this->value($x, '//ram:ApplicableHeaderTradeAgreement/ram:BuyerReference'));
		} finally {
			self::$customer->buyerReference = null;
			self::$customer->save();
		}
	}

	public function testPurchaseOrderNumberAndNote(): void
	{
		$doc = $this->create(['poNumber' => 'PO-4711', 'greeting' => '<p>Repair of the cello as agreed on <b>October 1</b> &amp; 2.</p>']);
		$x = $this->xpath($doc);

		$this->assertSame('PO-4711', $this->value($x, '//ram:ApplicableHeaderTradeAgreement/ram:BuyerOrderReferencedDocument/ram:IssuerAssignedID'));
		$note = $this->value($x, '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IncludedNote/ram:Content');
		// Html2Text writes bold text in capitals, like the plain text part of an e-mail
		$this->assertStringContainsStringIgnoringCase('October 1', $note);
		$this->assertStringContainsString('& 2.', $note);
		$this->assertStringNotContainsString('<', $note);

		$ubl = new DOMDocument();
		$ubl->loadXML((new UblInvoice($doc))->getXML());
		$cbc = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
		$this->assertSame('PO-4711', trim($ubl->getElementsByTagNameNS('urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2', 'OrderReference')->item(0)->getElementsByTagNameNS($cbc, 'ID')->item(0)->textContent));
		$this->assertSame($note, $ubl->getElementsByTagNameNS($cbc, 'Note')->item(0)->textContent);
	}

	public function testNoNoteWithoutGreeting(): void
	{
		$x = $this->xpath($this->create(['greeting' => null]));

		$this->assertSame(0, $x->query('//ram:IncludedNote')->length);
		$this->assertSame(0, $x->query('//ram:BuyerOrderReferencedDocument')->length);
	}

	/**
	 * XRechnung doesn't accept type code 84. A credit note is 381 with positive amounts.
	 */
	public function testCreditNote(): void
	{
		$x = $this->xpath($this->create(['itemGroups' => [['items' => [
			['description' => 'Refund', 'quantity' => 2, 'unitPrice' => -50, 'vatRate' => 19],
		]]]]));

		$this->assertSame('381', $this->value($x, '//rsm:ExchangedDocument/ram:TypeCode'));
		$this->assertSame('50.0000', $this->value($x, '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:ChargeAmount'));
		$this->assertSame('2.0000', $this->value($x, '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeDelivery/ram:BilledQuantity'));
		$this->assertSame('100.00', $this->value($x, '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'));
		$this->assertSame('100.00', $this->value($x, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:BasisAmount'));
		$this->assertSame('19.00', $this->value($x, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CalculatedAmount'));
		$summation = '//ram:SpecifiedTradeSettlementHeaderMonetarySummation';
		$this->assertSame('100.00', $this->value($x, $summation . '/ram:TaxBasisTotalAmount'));
		$this->assertSame('119.00', $this->value($x, $summation . '/ram:GrandTotalAmount'));
		$this->assertSame('119.00', $this->value($x, $summation . '/ram:DuePayableAmount'));
	}

	/**
	 * A credit note made from an invoice refers to it (BG-3), like the UBL credit note
	 */
	public function testCreditNoteRefersToLinkedInvoice(): void
	{
		$this->invoice = $this->create(['date' => new \DateTime('2026-10-15')]);
		$this->doc = null;
		$creditNote = $this->create(['itemGroups' => [['items' => [
			['description' => 'Refund', 'quantity' => 1, 'unitPrice' => -100, 'vatRate' => 19],
		]]]]);
		\go\core\model\Link::create($creditNote, $this->invoice);

		$x = $this->xpath($creditNote);

		$reference = '//ram:ApplicableHeaderTradeSettlement/ram:InvoiceReferencedDocument';
		$this->assertSame($this->invoice->number, $this->value($x, $reference . '/ram:IssuerAssignedID'));
		$this->assertSame('20261015', $this->value($x, $reference . '/ram:FormattedIssueDateTime/*'));
	}

	public function testCurrencyOfBook(): void
	{
		$this->dollarBook = new FinanceBook();
		$this->dollarBook->name = uniqid('dollar');
		$this->dollarBook->businessId = self::$business->id;
		$this->dollarBook->type = FinanceBook::TYPE_SALES_INVOICE;
		$this->dollarBook->currency = '$';
		$this->assertTrue($this->dollarBook->save(), $this->dollarBook->getValidationErrorsAsString());

		$x = $this->xpath($this->create([], $this->dollarBook));

		$this->assertSame('USD', $this->value($x, '//ram:ApplicableHeaderTradeSettlement/ram:InvoiceCurrencyCode'));
		$this->assertSame('USD', $this->value($x, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxTotalAmount/@currencyID'));
	}

	/**
	 * With reverse charge the lines keep their VAT rate, but the buyer pays the VAT. The breakdown must add up to the
	 * total without VAT.
	 */
	public function testReverseCharge(): void
	{
		$x = $this->xpath($this->create(['vatReverseCharge' => true, 'itemGroups' => [['items' => [
			['description' => 'Repair', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 19],
			['description' => 'Strings', 'quantity' => 2, 'unitPrice' => 10, 'vatRate' => 7],
		]]]]));

		$lineTax = '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax';
		$this->assertSame(2, $x->query($lineTax . "[ram:CategoryCode='AE'][ram:RateApplicablePercent='0.00']")->length);

		$tax = '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax';
		$this->assertSame(1, $x->query($tax)->length);
		$this->assertSame('AE', $this->value($x, $tax . '/ram:CategoryCode'));
		$this->assertSame('120.00', $this->value($x, $tax . '/ram:BasisAmount'));
		$this->assertSame('0.00', $this->value($x, $tax . '/ram:CalculatedAmount'));
		// BR-AE-10
		$this->assertSame('Reverse charge', $this->value($x, $tax . '/ram:ExemptionReason'));

		$summation = '//ram:SpecifiedTradeSettlementHeaderMonetarySummation';
		$this->assertSame('0.00', $this->value($x, $summation . '/ram:TaxTotalAmount'));
		$this->assertSame('120.00', $this->value($x, $summation . '/ram:GrandTotalAmount'));
	}

	public function testCreditNoteBookWithPositiveAmounts(): void
	{
		$x = $this->xpath($this->create([], self::$creditNoteBook));

		$this->assertSame('381', $this->value($x, '//rsm:ExchangedDocument/ram:TypeCode'));
		$this->assertSame('119.00', $this->value($x, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount'));
	}

	/**
	 * A discount has a negative quantity, because the price can't be negative (BR-27)
	 */
	public function testDiscountLine(): void
	{
		$x = $this->xpath($this->create(['itemGroups' => [['items' => [
			['description' => 'Repair', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 19],
			['description' => 'Discount', 'quantity' => 1, 'unitPrice' => -10, 'vatRate' => 19],
		]]]]));

		$line = '//ram:IncludedSupplyChainTradeLineItem[2]';
		$this->assertSame('380', $this->value($x, '//rsm:ExchangedDocument/ram:TypeCode'));
		$this->assertSame('10.0000', $this->value($x, $line . '/ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:ChargeAmount'));
		$this->assertSame('-1.0000', $this->value($x, $line . '/ram:SpecifiedLineTradeDelivery/ram:BilledQuantity'));
		$this->assertSame('-10.00', $this->value($x, $line . '/ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'));
		$this->assertSame('107.10', $this->value($x, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount'));
	}

	public function testDeliveryDate(): void
	{
		$x = $this->xpath($this->create(['deliveredAt' => new \DateTime('2026-10-20')]));

		$this->assertSame('20261020', $this->value($x, '//ram:ApplicableHeaderTradeDelivery/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/*'));
	}

	/**
	 * "Not specified" in the dialog was stored as 0, which isn't a valid UNTDID 4461 code
	 */
	public function testPaymentMeansNotSpecified(): void
	{
		$doc = $this->create(['paymentMeansCode' => 0]);
		$this->assertNull($doc->paymentMeansCode, 'Not specified is saved as null');

		// Documents saved before the fix
		$doc->paymentMeansCode = 0;
		$x = $this->xpath($doc);
		$this->assertSame('58', $this->value($x, '//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode'));

		$doc->paymentMeansCode = 59;
		$x = $this->xpath($doc);
		$this->assertSame('59', $this->value($x, '//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode'));
	}

	/**
	 * Empty addresses before the real one gave "-- missing --" as the street, postcode and city of the seller
	 */
	public function testSellerSkipsEmptyAddresses(): void
	{
		$this->useSeller([
			['type' => Address::TYPE_WORK, 'address' => '', 'zipCode' => '', 'city' => ''],
			['type' => Address::TYPE_POSTAL, 'address' => '', 'zipCode' => '', 'city' => ''],
			['type' => Address::TYPE_VISIT, 'address' => 'Bischof-Blum-Platz 9', 'zipCode' => '65366', 'city' => 'Geisenheim', 'countryCode' => 'DE'],
		]);
		$x = $this->xpath($this->create());

		$address = '//ram:SellerTradeParty/ram:PostalTradeAddress';
		$this->assertSame('Bischof-Blum-Platz 9', $this->value($x, $address . '/ram:LineOne'));
		$this->assertSame('65366', $this->value($x, $address . '/ram:PostcodeCode'));
		$this->assertSame('Geisenheim', $this->value($x, $address . '/ram:CityName'));
	}

	public function testSellerNeedsAddress(): void
	{
		$this->useSeller([['type' => Address::TYPE_POSTAL, 'address' => '', 'zipCode' => '', 'city' => '']]);
		$doc = $this->create();

		$this->expectException(UserMessage::class);
		$this->expectExceptionMessage('needs an address');
		(new ZUGFeRDInvoice($doc))->getXML();
	}

	/**
	 * Only the country of the buyer is required. Missing parts are left out instead of "-- missing --".
	 */
	public function testBuyerWithoutAddress(): void
	{
		$x = $this->xpath($this->create(['customerStreet' => null, 'customerZipCode' => null, 'customerCity' => null]));

		$address = '//ram:BuyerTradeParty/ram:PostalTradeAddress';
		$this->assertSame(0, $x->query($address . '/ram:LineOne')->length);
		$this->assertSame(0, $x->query($address . '/ram:PostcodeCode')->length);
		$this->assertSame(0, $x->query($address . '/ram:CityName')->length);
		$this->assertSame('DE', $this->value($x, $address . '/ram:CountryID'));
	}
}
