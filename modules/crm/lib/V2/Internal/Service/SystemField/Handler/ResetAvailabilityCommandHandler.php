<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Handler;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityLevel;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Internal\Repository\SystemField\AvailabilityRepositoryInterface;
use Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService;
use Bitrix\Crm\V2\Internal\Service\SystemField\Command\ResetAvailabilityCommand;
use Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldGuard;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;

/**
 * Takes the availability setting off one system field - the only place rules are deleted, which is why
 * a write with an empty set of addressees comes here as well
 * ({@see SaveAvailabilityCommandHandler}).
 *
 * A refused command carries exactly one error of
 * {@see \Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldError}; a successful one carries
 * `['canonicalName' => string, 'categoryId' => ?int, 'accessCodes' => string[], 'isReset' => bool]`,
 * with an empty set of addressees and `isReset` set, so that a caller reads the answer of a write and
 * of a reset the same way.
 *
 * A field nobody configured is a legal target and answers success with nothing deleted: the form is
 * not obliged to know the state of the storage, and a repeated reset is not a mistake to report.
 *
 * @internal
 */
final class ResetAvailabilityCommandHandler
{
	private readonly SystemFieldGuard $guard;
	private readonly AvailabilityRepositoryInterface $repository;
	private readonly AvailabilityService $availabilityService;

	public function __construct(
		?SystemFieldGuard $guard = null,
		?AvailabilityRepositoryInterface $repository = null,
		?AvailabilityService $availabilityService = null,
	)
	{
		$locator = ServiceLocator::getInstance();
		$this->guard = $guard ?? new SystemFieldGuard();
		$this->repository = $repository ?? $locator->get(AvailabilityRepositoryInterface::class);
		$this->availabilityService = $availabilityService ?? $locator->get(AvailabilityService::class);
	}

	public function __invoke(ResetAvailabilityCommand $command): Result
	{
		$categoryId = AvailabilityLevel::addressedCategoryId($command->entityType, $command->categoryId);

		$check = $this->guard->checkAvailabilityReset(
			$command->entityType,
			$categoryId,
			$command->fieldName,
		);
		if (!$check->isSuccess())
		{
			return $check;
		}

		$canonicalName = (string)$check->getData()[SystemFieldGuard::DATA_KEY_CANONICAL_NAME];
		$targets = SaveAvailabilityCommandHandler::targetsOf($check);

		$delete = function () use ($command, $targets, $categoryId): void {
			foreach ($targets as $target)
			{
				$this->repository->deleteRules(
					new SystemFieldKey($command->entityType, $target),
					$categoryId ?? AvailabilityRule::CATEGORY_ID_ALL,
					AvailabilityRule::PERMISSION_ID_VIEW,
				);
			}
		};

		// The reset of one field is one delete statement of the storage
		// ({@see \Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait::deleteByFilter()}), so either every
		// row of the address is gone or none is, and a transaction would add a boundary around nothing. A
		// composite field of the card is reset in all of its parts, one statement each, and those share a
		// transaction: a composite left with some of its parts reset is a setting nobody asked for.
		if (count($targets) === 1)
		{
			$delete();
		}
		else
		{
			$this->deleteInTransaction($command->entityType, $delete);
		}

		// Without this the setting read back inside this very request would answer with the value it had
		// before the reset: what the service remembers is the memory of the process.
		$this->availabilityService->reset($command->entityType);

		return (new Result())->setData([
			'canonicalName' => $canonicalName,
			'categoryId' => $categoryId,
			'accessCodes' => [],
			'isReset' => true,
		]);
	}

	/**
	 * The pattern of {@see SaveAvailabilityCommandHandler::writeInTransaction()}: a failure rolls the deletes
	 * back, drops what the service built in between and leaves as the exception it was.
	 *
	 * @param callable(): void $delete
	 */
	private function deleteInTransaction(EntityType $entityType, callable $delete): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$delete();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (TransactionException)
			{
			}

			$this->availabilityService->reset($entityType);

			throw $exception;
		}

		$connection->commitTransaction();
	}
}
