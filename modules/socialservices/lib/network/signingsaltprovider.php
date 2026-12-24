<?php

declare(strict_types=1);

namespace Bitrix\Socialservices\Network;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

class SigningSaltProvider
{
	public const OPTION_PORTAL_ID = 'bitrix24net_id';
	public const OPTION_RAW_SECRET = 'bitrix24net_secret';
	public const OPTION_DOMAIN = 'bitrix24net_domain';
	public const OPTION_SECRET_SALT = 'bitrix24net_secret_salt';

	private const MODULE_ID = 'socialservices';
	private const SIGNING_VERSION = 'v1';
	private const PROVISIONING_PATH = '/account/logout-other-network-sessions/signing-salt/';
	private const OPTION_PROVISIONING_RETRY_AFTER = 'bitrix24net_secret_salt_retry_after';
	private const PROVISIONING_RETRY_DELAY = 60;

	private readonly \Closure $optionsReader;
	private readonly \Closure $optionWriter;
	private readonly \Closure $optionDeleter;
	private readonly \Closure $saltRequester;
	private readonly \Closure $clock;
	private readonly \Closure $provisioningLockAcquirer;
	private readonly \Closure $provisioningLockReleaser;
	private readonly \Closure $freshOptionsReader;
	private readonly string $optionSuffix;

	public function __construct(
		?callable $optionsReader = null,
		?callable $optionWriter = null,
		?callable $optionDeleter = null,
		?callable $saltRequester = null,
		?string $optionSuffix = null,
		?callable $clock = null,
		?callable $provisioningLockAcquirer = null,
		?callable $provisioningLockReleaser = null,
		?callable $freshOptionsReader = null,
	)
	{
		$this->optionSuffix = $optionSuffix ?? $this->resolveOptionSuffix();
		$this->optionsReader = $optionsReader !== null
			? \Closure::fromCallable($optionsReader)
			: $this->readOptions(...)
		;
		$this->optionWriter = $optionWriter !== null
			? \Closure::fromCallable($optionWriter)
			: static fn(string $name, string $value) => Option::set(self::MODULE_ID, $name, $value)
		;
		$this->optionDeleter = $optionDeleter !== null
			? \Closure::fromCallable($optionDeleter)
			: static fn(string $name) => Option::delete(self::MODULE_ID, ['name' => $name])
		;
		$this->saltRequester = $saltRequester !== null
			? \Closure::fromCallable($saltRequester)
			: $this->requestSalt(...)
		;
		$this->clock = $clock !== null
			? \Closure::fromCallable($clock)
			: static fn(): int => time()
		;
		$this->provisioningLockAcquirer = $provisioningLockAcquirer !== null
			? \Closure::fromCallable($provisioningLockAcquirer)
			: $this->acquireProvisioningLock(...)
		;
		$this->provisioningLockReleaser = $provisioningLockReleaser !== null
			? \Closure::fromCallable($provisioningLockReleaser)
			: $this->releaseProvisioningLock(...)
		;
		$this->freshOptionsReader = $freshOptionsReader !== null
			? \Closure::fromCallable($freshOptionsReader)
			: ($optionsReader !== null ? $this->optionsReader : $this->readOptionsFromDatabase(...))
		;
	}

