<?php

namespace Bitrix\Sign\Service\Sign\Wizard;

use Bitrix\Main;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Sign\Internal\DocumentTable;

final class ManualDocumentMutationService
{
	public const DECISION_CONFIRMED_APPLIED = 'confirmed_applied';
	public const DECISION_CONFIRMED_NOT_APPLIED = 'confirmed_not_applied';
	public const DECISION_QUARANTINE = 'quarantine';
	public const ERROR_ACCESS_DENIED = 'SIGN_DOCUMENT_MUTATION_RESOLVE_ACCESS_DENIED';
	public const ERROR_INVALID_DECISION = 'SIGN_DOCUMENT_MUTATION_RESOLVE_INVALID_DECISION';
	public const ERROR_REQUEST_MISMATCH = 'SIGN_DOCUMENT_MUTATION_RESOLVE_REQUEST_MISMATCH';
	public const ERROR_AUDIT_FAILED = 'SIGN_DOCUMENT_MUTATION_RESOLVE_AUDIT_FAILED';

	private readonly \Closure $actorResolver;
	private readonly \Closure $authorizer;
	private readonly \Closure $auditor;

	public function __construct(
		private readonly AcceptedDocumentGuard $guard,
		?callable $actorResolver = null,
		?callable $authorizer = null,
		?callable $auditor = null,
	)
	{
		$this->actorResolver = $actorResolver !== null
			? \Closure::fromCallable($actorResolver)
			: static fn(): int => (int)CurrentUser::get()->getId();
		$this->authorizer = $authorizer !== null
			? \Closure::fromCallable($authorizer)
			: static function(int $actorId): bool {
				$user = Main\UserTable::getById($actorId)->fetchObject();

				return $user?->isAdmin() === true;
			};
		$this->auditor = $auditor !== null
			? \Closure::fromCallable($auditor)
			: static fn(array $entry): bool => \CEventLog::Add([
				'SEVERITY' => 'SECURITY',
				'AUDIT_TYPE_ID' => 'SIGN_DOCUMENT_MUTATION_RESOLVED',
				'MODULE_ID' => 'sign',
				'ITEM_ID' => (string)$entry['documentId'],
				'DESCRIPTION' => json_encode($entry, JSON_THROW_ON_ERROR),
			]) !== false;
	}

	public function getStatus(int $documentId): Main\Result
	{
		$row = DocumentTable::query()
			->setSelect(['MUTATION_TOKEN', 'META'])
			->where('ID', $documentId)
			->fetch()
		;
		if (!$row || ($row['MUTATION_TOKEN'] ?? null) === null)
		{
			return (new Main\Result())->setData(['pending' => false]);
		}

		$context = $this->guard->getDocumentMutationContext($documentId);
		if ($context === null)
		{
			return (new Main\Result())->setData([
				'pending' => true,
				'blocked' => true,
				'corrupt' => true,
				'errorCode' => AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_INVALID_DESCRIPTOR,
				'documentId' => $documentId,
				'auditStatus' => $this->readAuditStatus($row['META'] ?? null),
			]);
		}

		return (new Main\Result())->setData([
			'pending' => true,
			'blocked' => true,
			'errorCode' => $context->phase === DocumentMutationContext::PHASE_MANUAL_PENDING
				? AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_MANUAL_PENDING
				: AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_PENDING,
			'documentId' => $context->documentId,
			'kind' => $context->kind,
			'phase' => $context->phase,
			'wizardOperationId' => $context->wizardOperationId,
			'auditStatus' => $this->readAuditStatus($row['META'] ?? null),
		]);
	}

