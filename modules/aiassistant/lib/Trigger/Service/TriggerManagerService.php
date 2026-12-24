<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Trigger\Dto\RegisterTriggerDto;
use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Repository\AccessRepository;
use Bitrix\AiAssistant\Trigger\Repository\ModuleRepository;
use Bitrix\AiAssistant\Trigger\Repository\TriggerRepository;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\Loader;
use Bitrix\Main\SystemException;

/**
 * Manager for register, update and delete trigger
 */
class TriggerManagerService extends BaseService
{

	public const REGISTER_LOCK_CODE = 'TRIGGER_REGISTER_LOCK_CODE_21';

	public function __construct(
		protected TriggerRepository $triggerRepository,
		protected ModuleRepository $moduleRepository,
		protected AccessRepository $accessRepository
	)
	{
	}

	/**
	 * @param RegisterTriggerDto $registerTriggerDto
	 * @return array{0: bool, 1: int}
	 * @throws SystemException
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public function register(RegisterTriggerDto $registerTriggerDto): array
	{
		$declaredCode = $registerTriggerDto->className::getCode();
		if ($declaredCode !== $registerTriggerDto->code)
		{
			throw new \LogicException(
				"Trigger code mismatch: DTO has '{$registerTriggerDto->code}' "
				. "but {$registerTriggerDto->className}::getCode() returns '{$declaredCode}'"
			);
		}

		if (!$this->getConnection()->lock(static::REGISTER_LOCK_CODE))
		{
			return [false, 0];
		}

		$triggerId = $this->triggerRepository->getByClass($registerTriggerDto->className);
		if (!empty($triggerId))
		{
			try
			{
				$this->addMissingAccessCodes($triggerId, $registerTriggerDto->accessCodes);
			}
			finally
			{
				$this->getConnection()->unlock(static::REGISTER_LOCK_CODE);
			}

			return [false, $triggerId];
		}

		try
		{
			if (!Loader::includeModule($registerTriggerDto->moduleName))
			{
				$this->getConnection()->unlock(static::REGISTER_LOCK_CODE);
				return [false, 0];
			}
		}
		catch (\Throwable)
		{
			$this->getConnection()->unlock(static::REGISTER_LOCK_CODE);

			return [false, 0];
		}

		$this->getConnection()->startTransaction();

		try
		{
			return $this->addTriggerInTransaction($registerTriggerDto);
		}
		finally
		{
			$this->getConnection()->unlock(static::REGISTER_LOCK_CODE);
		}
	}

	/**
	 * Adds the trigger with its modules and access codes and ends the transaction started by register().
	 *
	 * @return array{0: bool, 1: int}
	 * @throws SystemException
	 */
	private function addTriggerInTransaction(RegisterTriggerDto $registerTriggerDto): array
	{
		try
		{
			$triggerId = $this->triggerRepository->add($registerTriggerDto);
		}
		catch (DuplicateEntryException $duplicate)
		{
			// The failed transaction is rolled back first: PostgreSQL rejects any query in it.
			$this->getConnection()->rollbackTransaction();

			return $this->takeTriggerOfDuplicateClass($registerTriggerDto, $duplicate);
		}
		catch (\Throwable $throwable)
		{
			$this->rollbackAndThrow($throwable);
		}

		if (empty($triggerId))
		{
			$this->getConnection()->rollbackTransaction();

			return [false, 0];
		}

		try
		{
			$this->moduleRepository->add($triggerId, $registerTriggerDto->modulesForStart);
			$this->accessRepository->add($triggerId, $registerTriggerDto->accessCodes);
			$this->getConnection()->commitTransaction();
		}
		catch (\Throwable $throwable)
		{
			$this->rollbackAndThrow($throwable);
		}

		return [true, $triggerId];
	}

