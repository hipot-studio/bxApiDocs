<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Socialservices\UserTable;

final class SocialservicesConnectionGateway
{
	private const PROVIDERS = [
		'dropbox' => 'Dropbox',
		'gdrive' => 'GoogleOAuth',
		'onedrive' => 'LiveIDOAuth',
		'office365' => 'Office365',
		'yandexdisk' => 'YandexOAuth',
		'box' => 'Box',
	];
	private const TOKEN_FIELDS = ['ID', 'XML_ID', 'OATOKEN', 'OATOKEN_EXPIRES', 'REFRESH_TOKEN'];

	public function __construct(private readonly int $userId)
	{
	}

	public function getServiceId(string $provider): ?string
	{
		return self::PROVIDERS[$provider] ?? null;
	}

	public function isAvailable(): bool
	{
		return Loader::includeModule('socialservices');
	}

	public function isConfigured(string $serviceId): bool
	{
		return (new \CSocServAuthManager())->isActiveAuthService($serviceId);
	}

	public function findConnection(string $serviceId): ?array
	{
		$row = $this->findAssociation($serviceId, ['ID', 'NAME', 'LAST_NAME', 'LOGIN', 'CAN_DELETE']);
		if ($row === null)
		{
			return null;
		}

		$label = trim($row['NAME'] . ' ' . $row['LAST_NAME']);
		$label = $label !== '' ? $label : trim((string)$row['LOGIN']);

		return [
			'connectionId' => (string)$row['ID'],
			'accountLabel' => $label !== '' ? $label : null,
			'canDisconnect' => $row['CAN_DELETE'] !== UserTable::DISALLOW,
		];
	}

	/** @return array<string, array{connection: ?array, ambiguous: bool}> */
	public function findConnections(array $serviceIds): array
	{
		if ($serviceIds === [])
		{
			return [];
		}

		$connections = array_fill_keys($serviceIds, ['connection' => null, 'ambiguous' => false]);
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = UserTable::query()
				->setSelect(['ID', 'EXTERNAL_AUTH_ID', 'NAME', 'LAST_NAME', 'LOGIN', 'CAN_DELETE'])
				->where('USER_ID', $this->userId)
				->whereIn('EXTERNAL_AUTH_ID', $serviceIds)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$serviceId = $row['EXTERNAL_AUTH_ID'];
				$current = $connections[$serviceId];
				if ($current['connection'] !== null || $current['ambiguous'])
				{
					$connections[$serviceId] = ['connection' => null, 'ambiguous' => true];

					continue;
				}

				$label = trim($row['NAME'] . ' ' . $row['LAST_NAME']);
				$label = $label !== '' ? $label : trim((string)$row['LOGIN']);
				$connections[$serviceId]['connection'] = [
					'connectionId' => (string)$row['ID'],
					'accountLabel' => $label !== '' ? $label : null,
					'canDisconnect' => $row['CAN_DELETE'] !== UserTable::DISALLOW,
				];
			}

			return $connections;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function buildAuthorizationUrl(string $provider, DocumentHandler $handler): string
	{
		$serviceId = self::PROVIDERS[$provider];
		if (!$this->isConfigured($serviceId))
		{
			throw new ConnectionException('PROVIDER_NOT_CONFIGURED');
		}

		return PickerOAuth::start($this->userId, $serviceId, $handler);
	}

	public function findAuthorizationConnection(string $serviceId): ?array
	{
		$row = $this->findAssociation($serviceId, ['ID', 'XML_ID']);

		return $row === null ? null : ['ID' => (string)$row['ID'], 'XML_ID' => (string)$row['XML_ID']];
	}

	public function runForConnection(
		string $serviceId,
		string $connectionId,
		DocumentHandler $handler,
		callable $operation,
		bool $lockForWrite = false,
	): mixed
	{
		if ($lockForWrite)
		{
			return $this->runForLockedConnection(
				$serviceId,
				$connectionId,
				fn () => $operation($handler, fn (): bool => $this->authorize($serviceId, $connectionId, $handler)),
			);
		}

		$this->requireAssociation($serviceId, $connectionId, ['ID']);

		return $operation($handler, fn (): bool => $this->authorize($serviceId, $connectionId, $handler));
	}

	/** @internal The operation must finish without network or file storage requests. */
	public function runForLockedConnection(string $serviceId, string $connectionId, callable $operation): mixed
	{
		if (UserTable::getEntity()->getConnection()->isTransactionActive())
		{
			$this->lockAssociation($serviceId, $connectionId, ['ID']);

			return $operation();
		}

		return $this->withLockedAssociation($serviceId, $connectionId, ['ID'], static fn () => $operation());
	}

