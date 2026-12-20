<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Command\Quota;

use Bitrix\Disk\Internal\Localization\CultureNumberFormatter;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\Quota\QuotaBatchAssignment;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\ValidationResult;
use Throwable;

/**
 * Assigns one personal storage quota, in whole gigabytes, to a batch of employees.
 *
 * The batch is no transaction for the administrator: everybody the limit was not assigned to is named
 * in the data of the result with a reason, and only them are to be sent again. The result itself is
 * unsuccessful never - a batch that could be made of the request is answered about employee by
 * employee, and a request no batch can be made of is refused by validation.
 */
class AssignUserQuotasCommand extends AbstractCommand
{
	/** Not a batch of employees: none, too many, or something that is no id. */
	public const ERROR_INVALID_BATCH = 'INVALID_BATCH';

	/** Not a size the column can hold, {@see SetUserQuotaCommand::ERROR_INVALID_QUOTA_SIZE}. */
	public const ERROR_INVALID_QUOTA_SIZE = SetUserQuotaCommand::ERROR_INVALID_QUOTA_SIZE;

	public const FAILURE_EMPLOYEE_UNAVAILABLE = QuotaBatchAssignment::FAILURE_EMPLOYEE_UNAVAILABLE;
	public const FAILURE_REPLACE_NOT_CONFIRMED = QuotaBatchAssignment::FAILURE_REPLACE_NOT_CONFIRMED;
	public const FAILURE_BELOW_USAGE_NOT_CONFIRMED = QuotaBatchAssignment::FAILURE_BELOW_USAGE_NOT_CONFIRMED;
	public const FAILURE_INTERNAL_FAILURE = QuotaBatchAssignment::FAILURE_INTERNAL_FAILURE;

	/** Employees one command assigns the limit to at most (decision Q2 of the ADR). */
	public const MAX_BATCH_SIZE = 100;

	public const MIN_QUOTA_GB = SetUserQuotaCommand::MIN_QUOTA_GB;
	public const MAX_QUOTA_GB = SetUserQuotaCommand::MAX_QUOTA_GB;

	public const DATA_ASSIGNED = 'assigned';
	public const DATA_FAILED = 'failed';
	public const DATA_CHANGED_COUNT = 'changedCount';

	protected const LOG_FEATURE = 'disk personal quota assignment';

	/**
	 * @param int[] $userIds Employees to assign the limit to, answered about in this order.
	 * @param int $quotaGb Limit in whole gigabytes.
	 * @param bool $confirmReplace Whether a limit an employee already has may be replaced.
	 * @param bool $confirmBelowUsage Whether a limit below the counted usage may be assigned.
	 */
	public function __construct(
		public readonly array $userIds,
		public readonly int $quotaGb,
		public readonly bool $confirmReplace,
		public readonly bool $confirmBelowUsage,
	)
	{
	}

	protected function validate(): ValidationResult
	{
		$result = new ValidationResult();

		if (!$this->isBatchWithinTheContract())
		{
			$result->addError(new Error(
				(string)Loc::getMessage('DISK_QUOTA_ASSIGN_ERROR_INVALID_BATCH', ['#MAX#' => self::MAX_BATCH_SIZE]),
				self::ERROR_INVALID_BATCH,
				['maxBatchSize' => self::MAX_BATCH_SIZE],
			));
		}

		if ($this->quotaGb < self::MIN_QUOTA_GB || $this->quotaGb > self::MAX_QUOTA_GB)
		{
			$result->addError(new Error(
				(string)Loc::getMessage('DISK_QUOTA_ASSIGN_ERROR_INVALID_SIZE', [
					'#MIN#' => CultureNumberFormatter::formatInteger(self::MIN_QUOTA_GB),
					'#MAX#' => CultureNumberFormatter::formatInteger(self::MAX_QUOTA_GB),
				]),
				self::ERROR_INVALID_QUOTA_SIZE,
			));
		}

		return $result;
	}

	/**
	 * A failure the assignment did not foresee fails the whole batch the same way a failed write
	 * does: nobody of it is known to have the limit, and everybody is to be sent again.
	 */
	protected function execute(): Result
	{
		try
		{
			$outcome = ServiceLocator::getInstance()->get(AssignUserQuotasCommandHandler::class)($this);
		}
		catch (Throwable $exception)
		{
			$this->logFailure($exception);

			$outcome = [
				'assigned' => [],
				'changedCount' => 0,
				'failed' => array_map(
					static fn(int $userId): array => [
						'userId' => $userId,
						'name' => '',
						'code' => self::FAILURE_INTERNAL_FAILURE,
					],
					$this->getDistinctUserIds(),
				),
			];
		}

		return (new Result())->setData([
			self::DATA_ASSIGNED => $outcome['assigned'],
			self::DATA_FAILED => array_map(
				fn(array $failure): array => $failure + ['message' => $this->describeFailure($failure['code'])],
				$outcome['failed'],
			),
			self::DATA_CHANGED_COUNT => $outcome['changedCount'],
		]);
	}

	protected function logFailure(Throwable $exception): void
	{
		LoggerFactory::create(feature: self::LOG_FEATURE)->error(
			'Personal quotas of users {userIds} were not stored: {exception}',
			[
				'userIds' => implode(',', $this->getDistinctUserIds()),
				'quotaGb' => $this->quotaGb,
				'exception' => $exception,
			],
		);
	}

	private function describeFailure(string $code): string
	{
		return (string)match ($code)
		{
			self::FAILURE_EMPLOYEE_UNAVAILABLE => Loc::getMessage('DISK_QUOTA_ASSIGN_FAILURE_EMPLOYEE_UNAVAILABLE'),
			self::FAILURE_REPLACE_NOT_CONFIRMED => Loc::getMessage('DISK_QUOTA_ASSIGN_FAILURE_REPLACE_NOT_CONFIRMED'),
			self::FAILURE_BELOW_USAGE_NOT_CONFIRMED => Loc::getMessage(
				'DISK_QUOTA_ASSIGN_FAILURE_BELOW_USAGE_NOT_CONFIRMED',
			),
			default => Loc::getMessage('DISK_QUOTA_ASSIGN_FAILURE_INTERNAL_FAILURE'),
		};
	}

	private function isBatchWithinTheContract(): bool
	{
		if ($this->userIds === [] || count($this->userIds) > self::MAX_BATCH_SIZE)
		{
			return false;
		}

		foreach ($this->userIds as $userId)
		{
			if (!is_int($userId) || $userId <= 0)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return int[]
	 */
	private function getDistinctUserIds(): array
	{
		return array_values(array_unique(array_map('intval', $this->userIds)));
	}
}
