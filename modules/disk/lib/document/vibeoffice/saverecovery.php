<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Clients\RetainedRetirementClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\SaveRecoveryClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformSource;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookEventPolicy;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Psr\Log\LoggerInterface;

final class SaveRecovery
{
	public const PENDING_HOST_CODE = 'save_recovery_pending';

	// The saving screen has a thirty-second automatic retry cycle.
	private const COPY_WINDOW_MS = 15_000;
	// Leave time for the next poll, signed retirement and admission of the replacement room.
	private const REOPEN_RESERVE_MS = 6_000;

	private const RETRYABLE_REFUSALS = [
		'file_missing',
		'format_restricted',
		'file_too_large',
		'vibeoffice_file_too_large',
		'session_missing',
		'vibeoffice_lock_order',
		'vibeoffice_registry_failed',
	];

	public function __construct(
		private readonly DocumentStateRepository $repository = new DocumentStateRepository(),
		private readonly ?SavedFileDownloader $downloader = null,
		private readonly ?LoggerInterface $logger = null,
	)
	{
	}

	/** @param callable(): Result $validateAccess */
	public function tryRecover(
		DocumentSession $session,
		SaveRecoveryClientInterface $client,
		float $deadline,
		callable $validateAccess,
		bool $platformAlreadyRetired = false,
		?float $openingDeadline = null,
		bool $allowRetiredKeyWithoutCopy = true,
	): ?Result
	{
		$deadline = min($deadline, $openingDeadline ?? $deadline);
		if ($deadline <= hrtime(true) / 1e9)
		{
			return $this->waitForRetry();
		}
		if (!$session->isEdit() || $session->isVersion() || !$client->isTrustedTransport()
			|| DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock()
			|| !DeliveryTable::getEntity()->hasField('SAVE_RECOVERY_PERMIT'))
		{
			return null;
		}

		$key = HostDocumentKey::resolve($session);
		try
		{
			return $this->recover(
				$session, $key, $client, $deadline, $validateAccess, $platformAlreadyRetired, $openingDeadline,
				$allowRetiredKeyWithoutCopy,
			);
		}
		catch (OpeningBudgetExpired)
		{
			return $this->waitForRetry();
		}
		catch (\Throwable $exception)
		{
			$this->log('save_recovery_blocked', 'exception', $key, exception: $exception);

			return $this->waitForRetry();
		}
	}

