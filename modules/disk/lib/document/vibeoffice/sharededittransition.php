<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Clients\LegacyRecoveryClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClient;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientFactory;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\RetainedRetirementClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\SavedStateClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Logging\WebhookRefusalLogLimiter;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenDefect;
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
	private array $observed = [];
	private bool $deferred = false;
	private ?string $observedAuthority = null;

	public function __construct(
		private readonly DocumentStateRepository $repository = new DocumentStateRepository(),
		?LoggerInterface $logger = null,
		private ?WebhookRefusalLogLimiter $refusalLogLimiter = null,
		private readonly bool $forOpenOperation = false,
	)
	{
		$this->logger = $logger ?? LoggerProvider::get('disk.vibeoffice.state');
	}

	/** Preparation may request saves, but never holds the final file row or a document mutex. */
	public function prepare(
		int $realObjectId, OpeningBudget $budget, ?array $access = null, ?\Closure $revalidate = null,
	): Result
	{
		$this->verifiedRetirementPlatform = null;
		$this->observed = [];
		$this->observedAuthority = null;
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
					if ($this->forOpenOperation)
					{
						$this->observed[$key] = $this->repository->observeDeferredTransition($state, $file);
					}
					$pending[$key] = $state;
				}
			}
			$key = null;
			if ($pending === [])
			{
				return $budget->remainingMs() > 0 ? new Result() : $this->refuse('budget_expired');
			}
			if ($this->forOpenOperation)
			{
				$this->observedAuthority = $this->repository->retirementAuthority()['authority'] ?? null;
			}
			$client ??= ProtocolClientFactory::create();
			$missingReceipts = [];
			try
			{
				$probed = $this->probePendingKeys(
					$file, $pending, $census, $client, $budget, $revalidate !== null, $missingReceipts,
				);
			}
			catch (OpeningBudgetExpired)
			{
				$probed = $this->refuse('budget_expired');
			}
			if ($missingReceipts !== [])
			{
				$stored = $this->repository->storeMissingLegacyRetirements(
					$realObjectId, $missingReceipts, $budget, $revalidate,
				);
				if (!$stored->isSuccess())
				{
					return $stored->getErrorCollection()->getErrorByCode('vibeoffice_access_denied') !== null
						? $stored
						: $this->refuse('retirement_proof_failed', array_key_first($missingReceipts), $stored);
				}
			}
			if (!$probed->isSuccess())
			{
				return $probed;
			}
			['needsSync' => $needsSync, 'historical' => $historical] = $probed->getData();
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
				if ($this->forOpenOperation)
				{
					return $this->historicalReadiness($realObjectId, $historical, $client, $budget);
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

	/** Called only by the new opening, before its first shared marker and outside the admission transaction. */
	public function prepareForAdmission(int $objectId, OpeningBudget $budget, array $access, \Closure $revalidate): Result
	{
		if (!$this->forOpenOperation)
		{
			return $this->prepare($objectId, $budget, $access);
		}
		$attempted = [];
		do
		{
			$result = $this->prepare($objectId, $budget, $access, $revalidate);
			$data = $result->getData();
			if ($result->isSuccess() || !($data['terminal'] ?? false) || empty($data['keys']))
			{
				return $result;
			}
			foreach ($data['keys'] as $key)
			{
				$expected = $this->observed[$key] ?? null;
				if ($expected === null || isset($attempted[$key]))
				{
					return $this->refuse($expected === null ? 'deferred_record_missing' : 'not_settled', $key);
				}
				$attempted[$key] = true;
				$stored = $this->deferObserved($key, $data['stage'], $budget, $expected, $revalidate);
				if (!$stored->isSuccess())
				{
					return $stored;
				}
			}
			// A real callback or another opener may have won. Only a fresh census can settle this transition.
		}
		while ($budget->remainingMs() > 0);

		return $this->refuse('budget_expired');
	}

	/** Probe only the complete legacy rows observed while holding the view admission lock. */
	public function prepareForView(int $objectId, OpeningBudget $budget, \Closure $revalidate): Result
	{
		if (!$this->forOpenOperation || $this->observed === [] || $budget->remainingMs() <= 0
			|| DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return $this->busy();
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$client = ProtocolClientFactory::create();
			if (!$client instanceof RetainedRetirementClientInterface)
			{
				return $this->refuse('readiness_failed');
			}
			$historical = array_fill_keys(array_keys($this->observed), true);
			$result = $this->historicalReadiness($objectId, $historical, $client, $budget, allStages: true);
			if (!$result->isSuccess())
			{
				return $result;
			}
			foreach ($result->getData()['stages'] ?? [] as $key => $stage)
			{
				$stored = $this->deferObserved($key, $stage, $budget, $this->observed[$key], $revalidate);
				if (!$stored->isSuccess())
				{
					return $stored;
				}
			}
			return new Result();
		}
		catch (OpeningBudgetExpired)
		{
			return $this->refuse('budget_expired');
		}
		catch (\Throwable)
		{
			return $this->refuse('readiness_failed');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function deferObserved(string $key, string $stage, OpeningBudget $budget, array $expected, \Closure $revalidate): Result
	{
		if (in_array($stage, ['historical_confirmation', 'close_unproven'], true))
		{
			$expected['retirementAuthority'] = $this->observedAuthority;
		}
		$stored = $this->repository->storeDeferredTransition($key, $stage, $budget, $expected, $revalidate);
		if (!$stored->isSuccess() && $stored->getErrorCollection()->getErrorByCode('vibeoffice_access_denied') === null)
		{
			return $this->refuse('not_settled', $key);
		}
		if (in_array($stored->getData()['outcome'] ?? null, ['stored', 'already_deferred'], true))
		{
			$this->deferred = true;
		}
		return $stored;
	}

	public function missingFile(): Result
	{
		return $this->forOpenOperation ? $this->classified('file_missing', []) : $this->busy();
	}

	public function withDeferredDefect(Result $result): Result
	{
		return $this->deferred
			? $result->setData($result->getData() + ['defect' => OpenDefect::DeferredRecord->value])
			: $result;
	}

	/** Collect verified platform receipts outside the file transaction. */
	private function probePendingKeys(
		File $file,
		array $pending,
		array $census,
		ProtocolClientInterface $client,
		OpeningBudget $openingBudget,
		bool $canRevalidate,
		array &$missingReceipts,
	): Result
	{
		$needsSync = false;
		$historical = [];
		$canRetire = $client instanceof RetainedRetirementClientInterface && $client->isTrustedTransport();
		$budget = $openingBudget;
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
			$missingScope = $state === null && $canRevalidate && $canRetire
				&& $client instanceof LegacyRecoveryClientInterface ? $this->repository->retirementAuthority() : null;
			$missingSource = $missingScope === null
				? null
				: $this->repository->observeMissingLegacyRetirement($key, $file, $census, $budget);
			$requested = $client->forcesaveWithinDeadline($key, null, $budget->deadlineForOpen());
			if ($missingSource !== null && $this->isVerifiedRefusal($requested, 404, 'not_found'))
			{
				$absence = $this->retireMissingLegacy($key, $client, $openingBudget, $missingScope);
				if (!$absence->isSuccess())
				{
					return $absence;
				}
				if ($missingReceipts === [])
				{
					// Keep time to persist verified receipts even if a later probe refuses or times out.
					$budget = $budget->limitedTo(max(0, $budget->remainingMs() - self::RETIREMENT_WRITE_RESERVE_MS));
				}
				$platformId = $absence->getData()['platformId'];
				$missingReceipts[$key] = ['source' => $missingSource, 'scope' => $missingScope, 'platformId' => $platformId];
				$this->verifiedRetirementPlatform = ['authority' => $missingScope['authority'], 'id' => $platformId];
				continue;
			}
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
		return (new Result())->setData(['needsSync' => $needsSync, 'historical' => $historical]);
	}

	private function retireMissingLegacy(
		string $key,
		RetainedRetirementClientInterface&LegacyRecoveryClientInterface $client,
		OpeningBudget $budget,
		array $scope,
	): Result
	{
		if ($budget->remainingMs() <= self::RETIREMENT_WRITE_RESERVE_MS)
		{
			return $this->refuse('budget_expired', $key);
		}
		$deadline = $budget->deadlineForOpen() - self::RETIREMENT_WRITE_RESERVE_MS / 1000;
		$readiness = $client->getRetirementReadiness($key, $deadline);
		if (!$readiness->isSuccess())
		{
			return $this->refuse('readiness_failed', $key);
		}
		$readiness = ProtocolClient::validateRetirementReadiness($key, $readiness->getData());
		if (!$readiness->isSuccess())
		{
			return $this->refuse('readiness_invalid', $key);
		}
		$data = $readiness->getData();
		if ($data['state'] !== 'ready' || $data['closed_outcome_unknown'] !== null)
		{
			return $this->refuse('not_settled', $key);
		}
		if ($budget->remainingMs() <= self::RETIREMENT_WRITE_RESERVE_MS)
		{
			return $this->refuse('budget_expired', $key);
		}
		$retired = $client->retireAbsent($key, $deadline);
		$receipt = $retired->isSuccess() ? $retired->getData() : [];
		$platformId = $receipt['platformInstanceId'] ?? null;
		$expectedPlatform = $this->retirementPlatform($scope);
		if (($receipt['host_doc_key'] ?? null) !== $key || ($receipt['settled_absent'] ?? null) !== true
			|| !SignatureStatus::isPlatformInstanceId($platformId)
			|| ($expectedPlatform !== null && $platformId !== $expectedPlatform))
		{
			return $this->refuse('not_settled', $key);
		}
		return (new Result())->setData(['platformId' => $platformId]);
	}

	private function historicalReadiness(
		int $objectId,
		array $historical,
		RetainedRetirementClientInterface $client,
		OpeningBudget $budget,
		bool $allStages = false,
	): Result
	{
		if ($this->observedAuthority === null || !$client->isTrustedTransport())
		{
			return $this->refuse('readiness_failed');
		}
		$stages = [];
		foreach ($historical as $key => $_)
		{
			if ($budget->remainingMs() <= 0)
			{
				return $this->refuse('budget_expired', $key);
			}
			try
			{
				$response = $client->getRetirementReadiness($key, $budget->deadlineForOpen());
			}
			catch (\Throwable)
			{
				return $this->refuse('readiness_failed', $key);
			}
			if ($response->isSuccess())
			{
				$response = ProtocolClient::validateRetirementReadiness($key, $response->getData());
			}
			if (!$response->isSuccess())
			{
				$invalid = $response->getErrorCollection()->getErrorByCode('vibeoffice_retirement_readiness_invalid') !== null;
				$stages[$key] = $invalid ? 'readiness_invalid' : 'readiness_failed';
				continue;
			}
			$state = $response->getData()['state'];
			$stages[$key] = $state === 'ready' ? 'historical_confirmation' : $state;
		}
		$census = $this->repository->getOldEditCensus($objectId, $budget);
		$verified = $this->verifyStates($census, $budget, $historical);
		if (!$verified->isSuccess() || $budget->remainingMs() <= 0)
		{
			return $this->refuse('not_settled');
		}
		$pending = array_intersect_key($stages, $historical);
		if ($pending === [])
		{
			return $verified;
		}
		foreach ($pending as $key => $stage)
		{
			if (!TerminalProof::isDeferredStage($stage))
			{
				return $this->refuse($stage, $key);
			}
		}
		if ($allStages)
		{
			return (new Result())->setData(['stages' => $pending]);
		}
		$stage = reset($pending);
		return $this->classified($stage, array_keys($pending, $stage, true));
	}

	private function classified(string $stage, array $keys): Result
	{
		$fileMissing = $stage === 'file_missing';
		$result = $fileMissing ? (new Result())->addError(new Error('The file is unavailable.', 'file_missing')) : $this->busy();
		return $result->setData(['stage' => $stage, 'terminal' => $fileMissing || TerminalProof::isDeferredStage($stage), 'keys' => $keys]);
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
	public function verifyLocked(File $file, ?OpeningBudget $budget = null, ?Open\EntryAdmission $view = null): Result
	{
		if (!DocumentStateRepository::hasOpenTransaction()
			|| ($file->isDeleted() && (!$view?->isUnifiedObjectView() || (int)$view->file->getRealObjectId() !== (int)$file->getId()))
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

			$census = $this->repository->getOldEditCensus($objectId, $budget);
			if ($view === null || !$this->forOpenOperation)
			{
				return $this->verifyStates($census, $budget);
			}

			$historical = array_fill_keys(array_keys($census['states']), true);
			$verified = $this->verifyStates($census, $budget, $historical);
			if (!$verified->isSuccess() || $historical === [])
			{
				return $verified;
			}
			$observed = [];
			foreach ($historical as $key => $_)
			{
				$state = $census['states'][$key];
				if ($state === null || ($census['localDebt'][$key] ?? false) || !$this->hasRemainingBudget($budget))
				{
					return $this->busy();
				}
				$observed[$key] = $this->repository->observeDeferredTransition($state, $file);
				if ($observed[$key] === null)
				{
					return $this->busy();
				}
			}
			$this->observed = $observed;
			$this->observedAuthority = $this->repository->retirementAuthority()['authority'] ?? null;
			return $this->busy()->setData(['viewReadinessRequired' => true]);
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
		if ($this->forOpenOperation && ($proof['kind'] ?? null) === 'transition_deferred')
		{
			$valid = $this->repository->canReuseDeferredTransition($state, $localDebt, $budget);
			if ($valid)
			{
				$this->deferred = true;
			}
			return $valid;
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
		if ($this->forOpenOperation)
		{
			return $this->classified($stage, $key === null ? [] : [$key]);
		}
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
		if ($this->forOpenOperation)
		{
			return;
		}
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