	public function resolve(
		int $documentId,
		string $token,
		string $kind,
		string $requestFingerprint,
		string $decision,
		string $evidence,
		?string $nextKind = null,
		?string $nextPhase = null,
	): Main\Result
	{
		$actorId = (int)($this->actorResolver)();
		if ($actorId < 1 || !($this->authorizer)($actorId))
		{
			return (new Main\Result())->addError(new Main\Error('Access denied', self::ERROR_ACCESS_DENIED));
		}
		$evidence = trim($evidence);
		if (
			!in_array($decision, [self::DECISION_CONFIRMED_APPLIED, self::DECISION_CONFIRMED_NOT_APPLIED], true)
			|| $evidence === ''
			|| strlen($evidence) > 512
			|| ($decision === self::DECISION_CONFIRMED_APPLIED
				&& (
					!is_string($nextKind)
					|| !is_string($nextPhase)
				)
			)
		)
		{
			return (new Main\Result())->addError(new Main\Error(
				'Invalid mutation recovery decision',
				self::ERROR_INVALID_DECISION,
			));
		}

		$auditId = hash('sha256', implode('|', [
			$documentId,
			$token,
			$kind,
			$requestFingerprint,
			$decision,
			$evidence,
			$nextKind ?? '',
			$nextPhase ?? '',
			$actorId,
		]));

		return $this->withAuditDeliveryLock($auditId, function() use (
			$documentId,
			$token,
			$kind,
			$requestFingerprint,
			$decision,
			$actorId,
			$evidence,
			$nextKind,
			$nextPhase,
			$auditId,
		): Main\Result {
			$storedAudit = $this->readStoredAudit($documentId);
			if (($storedAudit['auditId'] ?? null) === $auditId && ($storedAudit['status'] ?? null) === 'done')
			{
				return (new Main\Result())->setData(['status' => $this->getStatus($documentId)->getData()]);
			}
			$context = $this->guard->getDocumentMutationContext($documentId);
			if ($context === null || !hash_equals($context->token, $token))
			{
				return $this->requestMismatchError();
			}
			if (
				$decision === self::DECISION_CONFIRMED_APPLIED
				&& !$this->isConfirmedAppliedTarget($context, (string)$nextKind, (string)$nextPhase)
			)
			{
				return (new Main\Result())->addError(new Main\Error(
					'Invalid mutation recovery decision',
					self::ERROR_INVALID_DECISION,
				));
			}
			$auditEntry = ($storedAudit['auditId'] ?? null) === $auditId
				? array_diff_key($storedAudit, ['status' => true])
				: [
					'auditId' => $auditId,
					'documentId' => $documentId,
					'kind' => $kind,
					'requestFingerprint' => $requestFingerprint,
					'decision' => $decision,
					'actorId' => $actorId,
					'evidence' => $evidence,
					'timestamp' => (new Main\Type\DateTime())->format('c'),
				];
			$reservation = $this->reserveAuditDecision(
				$context,
				$requestFingerprint,
				$auditEntry,
				$nextKind,
				$nextPhase,
			);
			if (!$reservation->isSuccess())
			{
				return $reservation;
			}
			/** @var DocumentMutationContext $reservedContext */
			$reservedContext = $reservation->getData()['context'];

			try
			{
				$auditStored = ($this->auditor)($auditEntry);
			}
			catch (\Throwable)
			{
				$auditStored = false;
			}
			if (!$auditStored)
			{
				return (new Main\Result())->addError(new Main\Error(
					'Mutation recovery decision is pending audit delivery',
					self::ERROR_AUDIT_FAILED,
				));
			}

			return $this->commitAuditedDecision($reservedContext, $auditEntry);
		});
	}