	private function recover(
		DocumentSession $session,
		string $key,
		SaveRecoveryClientInterface $client,
		float $deadline,
		callable $validateAccess,
		bool $platformAlreadyRetired,
		?float $openingDeadline,
		bool $allowRetiredKeyWithoutCopy,
	): ?Result
	{
		$budget = OpeningBudget::until($deadline);
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$state = $this->repository->getByKey($key);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
		if (!$state || !HostDocumentKey::matchesSharedEditScope($state, $key)
			|| (int)$state['OBJECT_ID'] !== (int)$session->getObjectId()
			|| !in_array((int)$state['EDIT_FENCE_STATE'], [0, 1, 2], true)
			|| !$this->repository->isInCurrentNamespace($state))
		{
			return $this->blocked('state_unknown', $key);
		}

		$budget->requireTime();
		$access = $validateAccess();
		if (!$access->isSuccess())
		{
			$this->log('save_recovery_blocked', 'access_changed', $key);

			return $access;
		}
		$budget->requireTime();
		$record = SaveRecoveryReference::readCopyRecord($state);
		if ($platformAlreadyRetired && !$allowRetiredKeyWithoutCopy && $record === null)
		{
			return null;
		}
		if ((int)$state['EDIT_FENCE_STATE'] === 2)
		{
			return $this->waitForRetry();
		}
		if ($record !== null && ($platformAlreadyRetired || isset($record['refusedForcesaveIds'])))
		{
			// The retirement may have committed even if its response did not reach Disk.
			return $this->finishCopy($state, $record, $client, $deadline, $validateAccess);
		}
		if ($platformAlreadyRetired)
		{
			return $this->retireRetainedSave($state, $client, $deadline, $validateAccess, 'document_key_retired');
		}

		$response = $client->getSaveRecovery($key, $deadline);
		$budget->requireTime();
		if (!$response->isSuccess())
		{
			if ($this->isPermanentPlatformRefusal($response))
			{
				return $this->retireRetainedSave($state, $client, $deadline, $validateAccess, 'lookup_failed');
			}

			return $this->blocked('lookup_failed', $key, answer: $response);
		}
		$data = $response->getData();
		$platformState = $data['state'] ?? null;
		if ($platformState === 'pending' || ($platformState === 'clear' && $record === null))
		{
			return $this->waitForRetry();
		}
		$reference = SaveRecoveryReference::fromArray($data['recovery'] ?? null);
		$reason = $data['refusal_reason'] ?? null;
		$lastEditor = is_string($data['last_editor'] ?? null) ? $data['last_editor'] : null;
		if ($record !== null && $reference !== null
			&& SaveRecoveryReference::fromArray($record['receipt'])?->toArray() === $reference->toArray())
		{
			return $this->finishCopy($state, $record, $client, $deadline, $validateAccess);
		}
		$canSchedule = $platformState === 'ready' && ($data['reason'] ?? null) === 'save_refused'
			&& in_array($reason, self::RETRYABLE_REFUSALS, true);
		$canCopy = in_array($platformState, ['ready', 'conflict'], true)
			&& ($data['copy_available'] ?? null) === true
			&& (in_array($reason, self::RETRYABLE_REFUSALS, true)
				|| in_array($reason, ['validation', 'ssrf_blocked', 'stale_snapshot'], true));
		if ($record !== null || $reference === null || (!$canSchedule && !$canCopy))
		{
			$deliveryId = $reference?->deliveryId ?? $record['receipt']['delivery_id'] ?? $data['delivery_id'] ?? null;
			$stage = is_string($data['reason'] ?? null) ? $data['reason'] : 'copy_unavailable';

			return $this->retireRetainedSave(
				$state, $client, $deadline, $validateAccess, $stage, is_int($deliveryId) ? $deliveryId : null,
			);
		}

		$prepared = $this->prepareWithinBudget(
			$key, $budget,
			function (array $locked, ?File $file) use (
				$state, $session, $reference, $reason, $lastEditor, $validateAccess, $canSchedule, $canCopy, $client,
				$openingDeadline, $budget,
			): Result {
				if (!$this->matchesCopyScope($state, $locked, $file, $reference)
					|| SaveRecoveryReference::readCopyRecord($locked) !== null)
				{
					return (new Result())->setData(['retain' => 'reference_mismatch']);
				}
				$budget->requireTime();
				$access = $validateAccess();
				if (!$access->isSuccess())
				{
					return $access;
				}

				$delivery = $this->findRefusedDelivery($locked, $reference, $reason);
				if (!$delivery)
				{
					return (new Result())->setData(['retain' => 'reference_mismatch']);
				}

				$existing = self::readPermit($delivery);
				$previous = is_array($existing) && ($existing['activated'] ?? null) === true
					&& ($existing['state'] ?? null) === $this->stateIdentity($locked)
					? SaveRecoveryReference::fromArray($existing['reference'] ?? null)
					: null
				;
				$refusedAgain = $previous !== null && $previous->deliveryId === $reference->deliveryId
					&& $previous->snapshotSeq === $reference->snapshotSeq && $previous->placement() === $reference->placement()
					&& $previous->verdictId !== $reference->verdictId;
				$finalSave = $delivery['SOURCE'] === 'save';
				$refusedForcesaveIds = $this->repository->findRefusedForcesaveDebts($locked, $reference, $reason, $finalSave, $budget);
				if ($refusedForcesaveIds === null && ($this->repository->findTerminalDebt(
					$locked, $reference->deliveryId, $reference->placement(), budget: $budget,
				)['kind'] ?? null) === 'open_pending')
				{
					if (!$finalSave || !$canCopy)
					{
						return (new Result())->setData(['waitForOpen' => true]);
					}
					$released = (new SessionRegistry($this->repository))->refuseUnsentOpensForCopy($locked, $session, $budget);
					if (!$released->isSuccess())
					{
						return $released;
					}
					$refusedForcesaveIds = $this->repository->findRefusedForcesaveDebts($locked, $reference, $reason, true, $budget);
					if ($refusedForcesaveIds === null && ($this->repository->findTerminalDebt(
						$locked, $reference->deliveryId, $reference->placement(), budget: $budget,
					)['kind'] ?? null) === 'open_pending')
					{
						return (new Result())->setData(['waitForOpen' => true]);
					}
				}
				if ($refusedForcesaveIds === null || ($refusedForcesaveIds !== []
					&& (!$canCopy || !$client instanceof RetainedRetirementClientInterface || !$finalSave)))
				{
					return (new Result())->setData(['retain' => 'terminal_debt']);
				}
				$copyNeeded = !$canSchedule || $refusedAgain || $refusedForcesaveIds !== [];
				$owner = $this->findOwner($locked, $file, $reference, $copyNeeded && $canCopy ? $lastEditor : null);
				if ($owner === null && !$copyNeeded && $canCopy && $lastEditor !== null)
				{
					$owner = $this->findOwner($locked, $file, $reference, $lastEditor);
					$copyNeeded = true;
				}
				if ($owner === null)
				{
					return (new Result())->setData(['retain' => 'owner_missing']);
				}
				if ($copyNeeded)
				{
					if (!$canCopy)
					{
						return (new Result())->setData(['retain' => 'copy_unavailable']);
					}

					return $this->prepareCopy($delivery, $openingDeadline);
				}
				$permit = $this->buildPermit($locked, $reference, $reason);
				if ($existing !== null)
				{
					return $existing === $permit
						? new Result() : (new Result())->setData(['retain' => 'reference_mismatch']);
				}

				return DeliveryTable::update((int)$delivery['ID'], ['SAVE_RECOVERY_PERMIT' => Json::encode($permit)]);
			},
		);
		$budget->requireTime();
		if (!$prepared->isSuccess())
		{
			return $this->blocked('prepare_failed', $key, $reference->deliveryId, $prepared);
		}
		if (($prepared->getData()['waitForOpen'] ?? false) === true)
		{
			return $this->waitForRetry();
		}
		if (isset($prepared->getData()['retain']))
		{
			return $this->retireRetainedSave(
				$state, $client, $deadline, $validateAccess, $prepared->getData()['retain'], $reference->deliveryId,
			);
		}

		$access = $validateAccess();
		if (!$access->isSuccess())
		{
			return $access;
		}
		$budget->requireTime();
		if (isset($prepared->getData()['copyUntilMs']))
		{
			$until = $prepared->getData()['copyUntilMs'];
			Application::getInstance()->addBackgroundJob(new SaveRecoveryCopyJob(
				$key,
				function () use ($state, $key, $reference, $reason, $lastEditor, $client, $validateAccess, $until): ?Result {
					$copyDeadline = hrtime(true) / 1e9 + ($until / 1000 - microtime(true));
					$current = $this->repository->getByKey($key);
					if ($copyDeadline <= hrtime(true) / 1e9 || !$current || !$this->repository->isInCurrentNamespace($current)
						|| $this->stateIdentity($state) !== $this->stateIdentity($current)
						|| (int)$current['EDIT_FENCE_STATE'] === 2 || SaveRecoveryReference::readCopyRecord($current) !== null)
					{
						return null;
					}

					return $this->copyRetainedSave(
						$state, $reference, $reason, $client, $copyDeadline, $validateAccess, $until, $lastEditor,
					);
				},
			));

			return $this->waitForRetry();
		}
		$response = $client->scheduleSaveRecovery($key, $reference->toArray(), $deadline);
		if (!$response->isSuccess())
		{
			if ($this->isPermanentPlatformRefusal($response))
			{
				return $this->retireRetainedSave(
					$state, $client, $deadline, $validateAccess, 'replay_schedule_failed', $reference->deliveryId,
				);
			}

			return $this->blocked('replay_schedule_failed', $key, $reference->deliveryId, $response);
		}

		return in_array($response->getData()['state'] ?? null, ['pending', 'clear'], true)
			? $this->waitForRetry()
			: $this->blocked('replay_schedule_failed', $key, $reference->deliveryId);
	}