	/**
	 * @return array{portalId: string, registeredDomain: string, signingKey: string}|null
	 */
	public function getSigningContext(): ?array
	{
		$options = ($this->optionsReader)();
		$portalId = $this->readString($options, self::OPTION_PORTAL_ID);
		$rawSecret = $this->readString($options, self::OPTION_RAW_SECRET, false);
		$registeredDomain = $this->readString($options, self::OPTION_DOMAIN);
		$salt = $this->readString($options, self::OPTION_SECRET_SALT, false);

		if ($portalId === '' || $rawSecret === '' || $registeredDomain === '')
		{
			return null;
		}

		if ($salt === '')
		{
			$retryAfter = (int)$this->readString(
				$options,
				self::OPTION_PROVISIONING_RETRY_AFTER,
			);
			if ($retryAfter > ($this->clock)())
			{
				return null;
			}

			$lockPortalId = $portalId;
			if (!(($this->provisioningLockAcquirer)($lockPortalId)))
			{
				return null;
			}

			try
			{
				$options = ($this->freshOptionsReader)();
				$portalId = $this->readString($options, self::OPTION_PORTAL_ID);
				$rawSecret = $this->readString($options, self::OPTION_RAW_SECRET, false);
				$registeredDomain = $this->readString($options, self::OPTION_DOMAIN);
				$salt = $this->readString($options, self::OPTION_SECRET_SALT, false);
				if (
					$portalId !== $lockPortalId
					|| $rawSecret === ''
					|| $registeredDomain === ''
				)
				{
					return null;
				}

				if ($salt === '')
				{
					$retryAfter = (int)$this->readString(
						$options,
						self::OPTION_PROVISIONING_RETRY_AFTER,
					);
					if ($retryAfter > ($this->clock)())
					{
						return null;
					}

					try
					{
						$response = ($this->saltRequester)($portalId, $rawSecret);
					}
					catch (\Throwable)
					{
						$this->postponeProvisioning();

						return null;
					}

					if (
						!is_array($response)
						|| ($response['signingVersion'] ?? null) !== self::SIGNING_VERSION
						|| !is_string($response['salt'] ?? null)
						|| !$this->isValidSalt($response['salt'])
					)
					{
						$this->postponeProvisioning();

						return null;
					}

					$salt = $response['salt'];
					$this->writeOption(self::OPTION_SECRET_SALT, $salt);
					$this->deleteOption(self::OPTION_PROVISIONING_RETRY_AFTER);
				}
				elseif (!$this->isValidSalt($salt))
				{
					return null;
				}
			}
			finally
			{
				($this->provisioningLockReleaser)($lockPortalId);
			}
		}
		elseif (!$this->isValidSalt($salt))
		{
			return null;
		}

		return [
			'portalId' => $portalId,
			'registeredDomain' => $registeredDomain,
			'signingKey' => $salt . md5($salt . $rawSecret),
		];
	}

	/**
	 * @param array<string, mixed> $registration
	 */
	public function saveRegistration(string $domain, array $registration): bool
	{
		$portalId = is_string($registration['client_id'] ?? null)
			? trim($registration['client_id'])
			: ''
		;
		$rawSecret = is_string($registration['client_secret'] ?? null)
			? $registration['client_secret']
			: ''
		;
		$domain = trim($domain);
		if ($portalId === '' || $rawSecret === '' || $domain === '')
		{
			return false;
		}

		$this->writeOption(self::OPTION_DOMAIN, $domain);
		$this->writeOption(self::OPTION_PORTAL_ID, $portalId);
		$this->writeOption(self::OPTION_RAW_SECRET, $rawSecret);

		$salt = $registration['client_secret_salt'] ?? null;
		if (is_string($salt) && $this->isValidSalt($salt))
		{
			$this->writeOption(self::OPTION_SECRET_SALT, $salt);
		}
		else
		{
			$this->deleteOption(self::OPTION_SECRET_SALT);
		}
		$this->deleteOption(self::OPTION_PROVISIONING_RETRY_AFTER);

		return true;
	}

	/**
	 * @return array<string, string>
	 */
	private function readOptions(): array
	{
		return [
			self::OPTION_PORTAL_ID => Option::get(
				self::MODULE_ID,
				$this->getOptionName(self::OPTION_PORTAL_ID),
				'',
			),
			self::OPTION_RAW_SECRET => Option::get(
				self::MODULE_ID,
				$this->getOptionName(self::OPTION_RAW_SECRET),
				'',
			),
			self::OPTION_DOMAIN => Option::get(
				self::MODULE_ID,
				$this->getOptionName(self::OPTION_DOMAIN),
				'',
			),
			self::OPTION_SECRET_SALT => Option::get(
				self::MODULE_ID,
				$this->getOptionName(self::OPTION_SECRET_SALT),
				'',
			),
			self::OPTION_PROVISIONING_RETRY_AFTER => Option::get(
				self::MODULE_ID,
				$this->getOptionName(self::OPTION_PROVISIONING_RETRY_AFTER),
				'',
			),
		];
	}

