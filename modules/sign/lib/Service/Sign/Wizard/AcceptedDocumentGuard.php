<?php

namespace Bitrix\Sign\Service\Sign\Wizard;

use Bitrix\Main;
use Bitrix\Main\Security\Random;
use Bitrix\Sign\Internal\Document\WizardOperationDocumentTable;
use Bitrix\Sign\Internal\Document\WizardOperationTable;
use Bitrix\Sign\Internal\DocumentTable;
use Bitrix\Sign\Internal\NodeSyncTable;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\Document\EntityType;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\Hr\NodeSyncStatus;

final class AcceptedDocumentGuard
{
	private const MUTATION_LEASE_SECONDS = 900;
	public const ERROR_DOCUMENT_ACCEPTED = 'SIGN_DOCUMENT_ACCEPTED_BY_WIZARD';
	public const ERROR_OPERATION_MISMATCH = 'SIGN_WIZARD_OPERATION_MISMATCH';
	public const ERROR_DEPARTMENT_SYNC_PENDING = 'SIGN_DEPARTMENT_SYNC_PENDING';
	public const ERROR_DOCUMENT_MUTATION_PENDING = 'SIGN_DOCUMENT_MUTATION_PENDING';
	public const ERROR_DOCUMENT_MUTATION_TOKEN_MISMATCH = 'SIGN_DOCUMENT_MUTATION_TOKEN_MISMATCH';
	public const ERROR_DOCUMENT_MUTATION_INVALID_DESCRIPTOR = 'SIGN_DOCUMENT_MUTATION_INVALID_DESCRIPTOR';
	public const ERROR_DOCUMENT_MUTATION_MANUAL_PENDING = 'SIGN_DOCUMENT_MUTATION_MANUAL_PENDING';

	private ?DocumentRepository $documentRepository;
	private ?\Closure $acceptedOperationResolver;
	private ?\Closure $documentLocker;
	private ?\Closure $unfinishedDepartmentSyncResolver;
	private ?\Closure $pendingMutationResolver;
	private ?\Closure $mutationStarter;
	private ?\Closure $mutationFinisher;
	private ?\Closure $mutationTokenResolver;
	private ?\Closure $profileMutationLocker;
	/** @var array<int, string> */
	private array $seamMutationTokens = [];

	public function __construct(
		?callable $acceptedOperationResolver = null,
		?callable $documentLocker = null,
		?callable $unfinishedDepartmentSyncResolver = null,
		?callable $pendingMutationResolver = null,
		?callable $mutationStarter = null,
		?callable $mutationFinisher = null,
		?callable $mutationTokenResolver = null,
		?callable $profileMutationLocker = null,
		?DocumentRepository $documentRepository = null,
	)
	{
		$this->documentRepository = $documentRepository;
		$this->acceptedOperationResolver = $acceptedOperationResolver !== null
			? \Closure::fromCallable($acceptedOperationResolver)
			: null;
		$this->documentLocker = $documentLocker !== null ? \Closure::fromCallable($documentLocker) : null;
		$this->unfinishedDepartmentSyncResolver = $unfinishedDepartmentSyncResolver !== null
			? \Closure::fromCallable($unfinishedDepartmentSyncResolver)
			: null;
		$this->pendingMutationResolver = $pendingMutationResolver !== null
			? \Closure::fromCallable($pendingMutationResolver)
			: null;
		$this->mutationStarter = $mutationStarter !== null ? \Closure::fromCallable($mutationStarter) : null;
		$this->mutationFinisher = $mutationFinisher !== null ? \Closure::fromCallable($mutationFinisher) : null;
		$this->mutationTokenResolver = $mutationTokenResolver !== null
			? \Closure::fromCallable($mutationTokenResolver)
			: null;
		$this->profileMutationLocker = $profileMutationLocker !== null
			? \Closure::fromCallable($profileMutationLocker)
			: null;
	}

	public function getProfileMutationLockId(int $userId): string
	{
		return hash('sha256', (string)$userId);
	}

