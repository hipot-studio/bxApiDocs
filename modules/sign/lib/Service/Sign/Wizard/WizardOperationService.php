<?php

namespace Bitrix\Sign\Service\Sign\Wizard;

use Bitrix\Main;
use Bitrix\Sign\Operation\Document\Wizard\Run;
use Bitrix\Sign\Operation\Result\ConfigureResult;
use Bitrix\Sign\Repository\Document\WizardOperationRepository;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\DateTime;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;

final class WizardOperationService
{
	public const ERROR_NOT_FOUND = 'SIGN_WIZARD_OPERATION_NOT_FOUND';
	public const ERROR_BUSY = 'SIGN_WIZARD_OPERATION_BUSY';
	private const MAX_DOCUMENT_ATTEMPTS = 4;
	private const RETRY_DELAY_SECONDS = 60;
	private const DOCUMENT_DEADLINE_SECONDS = 3600;
	private const MAX_HAND_OUT_ATTEMPTS = 4;
	private const HAND_OUT_RETRY_DELAY_SECONDS = 60;
	private const HAND_OUT_DEADLINE_SECONDS = 3600;
	private const DOCUMENT_STATE_PENDING = 'pending';
	private const DOCUMENT_STATE_RUNNING = 'running';
	private const DOCUMENT_STATE_RETRY = 'retry';
	private const DOCUMENT_STATE_UNKNOWN = 'unknown';
	private const DOCUMENT_STATE_MANUAL = 'manual_pending';
	private const DOCUMENT_STATE_DONE = 'done';
	private const DOCUMENT_STATE_ERROR = 'error';

	private ?\Closure $documentLauncher;

	public function __construct(
		private readonly ?WizardOperationRepository $repository = null,
		private readonly ?HandOutGateway $handOutGateway = null,
		?callable $documentLauncher = null,
		private readonly int $leaseSeconds = 60,
		private readonly ?HandOutRepository $handOutRepository = null,
	)
	{
		$this->documentLauncher = $documentLauncher !== null ? \Closure::fromCallable($documentLauncher) : null;
	}

	public function drainQueue(int $limit = 10, float $timeBudget = 20.0): Main\Result
	{
		$result = new Main\Result();
		if ($limit < 1 || $timeBudget <= 0)
		{
			return $result->setData(['processed' => 0]);
		}
		$startedAt = microtime(true);
		$processed = 0;
		$processedOperationIds = [];
		while ($processed < $limit && microtime(true) - $startedAt < $timeBudget)
		{
			$claimed = $this->getRepository()->claimQueued(1, $this->leaseSeconds, $processedOperationIds);
			if ($claimed === [])
			{
				break;
			}
			$operation = $claimed[0];
			$resume = $this->resumeWithToken($operation, (string)$operation['claimToken'], false);
			if (!$resume->isSuccess())
			{
				$result->addErrors($resume->getErrors());
			}
			$processedOperationIds[] = (int)$operation['id'];
			$processed++;
		}

		return $result->setData(['processed' => $processed]);
	}

	public function resume(int $operationId): Main\Result
	{
		return $this->resumeOperation($operationId, true);
	}

	public function resumeAutomatically(int $operationId): Main\Result
	{
		return $this->resumeOperation($operationId, false);
	}

	public function resumeAfterHandOutCompletion(int $operationId): Main\Result
	{
		return $this->resumeOperation($operationId, false, false);
	}

	private function resumeOperation(
		int $operationId,
		bool $allowManualSigning,
		bool $resumeSigning = true,
	): Main\Result
	{
		$operation = $this->getRepository()->claimById($operationId, $this->leaseSeconds);
		if ($operation === null)
		{
			$existing = $this->getRepository()->findById($operationId);
			if (!$resumeSigning && $existing !== null && in_array($existing['status'], ['done', 'error'], true))
			{
				return new Main\Result();
			}

			return (new Main\Result())->addError(new Main\Error(
				$existing === null ? 'Wizard operation not found' : 'Wizard operation is already claimed',
				$existing === null ? self::ERROR_NOT_FOUND : self::ERROR_BUSY,
			));
		}

		return $this->resumeWithToken($operation, (string)$operation['claimToken'], $allowManualSigning, $resumeSigning);
	}

