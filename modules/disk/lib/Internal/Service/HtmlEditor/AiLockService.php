<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\HtmlEditor;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\UnifiedLink\BaseObjectResolver;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Internal\Service\Quota\PersonalQuotaService;
use Bitrix\Disk\Internal\Service\Quota\UsageNotReadyException;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\Result;
use Throwable;

final class AiLockService
{
	private const TTL = 600;

	public const ERROR_LOCKED = 'html_ai_locked';
	public const ERROR_UNAVAILABLE = 'html_ai_lock_unavailable';
	public const ERROR_INVALID_OPERATION = 'html_ai_invalid_operation';
	public const EVENT_SET = 'onHtmlAiLockSet';
	public const EVENT_REMOVED = 'onHtmlAiLockRemoved';

	private readonly PersistentStorageInterface $storage;
	private readonly \Closure $clock;
	private ?PersonalQuotaService $quotaService;

	public function __construct(
		?PersistentStorageInterface $storage = null,
		?callable $clock = null,
		?PersonalQuotaService $quotaService = null,
	)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
		$this->clock = $clock !== null ? $clock(...) : static fn(): int => time();
		$this->quotaService = $quotaService;
	}

	public static function isValidOperationId(string $operationId): bool
	{
		return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $operationId) === 1;
	}

	public function getSnapshot(int $realFileId): ?array
	{
		$lock = $this->read($realFileId);

		return $lock === null ? null : $this->toSnapshot($lock);
	}

	public function lockForOperation(
		int $fileId,
		int $userId,
		int $chatId,
		string $operationId,
		?int $attachedObjectId = null,
		?string $uniqueCode = null,
	): Result
	{
		if ($userId <= 0 || $chatId <= 0 || !self::isValidOperationId($operationId))
		{
			return $this->error(self::ERROR_INVALID_OPERATION);
		}

		// The used size of a personal disk that was never counted is counted here, before the row of
		// the file is locked: the count walks the whole version history of the disk, and the section
		// below judges the quota by a ready counter only.
		if (!(new AuditTransaction(Application::getConnection()))->canStartRootTransaction())
		{
			return $this->error(self::ERROR_UNAVAILABLE);
		}
		$preparedUsage = $this->prepareQuotaUsage($fileId, $userId, $attachedObjectId, $uniqueCode);

		return $this->mutate($fileId, function (int $realFileId, AuditTransaction $transaction) use (
			$userId,
			$chatId,
			$operationId,
			$attachedObjectId,
			$uniqueCode,
			$preparedUsage,
		): Result {
			$access = $this->resolveAccess($realFileId, $userId, $attachedObjectId, $uniqueCode);
			if ($access instanceof Result)
			{
				return $access;
			}
			[$file, $securityContext, $attachedObject] = $access;
			$availabilityService = new AvailabilityService();

			$current = $this->read($realFileId);
			if ($current !== null)
			{
				if (!$availabilityService->canEdit($file, $securityContext, $attachedObject))
				{
					return $this->error('access_denied');
				}

				return $current['operationId'] === $operationId
					&& $current['chatId'] === $chatId
					&& $current['userId'] === $userId
					? $this->unchanged($current)
					: $this->error(self::ERROR_LOCKED);
			}

			try
			{
				$availability = $this->getQuotaService()->runWithPreparedUsage(
					static fn(): Result => $availabilityService->validate($file, $securityContext, $attachedObject),
					$preparedUsage,
				);
			}
			catch (UsageNotReadyException)
			{
				return $this->error(self::ERROR_UNAVAILABLE);
			}
			if (!$availability->isSuccess())
			{
				return $availability;
			}
			$lock = [
				'operationId' => $operationId,
				'chatId' => $chatId,
				'userId' => $userId,
				'expiresAt' => ($this->clock)() + self::TTL,
			];
			if (!$this->storage->set($this->key($realFileId), $lock, $lock['expiresAt'] - ($this->clock)()))
			{
				return $this->error(self::ERROR_UNAVAILABLE);
			}
			$this->publishAfterCommit($transaction, self::EVENT_SET, $realFileId, $lock);

			return (new Result())->setData(['changed' => true, 'aiLock' => $this->toSnapshot($lock)]);
		});
	}

	/**
	 * Counts the used size of the personal disk the file is written into when the quota would have
	 * to aggregate it, for a request that may lock the file at all: no AI lock yet, edit access.
	 * The cheap question goes first, so a ready counter or an unapplied quota costs no access check.
	 * A count that broke leaves nothing prepared, and the section refuses as retryable.
	 *
	 * @return array<int, int>
	 */
	private function prepareQuotaUsage(int $fileId, int $userId, ?int $attachedObjectId, ?string $uniqueCode): array
	{
		try
		{
			$file = $fileId > 0 ? File::loadById($fileId) : null;
			if (!$file)
			{
				return [];
			}
			$quotaService = $this->getQuotaService();
			$ownerId = $quotaService->findOwnerOfUncountedUsage($file->getRealObject()?->getStorage());
			$realFileId = (int)$file->getRealObjectId();
			if ($ownerId === null || $this->read($realFileId) !== null)
			{
				return [];
			}
			$access = $this->resolveAccess($realFileId, $userId, $attachedObjectId, $uniqueCode);
			if ($access instanceof Result)
			{
				return [];
			}
			[$realFile, $securityContext, $attachedObject] = $access;
			if (!(new AvailabilityService())->canEdit($realFile, $securityContext, $attachedObject))
			{
				return [];
			}

			return $quotaService->prepareUsage($ownerId);
		}
		catch (Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return [];
		}
	}

	/**
	 * @return array{0: File, 1: SecurityContext, 2: AttachedObject|null}|Result
	 */
	private function resolveAccess(
		int $realFileId,
		int $userId,
		?int $attachedObjectId,
		?string $uniqueCode,
	): array|Result
	{
		$file = File::loadById($realFileId);
		if (!$file || ($uniqueCode !== null && !AvailabilityService::matchesUniqueCode($file, $uniqueCode)))
		{
			return $this->error('access_denied');
		}
		$attachedObject = $attachedObjectId === null
			? null
			: BaseObjectResolver::resolveAttachedObject($file, AttachedObject::loadById($attachedObjectId, ['OBJECT']))
		;
		$securityContext = (new AvailabilityService())->getFreshSecurityContext($file, $userId, $uniqueCode !== null);
		if ($securityContext === null || ($attachedObjectId !== null && $attachedObject === null))
		{
			return $this->error('access_denied');
		}
		if ($attachedObject?->isSpecificVersion())
		{
			return $this->error('historical_version_not_editable');
		}

		return [$file, $securityContext, $attachedObject];
	}

	private function getQuotaService(): PersonalQuotaService
	{
		return $this->quotaService ??= ServiceLocator::getInstance()->get(PersonalQuotaService::class);
	}

	public function removeMatching(int $fileId, int $chatId, string $operationId): Result
	{
		if ($chatId <= 0 || !self::isValidOperationId($operationId))
		{
			return $this->error(self::ERROR_INVALID_OPERATION);
		}

		return $this->mutate($fileId, function (int $realFileId, AuditTransaction $transaction) use (
			$chatId,
			$operationId,
		): Result {
			$current = $this->read($realFileId);
			if ($current === null || $current['chatId'] !== $chatId || $current['operationId'] !== $operationId)
			{
				return $this->unchanged($current);
			}
			if (!$this->storage->delete($this->key($realFileId)))
			{
				return $this->error(self::ERROR_UNAVAILABLE);
			}
			$this->publishAfterCommit($transaction, self::EVENT_REMOVED, $realFileId, $current);

			return (new Result())->setData(['changed' => true, 'aiLock' => null]);
		});
	}

	private function mutate(int $fileId, callable $mutation): Result
	{
		$connection = Application::getConnection();
		$transaction = new AuditTransaction($connection);
		if (!$transaction->canStartRootTransaction())
		{
			return $this->error(self::ERROR_UNAVAILABLE);
		}
		$file = $fileId > 0 ? File::loadById($fileId) : null;
		if (!$file)
		{
			return $this->error('access_denied');
		}
		$realFileId = (int)$file->getRealObjectId();
		$result = $transaction->executeRoot(static function (AuditTransaction $owner) use (
			$connection,
			$realFileId,
			$mutation,
		): AuditTransactionOutcome {
			$table = ObjectTable::getTableName();
			$row = $connection->query("SELECT ID FROM {$table} WHERE ID = {$realFileId} FOR UPDATE")->fetch();
			$value = $row
				? $mutation($realFileId, $owner)
				: (new Result())->addError(new Error('access_denied', 'access_denied'));

			return $value->isSuccess()
				? AuditTransactionOutcome::success($value)
				: AuditTransactionOutcome::failure($value);
		});
		foreach ($result->getExceptions() as $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
		$value = $result->getOutcome()->getValue();

		return ($result->isSuccess() || $result->isRollbackConfirmed()) && $value instanceof Result
			? $value
			: $this->error(self::ERROR_UNAVAILABLE);
	}

	private function read(int $realFileId): ?array
	{
		$lock = $this->storage->get($this->key($realFileId));
		if ($lock === null)
		{
			return null;
		}
		if (
			!is_array($lock)
			|| !is_string($lock['operationId'] ?? null)
			|| !self::isValidOperationId($lock['operationId'])
			|| !is_int($lock['chatId'] ?? null) || $lock['chatId'] <= 0
			|| !is_int($lock['userId'] ?? null) || $lock['userId'] <= 0
			|| !is_int($lock['expiresAt'] ?? null)
		)
		{
			throw new \UnexpectedValueException('Invalid HTML AI lock state.');
		}

		return $lock['expiresAt'] > ($this->clock)() ? $lock : null;
	}

	private function publishAfterCommit(
		AuditTransaction $transaction,
		string $eventName,
		int $fileId,
		array $lock,
	): void
	{
		$payload = ['fileId' => $fileId] + $this->toSnapshot($lock);
		$transaction->addAfterConfirmedCommit(static function () use ($eventName, $payload): void {
			(new Event('disk', $eventName, $payload))->send();
		});
	}

	private function toSnapshot(array $lock): array
	{
		return [
			'operationId' => $lock['operationId'],
			'expiresAt' => gmdate('c', $lock['expiresAt']),
		];
	}

	private function unchanged(?array $lock): Result
	{
		return (new Result())->setData([
			'changed' => false,
			'aiLock' => $lock === null ? null : $this->toSnapshot($lock),
		]);
	}

	private function key(int $realFileId): string
	{
		return 'disk:html-ai-lock:' . $realFileId;
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
