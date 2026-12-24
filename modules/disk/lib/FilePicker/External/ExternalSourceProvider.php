<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

use Bitrix\Disk\Config\Feature\DiskPickerCloudSourcesFlag;
use Bitrix\Disk\Document\Contract\CloudImportInterface;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Integration\Bitrix24Manager;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class ExternalSourceProvider
{
	private const LOGO_PATH = '/bitrix/js/disk/disk-picker/internal/images/';

	private const LOGOS = [
		'dropbox' => 'dropbox.svg',
		'gdrive' => 'google-drive.svg',
		'onedrive' => 'onedrive.svg',
		'office365' => 'office365.svg',
		'yandexdisk' => 'yandex-disk.svg',
		'box' => 'box.svg',
	];

	private readonly SocialservicesConnectionGateway $gateway;

	public function __construct(
		private readonly int $userId,
		private readonly ?\Closure $isImportFeatureEnabled = null,
	)
	{
		$this->gateway = new SocialservicesConnectionGateway($userId);
	}

	public static function isEnabled(int $userId): bool
	{
		return Feature::isEnabled(DiskPickerCloudSourcesFlag::class, new Context($userId));
	}

	public function isServiceAvailable(string $serviceId): bool
	{
		foreach (array_keys($this->getHandlers()) as $provider)
		{
			if ($this->gateway->getServiceId($provider) === $serviceId)
			{
				return $this->gateway->isConfigured($serviceId);
			}
		}

		return false;
	}

	public function listSources(): Result
	{
		if (!self::isEnabled($this->userId))
		{
			return self::error('feature_disabled');
		}

		try
		{
			$handlers = $this->getHandlers();
			$serviceIds = array_map($this->gateway->getServiceId(...), array_keys($handlers));
			$connections = $this->gateway->findConnections($serviceIds);
			$sources = [];
			foreach ($handlers as $provider => $handler)
			{
				$serviceId = $this->gateway->getServiceId($provider);
				$connection = null;
				try
				{
					$issue = $this->gateway->isConfigured($serviceId) ? null : 'provider_not_configured';
					$found = $connections[$serviceId];
					if ($found['ambiguous'])
					{
						throw new ConnectionException('CONNECTION_AMBIGUOUS');
					}
					$connection = $found['connection'];
				}
				catch (ConnectionException $exception)
				{
					$issue = $exception->getMessage() === 'CONNECTION_AMBIGUOUS'
						? 'ambiguous_connection'
						: 'provider_unavailable'
					;
				}
				catch (\Throwable)
				{
					$issue = 'provider_unavailable';
				}

				$sources[] = [
					'provider' => $provider,
					'connectionId' => $connection['connectionId'] ?? null,
					'accountLabel' => $connection['accountLabel'] ?? null,
					'title' => (string)$handler::getStorageName(),
					'logoUrl' => isset(self::LOGOS[$provider]) ? self::LOGO_PATH . self::LOGOS[$provider] : null,
					'connected' => $connection !== null,
					'capabilities' => [
						'connect' => $issue === null,
						'disconnect' => $connection['canDisconnect'] ?? false,
						'read' => $issue === null && $connection !== null,
					],
					'issue' => $issue,
				];
			}

			return (new Result())->setData(['sources' => $sources]);
		}
		catch (\Throwable)
		{
			return self::error('external_discovery_failed');
		}
	}

	public function getAuthorizationUrl(string $provider): Result
	{
		try
		{
			if (($handler = $this->getHandlers()[$provider] ?? null) === null)
			{
				return self::error('provider_not_configured');
			}

			return (new Result())->setData([
				'provider' => $provider,
				'authorizationUrl' => $this->gateway->buildAuthorizationUrl($provider, $handler),
			]);
		}
		catch (ConnectionException $exception)
		{
			return self::error(match ($exception->getMessage())
			{
				'PROVIDER_NOT_CONFIGURED', 'INVALID_PROVIDER' => 'provider_not_configured',
				'CONNECTION_EXISTS' => 'already_connected',
				'CONNECTION_AMBIGUOUS' => 'ambiguous_connection',
				default => 'oauth_initialization_failed',
			});
		}
		catch (\Throwable)
		{
			return self::error('oauth_initialization_failed');
		}
	}

	public function runForConnectedHandler(
		string $provider,
		string $connectionId,
		callable $operation,
		bool $lockForWrite = false,
	): Result
	{
		$handler = $this->getHandlers()[$provider] ?? null;
		$serviceId = $this->gateway->getServiceId($provider);
		if ($handler === null || $serviceId === null || !$this->gateway->isConfigured($serviceId))
		{
			return self::error('connection_not_found');
		}

		try
		{
			return $this->gateway->runForConnection($serviceId, $connectionId, $handler, $operation, $lockForWrite);
		}
		catch (ConnectionException $exception)
		{
			return self::error(match ($exception->getMessage())
			{
				'CONNECTION_NOT_FOUND' => 'connection_not_found',
				'OPERATION_IN_PROGRESS' => 'operation_in_progress',
				default => 'connection_mismatch',
			});
		}
	}

	public function getGateway(): SocialservicesConnectionGateway
	{
		return $this->gateway;
	}

	public static function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}

	/** @return array<string, DocumentHandler&CloudImportInterface> */
	private function getHandlers(): array
	{
		$enabled = $this->isImportFeatureEnabled
			?? static fn (): bool => (bool)Bitrix24Manager::isFeatureEnabled('disk_import_cloud_files')
		;
		if (!$enabled() || !$this->gateway->isAvailable())
		{
			return [];
		}

		$handlers = [];
		foreach (Driver::getInstance()->getDocumentHandlersManager()->getHandlersForImport() as $code => $handler)
		{
			if (is_string($code)
				&& $handler instanceof CloudImportInterface
				&& (int)$handler->getUserId() === $this->userId
				&& $this->gateway->getServiceId($code) !== null
			)
			{
				$handlers[$code] = $handler;
			}
		}

		return $handlers;
	}
}