	public function status(int $authorId, string $requestId): Main\Result
	{
		$operation = $this->getRepository()->findByAuthorAndRequestId($authorId, $requestId);
		if ($operation === null)
		{
			return (new Main\Result())->addError(new Main\Error(
				'Wizard request not found',
				'SIGN_WIZARD_REQUEST_NOT_FOUND',
			));
		}

		$response = Run::makeResponse($operation);
		$handOutId = (int)($operation['handOutId'] ?? 0);
		if ($handOutId > 0)
		{
			$repository = $this->handOutRepository ?? Container::instance()->getHandOutRepository();
			$counts = $repository->countItemsByStatus($handOutId);
			$response['handOut']['issuedCount'] = $counts[HandOutItemStatus::Issued->value] ?? 0;
			$response['handOut']['deliveredCount'] = $repository->countDeliveredItems($handOutId);
			$response['handOut']['failedCount'] = ($counts[HandOutItemStatus::Skipped->value] ?? 0)
				+ ($counts[HandOutItemStatus::Failed->value] ?? 0);
		}

		return (new Main\Result())->setData($response);
	}

	/** @param array<string, mixed> $operation */
	private function resumeWithToken(
		array $operation,
		string $claimToken,
		bool $allowManualSigning,
		bool $resumeSigning = true,
	): Main\Result
	{
		$result = new Main\Result();
		if ($claimToken === '' || !hash_equals((string)($operation['claimToken'] ?? ''), $claimToken))
		{
			return $result->addError(new Main\Error(
				'Wizard operation lease is stale',
				WizardOperationRepository::ERROR_LEASE_STALE,
			));
		}
		if (
			($resumeSigning || (int)($operation['handOutId'] ?? 0) > 0)
			&& in_array($operation['handOutState'], ['pending', 'running'], true)
		)
		{
			$branch = $this->advanceHandOut($operation, $claimToken);
			if (!$branch->isSuccess())
			{
				$result->addErrors($branch->getErrors());
			}
			$operation = $this->getRepository()->findById((int)$operation['id']) ?? $operation;
		}
		$handOutRegistered = (int)($operation['handOutId'] ?? 0) > 0
			|| in_array($operation['handOutState'], ['skipped', 'done', 'error'], true);
		if ($resumeSigning && $handOutRegistered && in_array($operation['signingState'], ['pending', 'running'], true))
		{
			$branch = $this->advanceSigning($operation, $claimToken, $allowManualSigning);
			if (!$branch->isSuccess())
			{
				$result->addErrors($branch->getErrors());
			}
		}
		$complete = $this->getRepository()->completeClaim((int)$operation['id'], $claimToken);
		if (!$complete->isSuccess())
		{
			$result->addErrors($complete->getErrors());
		}

		return $result;
	}