	public function resolveCorrupted(
		int $documentId,
		string $token,
		string $decision,
		string $evidence,
	): Main\Result
	{
		$actorId = (int)($this->actorResolver)();
		$evidence = trim($evidence);
		if ($actorId < 1 || !($this->authorizer)($actorId))
		{
			return (new Main\Result())->addError(new Main\Error('Access denied', self::ERROR_ACCESS_DENIED));
		}
		if (
			!in_array($decision, [self::DECISION_CONFIRMED_NOT_APPLIED, self::DECISION_QUARANTINE], true)
			|| $evidence === ''
			|| strlen($evidence) > 512
		)
		{
			return (new Main\Result())->addError(new Main\Error(
				'Invalid mutation recovery decision',
				self::ERROR_INVALID_DECISION,
			));
		}
		$auditId = hash('sha256', implode('|', [
			$documentId,
			$token,
			'corrupt',
			$decision,
			$evidence,
			$actorId,
		]));

		return $this->withAuditDeliveryLock($auditId, function() use (
			$documentId,
			$token,
			$decision,
			$evidence,
			$actorId,
			$auditId,
		): Main\Result {
			$storedAudit = $this->readStoredAudit($documentId);
			if (($storedAudit['auditId'] ?? null) === $auditId && ($storedAudit['status'] ?? null) === 'done')
			{
				return (new Main\Result())->setData(['status' => $this->getStatus($documentId)->getData()]);
			}
			if ($this->guard->getDocumentMutationContext($documentId) !== null)
			{
				return $this->requestMismatchError();
			}
			$auditEntry = ($storedAudit['auditId'] ?? null) === $auditId
				? array_diff_key($storedAudit, ['status' => true])
				: [
					'auditId' => $auditId,
					'documentId' => $documentId,
					'kind' => 'corrupt',
					'requestFingerprint' => null,
					'decision' => $decision,
					'actorId' => $actorId,
					'evidence' => $evidence,
					'timestamp' => (new Main\Type\DateTime())->format('c'),
				];
			$reservation = $this->guard->withRawDocumentMutationTokenLocks(
				$documentId,
				$token,
				function() use ($documentId, $auditEntry): Main\Result {
					$row = DocumentTable::query()->setSelect(['META'])->where('ID', $documentId)->fetch();
					$meta = is_array($row['META'] ?? null) ? $row['META'] : [];
					$pendingAudit = $meta['documentMutationAudit'] ?? null;
					if (
						is_array($pendingAudit)
						&& ($pendingAudit['status'] ?? null) === 'pending'
						&& ($pendingAudit['auditId'] ?? null) !== $auditEntry['auditId']
					)
					{
						return $this->requestMismatchError();
					}
					$meta['documentMutationAudit'] = $auditEntry + ['status' => 'pending'];

					return DocumentTable::update($documentId, ['META' => $meta]);
				},
			);
			if (!$reservation->isSuccess())
			{
				return $reservation;
			}
			try
			{
				$auditStored = ($this->auditor)($auditEntry);
			}
			catch (\Throwable)
			{
				$auditStored = false;
			}
			if (!$auditStored)
			{
				return (new Main\Result())->addError(new Main\Error(
					'Mutation recovery decision is pending audit delivery',
					self::ERROR_AUDIT_FAILED,
				));
			}

			return $this->guard->withRawDocumentMutationTokenLocks(
				$documentId,
				$token,
				function() use ($documentId, $decision, $auditEntry): Main\Result {
					$row = DocumentTable::query()->setSelect(['META'])->where('ID', $documentId)->fetch();
					$meta = is_array($row['META'] ?? null) ? $row['META'] : [];
					$pendingAudit = $meta['documentMutationAudit'] ?? null;
					if (
						!is_array($pendingAudit)
						|| ($pendingAudit['status'] ?? null) !== 'pending'
						|| ($pendingAudit['auditId'] ?? null) !== $auditEntry['auditId']
					)
					{
						return $this->requestMismatchError();
					}
					$meta['documentMutationAudit'] = $auditEntry + ['status' => 'done'];
					$fields = ['META' => $meta];
					if ($decision === self::DECISION_CONFIRMED_NOT_APPLIED)
					{
						$fields += [
							'MUTATION_TOKEN' => null,
							'MUTATION_STARTED_AT' => null,
							'MUTATION_KIND' => null,
							'MUTATION_PHASE' => null,
							'MUTATION_OPERATION_ID' => null,
							'MUTATION_CONTEXT' => null,
						];
					}

					return DocumentTable::update($documentId, $fields);
				},
			);
		});
	}

