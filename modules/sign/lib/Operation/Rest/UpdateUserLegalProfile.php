<?php

namespace Bitrix\Sign\Operation\Rest;

use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\UserTable;
use Bitrix\Sign\Config\LegalInfo;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item\B2e\LegalInfo\LegalValueCheckResult;
use Bitrix\Sign\Service\B2e\LegalInfo\CollabGuestChecker;
use Bitrix\Sign\Service\B2e\LegalInfo\LegalFieldCatalog;
use Bitrix\Sign\Service\B2e\LegalInfo\LegacyUserFieldAdapter;
use Bitrix\Sign\Service\B2e\LegalInfo\LegalValueValidator;
use Bitrix\Sign\Service\Providers\AddressFieldValue;
use Bitrix\Sign\Type\B2e\LegalInfo\UpdateErrorCode;
use Bitrix\Sign\Type\B2e\LegalInfo\ValueFormat;

/**
 * Writes the passed legal fields of one user at once: either every value is written or none is.
 *
 * Neither the result nor an error carries a value: the answer names the fields and the reasons only.
 * The write starts on a connection with no open transaction and leaves it that way whatever happens,
 * the level the core opens inside the write included.
 */
class UpdateUserLegalProfile implements Contract\Operation
{
	private const MAX_ROLLBACKS = 3;

	public function __construct(
		private readonly int $userId,
		private readonly array $values,
		private readonly LegalFieldCatalog $catalog,
		private readonly LegalValueValidator $validator,
		private readonly CollabGuestChecker $collabGuestChecker,
		private readonly LegacyUserFieldAdapter $userFields,
	)
	{
	}

	public function launch(): Main\Result
	{
		try
		{
			return $this->update();
		}
		catch (\Throwable $exception)
		{
			return (new Main\Result())->addError($this->createError(
				UpdateErrorCode::INTERNAL_ERROR,
				[
					'exceptionClass' => $exception::class,
					'exceptionCode' => $exception->getCode(),
				],
			));
		}
		finally
		{
			$this->userFields->resetException();
		}
	}

	/**
	 * The only write of the operation; the method is a seam for the tests of the transaction.
	 *
	 * @param array<string, mixed> $storageValues
	 */
	protected function writeUserFields(array $storageValues): bool
	{
		return $this->userFields->update($this->userId, $storageValues);
	}

