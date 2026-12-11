<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Handler;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityLevel;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Internal\Repository\SystemField\AvailabilityRepositoryInterface;
use Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService;
use Bitrix\Crm\V2\Internal\Service\SystemField\Command\ResetAvailabilityCommand;
use Bitrix\Crm\V2\Internal\Service\SystemField\Command\SaveAvailabilityCommand;
use Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldGuard;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;

/**
 * Makes the set of addressees of one system field the one the command carries.
 *
 * A refused command carries exactly one error of
 * {@see \Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldError}; a successful one carries
 * `['canonicalName' => string, 'categoryId' => ?int, 'accessCodes' => string[], 'isReset' => bool]`, where
 * the access codes are the ones in force after the write and the category is the one written - a contact or
 * a company naming none is written in its default category ({@see AvailabilityLevel}). A `null` category is
 * the level, and after its write no pipeline holds a record of its own.
 *
 * **An empty set is a reset and not "available to everyone"**, and it is handed to
 * {@see ResetAvailabilityCommandHandler} rather than written here: rows are deleted in one place, and
 * a row addressing everyone is never stored. The check of the guard is the same for both, so handing
 * the command over before it is made is not a check skipped.
 *
 * The level is the whole setting of the field: its write and the removal of the records the pipelines hold
 * are one change and share one transaction. An empty set there resets the level and takes the records of
 * the pipelines off all the same, so the field is left with no setting at all. The right is the one of the
 * level: an administrator of the entity type is an administrator of every pipeline of it - the pipelines
 * that differ in the right are the categories of contractors, and contacts and companies have no level.
 *
 * A partial outcome does not exist: the replacement of the set runs in one transaction, so either the
 * whole set is stored or none of it is. "Saved in part" is a state of a form - one press of its save
 * button starts several independent writes - and not a state of this command.
 *
 * @internal
 */
final class SaveAvailabilityCommandHandler
{
	private readonly SystemFieldGuard $guard;
	private readonly AvailabilityRepositoryInterface $repository;
	private readonly AvailabilityService $availabilityService;
	private readonly ResetAvailabilityCommandHandler $resetHandler;

	public function __construct(
		?SystemFieldGuard $guard = null,
		?AvailabilityRepositoryInterface $repository = null,
		?AvailabilityService $availabilityService = null,
		?ResetAvailabilityCommandHandler $resetHandler = null,
	)
	{
		$locator = ServiceLocator::getInstance();
		$this->repository = $repository ?? $locator->get(AvailabilityRepositoryInterface::class);
		$this->guard = $guard ?? new SystemFieldGuard();
		$this->availabilityService = $availabilityService ?? $locator->get(AvailabilityService::class);
		$this->resetHandler = $resetHandler ?? new ResetAvailabilityCommandHandler(
			$this->guard,
			$this->repository,
			$this->availabilityService,
		);
	}

	public function __invoke(SaveAvailabilityCommand $command): Result
	{
		if ($command->categoryId === null && AvailabilityLevel::hasLevelAll($command->entityType))
		{
			return $this->writeLevel($command);
		}

		if ($command->accessCodes === [])
		{
			return ($this->resetHandler)(new ResetAvailabilityCommand(
				$command->entityType,
				$command->categoryId,
				$command->fieldName,
			));
		}

		$categoryId = AvailabilityLevel::addressedCategoryId($command->entityType, $command->categoryId);

		$check = $this->guard->checkAvailabilityWrite(
			$command->entityType,
			$categoryId,
			$command->fieldName,
			$command->accessCodes,
		);
		if (!$check->isSuccess())
		{
			return $check;
		}

		$canonicalName = (string)$check->getData()[SystemFieldGuard::DATA_KEY_CANONICAL_NAME];
		$targets = self::targetsOf($check);
		$accessCodes = array_values(array_unique($command->accessCodes));

		$this->writeInTransaction(
			$command->entityType,
			function () use ($command, $targets, $categoryId, $accessCodes): Result {
				$result = new Result();
				foreach ($targets as $target)
				{
					$result = $this->repository->replaceRules(
						new SystemFieldKey($command->entityType, $target),
						$categoryId ?? AvailabilityRule::CATEGORY_ID_ALL,
						AvailabilityRule::PERMISSION_ID_VIEW,
						$accessCodes,
					);
					if (!$result->isSuccess())
					{
						break;
					}
				}

				return $result;
			},
		);

		// Called after the commit and never before it: what the service remembers is dropped once the
		// rows the next reader would build an answer from are really there. Without it the setting read
		// back inside this very request would answer with the value it had before the write. The other
		// way out of the boundary drops it as well ({@see self::undo()}).
		$this->availabilityService->reset($command->entityType);

		return (new Result())->setData([
			'canonicalName' => $canonicalName,
			'categoryId' => $categoryId,
			'accessCodes' => $accessCodes,
			'isReset' => false,
		]);
	}

