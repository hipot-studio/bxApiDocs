<?php

namespace Bitrix\Crm\Service\Operation;

use Bitrix\Crm\Automation\Helper;
use Bitrix\Crm\Automation\Starter;
use Bitrix\Crm\Integration\BizProc\Starter\CrmStarter;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\DocumentDto;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\RunDataDto;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Operation;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Crm\Service\PersonPhotoTransactionLevel;
use Bitrix\Crm\V2\Internal\Service\Item\Binding\PrimaryContactRestorer;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\EventManager;
use Bitrix\Main\ORM\Objectify\Values;
use Bitrix\Main\Result;
use CCrmBizProcEventType;

final class TransactionWrapper
{
	private const PHOTO_ROOT_ACTIVE = 'active';
	private const PHOTO_ROOT_UNCERTAIN = 'uncertain';

	/** @var \WeakMap<Connection, string>|null */
	private static ?\WeakMap $photoRootStates = null;

	private readonly Connection $connection;
	private bool $committed = false;

	public function __construct(
		private readonly Operation $operation,
		?Connection $connection = null,
	)
	{
		$this->connection = $connection ?? Application::getConnection();
	}

	/**
	 * Launches the operation, properly wrapped in transaction.
	 *
	 * @return Result
	 */
	public function launch(): Result
	{
		if ($this->operation instanceof Dynamic\PhotoOperationInterface && $this->operation->requiresPhotoRoot())
		{
			return $this->launchPhotoOperation($this->operation->launch(...));
		}
		if ($this->operation instanceof Operation\Delete)
		{
			return $this->launchWholeOperationInTransaction();
		}

		return $this->launchOperationInTransactionAndAutomationAfterIt();
	}

	/**
	 * Whether the transaction of the operation is committed. Set right after the commit, before the callbacks,
	 * business processes and robots that run after it, so an exception from them comes with true.
	 *
	 * @return bool
	 */
	public function isCommitted(): bool
	{
		return $this->committed;
	}

	/** Whether a new PHOTO stage or owned root may start on this connection. */
	public static function canRunPhotoRoot(?Connection $connection = null): bool
	{
		$connection ??= Application::getConnection();

		return !isset(self::$photoRootStates[$connection]) && PersonPhotoTransactionLevel::read($connection) === 0;
	}

	/** Root ownership includes internal savepoints; it does not authorize a PHOTO binding. */
	public static function isPhotoRootActive(?Connection $connection = null): bool
	{
		$connection ??= Application::getConnection();
		$level = PersonPhotoTransactionLevel::read($connection);

		return (self::$photoRootStates[$connection] ?? null) === self::PHOTO_ROOT_ACTIVE
			&& $level !== null && $level >= 1;
	}