	/**
	 * Reads current option values without the process-local Option cache.
	 *
	 * @return array<string, string>
	 */
	private function readOptionsFromDatabase(): array
	{
		$optionNames = [
			self::OPTION_PORTAL_ID,
			self::OPTION_RAW_SECRET,
			self::OPTION_DOMAIN,
			self::OPTION_SECRET_SALT,
			self::OPTION_PROVISIONING_RETRY_AFTER,
		];
		$effectiveToBase = [];
		foreach ($optionNames as $optionName)
		{
			$effectiveToBase[mb_strtolower($this->getOptionName($optionName))] = $optionName;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$quotedNames = array_map(
			static fn(string $name): string => "'" . $sqlHelper->forSql($name) . "'",
			array_keys($effectiveToBase),
		);
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = $connection->query(
				"SELECT NAME, VALUE
				FROM b_option
				WHERE MODULE_ID = '" . self::MODULE_ID . "'
					AND NAME IN (" . implode(', ', $quotedNames) . ')',
			);

			$options = [];
			while ($row = $rows->fetch())
			{
				$baseName = $effectiveToBase[mb_strtolower((string)$row['NAME'])] ?? null;
				if ($baseName !== null)
				{
					$options[$baseName] = (string)$row['VALUE'];
				}
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return $options;
	}

	/**
	 * @return array{salt: string, signingVersion: string}|null
	 */
	private function requestSalt(string $portalId, string $rawSecret): ?array
	{
		if (!class_exists(\CSocServBitrix24Net::class))
		{
			return null;
		}

		$networkUrl = rtrim((string)\CSocServBitrix24Net::NETWORK_URL, '/');
		$parts = parse_url($networkUrl);
		if (
			!is_array($parts)
			|| strtolower((string)($parts['scheme'] ?? '')) !== 'https'
			|| !is_string($parts['host'] ?? null)
			|| $parts['host'] === ''
		)
		{
			return null;
		}

		$client = new HttpClient([
			'redirect' => false,
			'socketTimeout' => 5,
			'streamTimeout' => 5,
		]);
		$client->setHeader('Authorization', 'Basic ' . base64_encode($portalId . ':' . $rawSecret));
		$response = $client->post($networkUrl . self::PROVISIONING_PATH, '');
		if ($client->getStatus() !== 200 || !is_string($response) || $response === '')
		{
			return null;
		}

		try
		{
			$data = Json::decode($response);
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_array($data) ? $data : null;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	private function readString(array $options, string $name, bool $trim = true): string
	{
		if (!is_string($options[$name] ?? null))
		{
			return '';
		}

		return $trim ? trim($options[$name]) : $options[$name];
	}

	private function isValidSalt(string $salt): bool
	{
		return preg_match('/^[A-Za-z0-9]{8}$/D', $salt) === 1;
	}

	private function postponeProvisioning(): void
	{
		$this->writeOption(
			self::OPTION_PROVISIONING_RETRY_AFTER,
			(string)(($this->clock)() + self::PROVISIONING_RETRY_DELAY),
		);
	}

	private function writeOption(string $name, string $value): void
	{
		($this->optionWriter)($this->getOptionName($name), $value);
	}

	private function deleteOption(string $name): void
	{
		($this->optionDeleter)($this->getOptionName($name));
	}

	private function getOptionName(string $name): string
	{
		return $name . $this->optionSuffix;
	}

	private function resolveOptionSuffix(): string
	{
		if (!class_exists(\CSocServAuth::class))
		{
			return '';
		}

		return (string)\CSocServAuth::OptionsSuffix();
	}

	private function acquireProvisioningLock(string $portalId): bool
	{
		return Application::getConnection()->lock($this->getProvisioningLockName($portalId));
	}

	private function releaseProvisioningLock(string $portalId): void
	{
		Application::getConnection()->unlock($this->getProvisioningLockName($portalId));
	}

	private function getProvisioningLockName(string $portalId): string
	{
		return 'socialservices_network_signing_salt_' . md5($this->optionSuffix . "\0" . $portalId);
	}
}