	public function withProfileMutationLock(string $lockId, callable $callback): Main\Result
	{
		if (!preg_match('/^[a-f0-9]{64}$/D', $lockId))
		{
			return $this->invalidMutationDescriptorError();
		}
		if ($this->profileMutationLocker !== null)
		{
			$result = ($this->profileMutationLocker)($lockId, $callback);

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		$connection = Main\Application::getConnection();
		$lockName = 'sign_profile_' . substr($lockId, 0, 50);
		if (!$connection->lock($lockName, 5))
		{
			return $this->mutationPendingError();
		}
		try
		{
			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	public function isOrdinaryB2BDocument(int $documentId): bool
	{
		$identities = $this->getDocumentRepository()->listRawMutationIdentityByIds([$documentId]);

		return $this->isOrdinaryB2BIdentity($identities[$documentId] ?? null);
	}

	public function withOrdinaryB2BDocumentLocks(int $documentId, callable $callback): Main\Result
	{
		return $this->withinLocks([$documentId], null, $callback, true, true);
	}

	private function getDocumentRepository(): DocumentRepository
	{
		return $this->documentRepository ??= Container::instance()->getDocumentRepository();
	}

	private function isOrdinaryB2BIdentity(?array $identity): bool
	{
		if ($identity === null || ($identity['ENTITY_TYPE'] ?? null) !== EntityType::SMART)
		{
			return false;
		}
		$scenarioId = $this->normalizeRawIdentityInteger($identity['SCENARIO'] ?? null);
		$origin = $this->normalizeRawIdentityInteger($identity['CREATION_SOURCE_TYPE'] ?? null);
		if (!in_array($origin, [CreationSourceType::UNKNOWN->toInt(), CreationSourceType::BIZPROC->toInt()], true))
		{
			return false;
		}
		foreach (DocumentScenario::getB2BScenarios() as $scenario)
		{
			$knownScenarioId = $this->getDocumentRepository()->getScenarioIdByName($scenario);
			if ($knownScenarioId !== null && $scenarioId === $knownScenarioId)
			{
				return true;
			}
		}

		return false;
	}

	private function normalizeRawIdentityInteger(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value;
		}
		if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1)
		{
			$integer = (int)$value;

			return (string)$integer === $value ? $integer : null;
		}

		return null;
	}

	public function checkEditable(Document $document, bool $allowOrdinaryB2B = true): Main\Result
	{
		if (
			$document->id === null
			|| ($allowOrdinaryB2B && $this->isOrdinaryB2BDocument($document->id))
			|| $this->resolveAcceptedOperationId($document->id) === null
		)
		{
			return new Main\Result();
		}

		return $this->acceptedError();
	}

	/**
	 * The caller must hold the provider-company lock, which prevents a document from being accepted
	 * between this filter and the following document locks.
	 *
	 * @param list<int> $documentIds
	 *
	 * @return list<int>
	 */
	public function filterEditableDocumentIdsUnderProviderCompanyLock(array $documentIds): array
	{
		$documentIds = $this->normalizeIds($documentIds);
		$identities = $this->getDocumentRepository()->listRawMutationIdentityByIds($documentIds);

		return array_values(array_filter(
			$documentIds,
			fn(int $documentId): bool => $this->isOrdinaryB2BIdentity($identities[$documentId] ?? null)
				|| $this->resolveAcceptedOperationId($documentId) === null,
		));
	}

	/**
	 * @param list<int> $documentIds
	 */
	public function withDocumentLocks(array $documentIds, callable $callback): Main\Result
	{
		return $this->withinLocks($documentIds, null, $callback, true);
	}

	/**
	 * Runs a server-side continuation only for documents owned by the accepted operation.
	 *
	 * @param list<int> $documentIds
	 */
	public function withAcceptedDocumentLocks(
		int $wizardOperationId,
		array $documentIds,
		callable $callback,
	): Main\Result
	{
		if ($wizardOperationId < 1)
		{
			return $this->operationMismatchError();
		}

		return $this->withinLocks($documentIds, $wizardOperationId, $callback);
	}


	/**
	 * @param list<int> $documentIds
	 */
	public function withAcceptanceLocks(array $documentIds, callable $callback): Main\Result
	{
		return $this->withProviderCompanyLocksForDocuments($documentIds, fn(): Main\Result => $this->withinLocks(
			$documentIds,
			null,
			function() use ($documentIds, $callback): Main\Result {
			$documentIds = $this->normalizeIds($documentIds);
			if ($this->hasUnfinishedDepartmentSync($documentIds))
			{
				return (new Main\Result())->addError(new Main\Error(
					'Department synchronization is not finished',
					self::ERROR_DEPARTMENT_SYNC_PENDING,
				));
			}
			if ($this->hasPendingMutation($documentIds))
			{
				return (new Main\Result())->addError(new Main\Error(
					'Document mutation is not finished',
					self::ERROR_DOCUMENT_MUTATION_PENDING,
				));
			}

			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
			},
		));
	}

	public function withProviderCompanyLock(string $companyUid, callable $callback): Main\Result
	{
		if ($companyUid === '')
		{
			return (new Main\Result())->addError(new Main\Error('Company UID is empty'));
		}

		return $this->withProviderCompanyLocks([$companyUid], $callback);
	}

	/** @param array<string, int|string|null> $details */
	public function beginDocumentMutation(
		int $documentId,
		string $kind = DocumentMutationContext::KIND_GENERIC,
		array $details = [],
	): Main\Result
	{
		return $this->withinLocks(
			[$documentId],
			null,
			fn(): Main\Result => $this->startMutationLocked($documentId, $kind, null, $details),
		);
	}

	/** @param array<string, int|string|null> $details */
	public function beginDocumentMutationForWizardOperation(
		int $wizardOperationId,
		int $documentId,
		string $kind,
		array $details = [],
	): Main\Result
	{
		return $this->withAcceptedDocumentLocks(
			$wizardOperationId,
			[$documentId],
			fn(): Main\Result => $this->startMutationLocked(
				$documentId,
				$kind,
				$wizardOperationId,
				$details,
			),
		);
	}

	/** @param array<string, int|string|null> $details */
	private function startMutationLocked(
		int $documentId,
		string $kind,
		?int $wizardOperationId,
		array $details,
	): Main\Result
	{
		if (!DocumentMutationContext::isKindSupported($kind))
		{
			return (new Main\Result())->addError(new Main\Error('Invalid document mutation kind'));
		}
		$initialPhase = DocumentMutationContext::getInitialPhase($kind);
		if ($initialPhase === null)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid document mutation kind'));
		}
		$details = $this->normalizeMutationDetails($details);
		if ($details === null)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid document mutation context'));
		}
		$details['requestFingerprint'] = $this->makeRequestFingerprint($kind, $details);

