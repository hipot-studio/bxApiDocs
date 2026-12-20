<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Clients\LegacyRecoveryClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientFactory;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\RetainedRetirementClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\SavedStateClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Logging\WebhookRefusalLogLimiter;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureStatus;
use Bitrix\Disk\File;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;
use Psr\Log\LoggerInterface;

final class SharedEditTransition
{
	private const REFUSAL_LOG_STATE = '/tmp/disk/vibeoffice-transition-refusal.state';
	private const RETIREMENT_WRITE_RESERVE_MS = 1200;

	private LoggerInterface $logger;
	private ?array $verifiedRetirementPlatform = null;

	public function __construct(
		private readonly DocumentStateRepository $repository = new DocumentStateRepository(),
		?LoggerInterface $logger = null,
		private ?WebhookRefusalLogLimiter $refusalLogLimiter = null,
	)
	{
		$this->logger = $logger ?? LoggerProvider::get('disk.vibeoffice.state');
	}

	/** Preparation may request saves, but never holds the final file row or a document mutex. */
	public function prepare(int $realObjectId, OpeningBudget $budget, ?array $access = null): Result
	{
		$this->verifiedRetirementPlatform = null;
		if (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock()
			|| $budget->remainingMs() <= 0)
		{
			return $this->refuse('precondition');
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		$key = null;
		try
		{
			$file = File::loadById($realObjectId);
			if (!$file || $file->isDeleted())
			{
				return $this->refuse('file_missing');
			}
			$pending = [];
			$client = null;
			$identityChecked = false;
			$verifyRetirementPlatform = function (array $scope) use (&$client, &$identityChecked, $budget): ?string {
				if ($identityChecked || $budget->remainingMs() <= 0)
				{
					return null;
				}
				$identityChecked = true;
				$client ??= ProtocolClientFactory::create();

				return $this->verifyRetirementPlatform($scope, $client, $budget);
			};
			$census = $this->repository->getOldEditCensus($realObjectId, $budget);
			foreach ($census['states'] as $key => $state)
			{
				if ($budget->remainingMs() <= 0)
				{
					return $this->refuse('budget_expired', $key);
				}
				if ($state === null)
				{
					$pending[$key] = null;
					continue;
				}
				if (!in_array((int)($state['EDIT_SCOPE_VERSION'] ?? 0), [0, 1], true))
				{
					return $this->refuse('state_unknown', $key);
				}
				if ((int)($state['EDIT_SCOPE_VERSION'] ?? 0) === 0
					&& !$this->isSettled($state, $census['localDebt'][$key] ?? false,
						$census['localOpenTrace'][$key] ?? false, $budget, $verifyRetirementPlatform))
				{
					$pending[$key] = $state;
				}
			}
			$key = null;
			if ($pending === [])
			{
				return $budget->remainingMs() > 0 ? new Result() : $this->refuse('budget_expired');
			}
			$client ??= ProtocolClientFactory::create();
			$needsSync = false;
			$historical = [];
			$canRetire = $client instanceof RetainedRetirementClientInterface && $client->isTrustedTransport();
			foreach ($pending as $key => $state)
			{
				if ($budget->remainingMs() <= 0)
				{
					return $this->refuse('budget_expired', $key);
				}
				if ($state === null && !$canRetire)
				{
					return $this->refuse('state_unknown', $key);
				}
				if ($state !== null && $client instanceof LegacyRecoveryClientInterface && $client->isTrustedTransport()
					&& $this->repository->isEmptyLegacyEditState(
						$state, $census['localOpenTrace'][$key] ?? false, $budget,
					)
					&& ($scope = $this->repository->retirementAuthority()) !== null)
				{
					if ($budget->remainingMs() <= self::RETIREMENT_WRITE_RESERVE_MS)
					{
						return $this->refuse('budget_expired', $key);
					}
					$retired = $client->retireAbsent(
						$key, $budget->deadlineForOpen() - self::RETIREMENT_WRITE_RESERVE_MS / 1000,
					);
					$receipt = $retired->isSuccess() ? $retired->getData() : [];
					$platformId = $receipt['platformInstanceId'] ?? null;
					$expectedPlatform = $this->retirementPlatform($scope);
					if (($receipt['host_doc_key'] ?? null) === $key && ($receipt['settled_absent'] ?? null) === true
						&& SignatureStatus::isPlatformInstanceId($platformId)
						&& ($expectedPlatform === null || $platformId === $expectedPlatform))
					{
						$stored = $this->repository->storeAbsentRetirement(
							$state, $scope['authority'], $platformId, $budget,
						);
						if (!$stored->isSuccess())
						{
							return $this->refuse('retirement_proof_failed', $key, $stored);
						}
						$this->verifiedRetirementPlatform = ['authority' => $scope['authority'], 'id' => $platformId];
						continue;
					}
				}
				if ($budget->remainingMs() <= 0)
				{
					return $this->refuse('budget_expired', $key);
				}
				$requested = $client->forcesaveWithinDeadline($key, null, $budget->deadlineForOpen());
				if ($requested->isSuccess())
				{
					$needsSync = true;
				}
				else
				{
					if ($canRetire && (
						$this->isVerifiedRefusal($requested, 410, 'document_key_retired')
						|| $this->isVerifiedRefusal($requested, 404, 'not_found')
					))
					{
						$historical[$key] = false;
						continue;
					}
					if (!$this->isVerifiedRefusal($requested, 409, 'not_active'))
					{
						return $this->refuse('forcesave_refused', $key, $requested);
					}
					if ($state === null)
					{
						$historical[$key] = true;
						continue;
					}
					$settled = $this->settleInactivePlacement($client, $state, $budget, $canRetire);
					if (($settled->getData()['historicalConfirmation'] ?? false) === true)
					{
						$historical[$key] = true;
						continue;
					}
					if (!$settled->isSuccess())
					{
						return $settled;
					}
				}
			}
			$key = null;
			$seconds = $budget->remainingMs() / 1000;
			if ($needsSync && $seconds > 0)
			{
				(new SavedContentSynchronizer($client, queuedBudgetSec: $seconds, recentClosedBudgetSec: $seconds))
					->synchronize($file, $budget)
				;
			}

			// A force-save response alone cannot establish a terminal content outcome.
			$census = $this->repository->getOldEditCensus($realObjectId, $budget);
			$verified = $this->verifyStates($census, $budget, $historical);
			if (!$verified->isSuccess())
			{
				return $this->refuse('not_settled');
			}
			if ($historical !== [] && $client instanceof RetainedRetirementClientInterface)
			{
				$confirmation = new HistoricalEditConfirmation($this->repository);
				$freshFile = File::loadById($realObjectId);
				$offer = $freshFile === null
					? null
					: $confirmation->offer($freshFile, $historical, $census, $client, $budget, $access);

				$unprovenKey = $offer?->getData()['unprovenKey'] ?? null;
				if ($unprovenKey !== null)
				{
					$offer->setData([]);
				}
				$isUnavailable = $offer?->getErrorCollection()->getErrorByCode(
					HistoricalEditConfirmation::ERROR_UNAVAILABLE,
				) !== null;
				$preserveOffer = $unprovenKey !== null || $isUnavailable;
				try
				{
					if ($preserveOffer && $budget->remainingMs() <= 0)
					{
						return $offer;
					}
					// A final callback may settle some or all of these keys during the platform probes.
					$unsettled = $historical;
					$fresh = $this->repository->getOldEditCensus($realObjectId, $budget);
					$verified = $this->verifyStates($fresh, $budget, $unsettled);
					if ($preserveOffer && $budget->remainingMs() <= 0)
					{
						return $offer;
					}
					if ($verified->isSuccess() && $unsettled === [])
					{
						return $verified;
					}
					if ($unprovenKey !== null)
					{
						$state = $fresh['states'][$unprovenKey] ?? null;
						$stillUnsettled = array_key_exists($unprovenKey, $fresh['states']) && ($state === null
							|| (SharedSessionScope::version($state) === 0 && !$this->isSettled(
								$state, $fresh['localDebt'][$unprovenKey] ?? false,
								$fresh['localOpenTrace'][$unprovenKey] ?? false, $budget,
							)));
						if ($stillUnsettled || $budget->remainingMs() <= 0)
						{
							return $offer;
						}
					}
				}
				catch (OpeningBudgetExpired $exception)
				{
					if ($preserveOffer)
					{
						return $offer;
					}
					throw $exception;
				}

				if ($offer !== null && ($isUnavailable
					|| ($unprovenKey === null && $verified->isSuccess() && $unsettled === $historical)))
				{
					return $offer;
				}

				return $this->refuse('not_settled', array_key_first($historical));
			}

			return $verified;
		}
		catch (OpeningBudgetExpired)
		{
			return $this->refuse('budget_expired', $key);
		}
		catch (\Throwable $exception)
		{
			return $this->refuse('exception', $key, exception: $exception);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * An inactive placement may have a clean close or permission to reopen from the host file.
	 * Both apply only to the exact placement the host recorded.
	 */
	private function settleInactivePlacement(
		ProtocolClientInterface $client,
		array $state,
		OpeningBudget $budget,
		bool $canRetire,
	): Result
	{
		$key = $state['HOST_DOC_KEY'];
		if (!($client instanceof SavedStateClientInterface))
		{
			return $this->refuse('precondition', $key);
		}
		if (!$client->isTrustedTransport())
		{
			return $this->refuse('untrusted_transport', $key);
		}
		$savedState = $client->getSavedState($key, $budget->deadlineForOpen());
		$data = $savedState->getData();
		if (!$savedState->isSuccess() || !is_bool($data['ready'] ?? null))
		{
			return $this->refuse('saved_state_failed', $key, $savedState);
		}
		$reopenFromHost = !$data['ready'] && ($data['reopen_from_host'] ?? null) === true;
		if ((!$data['ready'] && !$reopenFromHost)
			|| !is_string($data['editor_key'] ?? null) || !is_int($data['rev'] ?? null))
		{
			return $canRetire
				? (new Result())->setData(['historicalConfirmation' => true])
				: $this->refuse('saved_state_not_ready', $key);
		}
		if ($budget->remainingMs() <= 0)
		{
			return $this->refuse('budget_expired', $key);
		}
		$stored = $this->repository->storeVerifiedTransitionProof(
			$key,
			['editorKey' => $data['editor_key'], 'rev' => $data['rev']],
			$budget,
			reopenFromHost: $reopenFromHost,
		);
		if ($budget->remainingMs() <= 0)
		{
			return $this->refuse('budget_expired', $key);
		}
		$outcome = $stored->getData()['outcome'] ?? null;
		if ($stored->isSuccess() && $outcome === 'proof_present')
		{
			// Another open has stored it; the final verification judges that proof like any other.
			return new Result();
		}
		if (!$stored->isSuccess() || $outcome !== 'stored')
		{
			return $canRetire
				? (new Result())->setData(['historicalConfirmation' => true])
				: $this->refuseTransitionProof($key, $stored);
		}
		$this->log('info', [
			'code' => 'transition_proof_stored',
			'stage' => 'proof',
			'delivery_id' => $stored->getData()['deliveryId'],
			'document_correlation_id' => DiagnosticContext::documentCorrelationId($key),
		]);

		return new Result();
	}

	private function refuseTransitionProof(string $key, Result $stored): Result
	{
		$error = $stored->getErrors()[0] ?? null;
		$outcome = $stored->getData()['outcome'] ?? null;
		$stage = match (true)
		{
			$error?->getCode() === 'vibeoffice_lock_timeout' => 'lock_timeout',
			in_array($outcome, ['placement_mismatch', 'close_delivery_missing'], true) => $outcome,
			default => 'proof_refused',
		};
		$debt = $error?->getCustomData()['terminalDebt']['kind'] ?? $stored->getData()['terminalDebt']['kind'] ?? null;

		return $this->refuse($stage, $key, debtKind: is_string($debt) ? $debt : null);
	}

	private function isVerifiedRefusal(Result $result, int $status, string $code): bool
	{
		if (count($result->getErrors()) !== 1)
		{
			return false;
		}
		$data = $result->getErrors()[0]->getCustomData();

		return is_array($data) && ($data['responseVerified'] ?? null) === true
			&& ($data['httpStatus'] ?? null) === $status
			&& ($data['platformCode'] ?? null) === $code;
	}

	/** The caller owns the final real file row. This method neither commits nor takes a named lock. */
	public function verifyLocked(File $file, ?OpeningBudget $budget = null): Result
	{
		if (!DocumentStateRepository::hasOpenTransaction() || $file->isDeleted()
			|| !$this->hasRemainingBudget($budget))
		{
			return $this->busy();
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$objectId = (int)$file->getRealObjectId();
			if (!DocumentStateRepository::fetchForUpdate(
				\Bitrix\Disk\Internals\ObjectTable::query()->setSelect(['ID'])->where('ID', $objectId),
			))
			{
				return $this->busy();
			}

			return $this->verifyStates($this->repository->getOldEditCensus($objectId, $budget), $budget);
		}
		catch (\Throwable)
		{
			return $this->busy();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** Remove settled keys from the historical candidates before offering confirmation. */
	private function verifyStates(array $census, ?OpeningBudget $budget, array &$historical = []): Result
	{
		$historical = array_intersect_key($historical, $census['states']);
		foreach ($census['states'] as $key => $state)
		{
			if ($budget !== null && $budget->remainingMs() <= 0)
			{
				return $this->busy();
			}
			if ($state === null && array_key_exists($key, $historical))
			{
				continue;
			}
			if (!$state || !in_array((int)($state['EDIT_SCOPE_VERSION'] ?? 0), [0, 1], true))
			{
				return $this->busy();
			}
			if ((int)($state['EDIT_SCOPE_VERSION'] ?? 0) !== 0
				|| $this->isSettled($state, $census['localDebt'][$key] ?? false,
					$census['localOpenTrace'][$key] ?? false, $budget))
			{
				unset($historical[$key]);
			}
			elseif (!array_key_exists($key, $historical))
			{
				return $this->busy();
			}
		}

		return $this->hasRemainingBudget($budget) ? new Result() : $this->busy();
	}

	private function isSettled(
		array $state,
		bool $localDebt,
		bool $localOpenTrace,
		?OpeningBudget $budget,
		?\Closure $verifyRetirementPlatform = null,
	): bool
	{
		if (!$this->hasRemainingBudget($budget))
		{
			return false;
		}
		try
		{
			$proof = Json::decode($state['TERMINAL_PROOF'] ?? '');
		}
		catch (\Throwable)
		{
			return false;
		}
		if (!is_array($proof))
		{
			return false;
		}
		if (TerminalProof::matchesRetiredAbsenceState($proof, $state))
		{
			$scope = $this->repository->retirementAuthority();
			if ($localDebt || $scope === null || $proof['authority'] !== $scope['authority']
				|| !$this->repository->isEmptyLegacyEditState($state, $localOpenTrace, $budget))
			{
				return false;
			}
			$platformId = $this->retirementPlatform($scope) ?? $verifyRetirementPlatform?->__invoke($scope);

			return $proof['platformInstanceId'] === $platformId && $this->hasRemainingBudget($budget);
		}
		if (TerminalProof::matchesHistoricalConfirmation($proof, $state))
		{
			return ($this->repository->retirementAuthority()['authority'] ?? null) === $proof['authority'];
		}
		$reopenFromHost = TerminalProof::matchesReopenFromHost($proof, $state);
		if ((!$reopenFromHost && !TerminalProof::matchesState($proof, $state))
			|| !$this->hasRemainingBudget($budget)
			|| !$this->repository->matchesTerminalPlacement($state, $proof, $budget)
			|| !$this->hasRemainingBudget($budget)
			|| $this->repository->hasTerminalDebt($state, localDebt: $localDebt, budget: $budget)
			|| !$this->hasRemainingBudget($budget))
		{
			return false;
		}
		return ($reopenFromHost || TerminalProof::matchesReceipt($proof, $state, $this->repository))
			&& $this->hasRemainingBudget($budget);
	}

	private function retirementPlatform(array $scope): ?string
	{
		return $scope['platformId'] ?? ($scope['authority'] === ($this->verifiedRetirementPlatform['authority'] ?? null)
			? $this->verifiedRetirementPlatform['id'] : null);
	}

	private function verifyRetirementPlatform(
		array $scope, ProtocolClientInterface $client, OpeningBudget $budget,
	): ?string
	{
		if (!$client->isTrustedTransport())
		{
			return null;
		}
		try
		{
			$status = $client->getWebhookSignatureStatus(min($budget->deadlineForOpen(), hrtime(true) / 1e9 + 1));
			$identity = $status->isSuccess() ? SignatureStatus::validate($status->getData()) : null;
		}
		catch (\Throwable)
		{
			return null;
		}
		if ($identity === null)
		{
			return null;
		}
		$platformId = $identity['platform_instance_id'];
		$this->verifiedRetirementPlatform = ['authority' => $scope['authority'], 'id' => $platformId];

		return $platformId;
	}

	private function hasRemainingBudget(?OpeningBudget $budget): bool
	{
		return $budget === null || $budget->remainingMs() > 0;
	}

	/** Each refusal is logged with what blocked it; refusals of all documents share one log window. */
	private function refuse(
		string $stage,
		?string $key = null,
		?Result $answer = null,
		?string $debtKind = null,
		?\Throwable $exception = null,
	): Result
	{
		try
		{
			$this->refusalLogLimiter ??= new WebhookRefusalLogLimiter(
				Application::getDocumentRoot() . Application::getPersonalRoot() . self::REFUSAL_LOG_STATE,
			);
			if ($this->refusalLogLimiter->allow())
			{
				$data = ($answer?->getErrors()[0] ?? null)?->getCustomData();
				$data = is_array($data) ? $data : [];
				$this->log($exception === null ? 'warning' : 'error', [
					'code' => 'transition_busy',
					'stage' => $stage,
					'httpStatus' => $data['httpStatus'] ?? null,
					'platformCode' => $data['platformCode'] ?? null,
					'terminal_debt_kind' => $debtKind,
					'exception_class' => $exception === null ? null : $exception::class,
					'document_correlation_id' => DiagnosticContext::documentCorrelationId($key),
				]);
			}
		}
		catch (\Throwable)
		{
			// Diagnostics must not change the transition result.
		}

		return $this->busy();
	}

	private function log(string $level, array $context): void
	{
		try
		{
			$this->logger->log($level, 'vibeoffice state', ['operation' => 'transition'] + $context);
		}
		catch (\Throwable)
		{
			// Diagnostics must not change the transition result.
		}
	}

	private function busy(): Result
	{
		return (new Result())->addError(new Error(
			'Old editing sessions are not settled.', 'vibeoffice_transition_busy',
		));
	}
}