	/**
	 * Runs a server callback in an owned root. The callback must not finish its transaction.
	 * Unknown commit or rollback responses keep this connection unavailable for later PHOTO mutations.
	 *
	 * @param callable(): Result $launcher
	 * @return Result Data includes outcome: Committed|ConfirmedRollback|UnknownCommit
	 */
	public function runPhotoRoot(callable $launcher): Result
	{
		$this->committed = false;
		if (!self::canRunPhotoRoot($this->connection))
		{
			return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'))
				->setData(['outcome' => 'UnknownCommit'])
			;
		}

		self::$photoRootStates ??= new \WeakMap();
		self::$photoRootStates[$this->connection] = self::PHOTO_ROOT_ACTIVE;
		try
		{
			$this->connection->startTransaction();
		}
		catch (\Throwable)
		{
			return $this->unknownPhotoRoot(new Result());
		}
		if (PersonPhotoTransactionLevel::read($this->connection) !== 1)
		{
			return $this->unknownPhotoRoot(new Result());
		}

		try
		{
			$result = $launcher();
			if (!$result instanceof Result)
			{
				$result = (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
			}
		}
		catch (\Throwable)
		{
			$result = (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
		}
		if (PersonPhotoTransactionLevel::read($this->connection) !== 1)
		{
			return $this->unknownPhotoRoot($result);
		}

		$success = $result->isSuccess();
		try
		{
			if ($success)
			{
				$this->connection->commitTransaction();
			}
			else
			{
				$this->connection->rollbackTransaction();
			}
		}
		catch (\Throwable)
		{
			return $this->unknownPhotoRoot($result);
		}
		if (PersonPhotoTransactionLevel::read($this->connection) !== 0)
		{
			return $this->unknownPhotoRoot($result);
		}

		unset(self::$photoRootStates[$this->connection]);
		$this->committed = $success;

		return $result->setData(array_merge($result->getData(), [
			'outcome' => $success ? 'Committed' : 'ConfirmedRollback',
		]));
	}

	private function unknownPhotoRoot(Result $result): Result
	{
		self::$photoRootStates[$this->connection] = self::PHOTO_ROOT_UNCERTAIN;

		return $result->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'))
			->setData(array_merge($result->getData(), ['outcome' => 'UnknownCommit']))
		;
	}

	public function launchWithCallbacks(
		callable $launcher,
		callable $onRollback,
		callable $afterCommit,
	): Result
	{
		if ($this->operation instanceof Dynamic\PhotoOperationInterface && $this->operation->requiresPhotoRoot())
		{
			return $this->launchPhotoOperation($launcher, $onRollback, $afterCommit);
		}

		return $this->launchOperationInTransactionAndAutomationAfterItWithCallbacks(
			$launcher,
			$onRollback,
			$afterCommit,
		);
	}

	private function launchPhotoOperation(
		callable $launcher,
		?callable $onRollback = null,
		?callable $afterCommit = null,
	): Result
	{
		$isBizProcEnabled = $this->operation->isBizProcEnabled();
		$isAutomationEnabled = $this->operation->isAutomationEnabled();
		$this->operation->disableBizProc()->disableAutomation();
		try
		{
			$result = $launcher();
		}
		finally
		{
			$this->finishPhotoCallbacks($onRollback, $afterCommit);
		}
		if ($this->committed && !$this->isRecurringItem())
		{
			if ($isBizProcEnabled)
			{
				$this->runBizProc();
			}
			if ($isAutomationEnabled)
			{
				$this->runAutomation();
			}
		}

		return $result;
	}

	private function finishPhotoCallbacks(?callable $onRollback, ?callable $afterCommit): void
	{
		$outcome = $this->operation instanceof Dynamic\PhotoOperationInterface
			? $this->operation->getPhotoRootOutcome() : null;
		$this->committed = $outcome === 'Committed';
		if ($this->committed)
		{
			if ($afterCommit !== null)
			{
				$afterCommit();
			}
		}
		elseif ($outcome === 'ConfirmedRollback')
		{
			if ($onRollback !== null)
			{
				$onRollback();
			}
		}
	}

	private function launchWholeOperationInTransaction(): Result
	{
		$onRollback = null;
		if ($this->operation->getItem()->getEntityTypeId() === \CCrmOwnerType::Contact)
		{
			$onRollback = PrimaryContactRestorer::createRemovalRollbackCallback(
				$this->operation->getItem()->getId(),
				\Bitrix\Main\Config\Feature\Context::getCurrent(),
			);
		}
		$result = $this->launchInTransaction($this->operation->launch(...), $onRollback);
		if ($result->isSuccess())
		{
			$this->connection->commitTransaction();
			$this->committed = true;
		}
		else
		{
			$this->rollbackTransactionSafely();
			$onRollback?->__invoke();
		}

		return $result;
	}

	private function launchOperationInTransactionAndAutomationAfterIt(): Result
	{
		$isBizProcEnabled = $this->operation->isBizProcEnabled();
		$isAutomationEnabled = $this->operation->isAutomationEnabled();

		$this->operation
			->disableBizProc()
			->disableAutomation()
		;

		$result = $this->launchInTransaction($this->operation->launch(...));
		if (!$result->isSuccess())
		{
			$this->rollbackTransactionSafely();

			return $result;
		}

		$this->connection->commitTransaction();
		$this->committed = true;

		if ($isBizProcEnabled)
		{
			$this->runBizProc();
		}
		if ($isAutomationEnabled)
		{
			$this->runAutomation();
		}

		return $result;
	}

	private function launchOperationInTransactionAndAutomationAfterItWithCallbacks(
		callable $launcher,
		callable $onRollback,
		callable $afterCommit,
	): Result
	{
		$isBizProcEnabled = $this->operation->isBizProcEnabled();
		$isAutomationEnabled = $this->operation->isAutomationEnabled();

		$this->operation
			->disableBizProc()
			->disableAutomation()
		;

		$result = $this->launchInTransaction($launcher, $onRollback);
		if (!$result->isSuccess())
		{
			$this->rollbackTransactionSafely();
			$onRollback();

			return $result;
		}

		$this->connection->commitTransaction();
		$this->committed = true;
		$afterCommit();

		$isRecurringItem = $this->isRecurringItem();
		if (!$isRecurringItem && $isBizProcEnabled)
		{
			$this->runBizProc();
		}
		if (!$isRecurringItem && $isAutomationEnabled)
		{
			$this->runAutomation();
		}

		return $result;
	}

	/**
	 * Starts a transaction and runs the launcher in it. The transaction is left open for the caller to finish,
	 * unless the launcher throws: then it is rolled back and the exception goes up to the caller.
	 */
	private function launchInTransaction(callable $launcher, ?callable $onRollback = null): Result
	{
		$this->connection->startTransaction();

		try
		{
			return $launcher();
		}
		catch (\Throwable $throwable)
		{
			try
			{
				$this->rollbackTransactionSafely();
			}
			catch (\Throwable $rollbackException)
			{
				// The server may already have rolled back all savepoints after a deadlock.
				Application::getInstance()->getExceptionHandler()->writeToLog($throwable);
				Application::getInstance()->getExceptionHandler()->writeToLog($rollbackException);
			}
			if ($onRollback !== null)
			{
				try
				{
					$onRollback();
				}
				catch (\Throwable $rollbackException)
				{
					Application::getInstance()->getExceptionHandler()->writeToLog($throwable);
					Application::getInstance()->getExceptionHandler()->writeToLog($rollbackException);
				}
			}

			throw $throwable;
		}
	}

	private function rollbackTransactionSafely(): void
	{
		try
		{
			$this->connection->rollbackTransaction();
			PersonPhotoService::confirmMetadataRollback($this->connection);
		}
		catch (\Bitrix\Main\DB\TransactionException)
		{
			// MySQL rolls back to a savepoint and reports nested rollback as an exception.
		}
	}

	private function isRecurringItem(): bool
	{
		$factory = Container::getInstance()->getFactory($this->operation->getItem()->getEntityTypeId());

		return $factory?->isRecurringSupported() && $this->operation->getItem()->getIsRecurring();
	}

	/**
	 * @see Operation::runBizProc() - copy-paste, except for the fields collected by prepareFieldsToCompare()
	 */
	private function runBizProc(): void
	{
		$bizProcEventType = null;
		if ($this->operation instanceof Operation\Add)
		{
			$bizProcEventType = \CCrmBizProcEventType::Create;
		}
		elseif ($this->operation instanceof Operation\Update)
		{
			$bizProcEventType = \CCrmBizProcEventType::Edit;
		}

		if ($bizProcEventType === null)
		{
			return;
		}

		$request = Application::getInstance()->getContext()->getRequest();
		$data = $request->getPost('data');
		$workflowParameters = $data['bizproc_parameters'] ?? null;

		$starter = null;
		try
		{
			$starter = new CrmStarter(new DocumentDto(
				$this->operation->getItem()->getEntityTypeId(),
				$this->operation->getItem()->getId()
			));
		}
		catch (ArgumentException $exception)
		{}

		if ($starter)
		{
			$scope = (
				$this->operation->getContext()->getScope() === Context::SCOPE_AUTOMATION
					? CrmStarter::AUTOMATION_SCOPE
					: ''
			)
			;
			if ($this->operation->getContext()->getScope() === Context::SCOPE_REST)
			{
				$scope = CrmStarter::REST_SCOPE;
			}

			[$actualFields, $previousFields] = $this->prepareFieldsToCompare();

			$starter->runProcess(
				new RunDataDto(
					actualFields: $actualFields,
					previousFields: $previousFields,
					userId: $this->operation->resolveAutomationInitiatorUserId(),
					parameters: is_array($workflowParameters) || is_string($workflowParameters) ? $workflowParameters : null,
					scope: $scope,
					categoryId: $this->operation->getItem()->isCategoriesSupported()
						? $this->operation->getItem()->getCategoryId()
						: null,
				),
				$bizProcEventType,
			);
		}
	}

	/**
	 * Saved and previous values of the item to compare, or nulls when there is nothing to compare with.
	 *
	 * An update aborted as a no-op keeps no item before save, but its diff is known and empty, not unknown:
	 * unlike Operation::runBizProc(), the wrapper is reached by such an update.
	 *
	 * @return array{0: array|null, 1: array|null}
	 */
	private function prepareFieldsToCompare(): array
	{
		$itemBeforeSave = $this->operation->getItemBeforeSave();
		if (!$itemBeforeSave)
		{
			return $this->operation instanceof Operation\Update ? [[], []] : [null, null];
		}

		return [
			Helper::prepareCompatibleData(
				$itemBeforeSave->getEntityTypeId(),
				$itemBeforeSave->getCompatibleData(Values::CURRENT)
			),
			Helper::prepareCompatibleData(
				$itemBeforeSave->getEntityTypeId(),
				$itemBeforeSave->getCompatibleData(Values::ACTUAL)
			),
		];
	}

	/**
	 * @see Operation::runAutomation() - copy-paste
	 */
	private function runAutomation(): void
	{
		try
		{
			$starter = new CrmStarter(new DocumentDto(
				$this->operation->getItem()->getEntityTypeId(),
				$this->operation->getItem()->getId()
			));
		}
		catch (ArgumentException $exception)
		{
			return;
		}

		$scope = (
			$this->operation->getContext()->getScope() === Context::SCOPE_AUTOMATION
				? CrmStarter::AUTOMATION_SCOPE
				: ''
		);
		if ($this->operation->getContext()->getScope() === Context::SCOPE_REST)
		{
			$scope = CrmStarter::REST_SCOPE;
		}

		$userId = $this->operation->resolveAutomationInitiatorUserId();

		$eventType = $this->operation->getItem()->getEntityEventName('OnAfterUpdate');
		$eventId = EventManager::getInstance()->addEventHandler(
			'crm',
			$eventType,
			[$this->operation, 'updateItemFromUpdateEvent']
		);

		if ($this->operation instanceof Operation\Add)
		{
			$starter->runAutomation(new RunDataDto(userId: $userId, scope: $scope), CCrmBizProcEventType::Create);
		}
		elseif (
			$this->operation instanceof Operation\Update
			// maybe the item wasn't changed and the operation was aborted
			&& $this->operation->getItemBeforeSave()
		)
		{
			$starter->runAutomation(
				new RunDataDto(
					actualFields: Helper::prepareCompatibleData(
						$this->operation->getItemBeforeSave()->getEntityTypeId(),
						$this->operation->getItemBeforeSave()->getCompatibleData(Values::CURRENT)
					),
					previousFields: Helper::prepareCompatibleData(
						$this->operation->getItemBeforeSave()->getEntityTypeId(),
						$this->operation->getItemBeforeSave()->getCompatibleData(Values::ACTUAL)
					),
					userId: $userId,
					scope: $scope
				),
				CCrmBizProcEventType::Edit
			);
		}

		EventManager::getInstance()->removeEventHandler('crm', $eventType, $eventId);
	}
}