	private function update(): Main\Result
	{
		$connection = Application::getConnection();
		if ($this->readTransactionLevel($connection) !== 0)
		{
			// A transaction of a caller is not ours to commit or to roll back.
			throw new \LogicException('The legal data is written outside of any transaction only');
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$helper = $connection->getSqlHelper();
			$table = $helper->quote(UserTable::getTableName());
			$idColumn = $helper->quote('ID');
			$lockSql = "SELECT {$idColumn} FROM {$table} WHERE {$idColumn} = {$this->userId} FOR UPDATE";
			$connection->startTransaction();
			try
			{
				// The first SELECT must be the lock: an earlier read could retain a pre-wait snapshot.
				$lockedUser = $connection->query($lockSql)->fetch();
				$result = $lockedUser
					? $this->updateLockedTarget()
					: (new Main\Result())->addError($this->createError(UpdateErrorCode::USER_NOT_FOUND));
				if ($result->isSuccess())
				{
					$connection->commitTransaction();
				}
				else
				{
					$this->rollbackToZeroLevel($connection);
				}

				return $result;
			}
			catch (\Throwable $exception)
			{
				$this->rollbackToZeroLevel($connection);

				throw $exception;
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function updateLockedTarget(): Main\Result
	{
		$targetError = $this->checkTarget();
		if ($targetError !== null)
		{
			return (new Main\Result())->addError($targetError);
		}

		$checkResult = $this->validator->check($this->values, $this->catalog);
		if (!$checkResult->isValid())
		{
			return $this->refuseFields($checkResult);
		}

		$storageValues = $this->buildStorageValues($checkResult->normalized, $this->catalog);
		$coreCheckResult = $this->checkByCore($storageValues);
		if (!$coreCheckResult->isValid())
		{
			return $this->refuseFields($coreCheckResult);
		}

		if (!$this->writeUserFields($storageValues))
		{
			throw new \RuntimeException('The core refused to write the user fields');
		}

		return (new Main\Result())->setData(['updated' => array_keys($storageValues)]);
	}

	private function checkTarget(): ?Main\Error
	{
		$user = $this->userId > 0
			? UserTable::query()
				->setSelect(['ID', 'ACTIVE', 'IS_REAL_USER'])
				->setCacheTtl(0)
				->where('ID', $this->userId)
				->fetch()
			: null
		;

		if (!$user)
		{
			return $this->createError(UpdateErrorCode::USER_NOT_FOUND);
		}

		if ($user['ACTIVE'] !== 'Y')
		{
			return $this->createError(UpdateErrorCode::USER_INACTIVE);
		}

		if ($user['IS_REAL_USER'] !== 'Y' || $this->collabGuestChecker->isGuest($this->userId))
		{
			return $this->createError(UpdateErrorCode::USER_NOT_SUPPORTED);
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $normalized
	 *
	 * @return array<string, mixed>
	 */
	private function buildStorageValues(array $normalized, LegalFieldCatalog $catalog): array
	{
		$storageValues = [];
		foreach ($normalized as $fieldCode => $value)
		{
			$fieldCode = (string)$fieldCode;
			if ($catalog->getByCode($fieldCode)?->format === ValueFormat::ADDRESS)
			{
				$value = AddressFieldValue::build(
					AddressFieldValue::convertKeysToLocationFormat($value),
					AddressFieldValue::getCurrentAddressId(LegalInfo::USER_FIELD_ENTITY_ID, $fieldCode, $this->userId),
				);
			}

			$storageValues[$fieldCode] = $value;
		}

		return $storageValues;
	}

	/**
	 * The restrictions a field carries in its own settings (length, pattern) are checked by the core.
	 * Its messages quote the field and the setting, so only the codes of the fields are taken.
	 *
	 * @param array<string, mixed> $storageValues
	 */
	private function checkByCore(array $storageValues): LegalValueCheckResult
	{
		return $this->userFields->check($this->userId, $storageValues);
	}

	/**
	 * The core opens a level of its own and leaves it open when its query fails, so one rollback is
	 * made per open level. A rollback of a nested level throws after it is done.
	 */
	private function rollbackToZeroLevel(Connection $connection): void
	{
		for ($attempt = 0; $attempt < self::MAX_ROLLBACKS; $attempt++)
		{
			try
			{
				if ($this->readTransactionLevel($connection) <= 0)
				{
					return;
				}

				$connection->rollbackTransaction();
			}
			catch (\Throwable)
			{
			}
		}
	}

	/**
	 * The connection keeps its level in a protected property and has no public way to tell it.
	 */
	private function readTransactionLevel(Connection $connection): int
	{
		$level = (new \ReflectionProperty($connection, 'transactionLevel'))->getValue($connection);
		if (!is_int($level))
		{
			throw new \LogicException('The transaction level of the connection is unknown');
		}

		return $level;
	}

	private function refuseFields(LegalValueCheckResult $checkResult): Main\Result
	{
		return (new Main\Result())->addError($this->createError(
			UpdateErrorCode::FIELDS_INVALID,
			['fields' => $checkResult->toErrorList()],
		));
	}

	private function createError(UpdateErrorCode $code, ?array $customData = null): Main\Error
	{
		$message = match ($code)
		{
			UpdateErrorCode::USER_NOT_FOUND => 'The user is not found',
			UpdateErrorCode::USER_INACTIVE => 'The user is deactivated',
			UpdateErrorCode::USER_NOT_SUPPORTED => 'The user can not have legal data',
			UpdateErrorCode::FIELDS_INVALID => 'The values of the legal fields are invalid',
			UpdateErrorCode::INTERNAL_ERROR => 'The legal data is not written because of an internal error',
		};

		return new Main\Error($message, $code->value, $customData);
	}
}