	/**
	 * The fields of the registry the checked write addresses - one, or every part of a composite field of
	 * the card, which are written together inside the one transaction of the command.
	 *
	 * @return list<string>
	 */
	public static function targetsOf(Result $check): array
	{
		$data = $check->getData();
		$targets = $data[SystemFieldGuard::DATA_KEY_CANONICAL_NAMES] ?? null;

		return is_array($targets) && $targets !== []
			? array_values(array_map('strval', $targets))
			: [(string)$data[SystemFieldGuard::DATA_KEY_CANONICAL_NAME]]
		;
	}

	/**
	 * The level together with the removal of the records every pipeline holds for the field.
	 */
	private function writeLevel(SaveAvailabilityCommand $command): Result
	{
		$entityType = $command->entityType;
		$isReset = $command->accessCodes === [];
		$check = $isReset
			? $this->guard->checkAvailabilityReset($entityType, null, $command->fieldName)
			: $this->guard->checkAvailabilityWrite($entityType, null, $command->fieldName, $command->accessCodes)
		;
		if (!$check->isSuccess())
		{
			return $check;
		}

		$canonicalName = (string)$check->getData()[SystemFieldGuard::DATA_KEY_CANONICAL_NAME];
		$targets = self::targetsOf($check);
		$accessCodes = array_values(array_unique($command->accessCodes));

		$this->writeInTransaction(
			$entityType,
			function () use ($entityType, $targets, $accessCodes, $isReset): Result {
				$result = new Result();
				foreach ($targets as $target)
				{
					$key = new SystemFieldKey($entityType, $target);
					if ($isReset)
					{
						$this->repository->deleteRules(
							$key,
							AvailabilityRule::CATEGORY_ID_ALL,
							AvailabilityRule::PERMISSION_ID_VIEW,
						);
					}
					else
					{
						$result = $this->repository->replaceRules(
							$key,
							AvailabilityRule::CATEGORY_ID_ALL,
							AvailabilityRule::PERMISSION_ID_VIEW,
							$accessCodes,
						);
					}

					if (!$result->isSuccess())
					{
						break;
					}

					$this->repository->deleteRulesOfPipelines($key, AvailabilityRule::PERMISSION_ID_VIEW);
				}

				return $result;
			},
		);

		$this->availabilityService->reset($entityType);

		return (new Result())->setData([
			'canonicalName' => $canonicalName,
			'categoryId' => null,
			'accessCodes' => $accessCodes,
			'isReset' => $isReset,
		]);
	}

	/**
	 * Runs $write inside a transaction, by the pattern of
	 * {@see \Bitrix\Crm\V2\Internal\Service\Category\Handler\AbstractCategoryCommandHandler::writeInTransaction()}.
	 * The boundary is needed because replacing a set reaches the storage several times - the addressees
	 * that are gone are deleted, the new ones are inserted one by one - and a failure halfway through
	 * would leave a field addressed to a set nobody asked for.
	 *
	 * A write that does not succeed leaves as an exception rather than as a refused result: the refusals
	 * of this command are the closed set of the guard, and dressing a storage failure as one of them
	 * would tell the administrator that the setting was rejected when it was not even reached.
	 *
	 * @param callable(): Result $write
	 */
	private function writeInTransaction(EntityType $entityType, callable $write): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$result = $write();
		}
		catch (\Throwable $exception)
		{
			$this->undo($connection, $entityType);

			throw $exception;
		}

		if (!$result->isSuccess())
		{
			$this->undo($connection, $entityType);

			throw new SystemException(implode('; ', $result->getErrorMessages()));
		}

		$connection->commitTransaction();
	}

	/**
	 * Undoes the write of {@see self::writeInTransaction()} and drops the answers built inside it.
	 *
	 * A nested rollback is where the connection stops being quiet: it rolls the savepoint back and then
	 * reports itself as unsupported anyway. By that point the write is already undone, and the complaint
	 * is about the shape of the call rather than about the setting.
	 *
	 * What the service holds is dropped after the rollback and not before, by the pattern of
	 * {@see \Bitrix\Crm\V2\Internal\Service\Category\Handler\AbstractCategoryCommandHandler::undo()}: a
	 * rollback restores the rows and nothing else, while a reader that touched the setting between the
	 * write and the failure has already built an answer out of the rows it is about to throw away. That
	 * answer does not stay inside this request either - the shared ones are flushed by
	 * {@see \Bitrix\Main\Data\ManagedCache::finalize()}, and a rollback writes no mark that flush would
	 * check, so a set of addressees nobody kept goes on closing the field for the requests that follow.
	 *
	 * There is no question here of whether the write reached the storage, unlike the pattern above:
	 * every refusal of this command is settled by the guard before the boundary opens, so a rollback
	 * always undoes a write that had begun.
	 *
	 * A rollback of somebody else is not covered. A command running inside a transaction of an outer
	 * scenario is never told that one was rolled back - the platform publishes no event of a
	 * transaction - and the answers built under it stay as they are.
	 */
	private function undo(Connection $connection, EntityType $entityType): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}

		$this->availabilityService->reset($entityType);
	}
}
