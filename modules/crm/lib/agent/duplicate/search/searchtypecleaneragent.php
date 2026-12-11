<?php

declare(strict_types=1);

namespace Bitrix\Crm\Agent\Duplicate\Search;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\Command\Duplicate\DeleteSearchTypeDataCommand;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class SearchTypeCleanerAgent
{
	private const MODULE_ID = 'crm';
	private const INTERVAL = 60;
	private const MAX_TYPE_ID = 2147483647;

	public static function getAgentName(int $typeId): string
	{
		self::assertTypeId($typeId);

		return self::class . '::run(' . $typeId . ');';
	}

	public static function isRegistered(int $typeId): bool
	{
		return is_array(\CAgent::GetList([], [
			'=NAME' => self::getAgentName($typeId),
			'=MODULE_ID' => self::MODULE_ID,
			'=ACTIVE' => 'Y',
		])->Fetch());
	}

	public static function register(int $typeId): void
	{
		$name = self::getAgentName($typeId);
		$record = \CAgent::GetList([], ['=NAME' => $name])->Fetch();
		if ($record === false)
		{
			$agentId = \CAgent::AddAgent($name, self::MODULE_ID, 'N', self::INTERVAL, '', 'Y', '', 100, false, false);
			if (!$agentId)
			{
				throw new \RuntimeException('Agent scheduler rejected the duplicate search cleanup retry');
			}

			$record = \CAgent::GetList([], ['=NAME' => $name])->Fetch();
		}

		if (!is_array($record) || $record['MODULE_ID'] !== self::MODULE_ID)
		{
			throw new \RuntimeException('Duplicate search cleanup retry name is already occupied');
		}

		if ($record['ACTIVE'] !== 'Y' && !\CAgent::Update((int)$record['ID'], [
			'ACTIVE' => 'Y',
			'NEXT_EXEC' => \ConvertTimeStamp(time() + \CTimeZone::GetOffset(), 'FULL'),
		]))
		{
			throw new \RuntimeException('Agent scheduler could not activate the duplicate search cleanup retry');
		}

		if (!self::isRegistered($typeId))
		{
			throw new \RuntimeException('Duplicate search cleanup retry was not persisted');
		}
	}

	public static function remove(int $typeId): void
	{
		\CAgent::RemoveAgent(self::getAgentName($typeId), self::MODULE_ID);
		if (self::isRegistered($typeId))
		{
			throw new \RuntimeException('Agent scheduler could not remove the duplicate search cleanup retry');
		}
	}

	public static function run(int $typeId): string
	{
		try
		{
			$result = (new DeleteSearchTypeDataCommand($typeId))->run();
			if ($result->isSuccess())
			{
				return '';
			}

			$message = implode('; ', $result->getErrorMessages());
			self::logFailure($typeId, $message);
		}
		catch (\Throwable $exception)
		{
			self::logFailure($typeId, $exception->getMessage());
		}

		return self::getAgentName($typeId);
	}

	/** @internal Callbacks allow the failure ordering to be tested without patching the global agent scheduler. */
	public static function processTypeDeletion(
		int $typeId,
		?callable $register = null,
		?callable $cleanup = null,
		?callable $remove = null,
	): Result
	{
		$result = new Result();
		$register ??= static fn(int $id): mixed => self::register($id);
		$cleanup ??= static fn(int $id): Result => (new DeleteSearchTypeDataCommand($id))->run();
		$remove ??= static fn(int $id): mixed => self::remove($id);

		try
		{
			$register($typeId);
		}
		catch (\Throwable $exception)
		{
			$result->addError(new Error(
				'Could not register duplicate search cleanup retry agent',
				'DUPLICATE_SEARCH_TYPE_RETRY_REGISTRATION_FAILED',
			));
			self::logFailure($typeId, $exception->getMessage());
		}

		try
		{
			$cleanupResult = $cleanup($typeId);
			if (!$cleanupResult->isSuccess())
			{
				foreach ($cleanupResult->getErrors() as $error)
				{
					$result->addError($error);
				}

				return $result;
			}
		}
		catch (\Throwable $exception)
		{
			$result->addError(new Error($exception->getMessage(), 'DUPLICATE_SEARCH_TYPE_CLEANUP_FAILED'));
			self::logFailure($typeId, $exception->getMessage());

			return $result;
		}

		try
		{
			$remove($typeId);
		}
		catch (\Throwable $exception)
		{
			$result->addError(new Error(
				'Could not remove duplicate search cleanup retry agent',
				'DUPLICATE_SEARCH_TYPE_RETRY_REMOVAL_FAILED',
			));
			self::logFailure($typeId, $exception->getMessage());
		}

		return $result;
	}

	private static function assertTypeId(int $typeId): void
	{
		if (!EntityType::isPossibleSmartProcessTypeId($typeId) || $typeId > self::MAX_TYPE_ID)
		{
			throw new \Bitrix\Main\ArgumentException('Duplicate search cleanup type ID is invalid');
		}
	}

	private static function logFailure(int $typeId, string $message): void
	{
		try
		{
			Container::getInstance()->getLogger('Agent')->error(
				self::class . ': cleanup for type {typeId} failed: {message}',
				['typeId' => $typeId, 'message' => $message],
			);
		}
		catch (\Throwable)
		{
			// Logging must not interrupt cleanup; the returned Result carries the failure to the caller.
		}
	}
}