	/**
	 * Takes the trigger of the class inserted meanwhile for an already registered one.
	 *
	 * @return array{0: bool, 1: int}
	 * @throws SystemException when no trigger of the class is found, so another unique key is duplicated
	 */
	private function takeTriggerOfDuplicateClass(
		RegisterTriggerDto $registerTriggerDto,
		DuplicateEntryException $duplicate
	): array
	{
		$triggerId = $this->triggerRepository->getByClass($registerTriggerDto->className);
		if (empty($triggerId))
		{
			throw new SystemException($duplicate->getMessage(), $duplicate->getCode());
		}

		$this->addMissingAccessCodes($triggerId, $registerTriggerDto->accessCodes);

		return [false, $triggerId];
	}

	private function addMissingAccessCodes(int $triggerId, array $accessCodes): void
	{
		$existingCodes = $this->accessRepository->getCodesByTriggerId($triggerId);
		$missingCodes = array_values(array_diff($accessCodes, $existingCodes));
		if (!empty($missingCodes))
		{
			$this->accessRepository->add($triggerId, $missingCodes);
		}
	}

	private function rollbackAndThrow(\Throwable $failure): never
	{
		$this->getConnection()->rollbackTransaction();

		if ($failure instanceof \Exception)
		{
			throw new SystemException($failure->getMessage(), $failure->getCode());
		}

		throw $failure;
	}

	public function update(RegisterTriggerDto $registerTriggerDto): bool
	{
		$triggerId = $this->triggerRepository->getByClass($registerTriggerDto->className);

		if (empty($triggerId))
		{
			return false;
		}

		$this->getConnection()->startTransaction();

		try
		{
			$resultUpdate = $this->triggerRepository->update($triggerId, $registerTriggerDto);
		}
		catch (\Throwable $throwable)
		{
			$this->rollbackAndThrow($throwable);
		}

		if (!$resultUpdate->isSuccess())
		{
			$this->getConnection()->rollbackTransaction();

			return false;
		}

		try
		{
			$this->moduleRepository->deleteByTriggerId($triggerId);
			$this->moduleRepository->add($triggerId, $registerTriggerDto->modulesForStart);

			$this->accessRepository->deleteByTriggerId($triggerId);
			$this->accessRepository->add($triggerId, $registerTriggerDto->accessCodes);
		}
		catch (\Throwable $throwable)
		{
			$this->rollbackAndThrow($throwable);
		}

		$this->getConnection()->commitTransaction();

		return true;
	}

	public function delete(string $className): bool
	{
		$triggerId = $this->triggerRepository->getByClass($className);
		if (empty($triggerId))
		{
			return false;
		}

		$this->getConnection()->startTransaction();

		try
		{
			$this->moduleRepository->deleteByTriggerId($triggerId);
			$this->accessRepository->deleteByTriggerId($triggerId);
			$this->triggerRepository->deleteById($triggerId);
		}
		catch (\Throwable $throwable)
		{
			$this->rollbackAndThrow($throwable);
		}

		$this->getConnection()->commitTransaction();

		return true;
	}

	public function activate(string $className): bool
	{
		$triggerId = $this->triggerRepository->getByClass($className);
		if (empty($triggerId))
		{
			return false;
		}

		$this->triggerRepository->toActive($triggerId);

		return true;
	}

	public function addAccessForTrigger(string $className, int $userId): bool
	{
		$triggerId = $this->triggerRepository->getByClass($className);
		if (empty($triggerId))
		{
			return false;
		}

		try
		{
			$this->accessRepository->add($triggerId, ['U' . $userId]);
		} catch (SystemException)
		{
			return false;
		}

		return true;
	}

	public function getTriggerInitDtoByClassName(string $className, int $userId): ?TriggerInitDto
	{
		$actionData = $this->triggerRepository->getMainInfoByClassName($className);
		if ($actionData === null)
		{
			return null;
		}

		return new TriggerInitDto(
			triggerId: $actionData->id,
			classAction: $actionData->classForWork,
			moduleName: $actionData->moduleName,
			userId: $userId,
			status: ProgressStatusEnum::Empty->value
		);
	}
}