	private function reserveAuditDecision(
		DocumentMutationContext $context,
		string $requestFingerprint,
		array $auditEntry,
		?string $nextKind,
		?string $nextPhase,
	): Main\Result
	{
		return $this->guard->withDocumentMutationContextLocks(
			$context,
			function() use ($context, $requestFingerprint, $auditEntry, $nextKind, $nextPhase): Main\Result {
				$current = $this->guard->getDocumentMutationContext($context->documentId);
				if (
					$current === null
					|| $current->phase !== DocumentMutationContext::PHASE_MANUAL_PENDING
					|| !hash_equals($current->token, $context->token)
					|| $current->kind !== $auditEntry['kind']
					|| !isset($current->details['requestFingerprint'])
					|| !hash_equals((string)$current->details['requestFingerprint'], $requestFingerprint)
				)
				{
					return $this->requestMismatchError();
				}
				$pendingAuditId = $current->details['manualAuditId'] ?? null;
				if (
					($current->details['manualAuditStatus'] ?? null) === 'pending'
					&& (!is_string($pendingAuditId) || !hash_equals($pendingAuditId, $auditEntry['auditId']))
				)
				{
					return $this->requestMismatchError();
				}

				$details = array_replace($current->details, [
					'manualAuditId' => $auditEntry['auditId'],
					'manualAuditStatus' => 'pending',
					'manualDecision' => $auditEntry['decision'],
					'manualNextKind' => $nextKind,
					'manualNextPhase' => $nextPhase,
				]);
				$row = DocumentTable::query()->setSelect(['META'])->where('ID', $context->documentId)->fetch();
				$meta = is_array($row['META'] ?? null) ? $row['META'] : [];
				$meta['documentMutationAudit'] = $auditEntry + ['status' => 'pending'];
				$write = DocumentTable::update($context->documentId, [
					'MUTATION_CONTEXT' => $details,
					'META' => $meta,
				]);
				if (!$write->isSuccess())
				{
					return $write;
				}

				return (new Main\Result())->setData(['context' => new DocumentMutationContext(
					$current->documentId,
					$current->token,
					$current->kind,
					$current->phase,
					$current->wizardOperationId,
					$details,
				)]);
			},
		);
	}

	private function commitAuditedDecision(DocumentMutationContext $context, array $auditEntry): Main\Result
	{
		return $this->guard->withDocumentMutationContextLocks(
			$context,
			function() use ($context, $auditEntry): Main\Result {
				$current = $this->guard->getDocumentMutationContext($context->documentId);
				if (
					$current === null
					|| $current->phase !== DocumentMutationContext::PHASE_MANUAL_PENDING
					|| ($current->details['manualAuditId'] ?? null) !== $auditEntry['auditId']
				)
				{
					return $this->requestMismatchError();
				}
				$row = DocumentTable::query()->setSelect(['META'])->where('ID', $context->documentId)->fetch();
				$meta = is_array($row['META'] ?? null) ? $row['META'] : [];
				$meta['documentMutationAudit'] = $auditEntry + ['status' => 'done'];
				if ($auditEntry['decision'] === self::DECISION_CONFIRMED_NOT_APPLIED)
				{
					$write = DocumentTable::update($context->documentId, [
						'MUTATION_TOKEN' => null,
						'MUTATION_STARTED_AT' => null,
						'MUTATION_KIND' => null,
						'MUTATION_PHASE' => null,
						'MUTATION_OPERATION_ID' => null,
						'MUTATION_CONTEXT' => null,
						'META' => $meta,
					]);
				}
				else
				{
					$details = $current->details;
					unset(
						$details['recoveryPhase'],
						$details['manualAuditId'],
						$details['manualAuditStatus'],
						$details['manualDecision'],
						$details['manualNextKind'],
						$details['manualNextPhase'],
					);
					if (
						$current->kind === DocumentMutationContext::KIND_FILL
						&& ($current->details['profileEffectState'] ?? null) === 'external_pending'
						&& $current->details['manualNextPhase'] === DocumentMutationContext::PHASE_FILL_PENDING
					)
					{
						$details['profileEffectState'] = 'done';
					}
					$details['manualResolution'] = self::DECISION_CONFIRMED_APPLIED;
					$write = DocumentTable::update($context->documentId, [
						'MUTATION_STARTED_AT' => new Main\Type\DateTime(),
						'MUTATION_KIND' => $current->details['manualNextKind'],
						'MUTATION_PHASE' => $current->details['manualNextPhase'],
						'MUTATION_CONTEXT' => $details,
						'META' => $meta,
					]);
				}
				if (!$write->isSuccess())
				{
					return $write;
				}

				return (new Main\Result())->setData(['status' => $this->getStatus($context->documentId)->getData()]);
			},
		);
	}