	private function prepareWithinBudget(string $key, OpeningBudget $budget, \Closure $prepare): Result
	{
		return $this->repository->withLockedDocument(
			$key,
			static function (array $state, ?File $file) use ($budget, $prepare): Result {
				$budget->requireTime();
				$result = $prepare($state, $file);
				// Expiry rolls back any provisional refusals and copy permit together.
				$budget->requireTime();

				return $result;
			},
			lockObject: true,
			deadline: $budget->deadlineForOpen(),
		);
	}

	/** An opening may renew an expired copy window. The delivery is locked. */
	private function prepareCopy(array $delivery, ?float $openingDeadline): Result
	{
		$raw = DeliveryTable::readRedeliveryId($delivery) === null ? ($delivery['SAVE_RECOVERY_PERMIT'] ?? '') : '';
		$permit = $raw === '' ? [] : json_decode($raw, true);
		$nowMs = (int)floor(microtime(true) * 1000);
		if (!is_array($permit) || ($raw !== '' && self::readPermit($delivery) === null
			&& array_keys($permit) !== ['copyUntilMs'])
			|| (array_key_exists('copyUntilMs', $permit) && (!is_int($permit['copyUntilMs'])
				|| $permit['copyUntilMs'] <= 0 || $permit['copyUntilMs'] > $nowMs + self::COPY_WINDOW_MS)))
		{
			return (new Result())->setData(['retain' => 'reference_mismatch']);
		}

		$until = $permit['copyUntilMs'] ?? null;
		$availableMs = $openingDeadline === null ? self::COPY_WINDOW_MS
			: max(0, (int)(($openingDeadline - hrtime(true) / 1e9) * 1000) - self::REOPEN_RESERVE_MS);
		if ($availableMs <= 0)
		{
			return (new Result())->setData(['waitForOpen' => true]);
		}
		if ($until === null || $until <= $nowMs)
		{
			$until = $nowMs + min(self::COPY_WINDOW_MS, $availableMs);
			$permit['copyUntilMs'] = $until;
			$saved = DeliveryTable::update((int)$delivery['ID'], ['SAVE_RECOVERY_PERMIT' => Json::encode($permit)]);
			if (!$saved->isSuccess())
			{
				return $saved;
			}
		}

		return (new Result())->setData(['copyUntilMs' => $until]);
	}

	private function copyWindowIsOpen(array $delivery, int $expectedUntil): bool
	{
		$until = json_decode($delivery['SAVE_RECOVERY_PERMIT'] ?? '', true)['copyUntilMs'] ?? null;
		$now = (int)floor(microtime(true) * 1000);

		return $until === $expectedUntil && $until > $now && $until <= $now + self::COPY_WINDOW_MS;
	}

