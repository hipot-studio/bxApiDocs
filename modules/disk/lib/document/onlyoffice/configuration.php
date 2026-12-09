<?php

namespace Bitrix\Disk\Document\OnlyOffice;

use Bitrix\Disk\Internal\Enum\CustomServerTypes;
use Bitrix\Disk\Internal\Interface\CustomServerInterface;
use Bitrix\Disk\Internal\Service\CustomServerConfigAdapter;
use Bitrix\Disk\Public\Provider\CustomServerAvailabilityProvider;
use Bitrix\Disk\Public\Provider\CustomServerProvider;
use Bitrix\Main;
use Bitrix\Disk\Driver;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\IO\File;
use Bitrix\Main\ModuleManager;

final class Configuration
{
	private const DOMAIN_CHECK_DIAGNOSTICS_OPTION = 'disk_onlyoffice_domain_check_diagnostics';

	private ?string $emptyTempSecretRow = null;

	public const DEFAULT_MAX_FILESIZE = 104857600;
	public const MODE_CLOUD = 2;
	public const MODE_LOCAL = 3;

	public const CLOUD_REGISTRATION_OPTIONS = ['disk_onlyoffice_b24_clientid', 'disk_onlyoffice_b24_secretkey', 'disk_onlyoffice_b24_serverhost'];

	protected ?string $originalServer = null;
	protected ?string $customServer = null;
	protected ?string $originalSecretKey = null;
	protected ?string $customSecretKey = null;
	protected ?int $originalMaxFileSize = null;
	protected ?int $customMaxFileSize = null;
	/** @var array|null */
	protected $localValues;
	protected CustomServerAvailabilityProvider $customServerAvailabilityProvider;
	protected CustomServerProvider $customServerProvider;

	public function __construct()
	{
		$this->loadLocalValues();

		$this->customServerAvailabilityProvider =
			Main\DI\ServiceLocator
				::getInstance()
				->get(CustomServerAvailabilityProvider::class)
		;

		$this->customServerProvider = Main\DI\ServiceLocator::getInstance()->get(CustomServerProvider::class);
	}

	protected function loadLocalValues(): void
	{
		$path = $_SERVER["DOCUMENT_ROOT"]."/bitrix/php_interface/disk-documents.php";
		if (File::isFileExists($path))
		{
			$localValues = require($path);
			if (is_array($localValues))
			{
				$this->localValues = $localValues;
			}
		}
	}

	public function getInstallationMode(): ?int
	{
		return Option::get(Driver::INTERNAL_MODULE_ID, 'disk_onlyoffice_install_mode', null);
	}

	public function getB24DocumentsServerListEndpoint(): ?string
	{
		$b24documentsPrimary = Main\Config\Configuration::getInstance()->get('b24documents');
		$b24documents = Main\Config\Configuration::getInstance('disk')->get('b24documents');

		return $b24documentsPrimary['serverListEndpoint'] ?? $b24documents['serverListEndpoint'];
	}

	public function setInstallationMode(int $mode): void
	{
		if ($mode === self::MODE_LOCAL && !ModuleManager::isModuleInstalled('bitrix24'))
		{
			throw new ArgumentException('Installation mode should be MODE_CLOUD');
		}

		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_onlyoffice_install_mode', $mode);
	}

	/**
	 * Reads from the master past the option cache. The agent may write the secret in another process or on another node.
	 *
	 * @see \Bitrix\DocumentProxy\Controller\Registration::registerClientAction()
	 * @return string|null
	 */
	public function getTempSecretForDomainVerification(): ?string
	{
		$row = $this->readTempSecretRowFromMaster();
		$this->emptyTempSecretRow = match (true)
		{
			$row === false => 'missing',
			(string)$row['VALUE'] === '' => 'empty',
			default => null,
		};

		return $row === false ? null : $row['VALUE'];
	}

	public function resetTempSecretForDomainVerification(): void
	{
		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_onlyoffice_temp_secret', null);
	}

	/**
	 * Wipes the temporary secret only if it is still the given one: another registration running at the same
	 * time may have stored its own, and it must survive. The value is read past the option cache, from the master.
	 */
	public function resetTempSecretForDomainVerificationIfSame(string $secret): void
	{
		$row = $this->readTempSecretRowFromMaster();
		if ($row !== false && hash_equals($secret, (string)$row['VALUE']))
		{
			$this->resetTempSecretForDomainVerification();
		}
	}

	/**
	 * Remembers how the last failed domain check went on the registering side: whether the temporary secret came,
	 * when, and whether it was stored. Durations and enumerations only, never the secret.
	 */
	public function storeDomainCheckDiagnostics(string $operation, string $store, ?int $headerMs, int $totalMs): void
	{
		Option::set(Driver::INTERNAL_MODULE_ID, self::DOMAIN_CHECK_DIAGNOSTICS_OPTION, Main\Web\Json::encode([
			'operation' => $operation, 'store' => $store, 'headerMs' => $headerMs, 'totalMs' => $totalMs, 'time' => time(),
		]));
	}