		if ($this->mutationStarter !== null)
		{
			$result = ($this->mutationStarter)($documentId, $kind, $wizardOperationId, $details);
			if ($result instanceof Main\Result && $result->isSuccess())
			{
				$token = $result->getData()['token'] ?? null;
				if (is_string($token))
				{
					$this->seamMutationTokens[$documentId] = $token;
					$result->setData($result->getData() + [
						'context' => new DocumentMutationContext(
							$documentId,
							$token,
							$kind,
							$initialPhase,
							$wizardOperationId,
							$details,
						),
					]);
				}
			}

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		$row = DocumentTable::query()
			->setSelect(['MUTATION_TOKEN', 'MUTATION_STARTED_AT'])
			->where('ID', $documentId)
			->fetch()
		;
		if (!$row)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if (($row['MUTATION_TOKEN'] ?? null) !== null)
		{
			return $this->mutationPendingError();
		}

		$token = Random::getString(32, true);
		$updateResult = DocumentTable::update($documentId, [
			'MUTATION_TOKEN' => $token,
			'MUTATION_STARTED_AT' => new Main\Type\DateTime(),
			'MUTATION_KIND' => $kind,
			'MUTATION_PHASE' => $initialPhase,
			'MUTATION_OPERATION_ID' => $wizardOperationId,
			'MUTATION_CONTEXT' => $details,
		]);
		if (!$updateResult->isSuccess())
		{
			return $updateResult;
		}

		return (new Main\Result())->setData([
			'token' => $token,
			'context' => new DocumentMutationContext(
				$documentId,
				$token,
				$kind,
				$initialPhase,
				$wizardOperationId,
				$details,
			),
		]);
	}

	/** @param array<string, int|string|null> $requestedDetails */
	public function recoverDocumentMutation(
		int $documentId,
		callable $resolver,
		?string $requestedKind = null,
		array $requestedDetails = [],
	): Main\Result
	{
		$row = $this->readMutationRow($documentId);
		if (!$row || ($row['MUTATION_TOKEN'] ?? null) === null)
		{
			return (new Main\Result())->setData(['resolved' => true]);
		}
		$staleContext = $this->createMutationContext($documentId, $row);
		if ($staleContext === null)
		{
			return $this->invalidMutationDescriptorError();
		}
		if ($staleContext->phase === DocumentMutationContext::PHASE_MANUAL_PENDING)
		{
			return $this->manualPendingError();
		}
		$claim = $this->claimMutationRecovery($staleContext);
		if (!$claim->isSuccess())
		{
			return $claim;
		}
		/** @var DocumentMutationContext $recoveryContext */
		$recoveryContext = $claim->getData()['context'];
		$resolution = $resolver($documentId, $recoveryContext->token, $recoveryContext);
		if (!$resolution instanceof Main\Result || !$resolution->isSuccess())
		{
			$this->moveRecoveryToManualPending($recoveryContext);

			return $resolution instanceof Main\Result ? $resolution : $this->manualPendingError();
		}
		if (($resolution->getData()['resolved'] ?? false) === true)
		{
			$result = $this->finalizeDocumentMutationContext(
				$recoveryContext,
				static fn(): Main\Result => new Main\Result(),
			);
			if ($result->isSuccess())
			{
				$requestMatches = $this->doesRequestMatch(
					$recoveryContext,
					$requestedKind,
					$requestedDetails,
				);
				$result->setData(array_replace($resolution->getData(), [
					'resolved' => true,
					'completedRequest' => ($resolution->getData()['completedRequest'] ?? false) === true
						&& $requestMatches,
					'startRequestedMutation' => !$requestMatches,
				]));
			}

			return $result;
		}
		if (($resolution->getData()['retryAllowed'] ?? false) !== true)
		{
			$this->moveRecoveryToManualPending($recoveryContext);

			return $this->manualPendingError();
		}
		if (!$this->doesRequestMatch($recoveryContext, $requestedKind, $requestedDetails))
		{
			$result = $this->finalizeDocumentMutationContext(
				$recoveryContext,
				static fn(): Main\Result => new Main\Result(),
			);
			if ($result->isSuccess())
			{
				$result->setData(['resolved' => true, 'startRequestedMutation' => true]);
			}

			return $result;
		}

		$retryKind = $resolution->getData()['retryKind'] ?? $recoveryContext->kind;
		$retryPhase = $resolution->getData()['retryPhase'] ?? DocumentMutationContext::getInitialPhase($retryKind);
		$recoveryPhase = $recoveryContext->details['recoveryPhase'] ?? null;
		$restoresExactPhase = is_string($retryKind)
			&& is_string($retryPhase)
			&& is_string($recoveryPhase)
			&& $retryKind === $recoveryContext->kind
			&& $retryPhase === $recoveryPhase;
		$restoresInitialPhase = is_string($retryKind)
			&& is_string($retryPhase)
			&& $retryKind === $recoveryContext->kind
			&& $retryPhase === DocumentMutationContext::getInitialPhase($retryKind);
		$advancesPersistedStage = is_string($retryKind)
			&& is_string($retryPhase)
			&& is_string($recoveryPhase)
			&& DocumentMutationContext::canTransition(
				$recoveryContext->kind,
				$recoveryPhase,
				$retryKind,
				$retryPhase,
			);
		if (
			!is_string($retryKind)
			|| !is_string($retryPhase)
			|| !is_string($recoveryPhase)
			|| !DocumentMutationContext::isPhaseAllowed($retryKind, $retryPhase)
			|| (!$restoresExactPhase && !$restoresInitialPhase && !$advancesPersistedStage)
		)
		{
			$this->moveRecoveryToManualPending($recoveryContext);

			return $this->manualPendingError();
		}

		return $this->withDocumentMutationContextLocks(
			$recoveryContext,
			function() use ($documentId, $recoveryContext, $retryKind, $retryPhase): Main\Result {
				$details = $recoveryContext->details;
				unset($details['recoveryPhase']);
				$updateResult = DocumentTable::update($documentId, [
					'MUTATION_STARTED_AT' => new Main\Type\DateTime(),
					'MUTATION_KIND' => $retryKind,
					'MUTATION_PHASE' => $retryPhase,
					'MUTATION_CONTEXT' => $details,
				]);
				if (!$updateResult->isSuccess())
				{
					return $updateResult;
				}

				return (new Main\Result())->setData([
					'token' => $recoveryContext->token,
					'context' => new DocumentMutationContext(
						$documentId,
						$recoveryContext->token,
						$retryKind,
						$retryPhase,
						$recoveryContext->wizardOperationId,
						$details,
					),
				]);
			},
		);
	}