	private function copyRetainedSave(
		array $state,
		SaveRecoveryReference $reference,
		string $reason,
		SaveRecoveryClientInterface $client,
		float $deadline,
		callable $validateAccess,
		int $copyUntilMs,
		?string $lastEditor,
	): ?Result
	{
		$key = $state['HOST_DOC_KEY'];
		$original = File::loadById((int)$state['OBJECT_ID']);
		if (!$original)
		{
			return $this->blocked('file_missing', $key, $reference->deliveryId);
		}
		$authorizeRetirement = function (array $locked, File $file) use (
			$state, $reference, $reason, $copyUntilMs, $validateAccess,
		): Result {
			$access = $validateAccess($locked, $file);
			if (!$access->isSuccess())
			{
				return $access;
			}
			if (!$this->matchesCopyScope($state, $locked, $file, $reference)
				|| !($delivery = $this->findRefusedDelivery($locked, $reference, $reason)))
			{
				return $this->mismatch();
			}

			return $this->copyWindowIsOpen($delivery, $copyUntilMs) ? $access : $this->copyStageFailure('copy_stage_deadline');
		};
		$response = $client->getSaveRecoveryCopy($key, $reference->toArray(), $deadline);
		if (!$response->isSuccess())
		{
			if ($this->isTemporaryCopyFailure($response))
			{
				$this->log('save_recovery_blocked', 'copy_offer_failed', $key, $reference->deliveryId, $response);

				return $this->waitForRetry();
			}
			$code = ($response->getErrors()[0] ?? null)?->getCode();
			if ($this->isPermanentPlatformRefusal($response) || $code === 'vibeoffice_save_recovery_invalid')
			{
				return $this->retireRetainedSave(
					$state, $client, $deadline, $validateAccess, 'copy_offer_failed', $reference->deliveryId,
					authorizeRequest: $authorizeRetirement,
				);
			}

			return $this->blocked('copy_offer_failed', $key, $reference->deliveryId, $response);
		}
		try
		{
			$staging = $this->stageRetainedSave($response->getData(), $original->getName(), $deadline);
		}
		catch (\Throwable $exception)
		{
			$this->log('save_recovery_blocked', 'copy_stage_failed', $key, $reference->deliveryId, exception: $exception);
			$staging = $this->copyStageFailure();
		}
		if (!$staging->isSuccess())
		{
			if ($this->isTemporaryCopyFailure($staging))
			{
				$stage = $staging->getErrors()[0]->getCode() === 'copy_stage_deadline'
					? 'copy_stage_deadline' : 'copy_stage_failed';
				$this->log('save_recovery_blocked', $stage, $key, $reference->deliveryId, $staging);

				return $this->waitForRetry();
			}

			return $this->retireRetainedSave(
				$state, $client, $deadline, $validateAccess, 'copy_stage_failed', $reference->deliveryId,
				authorizeRequest: $authorizeRetirement,
			);
		}
		$staged = $staging->getData();
		$canRetireCoveredForcesaves = $client instanceof RetainedRetirementClientInterface;

		$stored = null;
		$writingCopy = false;
		$writeResult = null;
		try
		{
			$stored = $this->repository->withLockedDocument(
				$key,
				function (array $locked, ?File $file) use (
					$state, $reference, $reason, $lastEditor, $staged, $validateAccess, $copyUntilMs, $canRetireCoveredForcesaves,
					&$writingCopy, &$writeResult,
				): Result {
					if (!$this->matchesCopyScope($state, $locked, $file, $reference)
						|| !($delivery = $this->findRefusedDelivery($locked, $reference, $reason)))
					{
						return $this->mismatch();
					}
					if (!$this->copyWindowIsOpen($delivery, $copyUntilMs))
					{
						return $this->copyStageFailure('copy_stage_deadline');
					}
					$finalSave = $delivery['SOURCE'] === 'save';
					$refusedForcesaveIds = $this->repository->findRefusedForcesaveDebts($locked, $reference, $reason, $finalSave);
					if ($refusedForcesaveIds === null
						|| ($refusedForcesaveIds !== [] && (!$finalSave || !$canRetireCoveredForcesaves)))
					{
						return $this->mismatch();
					}
					$access = $validateAccess();
					if (!$access->isSuccess())
					{
						return $access;
					}
					$record = SaveRecoveryReference::readCopyRecord($locked);
					if ($record !== null)
					{
						return SaveRecoveryReference::fromArray($record['receipt'])?->toArray() === $reference->toArray()
							? (new Result())->setData($record) : $this->mismatch();
					}
					$owner = $this->findOwner($locked, $file, $reference, $lastEditor);
					if (!$owner)
					{
						return (new Result())->addError(new Error(
							'The originating editor cannot read the saved document.', 'owner_missing',
						));
					}

					$writingCopy = true;

					return $writeResult = $this->repository->storeSaveRecoveryCopy(
						$locked, $file, $reference, $staged, $owner, $refusedForcesaveIds, CopyReason::fromRefusal($reason),
					);
				},
				lockObject: true,
				auditFileChanges: true,
				deadline: $deadline,
			);
		}
		finally
		{
			// The repository returns the callback's error only after a confirmed rollback.
			$rollbackConfirmed = $writeResult !== null && $stored === $writeResult && !$writeResult->isSuccess();
			if (!$writingCopy || $rollbackConfirmed)
			{
				try
				{
					\CFile::Delete((int)$staged['file']['ID']);
				}
				catch (\Throwable $exception)
				{
					$this->log(
						'save_recovery_blocked', 'staged_cleanup_failed', $key, $reference->deliveryId,
						exception: $exception,
					);
				}
			}
		}
		if (!$stored->isSuccess())
		{
			if ($writingCopy && !$rollbackConfirmed)
			{
				$this->log('save_recovery_blocked', 'copy_commit_unknown', $key, $reference->deliveryId);

				return $this->waitForRetry();
			}
			if ($this->isAccessFailure($stored))
			{
				return $this->blocked('access_changed', $key, $reference->deliveryId, $stored);
			}
			if ($this->isTemporaryCopyFailure($stored))
			{
				$stage = $stored->getErrors()[0]->getCode() === 'copy_stage_deadline' ? 'copy_stage_deadline' : 'copy_store_failed';
				$this->log('save_recovery_blocked', $stage, $key, $reference->deliveryId, $stored);

				return $this->waitForRetry();
			}
			$stage = match (($stored->getErrors()[0] ?? null)?->getCode())
			{
				ConflictCopyService::ERROR_QUOTA => 'copy_quota',
				'owner_missing' => 'owner_missing',
				default => 'copy_store_failed',
			};

			return $this->retireRetainedSave(
				$state, $client, $deadline, $validateAccess, $stage, $reference->deliveryId,
				authorizeRequest: $authorizeRetirement,
			);
		}
		if ($writingCopy)
		{
			$this->log('save_recovery_copy_stored', 'copy_stored', $key, $reference->deliveryId);
		}

		return $this->finishCopy($state, $stored->getData(), $client, $deadline, $validateAccess);
	}

