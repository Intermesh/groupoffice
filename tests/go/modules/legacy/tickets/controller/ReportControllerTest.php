<?php
namespace go\modules\legacy\tickets\controller;

use GO\Tickets\Controller\ReportController;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * The year and month of the ticket reports come from the request and are used in the query
 */
class ReportControllerTest extends TestCase
{
	use ModuleTablesTrait;

	private static int $ticketId;

	public static function setUpBeforeClass(): void
	{
		try {
			self::createTables(go()->getEnvironment()->getInstallPath() . '/promodules/tickets/install/install.sql', ['ti_tickets']);

			// A ticket of 15 June 2001. No report of another year may count it.
			go()->getDbConnection()->insert('ti_tickets', [
				'subject' => 'Report test',
				'ctime' => mktime(12, 0, 0, 6, 15, 2001)
			])->execute();
			self::$ticketId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$ticketId)) {
			go()->getDbConnection()->delete('ti_tickets', ['id' => self::$ticketId])->execute();
		}
		self::uninstallModuleTables();
	}

	/**
	 * @return int the number of tickets in the report
	 */
	private function countTickets(string $action, array $params): int
	{
		$controller = new ReportController();
		$method = new \ReflectionMethod($controller, $action);
		$method->setAccessible(true);

		ob_start();
		try {
			$method->invoke($controller, $params);
		} finally {
			$response = json_decode(ob_get_clean(), true);
		}
		$this->assertTrue($response['success']);

		return array_sum(array_column($response['results'], 'count'));
	}

	public function testReportsCountTicket(): void
	{
		$this->assertSame(1, $this->countTickets('actionCreatedInMonth', ['year' => '2001', 'monthNr' => '6']));
		$this->assertSame(1, $this->countTickets('actionCreatedInYearPerWeek', ['year' => '2001']));
		$this->assertSame(0, $this->countTickets('actionCreatedInMonth', ['year' => '2002', 'monthNr' => '6']));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function injections(): array
	{
		return [
			'or' => ['2002 OR 1=1'],
			'subselect' => ['2002 OR t.id IN (SELECT id FROM ti_tickets)'],
		];
	}

	#[DataProvider('injections')]
	public function testYearAndMonthAreNotUsedAsSql(string $value): void
	{
		$this->assertSame(0, $this->countTickets('actionCreatedInMonth', ['year' => $value, 'monthNr' => '6']));
		$this->assertSame(0, $this->countTickets('actionCreatedInMonth', ['year' => '2002', 'monthNr' => '6 OR 1=1']));
		$this->assertSame(0, $this->countTickets('actionCreatedInYearPerWeek', ['year' => $value]));
	}
}