	private function advanceSigning(array $operation, string $claimToken, bool $allowManualSigning): Main\Result
	{
		$repository = $this->getRepository();
		if ($operation['signingState'] === 'pending')
		{
			$running = $repository->saveBranch(
				(int)$operation['id'],
				WizardOperationRepository::BRANCH_SIGNING,
				'running',
				claimToken: $claimToken,
			);
			if (!$running->isSuccess())
			{
				return $running;
			}
		}

		$documents = $this->normalizeDocuments($operation);
		foreach ($documents as &$document)
		{
			if (in_array($document['signingState'], [self::DOCUMENT_STATE_DONE, self::DOCUMENT_STATE_ERROR], true))
			{
				continue;
			}
			if ($document['signingState'] === self::DOCUMENT_STATE_MANUAL && !$allowManualSigning)
			{
				continue;
			}
			if (
				in_array($document['signingState'], [self::DOCUMENT_STATE_RETRY, self::DOCUMENT_STATE_UNKNOWN], true)
				&& ($operation['createdAt'] ?? null) instanceof DateTime
				&& $operation['createdAt']->getTimestamp() + self::DOCUMENT_DEADLINE_SECONDS <= time()
			)
			{
				$error = $this->diagnostic(
					'SIGN_WIZARD_DOCUMENT_DEADLINE_EXCEEDED',
					'Signing retry deadline exceeded',
				);
				$save = $repository->saveDocumentSigningState(
					(int)$operation['id'],
					(int)$document['documentId'],
					self::DOCUMENT_STATE_ERROR,
					$claimToken,
					$error,
					(int)$document['attemptCount'],
				);
				if (!$save->isSuccess())
				{
					return $save;
				}
				$document['signingState'] = self::DOCUMENT_STATE_ERROR;
				$document['signingError'] = $error;

				continue;
			}
			if (
				in_array($document['signingState'], [self::DOCUMENT_STATE_RETRY, self::DOCUMENT_STATE_UNKNOWN], true)
				&& $document['nextAttemptAt'] instanceof DateTime
				&& $document['nextAttemptAt']->getTimestamp() > time()
			)
			{
				continue;
			}

			$renew = $repository->renewClaim((int)$operation['id'], $claimToken);
			if (!$renew->isSuccess())
			{
				return $renew;
			}
			$running = $repository->saveDocumentSigningState(
				(int)$operation['id'],
				(int)$document['documentId'],
				self::DOCUMENT_STATE_RUNNING,
				$claimToken,
				attemptCount: (int)$document['attemptCount'],
			);
			if (!$running->isSuccess())
			{
				return $running;
			}
			try
			{
				$launch = $this->launchDocument((int)$operation['id'], (int)$document['documentId']);
				if (
					$launch instanceof ConfigureResult
					&& $launch->isSuccess()
					&& !$launch->completed
					&& $launch->progressed
				)
				{
					$renew = $repository->renewClaim((int)$operation['id'], $claimToken);
					if (!$renew->isSuccess())
					{
						return $renew;
					}
					$launch = $this->launchDocument((int)$operation['id'], (int)$document['documentId']);
				}
			}
			catch (\Throwable $exception)
			{
				$mutationState = $this->getPersistedMutationState(
					(int)$operation['id'],
					(int)$document['documentId'],
				);
				if ($mutationState !== null)
				{
					[$state, $error, $attemptCount, $nextAttemptAt] =
						$mutationState === self::DOCUMENT_STATE_MANUAL
							? [
								self::DOCUMENT_STATE_MANUAL,
								$this->diagnostic(
									AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_MANUAL_PENDING,
									$exception->getMessage(),
								),
								(int)$document['attemptCount'],
								null,
							]
							: $this->classifyUnknownMutation(
								$operation,
								$document,
								'SIGN_DOCUMENT_MUTATION_OUTCOME_UNKNOWN',
								$exception->getMessage(),
							)
					;
					$save = $repository->saveDocumentSigningState(
						(int)$operation['id'],
						(int)$document['documentId'],
						$state,
						$claimToken,
						$error,
						$attemptCount,
						$nextAttemptAt,
					);
					if (!$save->isSuccess())
					{
						return $save;
					}
					$document['signingState'] = $state;
					$document['signingError'] = $error;
					$document['attemptCount'] = $attemptCount;
					$document['nextAttemptAt'] = $nextAttemptAt;

					continue;
				}
				$attemptCount = (int)$document['attemptCount'] + 1;
				$deadlineExceeded = ($operation['createdAt'] ?? null) instanceof DateTime
					&& $operation['createdAt']->getTimestamp() + self::DOCUMENT_DEADLINE_SECONDS <= time();
				$state = $attemptCount >= self::MAX_DOCUMENT_ATTEMPTS || $deadlineExceeded
					? self::DOCUMENT_STATE_ERROR
					: self::DOCUMENT_STATE_RETRY;
				$errorCode = $state === self::DOCUMENT_STATE_ERROR
					? 'SIGN_WIZARD_DOCUMENT_RETRY_EXHAUSTED'
					: 'SIGN_WIZARD_DOCUMENT_RETRY';
				$nextAttemptAt = $state === self::DOCUMENT_STATE_RETRY
					? (new DateTime())->withAddSeconds(self::RETRY_DELAY_SECONDS)
					: null;
				$save = $repository->saveDocumentSigningState(
					(int)$operation['id'],
					(int)$document['documentId'],
					$state,
					$claimToken,
					$this->diagnostic($errorCode, $exception->getMessage()),
					$attemptCount,
					$nextAttemptAt,
				);
				if (!$save->isSuccess())
				{
					return $save;
				}
				$document['signingState'] = $state;
				$document['signingError'] = $this->diagnostic($errorCode, $exception->getMessage());
				$document['attemptCount'] = $attemptCount;
				$document['nextAttemptAt'] = $nextAttemptAt;

				continue;
			}
			$renew = $repository->renewClaim((int)$operation['id'], $claimToken);
			if (!$renew->isSuccess())
			{
				return $renew;
			}
			[$state, $error, $attemptCount, $nextAttemptAt] = $this->classifyLaunch(
				$launch,
				$operation,
				$document,
			);
			$save = $repository->saveDocumentSigningState(
				(int)$operation['id'],
				(int)$document['documentId'],
				$state,
				$claimToken,
				$error,
				$attemptCount,
				$nextAttemptAt,
			);
			if (!$save->isSuccess())
			{
				return $save;
			}
			$document['signingState'] = $state;
			$document['signingError'] = $error;
			$document['attemptCount'] = $attemptCount;
			$document['nextAttemptAt'] = $nextAttemptAt;
		}
		unset($document);

		$states = array_column($documents, 'signingState');
		if (array_diff($states, [self::DOCUMENT_STATE_DONE, self::DOCUMENT_STATE_ERROR]) !== [])
		{
			return $repository->saveBranch(
				(int)$operation['id'],
				WizardOperationRepository::BRANCH_SIGNING,
				'running',
				claimToken: $claimToken,
			);
		}
		$errors = array_values(array_filter(array_column($documents, 'signingError'), 'is_string'));
		$hasSuccessfulDocument = in_array(self::DOCUMENT_STATE_DONE, $states, true);

		return $repository->saveBranch(
			(int)$operation['id'],
			WizardOperationRepository::BRANCH_SIGNING,
			$hasSuccessfulDocument ? 'done' : 'error',
			$errors === [] ? null : $this->diagnostic('SIGN_WIZARD_DOCUMENTS_FAILED', implode('; ', $errors)),
			claimToken: $claimToken,
		);
	}