	private function finishCopy(
		array $state,
		array $record,
		SaveRecoveryClientInterface $client,
		float $deadline,
		callable $validateAccess,
	): ?Result
	{
		$key = $state['HOST_DOC_KEY'];
		$deliveryId = $record['receipt']['delivery_id'];
		$access = $validateAccess();
		if (!$access->isSuccess())
		{
			return $this->blocked('access_changed', $key, $deliveryId, $access);
		}
		if (!$this->repository->hasSaveRecoveryCopy($record))
		{
			return $this->retireRetainedSave($state, $client, $deadline, $validateAccess, 'copy_missing', $deliveryId, $record);
		}
		$confirmed = $client->preserveSaveRecoveryCopy($key, $record['receipt'], $deadline);
		if ($confirmed->isSuccess() && ($confirmed->getData()['state'] ?? null) === 'pending')
		{
			return $this->waitForRetry();
		}
		if (!$confirmed->isSuccess() || ($confirmed->getData()['state'] ?? null) !== 'preserved'
			|| ($confirmed->getData()['copy_receipt'] ?? null) !== $record['receipt'])
		{
			if ($this->isPermanentPlatformRefusal($confirmed))
			{
				return $this->retireRetainedSave(
					$state, $client, $deadline, $validateAccess, 'copy_confirmation_failed', $deliveryId, $record,
				);
			}
			$this->log('save_recovery_blocked', 'copy_confirmation_failed', $key, $deliveryId, $confirmed);

			return $this->waitForRetry();
		}
		if (isset($record['refusedForcesaveIds']))
		{
			return $this->retireRetainedSave(
				$state, $client, $deadline, $validateAccess, 'copy_preserved', $deliveryId, $record, preserveCopy: true,
			);
		}

		$retired = $this->repository->retireAfterSaveRecoveryCopy($key, $record, $deadline, $validateAccess);
		if ($retired->isSuccess())
		{
			if (($retired->getData()['retired'] ?? null) === true)
			{
				$this->log('save_recovery_retired', 'copy_preserved', $key, $deliveryId);
			}

			return $this->waitForRetry();
		}
		if ($this->isAccessFailure($retired))
		{
			return $this->blocked('access_changed', $key, $deliveryId, $retired);
		}
		if (in_array(($retired->getErrors()[0] ?? null)?->getCode(), [
			'vibeoffice_state_failed', SaveRecoveryNotificationAgent::SCHEDULE_FAILED,
		], true))
		{
			$this->log('save_recovery_blocked', 'local_retirement_failed', $key, $deliveryId, $retired);

			return $this->waitForRetry();
		}

		return $this->retireRetainedSave(
			$state, $client, $deadline, $validateAccess, 'copy_retirement_failed', $deliveryId, $record,
		);
	}

	private function retireRetainedSave(
		array $state,
		SaveRecoveryClientInterface $client,
		float $deadline,
		callable $validateAccess,
		string $stage,
		?int $deliveryId = null,
		?array $copyRecord = null,
		bool $preserveCopy = false,
		?callable $authorizeRequest = null,
	): ?Result
	{
		$key = $state['HOST_DOC_KEY'];
		$copyRecord ??= SaveRecoveryReference::readCopyRecord($state);
		$deliveryId ??= $copyRecord['receipt']['delivery_id'] ?? null;
		if (!$client instanceof RetainedRetirementClientInterface)
		{
			return $this->blocked($stage, $key, $deliveryId);
		}

		$validated = $this->repository->checkRetainedSaveRetirement(
			$state, $deadline, $authorizeRequest ?? $validateAccess, $copyRecord,
		);
		if (!$validated->isSuccess())
		{
			return $this->blocked('retirement_scope_changed', $key, $deliveryId, $validated) ?? $this->waitForRetry();
		}
		if ($validated->getData()['retired'] || $deadline <= hrtime(true) / 1e9)
		{
			return $this->waitForRetry();
		}

		$receipt = $client->retireRetained($key, $deadline);
		$ids = $receipt->getData()['delivery_ids'] ?? null;
		$copyDeliveryIds = $preserveCopy ? [...$copyRecord['refusedForcesaveIds'], $deliveryId] : [];
		if (!$receipt->isSuccess() || ($receipt->getData()['host_doc_key'] ?? null) !== $key
			|| !TerminalProof::validRetainedDeliveryIds($ids) || array_diff($copyDeliveryIds, $ids) !== [])
		{
			$this->log('save_recovery_blocked', 'retirement_unconfirmed', $key, $deliveryId, $receipt);

			return $this->waitForRetry();
		}
		$retired = $this->repository->retireAfterRetainedSave(
			$state, $validated->getData()['content'], $deadline, $validateAccess, $copyRecord, $preserveCopy,
		);
		if (!$retired->isSuccess())
		{
			return $this->blocked('local_retirement_failed', $key, $deliveryId, $retired) ?? $this->waitForRetry();
		}
		if ($retired->getData()['retired'])
		{
			if ($deliveryId !== null && !in_array($deliveryId, $ids, true))
			{
				$ids[] = $deliveryId;
			}
			foreach (array_unique($ids) ?: [null] as $retainedDeliveryId)
			{
				$this->log('save_recovery_retired', $stage, $key, $retainedDeliveryId);
			}
		}

		return $this->waitForRetry();
	}

