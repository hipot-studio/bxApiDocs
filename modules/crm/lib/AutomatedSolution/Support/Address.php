<?php

namespace Bitrix\Crm\AutomatedSolution\Support;

use Bitrix\Crm\Integration\Intranet\CustomSectionProvider;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Intranet\CustomSection\CodeValidator;
use Bitrix\Intranet\CustomSection\Entity\CustomSectionPageTable;
use Bitrix\Intranet\CustomSection\Entity\CustomSectionTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Manually set addresses of the workplaces (intranet section CODE) and of the type pages (intranet page CODE).
 *
 * All operations that write addresses share one named DB lock. Its owner takes the lock before any write,
 * holds it until the end of the operation and never takes another one: MySQL 5.6 keeps one lock per session.
 * Inner actions run under the held lock without a new acquire.
 *
 * @internal Not covered by backwards compatibility
 */
final class Address
{
	public const FIELD_CODE = 'CODE';
	public const FIELD_PAGE_CODE = 'CUSTOM_SECTION_PAGE_CODE';

	public const ERROR_CODE_INVALID = 'INVALID_ADDRESS';
	public const ERROR_CODE_ALREADY_EXISTS = 'ADDRESS_ALREADY_EXISTS';
	public const ERROR_CODE_BUSY = 'ADDRESS_BUSY';

	public const LOCK_TIMEOUT = 3;

	private const SECTIONS_LOCK_NAME = 'crm_automated_solution_address';
	private const SECTION_CODE_UNIQUE_INDEX = 'ux_intranet_custom_section_table';

	private static ?string $heldLockName = null;
	/** @var callable[] */
	private static array $afterRelease = [];

	public function __construct(
		private readonly ?Connection $connection = null,
	)
	{
	}

	public static function isEditingSupported(): bool
	{
		return Loader::includeModule('intranet') && class_exists(CodeValidator::class);
	}

	public static function isProvided(array $fields, string $field): bool
	{
		return array_key_exists($field, $fields);
	}

	public static function getSectionsLockName(): string
	{
		return self::SECTIONS_LOCK_NAME;
	}

	public static function getPagesLockName(int $intranetCustomSectionId): string
	{
		return self::SECTIONS_LOCK_NAME;
	}

	public static function validateSection(mixed $code, ?int $excludeIntranetCustomSectionId = null): Result
	{
		if (!self::isEditingSupported())
		{
			return self::createNotSupportedResult(self::FIELD_CODE);
		}

		$result = (new CodeValidator())->validateSection(self::toString($code), $excludeIntranetCustomSectionId);

		return self::bindErrorsToField($result, self::FIELD_CODE);
	}

	public static function validatePage(
		mixed $code,
		int $intranetCustomSectionId,
		?int $excludeIntranetPageId = null,
	): Result
	{
		if (!self::isEditingSupported())
		{
			return self::createNotSupportedResult(self::FIELD_PAGE_CODE);
		}

		$result = (new CodeValidator())->validatePage(
			self::toString($code),
			$intranetCustomSectionId,
			$excludeIntranetPageId,
		);

		return self::bindErrorsToField($result, self::FIELD_PAGE_CODE);
	}

	/**
	 * The page of a section that is created by the same operation: the section has no pages yet, so only the format
	 * and the codes of the system pages are checked.
	 */
	public static function validatePageOfNewSection(mixed $code): Result
	{
		if (!self::isEditingSupported())
		{
			return self::createNotSupportedResult(self::FIELD_PAGE_CODE);
		}

		$code = self::toString($code);

		// there is no section with id 0, so the validator stops at the format or at the section lookup
		$formatResult = (new CodeValidator())->validatePage($code, 0);
		foreach ($formatResult->getErrors() as $error)
		{
			if ($error->getCode() === self::ERROR_CODE_INVALID)
			{
				return self::bindErrorsToField((new Result())->addError($error), self::FIELD_PAGE_CODE);
			}
		}

		$result = new Result();
		if (in_array($code, array_keys(CustomSectionProvider::getSystemPageProviders()), true))
		{
			$result->addError(self::createError(
				Loc::getMessage('CRM_AUTOMATED_SOLUTION_ADDRESS_PAGE_ALREADY_EXISTS'),
				self::ERROR_CODE_ALREADY_EXISTS,
				self::FIELD_PAGE_CODE,
			));
		}

		return $result;
	}

	public static function createPageWithoutSectionResult(): Result
	{
		return (new Result())->addError(self::createError(
			Loc::getMessage('CRM_AUTOMATED_SOLUTION_ADDRESS_PAGE_WITHOUT_SECTION'),
			self::ERROR_CODE_INVALID,
			self::FIELD_PAGE_CODE,
		));
	}

	public static function isAddressError(Error $error): bool
	{
		return in_array(
			$error->getCode(),
			[self::ERROR_CODE_INVALID, self::ERROR_CODE_ALREADY_EXISTS, self::ERROR_CODE_BUSY],
			true,
		);
	}

	public static function hasAddressErrors(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if (self::isAddressError($error))
			{
				return true;
			}
		}