	/**
	 * What the portal can tell the proxy about an empty temporary secret, to find out why the domain check fails:
	 * the state of the secret row and the outcome of the previous failed attempt.
	 * Call it after getTempSecretForDomainVerification() returned nothing.
	 */
	public function describeEmptyTempSecret(): array
	{
		// The state seen by the very read that found no secret: a second read could already see a late one.
		$data = $this->emptyTempSecretRow === null ? [] : ['row' => $this->emptyTempSecretRow];
		$row = $this->readOptionRowFromMaster(self::DOMAIN_CHECK_DIAGNOSTICS_OPTION);
		try
		{
			$last = $row === false || (string)$row['VALUE'] === '' ? null : Main\Web\Json::decode((string)$row['VALUE']);
		}
		catch (ArgumentException)
		{
			// A damaged note must not hide the row state.
			$last = null;
		}
		if (is_array($last) && is_int($last['time'] ?? null))
		{
			$data['last'] = [
				'operation' => (string)($last['operation'] ?? ''),
				'store' => (string)($last['store'] ?? ''),
				'headerMs' => is_int($last['headerMs'] ?? null) ? $last['headerMs'] : null,
				'totalMs' => (int)($last['totalMs'] ?? 0),
				'ageSec' => max(0, time() - $last['time']),
			];
		}

		return $data;
	}

	private function readTempSecretRowFromMaster(): array|false
	{
		return $this->readOptionRowFromMaster('disk_onlyoffice_temp_secret');
	}

