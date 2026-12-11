<?php

namespace Bitrix\Crm\Service\EventHistory\BulkDelete;

use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Session\KernelSession;
use Bitrix\Main\Session\SessionInterface;
use Bitrix\Main\Session\Handlers\AbstractSessionHandler;
use Bitrix\Main\Session\Handlers\NullSessionHandler;
use Bitrix\Main\Session\Handlers\StrictSessionHandler;

final class ContextStore
{
	private const SESSION_KEY = 'crm.history.bulk-delete.v1';
	private const TTL = 1800;
	private const MAX_CONTEXTS = 16;
	private const MAX_PROTECTED_OPERATIONS = 14;
	private const MAX_VISIBLE_IDS = 1000;

	private SessionInterface $session;
	private \Closure $clock;
	private \Closure $currentUserId;
	private bool $operationLocked = false;
	private ?string $lockedRef = null;
	private \Closure $encodeSession;
	private SnapshotStore $snapshots;
	private static array $locks = [];

	public function __construct(
		?SessionInterface $session = null,
		?\Closure $clock = null,
		?\Closure $currentUserId = null,
		?\Closure $encodeSession = null,
		?SnapshotStore $snapshots = null,
	)
	{
		$this->session = $session ?? Application::getInstance()->getSession();
		$this->clock = $clock ?? static fn(): int => time();
		$this->currentUserId = $currentUserId ?? static fn(): int => (int)CurrentUser::get()->getId();
		$this->encodeSession = $encodeSession ?? static fn(): string|false => session_encode();
		$this->snapshots = $snapshots ?? new SnapshotStore();
	}

	public function issueRender(int $userId, string $gridId, array $filter, array $visibleIds): string
	{
		if ($userId <= 0 || $gridId === '' || count($visibleIds) > self::MAX_VISIBLE_IDS)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$this->validateIds($visibleIds, 'INVALID_CONTEXT');

		return $this->issue('render', [
			'userId' => $userId,
			'gridId' => $gridId,
			'filter' => $this->copyFilter($filter),
			'visibleIds' => array_map(static fn(int $id): int => $id, array_values($visibleIds)),
		]);
	}

	public function continueRender(
		int $userId,
		string $gridId,
		array $filter,
		array $visibleIds,
		string $renderRef,
	): string
	{
		$this->startSession();
		if ($userId <= 0 || $userId !== ($this->currentUserId)() || $gridId === '')
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$source = $this->readOwned($renderRef, $userId);
		$filter = $this->copyFilter($filter);
		if (
			($source['purpose'] ?? null) !== 'render'
			|| !$this->isReplaceable($source)
			|| $source['gridId'] !== $gridId
			|| $this->copyFilter($source['filter']) !== $filter
			|| count($visibleIds) > self::MAX_VISIBLE_IDS
		)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$this->validateIds($source['visibleIds'], 'INVALID_CONTEXT');
		$this->validateIds($visibleIds, 'INVALID_CONTEXT');
		$union = array_values(array_unique([...$source['visibleIds'], ...$visibleIds]));

		return $this->issue('render', [
			'userId' => $userId,
			'gridId' => $gridId,
			'filter' => $filter,
			'visibleIds' => array_map(static fn(int $id): int => $id, $union),
		], $renderRef);
	}

	public function select(string $renderRef, string $mode, array $ids): array
	{
		$this->startSession();
		$userId = ($this->currentUserId)();
		$render = $this->readOwned($renderRef, $userId);
		if ($render['purpose'] !== 'render')
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		if (!in_array($mode, ['explicit', 'filter'], true) || ($mode === 'filter' && $ids !== []))
		{
			throw new \RuntimeException('INVALID_SELECTION');
		}
		$this->validateIds($ids, 'INVALID_SELECTION');
		if ($mode === 'explicit' && ($ids === [] || array_diff($ids, $render['visibleIds']) !== []))
		{
			throw new \RuntimeException('INVALID_SELECTION');
		}
		$selectionRef = $this->issue('selection', [
			'userId' => $userId,
			'gridId' => $render['gridId'],
			'renderRef' => $renderRef,
			'filter' => $render['filter'],
			'mode' => $mode,
			'ids' => array_map(static fn(int $id): int => $id, array_values($ids)),
		], $renderRef);
		$this->getOwned($renderRef, $userId);

		return ['selectionRef' => $selectionRef];
	}

