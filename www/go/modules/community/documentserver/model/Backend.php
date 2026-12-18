<?php

namespace go\modules\community\documentserver\model;

use go\modules\community\documentserver\service\DocumentService;

/**
 * The document server that is configured, as detected with the "version" and "license" commands
 *
 * GroupOffice works with ONLYOFFICE Docs and with Euro-Office, a fork of ONLYOFFICE. They have the same API, but
 * differ in what they allow, like the number of simultaneous connections. The product is detected, not configured.
 * Both report an open source package (packageType 0). Euro-Office reports 99999 connections, its built-in limit, where
 * ONLYOFFICE Community reports 20 (up to 9.3) or 2147483647 (from 9.4). Euro-Office builds from its main branch also
 * report the customization of the paid editions. This is a heuristic, so the settings show it as detected.
 */
final class Backend
{
	public const PRODUCT_EURO_OFFICE = 'Euro-Office';
	public const PRODUCT_ONLYOFFICE = 'ONLYOFFICE';

	/**
	 * A connection limit from this number is shown as unlimited. Euro-Office reports 99999, ONLYOFFICE Community from
	 * 9.4 reports 2147483647.
	 */
	public const UNLIMITED_CONNECTIONS = 99999;

	/**
	 * The connection limit that Euro-Office reports (LICENSE_CONNECTIONS in its server)
	 */
	private const EURO_OFFICE_CONNECTIONS = 99999;

	/**
	 * Seconds that a detection is cached
	 */
	private const CACHE_TTL = 3600;

	private const PACKAGE_TYPES = [0 => 'Open source', 1 => 'Enterprise', 2 => 'Developer'];

	/**
	 * @param string|null $product One of the PRODUCT_* constants, or null when it isn't known
	 * @param string|null $version Like "9.3.8.12"
	 * @param string|null $edition Like "Open source"
	 * @param int|null $connections Maximum simultaneous edit connections. Null for unlimited or unknown.
	 * @param bool $automationApi Whether the license allows the Automation API ("advanced_api")
	 */
	public function __construct(
		public readonly ?string $product,
		public readonly ?string $version,
		public readonly ?string $edition,
		public readonly ?int $connections,
		public readonly bool $automationApi
	) {
	}

	/**
	 * Detect the backend from the answers of the command service
	 *
	 * The answer to "license" differs per edition. When a license file is installed it contains the license file as
	 * it is, so every property may be missing.
	 *
	 * @param array $version The answer to the "version" command
	 * @param array $license The answer to the "license" command
	 */
	public static function fromCommands(array $version, array $license): self
	{
		$lic = is_array($license['license'] ?? null) ? $license['license'] : [];
		$server = is_array($license['server'] ?? null) ? $license['server'] : [];

		$packageType = isset($server['packageType']) && is_int($server['packageType']) ? $server['packageType'] : null;
		$customization = ($lic['customization'] ?? false) === true;
		$connections = isset($lic['connections']) && is_int($lic['connections']) ? $lic['connections'] : null;

		$product = match (true) {
			$packageType === null => null,
			$packageType === 0 && ($customization || $connections === self::EURO_OFFICE_CONNECTIONS) => self::PRODUCT_EURO_OFFICE,
			default => self::PRODUCT_ONLYOFFICE
		};

		if ($connections !== null && $connections >= self::UNLIMITED_CONNECTIONS) {
			$connections = null;
		}

		$versionStr = is_string($version['version'] ?? null) ? $version['version'] : null;

		return new self(
			$product,
			$versionStr,
			$packageType !== null ? (self::PACKAGE_TYPES[$packageType] ?? null) : null,
			$connections,
			($lic['advanced_api'] ?? false) === true
		);
	}

	/**
	 * Detect the configured document server. The result is cached.
	 *
	 * @param bool $refresh Ask the document server again, also when a result is cached
	 * @throws \Exception When the document server can't be reached or refuses the commands
	 */
	public static function detect(bool $refresh = false): self
	{
		$cacheKey = 'documentserver-backend-' . md5(Settings::get()->documentServerUrl);
		if (!$refresh) {
			$cached = go()->getCache()->get($cacheKey);
			if (is_array($cached)) {
				return new self(...$cached);
			}
		}

		$service = new DocumentService();
		$version = $service->command('version');
		$license = $service->command('license');

		foreach (['version' => $version, 'license' => $license] as $command => $response) {
			if ($response['error'] !== 0) {
				throw new \Exception('The document server refused the command "' . $command . '": ' . (DocumentService::COMMAND_ERRORS[$response['error']] ?? 'error ' . $response['error']));
			}
		}

		$backend = self::fromCommands($version, $license);
		go()->getCache()->set($cacheKey, $backend->toArray(), true, self::CACHE_TTL);
		return $backend;
	}

	/**
	 * @return array{product: ?string, version: ?string, edition: ?string, connections: ?int, automationApi: bool}
	 */
	public function toArray(): array
	{
		return [
			'product' => $this->product,
			'version' => $this->version,
			'edition' => $this->edition,
			'connections' => $this->connections,
			'automationApi' => $this->automationApi
		];
	}
}