	private function authorize(string $serviceId, string $connectionId, DocumentHandler $handler): bool
	{
		$handler->getErrorContainer()->clear();
		$row = $this->requireAssociation($serviceId, $connectionId, self::TOKEN_FIELDS);
		if (!self::hasValidToken($row) && !empty($row['REFRESH_TOKEN']))
		{
			$token = $this->refreshToken($serviceId, $connectionId, $handler, $row);
		}
		else
		{
			$token = self::hasValidToken($row) ? $row['OATOKEN'] : null;
		}

		$handler->setPickerAccessToken($token);

		return $handler->hasAccessToken();
	}

	private static function hasValidToken(array $row): bool
	{
		return !empty($row['OATOKEN']) && (!(int)$row['OATOKEN_EXPIRES'] || (int)$row['OATOKEN_EXPIRES'] > time());
	}

	private function refreshToken(string $serviceId, string $id, DocumentHandler $handler, array $row): ?string
	{
		$lock = ExternalConnectionLock::acquireRefresh($this->userId, $serviceId);
		try
		{
			$current = $this->requireAssociation($serviceId, $id, self::TOKEN_FIELDS);
			if ($current['XML_ID'] !== $row['XML_ID'])
			{
				throw new ConnectionException('CONNECTION_NOT_FOUND');
			}
			if (self::hasValidToken($current))
			{
				return $current['OATOKEN'];
			}
			if ($lock === null)
			{
				throw new ConnectionException('OPERATION_IN_PROGRESS');
			}
			if (empty($current['REFRESH_TOKEN']))
			{
				return null;
			}

			try
			{
				$fields = $handler->refreshPickerAccessToken($current['REFRESH_TOKEN']);
			}
			catch (\Throwable)
			{
				return null;
			}
			if ($fields === null)
			{
				return null;
			}

			return $this->withLockedAssociation(
				$serviceId,
				$id,
				self::TOKEN_FIELDS,
				static function (array $latest) use ($current, $fields): ?string {
					if ($latest['XML_ID'] !== $current['XML_ID'])
					{
						throw new ConnectionException('CONNECTION_NOT_FOUND');
					}
					if (self::hasValidToken($latest))
					{
						return $latest['OATOKEN'];
					}

					return $latest === $current && UserTable::update($latest['ID'], $fields)->isSuccess()
						? $fields['OATOKEN']
						: null
					;
				},
			);
		}
		finally
		{
			$lock?->release();
		}
	}

	public function disconnect(string $serviceId, string $connectionId): array
	{
		try
		{
			$this->withLockedAssociation($serviceId, $connectionId, ['ID', 'CAN_DELETE'], static function (array $row) {
				if ($row['CAN_DELETE'] === UserTable::DISALLOW)
				{
					throw new ConnectionException('DISCONNECT_FORBIDDEN');
				}
				if (!UserTable::delete($row['ID'])->isSuccess())
				{
					throw new ConnectionException('DELETE_FAILED');
				}
			});
		}
		catch (ConnectionException $exception)
		{
			return ['success' => false, 'errorCode' => $exception->getMessage()];
		}

		(new \CPHPCache())->Clean('socserv_ar_user', '/bx/socserv_ar_user');

		return ['success' => true, 'errorCode' => null];
	}

	private function findAssociation(string $serviceId, array $select): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = UserTable::getList([
				'filter' => ['=USER_ID' => $this->userId, '=EXTERNAL_AUTH_ID' => $serviceId],
				'select' => $select,
				'limit' => 2,
			]);
			$row = $rows->fetch();
			if ($rows->fetch() !== false)
			{
				throw new ConnectionException('CONNECTION_AMBIGUOUS');
			}

			return $row ?: null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function requireAssociation(string $serviceId, string $connectionId, array $select): array
	{
		$row = $this->findAssociation($serviceId, $select);
		if ($row === null || (string)$row['ID'] !== $connectionId)
		{
			throw new ConnectionException('CONNECTION_NOT_FOUND');
		}

		return $row;
	}

	private function withLockedAssociation(
		string $serviceId,
		string $connectionId,
		array $fields,
		callable $operation,
	): mixed
	{
		$connection = UserTable::getEntity()->getConnection();
		$connection->startTransaction();
		try
		{
			$result = $operation($this->lockAssociation($serviceId, $connectionId, $fields));
			$connection->commitTransaction();

			return $result;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
	}

	private function lockAssociation(string $serviceId, string $connectionId, array $fields): array
	{
		if (!preg_match('/\A[1-9][0-9]*\z/', $connectionId))
		{
			throw new ConnectionException('INVALID_CONNECTION_ID');
		}

		$select = UserTable::query()->setSelect(['ID'])
			->where('ID', $connectionId)
			->where('USER_ID', $this->userId)
			->where('EXTERNAL_AUTH_ID', $serviceId);
		// Keep the row locked until the owning transaction commits the write.
		$connection = UserTable::getEntity()->getConnection();
		if (!$connection->query($select->getQuery() . ' FOR UPDATE')->fetch())
		{
			throw new ConnectionException('CONNECTION_NOT_FOUND');
		}

		return $this->requireAssociation($serviceId, $connectionId, $fields);
	}
}