	private function advanceHandOut(array $operation, string $claimToken): Main\Result
	{
		$repository = $this->getRepository();
		if (
			(int)($operation['handOutId'] ?? 0) < 1
			&& ($operation['handOutNextAttemptAt'] ?? null) instanceof DateTime
			&& $operation['handOutNextAttemptAt']->getTimestamp() > time()
		)
		{
			return new Main\Result();
		}
		if ($operation['handOutState'] === 'pending')
		{
			$running = $repository->saveBranch(
				(int)$operation['id'],
				WizardOperationRepository::BRANCH_HAND_OUT,
				'running',
				claimToken: $claimToken,
			);
			if (!$running->isSuccess())
			{
				return $running;
			}
		}

		$renew = $repository->renewClaim((int)$operation['id'], $claimToken);
		if (!$renew->isSuccess())
		{
			return $renew;
		}
		try
		{
			$launch = ($this->handOutGateway ?? new HandOutGateway())->launch($operation);
		}
		catch (\Throwable $exception)
		{
			return $this->scheduleHandOutRetry(
				$operation,
				$claimToken,
				$this->diagnostic('SIGN_WIZARD_HAND_OUT_RETRY', $exception->getMessage()),
			);
		}
		$renew = $repository->renewClaim((int)$operation['id'], $claimToken);
		if (!$renew->isSuccess())
		{
			return $renew;
		}
		if (!$launch->isSuccess())
		{
			return $this->scheduleHandOutRetry(
				$operation,
				$claimToken,
				$this->diagnostic('SIGN_WIZARD_HAND_OUT_RETRY', implode('; ', $launch->getErrorMessages())),
			);
		}
		$handOutId = (int)$launch->getData()['operationId'];
		if (($launch->getData()['completed'] ?? false) !== true)
		{
			return $repository->saveBranch(
				(int)$operation['id'],
				WizardOperationRepository::BRANCH_HAND_OUT,
				'running',
				handOutId: $handOutId,
				claimToken: $claimToken,
			);
		}
		if (($launch->getData()['failed'] ?? false) === true)
		{
			return $repository->saveBranch(
				(int)$operation['id'],
				WizardOperationRepository::BRANCH_HAND_OUT,
				'error',
				$this->diagnostic('SIGN_WIZARD_HAND_OUT_FAILED', 'Hand-out operation failed'),
				handOutId: $handOutId,
				claimToken: $claimToken,
			);
		}

		return $repository->saveBranch(
			(int)$operation['id'],
			WizardOperationRepository::BRANCH_HAND_OUT,
			'done',
			handOutId: $handOutId,
			claimToken: $claimToken,
		);
	}