	public function withDocumentMutationContextLocks(
		DocumentMutationContext $context,
		callable $callback,
	): Main\Result
	{
		$write = function() use ($context, $callback): Main\Result {
			if (!$this->hasMutationToken($context->documentId, $context->token))
			{
				return $this->mutationTokenMismatchError();
			}

			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		};

		return $context->wizardOperationId === null
			? $this->withinLocks([$context->documentId], null, $write)
			: $this->withAcceptedDocumentLocks($context->wizardOperationId, [$context->documentId], $write);
	}

	public function markDocumentMutationUnknown(DocumentMutationContext $context): Main\Result
	{
		if ($this->mutationStarter !== null)
		{
			return new Main\Result();
		}

		return $this->withDocumentMutationContextLocks(
			$context,
			function() use ($context): Main\Result {
				$current = $this->getDocumentMutationContext($context->documentId);
				if (
					$current === null
					|| $current->kind !== $context->kind
					|| $current->phase !== $context->phase
					|| !DocumentMutationContext::canTransition(
						$context->kind,
						$context->phase,
						$context->kind,
						DocumentMutationContext::PHASE_UNKNOWN,
					)
				)
				{
					return $this->mutationTokenMismatchError();
				}

				return DocumentTable::update($context->documentId, [
					'MUTATION_PHASE' => DocumentMutationContext::PHASE_UNKNOWN,
				]);
			},
		);
	}

	public function transitionDocumentMutationPhase(
		DocumentMutationContext $context,
		string $phase,
	): Main\Result
	{
		if (!DocumentMutationContext::canTransition($context->kind, $context->phase, $context->kind, $phase))
		{
			return (new Main\Result())->addError(new Main\Error('Invalid document mutation phase'));
		}
		if ($this->mutationStarter !== null)
		{
			return new Main\Result();
		}

		return $this->withDocumentMutationContextLocks(
			$context,
			static fn(): Main\Result => DocumentTable::update($context->documentId, ['MUTATION_PHASE' => $phase]),
		);
	}

	public function transitionDocumentMutationStage(
		DocumentMutationContext $context,
		string $kind,
		string $phase,
		?callable $callback = null,
	): Main\Result
	{
		if (!DocumentMutationContext::canTransition($context->kind, $context->phase, $kind, $phase))
		{
			return (new Main\Result())->addError(new Main\Error('Invalid document mutation transition'));
		}

		return $this->withDocumentMutationContextLocks(
			$context,
			function() use ($context, $kind, $phase, $callback): Main\Result {
				if ($this->mutationStarter === null)
				{
					$current = $this->getDocumentMutationContext($context->documentId);
					if (
						$current === null
						|| $current->kind !== $context->kind
						|| $current->phase !== $context->phase
					)
					{
						return $this->mutationTokenMismatchError();
					}
				}

				$result = $callback === null ? new Main\Result() : $callback();
				$result = $result instanceof Main\Result ? $result : new Main\Result();
				if (!$result->isSuccess())
				{
					return $result;
				}
				if ($this->mutationStarter === null)
				{
					$update = DocumentTable::update($context->documentId, [
						'MUTATION_KIND' => $kind,
						'MUTATION_PHASE' => $phase,
					]);
					if (!$update->isSuccess())
					{
						return $update;
					}
				}

				return $result->setData($result->getData() + [
					'context' => new DocumentMutationContext(
						$context->documentId,
						$context->token,
						$kind,
						$phase,
						$context->wizardOperationId,
						$context->details,
					),
				]);
			},
		);
	}