	private function isConfirmedAppliedTarget(
		DocumentMutationContext $context,
		string $nextKind,
		string $nextPhase,
	): bool
	{
		return match ($context->kind)
		{
			DocumentMutationContext::KIND_CONFIGURE => $nextKind === DocumentMutationContext::KIND_FILL
				&& $nextPhase === DocumentMutationContext::PHASE_FILL_PENDING,
			DocumentMutationContext::KIND_FILL => $nextKind === DocumentMutationContext::KIND_FILL
				&& $nextPhase === (
					($context->details['profileEffectState'] ?? null) === 'external_pending'
						? DocumentMutationContext::PHASE_FILL_PENDING
						: DocumentMutationContext::PHASE_EXTERNAL_FILLED
				),
			DocumentMutationContext::KIND_SIGNING_START => $nextKind === DocumentMutationContext::KIND_SIGNING_START
				&& $nextPhase === DocumentMutationContext::PHASE_EXTERNAL_STARTED,
			DocumentMutationContext::KIND_UPLOAD,
			DocumentMutationContext::KIND_EDITOR,
			DocumentMutationContext::KIND_CHANGE_BLANK,
			DocumentMutationContext::KIND_DATE_SIGN_UNTIL => $nextKind === $context->kind
				&& $nextPhase === DocumentMutationContext::PHASE_EXTERNAL_APPLIED,
			DocumentMutationContext::KIND_MEMBER => $nextKind === DocumentMutationContext::KIND_MEMBER
				&& $nextPhase === DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE,
			default => false,
		};
	}

	private function readAuditStatus(mixed $meta): ?string
	{
		return is_array($meta)
			&& is_array($meta['documentMutationAudit'] ?? null)
			&& is_string($meta['documentMutationAudit']['status'] ?? null)
				? $meta['documentMutationAudit']['status']
				: null;
	}

	/** @return array<string, mixed> */
	private function readStoredAudit(int $documentId): array
	{
		$row = DocumentTable::query()->setSelect(['META'])->where('ID', $documentId)->fetch();
		$audit = is_array($row['META'] ?? null) ? ($row['META']['documentMutationAudit'] ?? null) : null;

		return is_array($audit) ? $audit : [];
	}

	private function withAuditDeliveryLock(string $auditId, callable $callback): Main\Result
	{
		$connection = Main\Application::getConnection();
		$lockName = 'sign_mut_audit_' . substr($auditId, 0, 49);
		if (!$connection->lock($lockName, 5))
		{
			return (new Main\Result())->addError(new Main\Error(
				'Mutation recovery audit delivery is busy',
				self::ERROR_AUDIT_FAILED,
			));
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

	private function requestMismatchError(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			'Document mutation request does not match',
			self::ERROR_REQUEST_MISMATCH,
		));
	}
}