	private function scheduleHandOutRetry(array $operation, string $claimToken, string $error): Main\Result
	{
		$attemptCount = (int)($operation['handOutAttemptCount'] ?? 0) + 1;
		$deadlineExceeded = ($operation['createdAt'] ?? null) instanceof DateTime
			&& $operation['createdAt']->getTimestamp() + self::HAND_OUT_DEADLINE_SECONDS <= time();
		if ($attemptCount >= self::MAX_HAND_OUT_ATTEMPTS || $deadlineExceeded)
		{
			$attempt = $this->getRepository()->saveHandOutRetry(
				(int)$operation['id'],
				$claimToken,
				$attemptCount,
				$error,
				null,
			);
			if (!$attempt->isSuccess())
			{
				return $attempt;
			}

			return $this->getRepository()->saveBranch(
				(int)$operation['id'],
				WizardOperationRepository::BRANCH_HAND_OUT,
				'error',
				$this->diagnostic(
					$deadlineExceeded
						? 'SIGN_WIZARD_HAND_OUT_DEADLINE_EXCEEDED'
						: 'SIGN_WIZARD_HAND_OUT_RETRY_EXHAUSTED',
					$error,
				),
				claimToken: $claimToken,
			);
		}

		return $this->getRepository()->saveHandOutRetry(
			(int)$operation['id'],
			$claimToken,
			$attemptCount,
			$error,
			(new DateTime())->withAddSeconds(self::HAND_OUT_RETRY_DELAY_SECONDS),
		);
	}