	public function getDocumentMutationContext(int $documentId): ?DocumentMutationContext
	{
		$row = $this->readMutationRow($documentId);

		return $row === null ? null : $this->createMutationContext($documentId, $row);
	}

	/** @param array<string, int|string|null> $details */
	public function resumeManuallyResolvedMutation(
		int $documentId,
		string $kind,
		array $details,
	): Main\Result
	{
		$context = $this->getDocumentMutationContext($documentId);
		if (
			$context === null
			|| ($context->details['manualResolution'] ?? null) !== 'confirmed_applied'
		)
		{
			return $this->mutationPendingError();
		}
		$requestMatches = $this->doesRequestMatch($context, $kind, $details);
		if (
			$context->kind === DocumentMutationContext::KIND_MEMBER
			&& $context->phase === DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE
		)
		{
			$result = $this->finalizeDocumentMutationContext(
				$context,
				static fn(): Main\Result => new Main\Result(),
			);
			if ($result->isSuccess())
			{
				$result->setData([
					'completedRequest' => $requestMatches,
					'startRequestedMutation' => !$requestMatches,
				]);
			}

			return $result;
		}
		if (!$requestMatches)
		{
			return $this->mutationPendingError();
		}

		return $this->withDocumentMutationContextLocks(
			$context,
			static fn(): Main\Result => (new Main\Result())->setData(['context' => $context]),
		);
	}

	/** @param array<string, int|string|null> $details */
	public function updateDocumentMutationDetails(
		DocumentMutationContext $context,
		array $details,
	): Main\Result
	{
		$details = $this->normalizeMutationDetails(array_replace($context->details, $details));
		if ($details === null)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid document mutation context'));
		}