	private function stageRetainedSave(array $offer, string $name, float $deadline): Result
	{
		if ($deadline <= hrtime(true) / 1e9)
		{
			return $this->copyStageFailure('copy_stage_deadline');
		}
		$url = $offer['file_url'] ?? null;
		$size = $offer['size_bytes'] ?? null;
		$configuration = ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');
		$source = PlatformSource::current($configuration->getServer(), (string)$configuration->getWebhookSecret());
		if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || !$source->allowsFileUrl($url)
			|| parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
			|| !is_int($size) || $size <= 0)
		{
			return $this->copyStageFailure();
		}
		$downloader = $this->downloader ?? new SavedFileDownloader(static function (): HttpClient {
			$http = new Clients\SavedDownloadHttpClient();
			$http->setHeader('Accept-Encoding', 'identity');

			return $http;
		});
		$download = $downloader->download($url, $size, $deadline);
		if (!$download->isSuccess())
		{
			$diagnostic = SavedFileDownloader::failureDiagnostic($download);

			return $this->copyStageFailure(data: [
				'downloadFailure' => $diagnostic['download_failure'] ?? null,
				'observedHttpStatus' => $diagnostic['observed_http_status'] ?? null,
			]);
		}
		$tmp = $download->getData()['file'];
		try
		{
			$file = \CFile::MakeFileArray($tmp);
			if (!is_array($file) || (int)$file['size'] !== $size)
			{
				return $this->copyStageFailure();
			}
			$file['MODULE_ID'] = Driver::INTERNAL_MODULE_ID;
			$file['name'] = strlen($name) <= 255 ? $name : $file['name'];
			$file['type'] = TypeFile::normalizeMimeType($file['type'], $name);
			$fileId = (int)\CFile::SaveFile($file, Driver::INTERNAL_MODULE_ID, true, true);
			$staged = $fileId > 0 ? \CFile::GetFileArray($fileId) : false;
			$hash = $staged && hrtime(true) / 1e9 < $deadline ? (new SavedSnapshotHasher())->hash($fileId) : null;
			$expired = $deadline <= hrtime(true) / 1e9;
			if (!$hash?->isSuccess() || $expired)
			{
				if ($fileId > 0)
				{
					\CFile::Delete($fileId);
				}
				return $this->copyStageFailure($expired ? 'copy_stage_deadline' : 'copy_stage_failed');
			}

			return (new Result())->setData(['file' => $staged, 'sha256' => $hash->getData()['sha256']]);
		}
		finally
		{
			unlink($tmp);
		}
	}

	private function copyStageFailure(string $code = 'copy_stage_failed', array $data = []): Result
	{
		return (new Result())->addError(new Error('Could not stage the retained save.', $code, $data));
	}

	private function matchesCopyScope(
		array $state,
		array $locked,
		?File $file,
		SaveRecoveryReference $reference,
	): bool
	{
		return $file && !$file->isDeleted()
			&& (int)$file->getId() === (int)$state['OBJECT_ID']
			&& HostDocumentKey::matchesSharedEditScope($locked, $state['HOST_DOC_KEY'])
			&& $this->repository->isInCurrentNamespace($locked)
			&& $this->stateIdentity($locked) === $this->stateIdentity($state)
			&& in_array((int)$locked['EDIT_FENCE_STATE'], [0, 1], true)
			&& $this->repository->matchesTerminalPlacement($locked, $reference->placement());
	}

	private function findOwner(array $state, File $file, SaveRecoveryReference $reference, ?string $lastEditor): ?int
	{
		return (new CopyOwner($this->repository))->resolve(
			$state, $file, $lastEditor, $reference->editorKey, $reference->rev,
		);
	}

	private function findRefusedDelivery(array $state, SaveRecoveryReference $reference, string $reason): ?array
	{
		$namespaces = $this->repository->currentNamespaceValues();
		if (!$namespaces)
		{
			return null;
		}
		$row = DocumentStateRepository::fetchForUpdate(
			DeliveryTable::queryCanonicalSaves()->setSelect(['*'])
				->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])->whereIn('NAMESPACE', $namespaces)
				->where('DELIVERY_ID', $reference->deliveryId)->setLimit(1),
		);

		return $row && $this->matchesRefusedDelivery($row, $reference, $reason) ? $row : null;
	}

	/** The delivery mutex is held by the webhook dispatcher. */
	public function activate(array $delivery, array $payload): Result
	{
		$key = $delivery['HOST_DOC_KEY'];
		if (!is_string($key) || $key === '')
		{
			return $this->mismatch();
		}

		return $this->repository->withLockedDocument(
			$key,
			function (array $state) use ($delivery, $payload): Result {
				$row = DocumentStateRepository::fetchForUpdate(
					DeliveryTable::query()->setSelect(['*'])->where('ID', (int)$delivery['ID']),
				);
				$permit = $this->findDeliveryPermit($row, $payload);
				if ($permit === null)
				{
					return $this->mismatch();
				}
				if ($permit['activated']
					&& in_array($row['STATUS'], [DeliveryTable::STATUS_APPLIED, DeliveryTable::STATUS_DONE], true)
					&& $row['OUTCOME'] === DeliveryTable::OUTCOME_APPLIED)
				{
					return $this->hasAppliedProof($row) ? new Result() : $this->mismatch();
				}
				if (!$this->matchesPermitScope($state, $row, $permit))
				{
					return $this->mismatch();
				}
				$reference = SaveRecoveryReference::fromArray($permit['reference']);
				if ($permit['activated'])
				{
					return new Result();
				}
				if ($reference === null || !$this->matchesRefusedDelivery($row, $reference, $permit['reason']))
				{
					return $this->mismatch();
				}

				$permit['activated'] = true;

				return DeliveryTable::update((int)$row['ID'], [
					'SAVE_RECOVERY_PERMIT' => Json::encode($permit),
					'STATUS' => (int)$row['STAGED_FILE_ID'] > 0
						? DeliveryTable::STATUS_STAGED : DeliveryTable::STATUS_PENDING,
					'OUTCOME' => null,
					'REASON' => DeliveryTable::REASON_SAVE_RECOVERY,
					'RESULT_OBJECT_ID' => null,
					'RESULT_VERSION_ID' => null,
					'RESULT_CONTENT_VERSION' => null,
					'NOTIFIED' => 0,
				]);
			},
		);
	}

	public function matchesPermit(array $state, ?array $delivery, array $payload): bool
	{
		$permit = $this->findDeliveryPermit($delivery, $payload);

		return ($permit['activated'] ?? false) === true && $this->matchesPermitScope($state, $delivery, $permit);
	}

	private function matchesPermitScope(array $state, array $delivery, array $permit): bool
	{
		$reference = SaveRecoveryReference::fromArray($permit['reference']);

		return $reference !== null
			&& HostDocumentKey::matchesSharedEditScope($state, $delivery['HOST_DOC_KEY'])
			&& in_array((int)$state['EDIT_FENCE_STATE'], [0, 1], true)
			&& SaveRecoveryReference::readCopyRecord($state) === null
			&& $this->repository->isInCurrentNamespace($state)
			&& $permit['state'] === $this->stateIdentity($state)
			&& $this->repository->matchesTerminalPlacement($state, $reference->placement());
	}

	private function findDeliveryPermit(?array $delivery, array $payload): ?array
	{
		if (!$delivery || $delivery['EVENT'] !== WebhookProcessor::EVENT_SAVED
			|| ($payload['host_doc_key'] ?? null) !== $delivery['HOST_DOC_KEY']
			|| ($payload['source'] ?? null) !== 'save'
			|| !in_array($payload['session_finalization'] ?? null, [
				WebhookEventPolicy::FINALIZATION_SEPARATE, WebhookEventPolicy::FINALIZATION_THIS_EVENT,
			], true)
			|| ($payload['origin_unknown'] ?? false) !== false)
		{
			return null;
		}
		$reference = SaveRecoveryReference::fromWebhook((int)$delivery['DELIVERY_ID'], $payload);
		$permit = self::readPermit($delivery);

		return $reference !== null && $reference->snapshotSeq === (int)$delivery['SNAPSHOT_SEQ']
			&& $reference->toArray() === ($permit['reference'] ?? null)
			? $permit : null;
	}

	private static function readPermit(array $delivery): ?array
	{
		$permit = json_decode($delivery['SAVE_RECOVERY_PERMIT'] ?? '', true);
		if (!is_array($permit))
		{
			return null;
		}
		unset($permit['copyUntilMs']);

		return is_bool($permit['activated'] ?? null) && is_string($permit['reason'] ?? null)
			&& is_array($permit['reference'] ?? null) && is_array($permit['state'] ?? null)
			? $permit : null;
	}

	public function hasAppliedProof(array $delivery): bool
	{
		$key = $delivery['HOST_DOC_KEY'];
		$state = $this->repository->getByKey($key);
		$receipt = $this->repository->getSnapshot($key, (int)$delivery['SNAPSHOT_SEQ']);

		return $state && $receipt
			&& (int)$receipt['DELIVERY_ID'] === (int)$delivery['DELIVERY_ID']
			&& (int)$receipt['RESULT_OBJECT_ID'] > 0
			&& (int)$receipt['RESULT_OBJECT_ID'] === (int)$state['OBJECT_ID']
			&& (int)$receipt['RESULT_OBJECT_ID'] === (int)$delivery['RESULT_OBJECT_ID']
			&& $receipt['RESULT_VERSION_ID'] === $delivery['RESULT_VERSION_ID']
			&& $receipt['RESULT_CONTENT_VERSION'] !== null
			&& $receipt['RESULT_CONTENT_VERSION'] === $delivery['RESULT_CONTENT_VERSION']
			&& preg_match('/^[a-f0-9]{64}$/D', $receipt['CONTENT_SHA256'] ?? '') === 1;
	}

	private function matchesRefusedDelivery(array $row, SaveRecoveryReference $reference, string $reason): bool
	{
		return (int)$row['DELIVERY_ID'] === $reference->deliveryId
			&& (int)$row['SNAPSHOT_SEQ'] === $reference->snapshotSeq
			&& $row['STATUS'] === DeliveryTable::STATUS_DONE
			&& $row['OUTCOME'] === ($reason === 'stale_snapshot'
				? DeliveryTable::OUTCOME_IGNORED : DeliveryTable::OUTCOME_REFUSED)
			&& $row['REASON'] === $reason
			&& (int)$row['RESULT_OBJECT_ID'] === 0
			&& $row['RESULT_VERSION_ID'] === null
			&& $row['RESULT_CONTENT_VERSION'] === null;
	}

	private function buildPermit(array $state, SaveRecoveryReference $reference, string $reason): array
	{
		return [
			'state' => $this->stateIdentity($state),
			'reference' => $reference->toArray(),
			'reason' => $reason,
			'activated' => false,
		];
	}

	private function stateIdentity(array $state): array
	{
		return [
			(int)$state['ID'],
			(int)$state['OBJECT_ID'],
			(string)$state['NAMESPACE'],
			(string)$state['CONTENT_GENERATION'],
		];
	}

	private function isPermanentPlatformRefusal(Result $answer): bool
	{
		$data = ($answer->getErrors()[0] ?? null)?->getCustomData();
		if (!is_array($data) || ($data['responseVerified'] ?? null) !== true)
		{
			return false;
		}
		$status = $data['httpStatus'] ?? null;

		return in_array($status, [404, 409, 413, 422], true)
			|| ($status === 410 && ($data['platformCode'] ?? null) === 'document_key_retired');
	}

	private function isTemporaryCopyFailure(Result $answer): bool
	{
		$error = $answer->getErrors()[0] ?? null;
		$code = $error?->getCode();
		$data = $error?->getCustomData();
		$status = $data['observedHttpStatus'] ?? $data['httpStatus'] ?? $code;
		$downloadFailure = $data['downloadFailure'] ?? null;

		// The gateway can send HTTP 200 and then lose the connection before all bytes arrive.
		return ($status === 200 && $downloadFailure === SavedFileDownloader::FAILURE_CONTENT_LENGTH)
			|| in_array($downloadFailure, [SavedFileDownloader::FAILURE_TRANSPORT, SavedFileDownloader::FAILURE_DEADLINE], true)
			|| (is_int($status) && $status >= 500 && $status <= 599)
			|| in_array($code, [
				'vibeoffice_transport_unknown', 'vibeoffice_open_deadline', 'vibeoffice_lock_timeout', 'copy_stage_deadline',
			], true);
	}

	private function isAccessFailure(Result $answer): bool
	{
		return in_array(($answer->getErrors()[0] ?? null)?->getCode(), [
			'open_access_revoked', 'open_identity_mismatch', 'vibeoffice_session_closed',
		], true);
	}

	private function blocked(string $stage, string $key, ?int $deliveryId = null, ?Result $answer = null): ?Result
	{
		$this->log('save_recovery_blocked', $stage, $key, $deliveryId, $answer);
		if ($answer !== null && $this->isAccessFailure($answer))
		{
			return $answer;
		}
		$code = ($answer?->getErrors()[0] ?? null)?->getCode();

		return in_array($code, [
			'vibeoffice_transport_unknown', 'vibeoffice_open_deadline', 'vibeoffice_lock_timeout', 408, 502, 503, 504,
		], true) ? $this->waitForRetry() : null;
	}

	private function log(
		string $code,
		string $stage,
		string $key,
		?int $deliveryId = null,
		?Result $answer = null,
		?\Throwable $exception = null,
	): void
	{
		try
		{
			$data = ($answer?->getErrors()[0] ?? null)?->getCustomData();
			$data = is_array($data) ? $data : [];
			$level = $code === 'save_recovery_blocked' || ($code === 'save_recovery_retired' && $stage !== 'copy_preserved')
				? 'warning' : 'info';
			($this->logger ?? LoggerProvider::get('disk.vibeoffice.state'))->log($level, 'vibeoffice state', [
				'operation' => 'save_recovery',
				'code' => $code,
				'stage' => $stage,
				'delivery_id' => $deliveryId,
				'httpStatus' => $data['httpStatus'] ?? $data['observedHttpStatus'] ?? null,
				'platformCode' => $data['platformCode'] ?? null,
				'exception_class' => $exception === null ? null : $exception::class,
				'document_correlation_id' => DiagnosticContext::documentCorrelationId($key),
			]);
		}
		catch (\Throwable)
		{
			// Diagnostics must not change the recovery result.
		}
	}

	private function mismatch(): Result
	{
		return (new Result())->addError(new Error(
			'The saved recovery authorization does not match the retained delivery.',
			'vibeoffice_save_recovery_mismatch',
		));
	}

	private function waitForRetry(): Result
	{
		return (new Result())->addError(new Error(
			'Waiting for the retained save to be applied.',
			OpenFailureCode::InProgress->value,
			['retryAfter' => 2, 'hostCode' => self::PENDING_HOST_CODE],
		));
	}
}