	private function readOptionRowFromMaster(string $name): array|false
	{
		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return Main\Application::getConnection()->query((new Main\DB\SqlExpression(
				'SELECT VALUE FROM b_option WHERE MODULE_ID = ?s AND NAME = ?s',
				Driver::INTERNAL_MODULE_ID, $name,
			))->compile())->fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function storeTempSecretForDomainVerification(string $value): void
	{
		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_onlyoffice_temp_secret', $value);
	}

	/**
	 * @param array{clientId: string, secretKey: string, serverHost: string} $data
	 * @return void
	 */
	public function storeCloudRegistration(array $data): void
	{
		if (!isset($data['clientId'], $data['secretKey'], $data['serverHost']))
		{
			return;
		}

		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_onlyoffice_b24_clientId', $data['clientId']);
		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_onlyoffice_b24_secretKey', $data['secretKey']);
		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_onlyoffice_b24_serverHost', $data['serverHost']);
	}

	public function resetCloudRegistration(): void
	{
		Option::delete('disk', [
			'name' => 'disk_onlyoffice_b24_clientId',
		]);
		Option::delete('disk', [
			'name' => 'disk_onlyoffice_b24_secretKey',
		]);
		Option::delete('disk', [
			'name' => 'disk_onlyoffice_b24_serverHost',
		]);
	}

	/**
	 * @return null|array{clientId: string, secretKey: string, serverHost: string}
	 */
	public function getCloudRegistrationData(): ?array
	{
		if (
			(new \Bitrix\Disk\Document\Vibeoffice\Configuration())->getManagedState() !== null
			&& \Bitrix\Disk\Configuration::isCustomServerSaved()
		)
		{
			return null;
		}

		return $this->getStoredCloudRegistrationData();
	}

	/**
	 * @return null|array{clientId: string, secretKey: string, serverHost: string}
	 */
	public function getStoredCloudRegistrationData(bool $fresh = false): ?array
	{
		$fields = ['clientId', 'secretKey', 'serverHost'];
		$values = $fresh ? $this->readCloudRegistrationOptions() : [];
		$data = [];
		foreach ($fields as $field)
		{
			$name = 'disk_onlyoffice_b24_' . $field;
			$value = $fresh ? ($values[strtolower($name)] ?? null) : Option::get(Driver::INTERNAL_MODULE_ID, $name);
			if (!is_string($value) || trim($value) === '')
			{
				return null;
			}
			$data[$field] = $value;
		}

		return $data;
	}

	/** Returns primary registration metadata, including a partial installation, without exposing the secret. */
	public function getStoredCloudRegistrationHints(): array
	{
		$values = $this->readCloudRegistrationOptions();
		$clientId = $values['disk_onlyoffice_b24_clientid'] ?? '';
		$serverHost = $values['disk_onlyoffice_b24_serverhost'] ?? '';
		$secret = $values['disk_onlyoffice_b24_secretkey'] ?? '';
		$hasSecret = trim($secret) !== '';

		return [
			'clientId' => trim($clientId) !== '' ? $clientId : null,
			'serverHost' => trim($serverHost) !== '' ? $serverHost : null,
			'secretIdentity' => $hasSecret ? hash('sha256', $secret) : null,
			'complete' => trim($clientId) !== '' && trim($serverHost) !== '' && $hasSecret,
		];
	}

	/** Keys rows by lowercase option name; the row already stored in lowercase wins over a legacy spelling. */
	private static function mapOptionRowsByLowercaseName(array $rows): array
	{
		$values = [];
		foreach ($rows as $row)
		{
			$name = strtolower((string)$row['NAME']);
			if (!array_key_exists($name, $values) || $row['NAME'] === $name)
			{
				$values[$name] = $row['VALUE'];
			}
		}

		return $values;
	}

	private function readCloudRegistrationOptions(): array
	{
		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Main\Application::getConnection();
			$names = self::CLOUD_REGISTRATION_OPTIONS;
			// Portals registered before the kernel started lowercasing option names keep rows like disk_onlyoffice_b24_clientId.
			$query = new Main\DB\SqlExpression('SELECT NAME, VALUE FROM b_option WHERE MODULE_ID = ?s AND LOWER(NAME) IN (?@)',
				Driver::INTERNAL_MODULE_ID, $names);
			$values = self::mapOptionRowsByLowercaseName($connection->query($query->compile())->fetchAll());
			$site = Main\Application::getInstance()->getContext()?->getSite();
			if ($site)
			{
				// Site rows keep the exact match: hasStoredSiteConnection() finds a site registration the same way.
				$query = new Main\DB\SqlExpression(
					'SELECT NAME, VALUE FROM b_option_site WHERE MODULE_ID = ?s AND SITE_ID = ?s AND NAME IN (?@)',
					Driver::INTERNAL_MODULE_ID, $site, $names,
				);
				try
				{
					$values = array_replace($values,
						self::mapOptionRowsByLowercaseName($connection->query($query->compile())->fetchAll()));
				}
				catch (Main\DB\SqlQueryException $exception)
				{
					if ($connection->isTableExists('b_option_site'))
					{
						throw $exception;
					}
				}
			}

			return $values;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function getServer(bool $original = false): ?string
	{
		if (!$original)
		{
			if (!is_string($this->customServer))
			{
				$this->customServer = $this->getValue(
					key: 'server',
					optionName: 'disk_onlyoffice_server',
				);
			}

			if (is_string($this->customServer))
			{
				return $this->customServer;
			}
		}

		if (!is_string($this->originalServer))
		{
			$this->originalServer = $this->getValue(
				key: 'server',
				optionName: 'disk_onlyoffice_server',
				original: true,
			);
		}

		return $this->originalServer;
	}

	public function getDomain(): ?string
	{
		$server = $this->getServer();

		if (!is_string($server))
		{
			return null;
		}

		$server = preg_replace('/^https?:\/\//', '', $server);

		return rtrim($server, '/');
	}

	public function getSecretKey(bool $original = false): ?string
	{
		if (!$original)
		{
			if (!is_string($this->customSecretKey))
			{
				$this->customSecretKey = $this->getValue(
					key: 'secret_key',
					optionName: 'disk_onlyoffice_secret_key',
				);
			}

			if (is_string($this->customSecretKey))
			{
				return $this->customSecretKey;
			}
		}

		if (!is_string($this->originalSecretKey))
		{
			$cloudData = $this->getCloudRegistrationData();
			if (isset($cloudData['secretKey']) && $cloudData['secretKey'])
			{
				$this->originalSecretKey = $cloudData['secretKey'];
			}
			else
			{
				$this->originalSecretKey = $this->getValue(
					key: 'secret_key',
					optionName: 'disk_onlyoffice_secret_key',
					original: true,
				);
			}
		}

		return $this->originalSecretKey;
	}

	public function getMaxFileSize(bool $original = false): ?int
	{
		if (!$original)
		{
			if (!is_int($this->customMaxFileSize))
			{
				$this->customMaxFileSize = $this->getValue(
					key: 'max_filesize',
					optionName: 'disk_onlyoffice_max_filesize',
				);
			}

			if (is_int($this->customMaxFileSize))
			{
				return $this->customMaxFileSize;
			}
		}

		if (!is_int($this->originalMaxFileSize))
		{
			$value = $this->getValue(
				key: 'max_filesize',
				optionName: 'disk_onlyoffice_max_filesize',
				original: true,
			);

			$this->originalMaxFileSize = ($value === null || $value === '') ? self::DEFAULT_MAX_FILESIZE : (int)$value;
		}

		return $this->originalMaxFileSize;
	}

	protected function getValue($key, string $optionName, bool $original = false): mixed
	{
		if ($original)
		{
			$value = $this->getLocalValues($key);
			if ($value === null)
			{
				return Option::get(Driver::INTERNAL_MODULE_ID, $optionName, null);
			}

			return $value;
		}

		$customConfigType = \Bitrix\Disk\Configuration::getDefaultViewerCustomConfigType();

		if (!$customConfigType instanceof CustomServerTypes)
		{
			return null;
		}

		$customServer = $this->customServerProvider->getFirstByType($customConfigType);

		if (!$customServer instanceof CustomServerInterface)
		{
			return null;
		}

		if (!$this->customServerAvailabilityProvider->isAvailableCustomServerForUse($customServer))
		{
			return null;
		}

		return CustomServerConfigAdapter::getValue($customServer, $optionName);
	}

	public function getLocalValues($key)
	{
		return $this->localValues[$key] ?? null;
	}
}