	public function setSelectionScope(string $selectionRef, int $upperId, int $count): void
	{
		$this->startSession();
		$userId = ($this->currentUserId)();
		$selection = $this->readOwned($selectionRef, $userId);
		if (
			$selection['purpose'] !== 'selection'
			|| $upperId < 0
			|| $count < 0
			|| ($count > 0 && $upperId <= 0)
		)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$selection['upperId'] = $upperId;
		$selection['count'] = $count;
		$selection['touchedAt'] = ($this->clock)();
		$contexts = $this->getContexts();
		$contexts[$selectionRef] = $selection;
		$this->session->set(self::SESSION_KEY, $contexts);
	}

	public function getOwned(string $ref, int $userId): array
	{
		$this->startSession();
		$context = $this->readOwned($ref, $userId);
		$context['touchedAt'] = ($this->clock)();
		$contexts = $this->getContexts();
		$contexts[$ref] = $context;
		$this->session->set(self::SESSION_KEY, $contexts);

		return $context;
	}

	public function createOperation(string $selectionRef, array $ids): string
	{
		$this->validateIds($ids, 'INVALID_CONTEXT');
		if ($ids === [])
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		sort($ids, SORT_NUMERIC);
		$snapshotRef = $this->snapshots->create();
		try
		{
			$this->snapshots->append($snapshotRef, $ids);

			return $this->createOperationFromSnapshot($selectionRef, $snapshotRef, count($ids), max($ids));
		}
		catch (\Throwable $exception)
		{
			$this->snapshots->delete($snapshotRef);
			throw $exception;
		}
	}

	public function createOperationFromSnapshot(
		string $selectionRef,
		string $snapshotRef,
		int $count,
		int $upperId,
	): string
	{
		$this->startSession();
		$selection = $this->readOwned($selectionRef, ($this->currentUserId)());
		if ($selection['purpose'] !== 'selection' || $count <= 0 || $upperId <= 0)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}