	private function launchDocument(int $operationId, int $documentId): Main\Result
	{
		if ($this->documentLauncher !== null)
		{
			$result = ($this->documentLauncher)($operationId, $documentId);

			return $result instanceof Main\Result ? $result : new Main\Result();
		}
		$document = Container::instance()->getDocumentRepository()->getById($documentId);
		if ($document?->uid === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		return Container::instance()->getDocumentService()->configureAndStartForWizardOperation(
			$operationId,
			$document->uid,
		);
	}

	private function getRepository(): WizardOperationRepository
	{
		return $this->repository ?? new WizardOperationRepository();
	}

	private function getPersistedMutationState(int $operationId, int $documentId): ?string
	{
		$context = (new AcceptedDocumentGuard())->getDocumentMutationContext($documentId);
		if ($context === null || $context->wizardOperationId !== $operationId)
		{
			return null;
		}

		return match ($context->phase)
		{
			DocumentMutationContext::PHASE_MANUAL_PENDING => self::DOCUMENT_STATE_MANUAL,
			DocumentMutationContext::PHASE_UNKNOWN,
			DocumentMutationContext::PHASE_RECOVERING => self::DOCUMENT_STATE_UNKNOWN,
			default => null,
		};
	}

	/** @return list<array<string, mixed>> */
	private function normalizeDocuments(array $operation): array
	{
		if (isset($operation['documents']) && is_array($operation['documents']))
		{
			return array_values($operation['documents']);
		}

		return array_map(
			static fn(int $documentId): array => [
				'documentId' => $documentId,
				'signingState' => self::DOCUMENT_STATE_PENDING,
				'signingError' => null,
				'attemptCount' => 0,
				'nextAttemptAt' => null,
			],
			array_map('intval', $operation['documentIds'] ?? []),
		);
	}

	/** @return array{string, ?string, int, ?DateTime} */
	private function classifyLaunch(Main\Result $launch, array $operation, array $document): array
	{
		$attemptCount = (int)($document['attemptCount'] ?? 0);
		if ($launch->isSuccess() && (!$launch instanceof ConfigureResult || $launch->completed))
		{
			return [self::DOCUMENT_STATE_DONE, null, $attemptCount, null];
		}
		$errorCodes = array_map(
			static fn(Main\Error $error): string|int => $error->getCode(),
			$launch->getErrors(),
		);
		$manual = in_array(AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_MANUAL_PENDING, $errorCodes, true);
		$mutationPending = array_intersect($errorCodes, [
			AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_PENDING,
			AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_TOKEN_MISMATCH,
		]) !== [];
		if (($launch->getData()['mutationOutcomeUnknown'] ?? false) === true || $manual || $mutationPending)
		{
			if ($manual)
			{
				return [
					self::DOCUMENT_STATE_MANUAL,
					$this->diagnostic(
						AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_MANUAL_PENDING,
						implode('; ', $launch->getErrorMessages()),
					),
					$attemptCount,
					null,
				];
			}

			return $this->classifyUnknownMutation(
				$operation,
				$document,
				'SIGN_DOCUMENT_MUTATION_OUTCOME_UNKNOWN',
				implode('; ', $launch->getErrorMessages()),
			);
		}
		$isRetryable = $launch instanceof ConfigureResult && !$launch->completed;
		if ($isRetryable)
		{
			$attemptCount++;
			if ($attemptCount < self::MAX_DOCUMENT_ATTEMPTS)
			{
				return [
					self::DOCUMENT_STATE_RETRY,
					$launch->isSuccess()
						? null
						: $this->diagnostic(
							'SIGN_WIZARD_DOCUMENT_RETRY',
							implode('; ', $launch->getErrorMessages()),
						),
					$attemptCount,
					(new DateTime())->withAddSeconds(self::RETRY_DELAY_SECONDS),
				];
			}

			return [
				self::DOCUMENT_STATE_ERROR,
				$this->diagnostic('SIGN_WIZARD_DOCUMENT_RETRY_EXHAUSTED', implode('; ', $launch->getErrorMessages())),
				$attemptCount,
				null,
			];
		}

		return [
			self::DOCUMENT_STATE_ERROR,
			$this->diagnostic('SIGN_WIZARD_DOCUMENT_FAILED', implode('; ', $launch->getErrorMessages())),
			$attemptCount + 1,
			null,
		];
	}

	/** @return array{string, ?string, int, ?DateTime} */
	private function classifyUnknownMutation(
		array $operation,
		array $document,
		string $errorCode,
		string $message,
	): array
	{
		$attemptCount = (int)($document['attemptCount'] ?? 0) + 1;
		$deadlineExceeded = ($operation['createdAt'] ?? null) instanceof DateTime
			&& $operation['createdAt']->getTimestamp() + self::DOCUMENT_DEADLINE_SECONDS <= time();
		if ($attemptCount >= self::MAX_DOCUMENT_ATTEMPTS || $deadlineExceeded)
		{
			$terminalCode = $deadlineExceeded
				? 'SIGN_WIZARD_DOCUMENT_DEADLINE_EXCEEDED'
				: 'SIGN_WIZARD_DOCUMENT_RETRY_EXHAUSTED';

			return [
				self::DOCUMENT_STATE_ERROR,
				$this->diagnostic($terminalCode, $message),
				$attemptCount,
				null,
			];
		}

		return [
			self::DOCUMENT_STATE_UNKNOWN,
			$this->diagnostic($errorCode, $message),
			$attemptCount,
			(new DateTime())->withAddSeconds(self::RETRY_DELAY_SECONDS),
		];
	}

	private function diagnostic(string $code, string $message): string
	{
		return mb_strcut($code . ($message === '' ? '' : ': ' . $message), 0, 255, 'UTF-8');
	}
}