		return $this->withDocumentMutationContextLocks(
			$context,
			function() use ($context, $details): Main\Result {
				if ($this->mutationStarter === null)
				{
					$result = DocumentTable::update($context->documentId, [
						'MUTATION_STARTED_AT' => new Main\Type\DateTime(),
						'MUTATION_CONTEXT' => $details,
					]);
					if (!$result->isSuccess())
					{
						return $result;
					}
				}

				return (new Main\Result())->setData([
					'context' => new DocumentMutationContext(
						$context->documentId,
						$context->token,
						$context->kind,
						$context->phase,
						$context->wizardOperationId,
						$details,
					),
				]);
			},
		);
	}

	/** Runs one local write only while the caller owns the current mutation lease. */
	public function withDocumentMutationLocks(
		int $documentId,
		string $token,
		callable $callback,
	): Main\Result
	{
		return $this->withinLocks([$documentId], null, function() use ($documentId, $token, $callback): Main\Result {
			if (!$this->hasMutationToken($documentId, $token))
			{
				return $this->mutationTokenMismatchError();
			}

			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		});
	}

	public function withRawDocumentMutationTokenLocks(
		int $documentId,
		string $token,
		callable $callback,
	): Main\Result
	{
		$row = $this->readMutationRow($documentId);
		$operationId = isset($row['MUTATION_OPERATION_ID']) ? (int)$row['MUTATION_OPERATION_ID'] : null;
		$write = function() use ($documentId, $token, $callback): Main\Result {
			$row = $this->readMutationRow($documentId);
			if (!$row || !hash_equals((string)($row['MUTATION_TOKEN'] ?? ''), $token))
			{
				return $this->mutationTokenMismatchError();
			}
			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		};

		return $operationId === null
			? $this->withinLocks([$documentId], null, $write)
			: $this->withAcceptedDocumentLocks($operationId, [$documentId], $write);
	}

	/** Atomically runs the last local write and releases its mutation lease. */
	public function finalizeDocumentMutation(
		int $documentId,
		string $token,
		callable $callback,
	): Main\Result
	{
		return $this->withDocumentMutationLocks(
			$documentId,
			$token,
			function() use ($documentId, $token, $callback): Main\Result {
				$result = $callback();
				$result = $result instanceof Main\Result ? $result : new Main\Result();
				if (!$result->isSuccess())
				{
					return $result;
				}

				$finishResult = $this->finishMutationLocked($documentId, $token);
				if (!$finishResult->isSuccess())
				{
					$result->addErrors($finishResult->getErrors());
				}

				return $result;
			},
		);
	}

	public function finalizeDocumentMutationContext(
		DocumentMutationContext $context,
		callable $callback,
	): Main\Result
	{
		return $this->withDocumentMutationContextLocks(
			$context,
			function() use ($context, $callback): Main\Result {
				$result = $callback();
				$result = $result instanceof Main\Result ? $result : new Main\Result();
				if (!$result->isSuccess())
				{
					return $result;
				}

				$finishResult = $this->finishMutationLocked($context->documentId, $context->token);
				if (!$finishResult->isSuccess())
				{
					$result->addErrors($finishResult->getErrors());
				}

				return $result;
			},
		);
	}

	public function endDocumentMutation(int $documentId, string $token): Main\Result
	{
		return $this->finalizeDocumentMutation($documentId, $token, static fn(): Main\Result => new Main\Result());
	}

	/**
	 * @param list<int> $documentIds
	 */
	private function withinLocks(
		array $documentIds,
		?int $acceptedOperationId,
		callable $callback,
		bool $allowOrdinaryB2B = false,
		bool $requireOrdinaryB2B = false,
	): Main\Result
	{
		$documentIds = $this->normalizeIds($documentIds);
		if ($documentIds === [])
		{
			return (new Main\Result())->addError(new Main\Error('Document IDs are empty'));
		}

		if ($this->documentLocker !== null)
		{
			($this->documentLocker)($documentIds);

			return $this->runAfterLocks(
				$documentIds, $acceptedOperationId, $callback, $allowOrdinaryB2B, $requireOrdinaryB2B,
			);
		}

		$connection = Main\Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->lockDocuments($documentIds);
			$result = $this->runAfterLocks(
				$documentIds, $acceptedOperationId, $callback, $allowOrdinaryB2B, $requireOrdinaryB2B,
			);
			if ($result->isSuccess())
			{
				$connection->commitTransaction();
			}
			else
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (Main\DB\TransactionException)
				{
				}
			}

			return $result;
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (Main\DB\TransactionException)
			{
			}

			throw $exception;
		}
	}

	private function runAfterLocks(
		array $documentIds,
		?int $acceptedOperationId,
		callable $callback,
		bool $allowOrdinaryB2B = false,
		bool $requireOrdinaryB2B = false,
	): Main\Result
	{
		$identities = $allowOrdinaryB2B
			? $this->getDocumentRepository()->listRawMutationIdentityByIds($documentIds)
			: [];
		foreach ($documentIds as $documentId)
		{
			if ($allowOrdinaryB2B && $this->isOrdinaryB2BIdentity($identities[$documentId] ?? null))
			{
				continue;
			}
			if ($requireOrdinaryB2B)
			{
				return $this->operationMismatchError();
			}
			$actualOperationId = $this->resolveAcceptedOperationId($documentId);
			if ($acceptedOperationId === null && $actualOperationId !== null)
			{
				return $this->acceptedError();
			}
			if ($acceptedOperationId !== null && $actualOperationId !== $acceptedOperationId)
			{
				return $this->operationMismatchError();
			}
		}

		$result = $callback();

		return $result instanceof Main\Result ? $result : new Main\Result();
	}

	private function resolveAcceptedOperationId(int $documentId): ?int
	{
		if ($this->acceptedOperationResolver !== null)
		{
			return ($this->acceptedOperationResolver)($documentId);
		}

		$row = WizardOperationDocumentTable::query()
			->setSelect(['WIZARD_OPERATION_ID', 'SIGNING_STATE'])
			->where('DOCUMENT_ID', $documentId)
			->setLimit(1)
			->fetch()
		;
		if (!$row)
		{
			return null;
		}
		$operationId = (int)$row['WIZARD_OPERATION_ID'];
		if ((string)$row['SIGNING_STATE'] !== 'skipped')
		{
			return $operationId;
		}

		$operation = WizardOperationTable::query()
			->setSelect(['HAND_OUT_STATE', 'HAND_OUT_ID'])
			->where('ID', $operationId)
			->fetch()
		;
		if (!$operation)
		{
			return $operationId;
		}
		$handOutRegistered = (int)($operation['HAND_OUT_ID'] ?? 0) > 0;
		$handOutFinished = in_array((string)$operation['HAND_OUT_STATE'], ['skipped', 'done', 'error'], true);

		return $handOutRegistered || $handOutFinished ? null : $operationId;
	}

	/** @param list<int> $documentIds */
	private function hasUnfinishedDepartmentSync(array $documentIds): bool
	{
		if ($this->unfinishedDepartmentSyncResolver !== null)
		{
			return (bool)($this->unfinishedDepartmentSyncResolver)($documentIds);
		}

		return NodeSyncTable::query()
			->whereIn('DOCUMENT_ID', $documentIds)
			->whereNot('STATUS', NodeSyncStatus::Done->value)
			->setLimit(1)
			->fetchObject() !== null
		;
	}

	/** @param list<int> $documentIds */
	private function hasPendingMutation(array $documentIds): bool
	{
		if ($this->pendingMutationResolver !== null)
		{
			return (bool)($this->pendingMutationResolver)($documentIds);
		}

		return DocumentTable::query()
			->whereIn('ID', $documentIds)
			->whereNotNull('MUTATION_TOKEN')
			->setLimit(1)
			->fetchObject() !== null
		;
	}

	private function hasMutationToken(int $documentId, string $token): bool
	{
		if ($this->mutationTokenResolver !== null)
		{
			return (bool)($this->mutationTokenResolver)($documentId, $token);
		}
		if ($this->mutationStarter !== null)
		{
			return isset($this->seamMutationTokens[$documentId])
				&& hash_equals($this->seamMutationTokens[$documentId], $token);
		}

		$row = $this->readMutationRow($documentId);

		return $row && hash_equals((string)($row['MUTATION_TOKEN'] ?? ''), $token);
	}

	private function finishMutationLocked(int $documentId, string $token): Main\Result
	{
		if ($this->mutationFinisher !== null)
		{
			$result = ($this->mutationFinisher)($documentId, $token);
			if ($result instanceof Main\Result && $result->isSuccess())
			{
				unset($this->seamMutationTokens[$documentId]);
			}

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		return DocumentTable::update($documentId, [
			'MUTATION_TOKEN' => null,
			'MUTATION_STARTED_AT' => null,
			'MUTATION_KIND' => null,
			'MUTATION_PHASE' => null,
			'MUTATION_OPERATION_ID' => null,
			'MUTATION_CONTEXT' => null,
		]);
	}

	private function readMutationRow(int $documentId): ?array
	{
		$row = DocumentTable::query()
			->setSelect([
				'MUTATION_TOKEN',
				'MUTATION_STARTED_AT',
				'MUTATION_KIND',
				'MUTATION_PHASE',
				'MUTATION_OPERATION_ID',
				'MUTATION_CONTEXT',
			])
			->where('ID', $documentId)
			->fetch()
		;

		return $row ?: null;
	}

	private function createMutationContext(int $documentId, array $row): ?DocumentMutationContext
	{
		$token = $row['MUTATION_TOKEN'] ?? null;
		$kind = $row['MUTATION_KIND'] ?? null;
		$phase = $row['MUTATION_PHASE'] ?? null;
		$details = $row['MUTATION_CONTEXT'] ?? [];
		if (
			!is_string($token)
			|| !is_string($kind)
			|| !is_string($phase)
			|| !is_array($details)
			|| !DocumentMutationContext::isKindSupported($kind)
			|| !DocumentMutationContext::isPhaseAllowed($kind, $phase)
			|| $this->normalizeMutationDetails($details) === null
		)
		{
			return null;
		}

		return new DocumentMutationContext(
			$documentId,
			$token,
			$kind,
			$phase,
			isset($row['MUTATION_OPERATION_ID']) ? (int)$row['MUTATION_OPERATION_ID'] : null,
			$details,
		);
	}

	/** @param array<string, mixed> $details
	 * @return array<string, int|string|null>|null
	 */
	private function normalizeMutationDetails(array $details): ?array
	{
		$allowed = [
			'documentUid',
			'oldBlankId',
			'newBlankId',
			'diskFileId',
			'userId',
			'desiredStatus',
			'ownedFileId',
			'companyId',
			'hcmJobId',
			'expectedStatus',
			'effectsMask',
			'dateSignUntilTimestamp',
			'requestFingerprint',
			'recoveryPhase',
			'memberAction',
			'requestKey',
			'skipReuse',
			'copyBlocksFromPreviousBlank',
			'autoDetectType',
			'manualAuditId',
			'manualAuditStatus',
			'manualDecision',
			'manualNextKind',
			'manualNextPhase',
			'manualResolution',
			'profileEffectKey',
			'profileEffectState',
			'profileLockId',
			'cleanupState',
			'cleanupDiskFileId',
		];
		if (count($details) > count($allowed) || array_diff(array_keys($details), $allowed) !== [])
		{
			return null;
		}
		foreach ($details as $value)
		{
			if ((!is_int($value) && !is_string($value) && $value !== null) || (is_string($value) && strlen($value) > 255))
			{
				return null;
			}
		}

		return $details;
	}

	private function claimMutationRecovery(DocumentMutationContext $staleContext): Main\Result
	{
		$claim = function() use ($staleContext): Main\Result {
			$row = $this->readMutationRow($staleContext->documentId);
			$current = $row === null ? null : $this->createMutationContext($staleContext->documentId, $row);
			if ($current === null)
			{
				return $this->invalidMutationDescriptorError();
			}
			if (!hash_equals($current->token, $staleContext->token))
			{
				return $this->mutationTokenMismatchError();
			}
			$startedAt = $row['MUTATION_STARTED_AT'] ?? null;
			if (
				$current->phase !== DocumentMutationContext::PHASE_MANUAL_PENDING
				&& (
					!$startedAt instanceof Main\Type\DateTime
					|| $startedAt->getTimestamp() > time() - self::MUTATION_LEASE_SECONDS
				)
			)
			{
				return $this->mutationPendingError();
			}

			$token = Random::getString(32, true);
			$details = array_replace($current->details, ['recoveryPhase' => $current->phase]);
			$update = DocumentTable::update($current->documentId, [
				'MUTATION_TOKEN' => $token,
				'MUTATION_STARTED_AT' => new Main\Type\DateTime(),
				'MUTATION_PHASE' => DocumentMutationContext::PHASE_RECOVERING,
				'MUTATION_CONTEXT' => $details,
			]);
			if (!$update->isSuccess())
			{
				return $update;
			}

			return (new Main\Result())->setData([
				'token' => $token,
				'context' => new DocumentMutationContext(
					$current->documentId,
					$token,
					$current->kind,
					DocumentMutationContext::PHASE_RECOVERING,
					$current->wizardOperationId,
					$details,
				),
			]);
		};

		$claimWithDocumentLock = fn(): Main\Result => $staleContext->wizardOperationId === null
			? $this->withinLocks([$staleContext->documentId], null, $claim)
			: $this->withAcceptedDocumentLocks(
				$staleContext->wizardOperationId,
				[$staleContext->documentId],
				$claim,
			);
		$profileLockId = $staleContext->kind === DocumentMutationContext::KIND_FILL
			&& ($staleContext->details['profileEffectState'] ?? null) === 'external_pending'
			? ($staleContext->details['profileLockId'] ?? null)
			: null;

		return is_string($profileLockId)
			? $this->withProfileMutationLock($profileLockId, $claimWithDocumentLock)
			: $claimWithDocumentLock();
	}

	private function moveRecoveryToManualPending(DocumentMutationContext $context): Main\Result
	{
		return $this->withDocumentMutationContextLocks(
			$context,
			static fn(): Main\Result => DocumentTable::update($context->documentId, [
				'MUTATION_PHASE' => DocumentMutationContext::PHASE_MANUAL_PENDING,
			]),
		);
	}

	/** @param array<string, int|string|null> $details */
	private function doesRequestMatch(
		DocumentMutationContext $context,
		?string $requestedKind,
		array $details,
	): bool
	{
		if ($requestedKind === null || !DocumentMutationContext::isKindSupported($requestedKind))
		{
			return false;
		}
		$details = $this->normalizeMutationDetails($details);
		if ($details === null)
		{
			return false;
		}
		$persisted = $context->details['requestFingerprint'] ?? null;
		if (!is_string($persisted))
		{
			return false;
		}

		return hash_equals($persisted, $this->makeRequestFingerprint($requestedKind, $details));
	}

	/** @param array<string, int|string|null> $details */
	private function makeRequestFingerprint(string $kind, array $details): string
	{
		unset(
			$details['requestFingerprint'],
			$details['recoveryPhase'],
			$details['effectsMask'],
			$details['hcmJobId'],
			$details['oldBlankId'],
			$details['ownedFileId'],
			$details['profileEffectKey'],
			$details['profileEffectState'],
			$details['profileLockId'],
			$details['cleanupState'],
			$details['cleanupDiskFileId'],
			$details['manualAuditId'],
			$details['manualAuditStatus'],
			$details['manualDecision'],
			$details['manualNextKind'],
			$details['manualNextPhase'],
			$details['manualResolution'],
		);
		ksort($details, SORT_STRING);

		return hash('sha256', json_encode([$kind, $details], JSON_THROW_ON_ERROR));
	}

	private function lockDocuments(array $documentIds): void
	{
		$connection = DocumentTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = $sqlHelper->quote(DocumentTable::getTableName());
		$idColumn = $sqlHelper->quote('ID');
		$ids = implode(', ', $documentIds);
		$connection->query("SELECT {$idColumn} FROM {$table} WHERE {$idColumn} IN ({$ids}) ORDER BY {$idColumn} FOR UPDATE");
	}

	/** @param list<int> $documentIds */
	private function withProviderCompanyLocksForDocuments(array $documentIds, callable $callback): Main\Result
	{
		$documentIds = $this->normalizeIds($documentIds);
		if ($documentIds === [] || $this->documentLocker !== null)
		{
			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		$companyUids = array_values(array_unique(array_filter(array_column(
			DocumentTable::query()
				->setSelect(['COMPANY_UID'])
				->whereIn('ID', $documentIds)
				->fetchAll(),
			'COMPANY_UID',
		), static fn(mixed $companyUid): bool => is_string($companyUid) && $companyUid !== '')));

		return $this->withProviderCompanyLocks($companyUids, $callback);
	}

	/** @param list<string> $companyUids */
	private function withProviderCompanyLocks(array $companyUids, callable $callback): Main\Result
	{
		sort($companyUids, SORT_STRING);
		$connection = Main\Application::getConnection();
		$lockNames = [];
		try
		{
			foreach ($companyUids as $companyUid)
			{
				$lockName = 'sign_provider_company_' . hash('sha256', $companyUid);
				if (!$connection->lock($lockName, 5))
				{
					return (new Main\Result())->addError(new Main\Error('Provider company is busy'));
				}
				$lockNames[] = $lockName;
			}

			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}
		finally
		{
			foreach (array_reverse($lockNames) as $lockName)
			{
				$connection->unlock($lockName);
			}
		}
	}

	private function acceptedError(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			'Document was accepted by a wizard operation and cannot be changed',
			self::ERROR_DOCUMENT_ACCEPTED,
		));
	}

	private function operationMismatchError(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			'Document does not belong to the wizard operation',
			self::ERROR_OPERATION_MISMATCH,
		));
	}

	private function mutationPendingError(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			'Document mutation is already running',
			self::ERROR_DOCUMENT_MUTATION_PENDING,
		));
	}

	private function mutationTokenMismatchError(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			'Document mutation token mismatch',
			self::ERROR_DOCUMENT_MUTATION_TOKEN_MISMATCH,
		));
	}

	private function invalidMutationDescriptorError(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			'Invalid persisted document mutation descriptor',
			self::ERROR_DOCUMENT_MUTATION_INVALID_DESCRIPTOR,
		));
	}

	private function manualPendingError(): Main\Result
	{
		return (new Main\Result())
			->addError(new Main\Error(
				'Document mutation requires manual reconciliation',
				self::ERROR_DOCUMENT_MUTATION_MANUAL_PENDING,
			))
			->setData(['mutationOutcomeUnknown' => true])
		;
	}

	/** @return list<int> */
	private function normalizeIds(array $documentIds): array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $documentIds),
			static fn(int $documentId): bool => $documentId > 0,
		)));
		sort($ids, SORT_NUMERIC);

		return $ids;
	}
}