		return $this->issue('operation', [
			'userId' => $selection['userId'],
			'gridId' => $selection['gridId'],
			'renderRef' => $selection['renderRef'],
			'filter' => $selection['filter'],
			'mode' => $selection['mode'],
			'snapshotRef' => $snapshotRef,
			'snapshotOffset' => 0,
			'upperId' => $upperId,
			'count' => $count,
			'state' => 'prepared',
			'position' => 0,
			'afterId' => 0,
			'deleted' => 0,
			'skipped' => 0,
			'failed' => 0,
			'reasons' => [],
		], null, $selectionRef);
	}

	public function createSnapshot(): string
	{
		return $this->snapshots->create();
	}

	public function appendSnapshot(string $snapshotRef, array $ids): void
	{
		$this->snapshots->append($snapshotRef, $ids);
	}

	public function appendSnapshotAt(string $snapshotRef, int $offset, array $ids): int
	{
		return $this->snapshots->appendAt($snapshotRef, $offset, $ids);
	}

	public function saveSelectionPreparation(
		string $selectionRef,
		string $snapshotRef,
		int $afterId,
		int $count,
		int $offset,
	): void
	{
		$this->startSession();
		$selection = $this->readOwned($selectionRef, ($this->currentUserId)());
		if (
			$selection['purpose'] !== 'selection'
			|| preg_match('/^[a-f0-9]{64}$/D', $snapshotRef) !== 1
			|| $afterId < 0
			|| $count < 0
			|| $offset < 0
		)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$selection['snapshotRef'] = $snapshotRef;
		$selection['preparationAfterId'] = $afterId;
		$selection['preparationCount'] = $count;
		$selection['preparationOffset'] = $offset;
		$this->writeOperation($selectionRef, $selection);
	}

	public function clearSelectionPreparation(string $selectionRef): void
	{
		$this->startSession();
		$selection = $this->readOwned($selectionRef, ($this->currentUserId)());
		if ($selection['purpose'] !== 'selection')
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		unset(
			$selection['snapshotRef'],
			$selection['preparationAfterId'],
			$selection['preparationCount'],
			$selection['preparationOffset'],
		);
		$this->writeOperation($selectionRef, $selection);
	}

	public function promoteSelectionFromSnapshot(
		string $selectionRef,
		string $snapshotRef,
		int $count,
		int $upperId,
	): string
	{
		$this->startSession();
		$selection = $this->readOwned($selectionRef, ($this->currentUserId)());
		if (
			$selection['purpose'] !== 'selection'
			|| ($selection['snapshotRef'] ?? null) !== $snapshotRef
			|| $count <= 0
			|| $upperId <= 0
		)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		unset(
			$selection['ids'],
			$selection['preparationAfterId'],
			$selection['preparationCount'],
			$selection['preparationOffset'],
		);
		$selection['purpose'] = 'operation';
		$selection['snapshotOffset'] = 0;
		$selection['upperId'] = $upperId;
		$selection['count'] = $count;
		$selection['state'] = 'prepared';
		$selection['position'] = 0;
		$selection['afterId'] = 0;
		$selection['deleted'] = 0;
		$selection['skipped'] = 0;
		$selection['failed'] = 0;
		$selection['reasons'] = [];
		$this->writeOperation($selectionRef, $selection);

		return $selectionRef;
	}

	public function readSnapshot(string $snapshotRef, int $offset, int $limit): array
	{
		return $this->snapshots->read($snapshotRef, $offset, $limit);
	}

	public function deleteSnapshot(string $snapshotRef): void
	{
		$this->snapshots->delete($snapshotRef);
	}

	public function writeStepCheckpoint(string $snapshotRef, string $stepRef, string $state, array $payload): void
	{
		$this->snapshots->writeStepCheckpoint($snapshotRef, $stepRef, $state, $payload);
	}

	public function readStepCheckpoint(string $snapshotRef, string $stepRef): ?array
	{
		return $this->snapshots->readStepCheckpoint($snapshotRef, $stepRef);
	}

	public function withOperationLock(string $operationRef, callable $callback): array
	{
		if ($this->operationLocked)
		{
			throw new \RuntimeException('BUSY');
		}
		$this->startSession();
		$lockKey = $this->getLockKey();
		if (isset(self::$locks[$lockKey]))
		{
			throw new \RuntimeException('BUSY');
		}
		$operation = $this->readOwned($operationRef, ($this->currentUserId)());
		if ($operation['purpose'] !== 'operation')
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$confirmedSnapshotRef = is_string($operation['snapshotRef'] ?? null)
			? $operation['snapshotRef']
			: null
		;
		$confirmedLastStepRef = is_string($operation['lastStepRef'] ?? null)
			? $operation['lastStepRef']
			: null
		;
		$confirmedTerminalState = in_array(
			$operation['state'] ?? null,
			['completed', 'cancelled', 'failed'],
			true,
		);
		if (($operation['state'] ?? null) === 'prepared')
		{
			$protected = 0;
			$now = ($this->clock)();
			foreach ($this->getContexts() as $ref => $context)
			{
				if ($ref !== $operationRef && !$this->isExpired($context, $now) && !$this->isReplaceable($context))
				{
					$protected++;
				}
			}
			if ($protected >= self::MAX_PROTECTED_OPERATIONS)
			{
				throw new \RuntimeException('BUSY');
			}
		}
		$this->operationLocked = true;
		$this->lockedRef = $operationRef;
		self::$locks[$lockKey] = true;
		try
		{
			return $callback($operation);
		}
		finally
		{
			try
			{
				if ($confirmedTerminalState)
				{
					unset($operation['snapshotRef'], $operation['snapshotOffset']);
				}
				$this->writeOperation($operationRef, $operation);
				$this->session->save();
				if ($confirmedSnapshotRef !== null && $confirmedLastStepRef !== null)
				{
					$this->snapshots->deleteStepCheckpoint($confirmedSnapshotRef, $confirmedLastStepRef);
				}
				if ($confirmedSnapshotRef !== null && $confirmedTerminalState)
				{
					$this->snapshots->delete($confirmedSnapshotRef);
				}
			}
			finally
			{
				$this->operationLocked = false;
				$this->lockedRef = null;
				unset(self::$locks[$lockKey]);
			}
		}
	}

	public function supportsCheckpoint(): bool
	{
		$handler = $this->session->getSessionHandler();

		return $handler instanceof AbstractSessionHandler
			&& !($handler instanceof StrictSessionHandler)
			&& !($handler instanceof NullSessionHandler);
	}

	public function checkpoint(string $operationRef, array $operation): void
	{
		if (!$this->operationLocked || $this->lockedRef !== $operationRef || !$this->session->isStarted())
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$this->writeOperation($operationRef, $operation);
		if (!$this->supportsCheckpoint())
		{
			return;
		}
		$encoded = ($this->encodeSession)();
		// Closing and restarting the same session would reacquire a non-reentrant handler lock.
		if ($encoded === false || !$this->session->getSessionHandler()->write($this->session->getId(), $encoded))
		{
			throw new \RuntimeException('OPERATION_FAILED');
		}
	}

	private function writeOperation(string $ref, array $operation): void
	{
		$contexts = $this->getContexts();
		$operation['touchedAt'] = ($this->clock)();
		$contexts[$ref] = $operation;
		$this->session->set(self::SESSION_KEY, $contexts);
	}

	private function startSession(): void
	{
		if (
			(defined('BX_SECURITY_SESSION_READONLY') && BX_SECURITY_SESSION_READONLY)
			|| (defined('BX_SECURITY_SESSION_VIRTUAL') && BX_SECURITY_SESSION_VIRTUAL)
			|| $this->session instanceof KernelSession
			|| $this->session->getSessionHandler() instanceof NullSessionHandler
		)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		if (!$this->session->isStarted() && $this->session->start() === false)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		if (!$this->session->isStarted())
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
	}

	private function readOwned(string $ref, int $userId): array
	{
		$context = $this->getContexts()[$ref] ?? null;
		if (!is_array($context) || $userId <= 0 || ($context['userId'] ?? null) !== $userId)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		if (!isset($context['touchedAt']) || !is_int($context['touchedAt']))
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		if ($ref !== $this->lockedRef && $this->isExpired($context, ($this->clock)()))
		{
			throw new \RuntimeException('CONTEXT_EXPIRED');
		}

		return $context;
	}

	private function issue(
		string $purpose,
		array $data,
		?string $preservedRef = null,
		?string $replacedRef = null,
	): string
	{
		$this->startSession();
		if ($this->operationLocked || isset(self::$locks[$this->getLockKey()]))
		{
			throw new \RuntimeException('BUSY');
		}
		$now = ($this->clock)();
		$sourceRef = $preservedRef ?? $replacedRef;
		$contexts = $this->getContexts();
		foreach ($contexts as $ref => $context)
		{
			if ($ref !== $this->lockedRef && $ref !== $sourceRef && $this->isExpired($context, $now))
			{
				$this->deleteContextSnapshot($context);
				unset($contexts[$ref]);
			}
		}
		if ($sourceRef !== null)
		{
			$contexts[$sourceRef]['touchedAt'] = $now;
		}
		while (count($contexts) >= self::MAX_CONTEXTS)
		{
			$victim = null;
			if ($replacedRef !== null && isset($contexts[$replacedRef]) && $this->isReplaceable($contexts[$replacedRef]))
			{
				$victim = $replacedRef;
			}
			else
			{
				foreach ($contexts as $ref => $context)
				{
					if ($ref === $preservedRef || $ref === $this->lockedRef || !$this->isReplaceable($context))
					{
						continue;
					}
					if (
						$victim === null
						|| [$context['touchedAt'], $context['createdAt'], $ref]
							< [$contexts[$victim]['touchedAt'], $contexts[$victim]['createdAt'], $victim]
					)
					{
						$victim = $ref;
					}
				}
			}
			if ($victim === null)
			{
				throw new \RuntimeException('BUSY');
			}
			$this->deleteContextSnapshot($contexts[$victim]);
			unset($contexts[$victim]);
		}
		do
		{
			$ref = $purpose . '_' . bin2hex(random_bytes(32));
		}
		while (array_key_exists($ref, $contexts));
		$contexts[$ref] = $data + [
			'purpose' => $purpose,
			'createdAt' => $now,
			'touchedAt' => $now,
		];
		$this->session->set(self::SESSION_KEY, $contexts);

		return $ref;
	}

	private function getLockKey(): string
	{
		return $this->session->getId() ?: (string)spl_object_id($this->session);
	}

	private function isExpired(mixed $context, int $now): bool
	{
		if (!is_array($context) || !is_int($context['touchedAt'] ?? null))
		{
			return false;
		}
		$snapshotExpiresAt = is_string($context['snapshotRef'] ?? null)
			? SnapshotStore::getExpiresAt($context['snapshotRef'])
			: null
		;
		if ($snapshotExpiresAt !== null && $now >= $snapshotExpiresAt)
		{
			return true;
		}

		return $now - $context['touchedAt'] >= self::TTL;
	}

	private function isReplaceable(mixed $context): bool
	{
		if (
			!is_array($context)
			|| !is_int($context['createdAt'] ?? null)
			|| !is_int($context['touchedAt'] ?? null)
			|| !is_int($context['userId'] ?? null)
			|| $context['userId'] <= 0
			|| !is_string($context['gridId'] ?? null)
			|| $context['gridId'] === ''
			|| !is_array($context['filter'] ?? null)
		)
		{
			return false;
		}
		$purpose = $context['purpose'] ?? null;
		if ($purpose === 'render')
		{
			return !$this->hasExecutionFootprint($context) && is_array($context['visibleIds'] ?? null);
		}
		if (!is_string($context['renderRef'] ?? null) || !in_array($context['mode'] ?? null, ['explicit', 'filter'], true))
		{
			return false;
		}
		if ($purpose === 'selection')
		{
			return !$this->hasExecutionFootprint($context)
				&& is_array($context['ids'] ?? null)
			;
		}

		if ($purpose !== 'operation')
		{
			return false;
		}
		$state = $context['state'] ?? null;
		if ($state === 'completed' || $state === 'cancelled')
		{
			foreach (['armedStepRef', 'armedIds', 'nextStepRef', 'uncertain'] as $key)
			{
				if (array_key_exists($key, $context))
				{
					return false;
				}
			}
			if (array_key_exists('inFlight', $context) && $context['inFlight'] !== null)
			{
				return false;
			}

			if (!is_array($context['lastResponse'] ?? null) || ($context['lastResponse']['state'] ?? null) !== $state)
			{
				return false;
			}

			return $state === 'cancelled' || is_string($context['lastStepRef'] ?? null);
		}
		foreach (['inFlight', 'armedStepRef', 'armedIds', 'nextStepRef', 'lastStepRef', 'lastResponse', 'uncertain'] as $key)
		{
			if (array_key_exists($key, $context))
			{
				return false;
			}
		}

		return $state === 'prepared'
			&& is_string($context['snapshotRef'] ?? null)
			&& ($context['snapshotOffset'] ?? null) === 0
			&& is_int($context['upperId'] ?? null)
			&& $context['upperId'] > 0
			&& is_int($context['count'] ?? null)
			&& $context['count'] > 0
			&& ($context['afterId'] ?? null) === 0
			&& ($context['position'] ?? 0) === 0
			&& ($context['deleted'] ?? null) === 0
			&& ($context['skipped'] ?? null) === 0
			&& ($context['failed'] ?? null) === 0
			&& ($context['reasons'] ?? null) === []
		;
	}

	private function hasExecutionFootprint(array $context): bool
	{
		$footprints = [
			'state',
			'inFlight',
			'armedStepRef',
			'armedIds',
			'nextStepRef',
			'lastStepRef',
			'lastResponse',
			'uncertain',
		];
		foreach ($footprints as $key)
		{
			if (array_key_exists($key, $context))
			{
				return true;
			}
		}

		return false;
	}

	private function deleteContextSnapshot(mixed $context): void
	{
		if (is_array($context) && is_string($context['snapshotRef'] ?? null))
		{
			$this->snapshots->delete($context['snapshotRef']);
		}
	}

	private function getContexts(): array
	{
		return $this->session->get(self::SESSION_KEY) ?? [];
	}

	private function validateIds(array $ids, string $error): void
	{
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= 0)
			{
				throw new \RuntimeException($error);
			}
		}
		if (count(array_unique($ids)) !== count($ids))
		{
			throw new \RuntimeException($error);
		}
	}

	private function copyFilter(array $filter, int $depth = 0): array
	{
		if ($depth > 16)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$copy = [];
		foreach ($filter as $key => $value)
		{
			if (is_array($value))
			{
				$copy[$key] = $this->copyFilter($value, $depth + 1);
			}
			elseif (is_scalar($value) || $value === null)
			{
				$copy[$key] = $value;
			}
			else
			{
				throw new \RuntimeException('INVALID_CONTEXT');
			}
		}

		return $copy;
	}
}