		return false;
	}

	public static function isLocked(): bool
	{
		return self::$heldLockName !== null;
	}

	/**
	 * The callback runs right after the owner releases the lock, or at once if no lock is held.
	 * It is meant for the steps that take named locks of their own.
	 *
	 * @param callable(): Result $callback
	 */
	public static function runAfterRelease(callable $callback): ?Result
	{
		if (!self::isLocked())
		{
			return $callback();
		}

		self::$afterRelease[] = $callback;

		return null;
	}

	/**
	 * Takes the lock as the owner of the operation. Fails with ADDRESS_BUSY after the timeout, before any write.
	 *
	 * @throws InvalidOperationException if a lock is already held
	 */
	public function acquire(string $lockName, string $field): Result
	{
		if (self::isLocked())
		{
			throw new InvalidOperationException(
				'Address lock "' . self::$heldLockName . '" is already held, a nested lock is not allowed',
			);
		}

		if (!$this->getConnection()->lock($lockName, self::LOCK_TIMEOUT))
		{
			return (new Result())->addError(self::createError(
				Loc::getMessage('CRM_AUTOMATED_SOLUTION_ADDRESS_BUSY'),
				self::ERROR_CODE_BUSY,
				$field,
			));
		}

		self::$heldLockName = $lockName;

		return new Result();
	}

	/**
	 * Releases the lock of the owner and runs the steps postponed until the release.
	 */
	public function release(): Result
	{
		$result = new Result();
		if (!self::isLocked())
		{
			return $result;
		}

		$lockName = self::$heldLockName;
		self::$heldLockName = null;
		$this->getConnection()->unlock($lockName);

		$postponed = self::$afterRelease;
		self::$afterRelease = [];
		foreach ($postponed as $callback)
		{
			$result->addErrors($callback()->getErrors());
		}

		$result->setData(['hasPostponedSteps' => !empty($postponed)]);

		return $result;
	}

	/**
	 * Runs the related writes in a transaction under the lock: takes the lock as the owner if none is held,
	 * otherwise joins the held one. The transaction is rolled back if the operation fails.
	 *
	 * @param callable(): Result $operation
	 */
	public function run(string $lockName, string $field, callable $operation): Result
	{
		if (self::isLocked())
		{
			return $this->runInTransaction($operation);
		}

		$acquireResult = $this->acquire($lockName, $field);
		if (!$acquireResult->isSuccess())
		{
			return $acquireResult;
		}

		try
		{
			$result = $this->runInTransaction($operation);
		}
		finally
		{
			$releaseResult = $this->release();
		}

		return $result->addErrors($releaseResult->getErrors());
	}

	/**
	 * @param callable(): Result $operation
	 */
	private function runInTransaction(callable $operation): Result
	{
		$connection = $this->getConnection();
		$connection->startTransaction();

		try
		{
			$result = $operation();
		}
		catch (DuplicateEntryException $exception)
		{
			$this->rollback();

			return (new Result())->addError($this->convertDuplicateEntryException($exception));
		}
		catch (SqlQueryException $exception)
		{
			$this->rollback();
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return (new Result())->addError(new Error(Loc::getMessage('CRM_AUTOMATED_SOLUTION_ADDRESS_SAVE_ERROR')));
		}
		catch (\Throwable $exception)
		{
			$this->rollback();

			throw $exception;
		}

		if ($result->isSuccess())
		{
			$connection->commitTransaction();
			self::cleanCustomSectionCaches();
		}
		else
		{
			$this->rollback();
		}

		return $result;
	}

	// the ORM events of crm types and intranet clean these caches before the commit,
	// a concurrent hit may cache old rows in between
	private static function cleanCustomSectionCaches(): void
	{
		Container::getInstance()->getDynamicTypesMap()->invalidateTypesCollectionCache();

		if (!IntranetManager::isCustomSectionsAvailable())
		{
			return;
		}

		CustomSectionTable::cleanCache();
		CustomSectionPageTable::cleanCache();
		IntranetManager::clearLeftMenuCache();
	}

	private function rollback(): void
	{
		try
		{
			$this->getConnection()->rollbackTransaction();
		}
		catch (TransactionException)
		{
			// MySQL rolls back to a savepoint and reports nested rollback as an exception.
		}
	}

	private function convertDuplicateEntryException(DuplicateEntryException $exception): Error
	{
		// only a confirmed conflict of the section code is reported as a busy address
		if (str_contains((string)$exception->getDatabaseMessage(), self::SECTION_CODE_UNIQUE_INDEX))
		{
			return self::createError(
				Loc::getMessage('CRM_AUTOMATED_SOLUTION_ADDRESS_SECTION_ALREADY_EXISTS'),
				self::ERROR_CODE_ALREADY_EXISTS,
				self::FIELD_CODE,
			);
		}

		Application::getInstance()->getExceptionHandler()->writeToLog($exception);

		return new Error(Loc::getMessage('CRM_AUTOMATED_SOLUTION_ADDRESS_SAVE_ERROR'));
	}

	private function getConnection(): Connection
	{
		return $this->connection ?? Application::getConnection();
	}

	private static function toString(mixed $code): string
	{
		// an explicit null or a non-string value is not a code, the validator rejects an empty string
		return is_string($code) ? $code : '';
	}

	private static function bindErrorsToField(Result $result, string $field): Result
	{
		if ($result->isSuccess())
		{
			return $result;
		}

		$boundResult = new Result();
		foreach ($result->getErrors() as $error)
		{
			$boundResult->addError(self::createError($error->getMessage(), $error->getCode(), $field));
		}

		return $boundResult;
	}

	private static function createNotSupportedResult(string $field): Result
	{
		return (new Result())->addError(self::createError(
			Loc::getMessage('CRM_AUTOMATED_SOLUTION_ADDRESS_NOT_SUPPORTED'),
			self::ERROR_CODE_INVALID,
			$field,
		));
	}

	private static function createError(?string $message, int|string $code, string $field): Error
	{
		return new Error((string)$message, $code, ['field' => $field]);
	}
}
