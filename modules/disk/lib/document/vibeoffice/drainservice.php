<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientFactory;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Driver;
use Bitrix\Main\Application;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Closure;

/**
 * Safe drain of active vibeoffice sessions on rollback.
 *
 * This path first persists in-flight edits with `forcesave`, waits until the corresponding
 * `document.saved` delivery is applied, and only then deletes the local session row. A
 * `not_active` platform response can skip the wait once Disk has no staged save or
 * saved notification that still needs the local sessions.
 *
 * The protocol has no close-session command. After a confirmed save, the drain revokes grants
 * of all local participants for the document key and then finalizes its local sessions together.
 * Revoke progress is persisted so a later agent run resumes from the last completed participant page.
 */
final class DrainService
{
	/** Self-rescheduling drain agent name; single source of truth for register() and drainAgent(). */
	private const AGENT_NAME = self::class . '::drainAgent();';
	private const CURSOR_OPTION = 'vibeoffice_drain_last_session_id';
	private const PARTICIPANT_PROGRESS_OPTION = 'vibeoffice_drain_participant_progress';
	private const SHARED_REVOKE_CURSOR_OPTION = 'vibeoffice_drain_shared_revoke_cursor';
	private const SHARED_REVOKE_PAGE_SIZE = 100;
	/** No active vibeoffice session has an ID at or below this bound; rows above it are not checked yet. */
	private const FLOOR_OPTION = 'vibeoffice_drain_floor_session_id';
	private const CONFIGURATION_FAILURES_OPTION = 'vibeoffice_drain_config_failures';
	private const MAX_CONFIGURATION_FAILURES = 24;
	private const FLOOR_PAGE_SIZE = 1000;
	private const RUN_TIME_BUDGET_SECONDS = 30.0;
	private const LOGGER_ID = 'disk.vibeoffice.drain';

	private ProtocolClientInterface $protocolClient;
	private Configuration $configuration;
	private SavedDeliveryWaiterInterface $savedDeliveryWaiter;
	private TerminalSessionFinalizerInterface $terminalSessionFinalizer;
	private Closure $clock;

	/**
	 * @param ProtocolClientInterface|null $protocolClient injectable for tests; built from
	 *        the configuration by default.
	 * @param Configuration|null $configuration injectable for tests.
	 * @param SavedDeliveryWaiterInterface|null $savedDeliveryWaiter injectable for tests.
	 * @param TerminalSessionFinalizerInterface|null $terminalSessionFinalizer injectable for tests.
	 * @param Closure|null $clock monotonic clock injectable for tests.
	 *
	 * @throws \Bitrix\Main\Config\ConfigurationException when the client cannot be assembled
	 */
	public function __construct(
		?ProtocolClientInterface $protocolClient = null,
		?Configuration $configuration = null,
		?SavedDeliveryWaiterInterface $savedDeliveryWaiter = null,
		?TerminalSessionFinalizerInterface $terminalSessionFinalizer = null,
		?Closure $clock = null,
	)
	{
		$this->protocolClient = $protocolClient ?? ProtocolClientFactory::create();
		$this->configuration = $configuration ?? ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');
		$this->savedDeliveryWaiter = $savedDeliveryWaiter ?? new SavedDeliveryWaiter();
		$this->terminalSessionFinalizer = $terminalSessionFinalizer ?? new TerminalSessionFinalizer();
		$this->clock = $clock ?? static fn(): float => microtime(true);
	}

	/**
	 * Registers the self-rescheduling drain agent in the successful open's background job.
	 *
	 * The agent is not installed unconditionally at module install/update anymore: on portals
	 * that never enabled vibeoffice it would otherwise probe the hot, shared
	 * `b_disk_document_session` table hourly for nothing. Instead it is created the first time a
	 * vibeoffice session is actually opened, so it exists ONLY where vibeoffice was really used.
	 *
	 * Idempotent: {@see \CAgent::AddAgent()} de-duplicates by NAME (with `existError: false` it
	 * returns the existing agent id without a duplicate and without throwing), so every successful
	 * open can queue registration in the same request after its response. It also re-installs the agent
	 * after {@see self::drainAgent()} self-unregistered on an idle portal. The next time vibeoffice is used, register()
	 * brings the drain reconciler back.
	 */
	public static function register(): void
	{
		\CAgent::AddAgent(self::AGENT_NAME, 'disk', 'N', 3600, existError: false);
	}

	/**
	 * Background entry point for the rollback drain.
	 *
	 * The drain is a rollback-only procedure whose first step is {@see Configuration::disableOnPortal()},
	 * so it must NEVER run while vibeoffice is live on the portal. There is no admin call site
	 * that runs {@see self::drain()}; disabling vibeoffice is a switch of the feature registry. Without
	 * this agent a manual roll-back would leave the already-open sessions to lose their final
	 * `document.saved`. This agent reconciles that state: once the portal flag is already
	 * off, it finishes draining the sessions that are still active. It is a no-op while the flag
	 * is on (normal operation). The agent skips the disable step of {@see self::drain()}: whatever
	 * turned the flag off (a rule, a requirement or the stored value), that decision of the
	 * registry stays as it is. A run that leaves sessions undrained is logged and retried.
	 *
	 * Lazy lifecycle: the agent is (re)installed on demand by {@see self::register()} from the
	 * successful open's background job, so it exists only on portals that actually used vibeoffice. When the
	 * flag is off AND nothing is left to drain the agent SELF-UNREGISTERS (returns ''), so an idle
	 * portal keeps no hourly probe of the hot shared session table; the next open re-registers it.
	 * While the flag is on the probe is skipped entirely (early return BEFORE any table scan or
	 * protocol client build).
	 *
	 * The probe for active sessions pages the shared table by the primary key from a stored lower bound
	 * ({@see self::probeActiveSessions()}). An unconfigured platform integration fails every run with
	 * {@see ConfigurationException}; after {@see self::MAX_CONFIGURATION_FAILURES} such runs in a row the
	 * remaining sessions are abandoned ({@see self::abandonActiveSessions()}) so the agent can go away.
	 *
	 * @return string the agent re-registration call, or '' to self-unregister when idle.
	 */
	public static function drainAgent(): string
	{
		/** @var Configuration $configuration */
		$configuration = ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');

		// Never drain while vibeoffice is live: the drain's first step disables the portal flag.
		if (Feature::isEnabledOnPortal())
		{
			return self::AGENT_NAME;
		}

		$hasActiveSessions = self::probeActiveSessions(microtime(true), static fn(): float => microtime(true));
		// The run budget ended before the table end: the next run resumes from the stored floor.
		if ($hasActiveSessions === null)
		{
			return self::AGENT_NAME;
		}

		// Flag already off and nothing left to drain: the portal is idle. Self-unregister before
		// constructing a protocol client, which can fail on an unconfigured portal.
		if (!$hasActiveSessions && !self::hasPendingSharedRevokes())
		{
			foreach (
				[
					self::CURSOR_OPTION,
					self::PARTICIPANT_PROGRESS_OPTION,
					self::SHARED_REVOKE_CURSOR_OPTION,
					self::FLOOR_OPTION,
					self::CONFIGURATION_FAILURES_OPTION,
				] as $name
			)
			{
				Option::delete(Driver::INTERNAL_MODULE_ID, ['name' => $name]);
			}

			return '';
		}

		try
		{
			$result = (new self(null, $configuration))->drainActiveSessions();
			if (!$result->isSuccess())
			{
				self::logUndrainedRun($result);
			}
			if (Option::get(Driver::INTERNAL_MODULE_ID, self::CONFIGURATION_FAILURES_OPTION, '') !== '')
			{
				Option::delete(Driver::INTERNAL_MODULE_ID, ['name' => self::CONFIGURATION_FAILURES_OPTION]);
			}
		}
		catch (ConfigurationException)
		{
			// Platform integration is not configured, so the in-flight edits cannot be
			// persisted from here; leave the sessions in place and retry on the next run
			// until the bounded number of failures in a row is reached.
			$failures = (int)Option::get(Driver::INTERNAL_MODULE_ID, self::CONFIGURATION_FAILURES_OPTION, 0) + 1;
			Option::set(Driver::INTERNAL_MODULE_ID, self::CONFIGURATION_FAILURES_OPTION, (string)$failures);
			if ($hasActiveSessions && $failures >= self::MAX_CONFIGURATION_FAILURES)
			{
				self::abandonActiveSessions();
			}
		}

		return self::AGENT_NAME;
	}

	/**
	 * Closes the remaining active vibeoffice sessions without saving: the platform integration stayed
	 * unconfigured for {@see self::MAX_CONFIGURATION_FAILURES} runs in a row, so their edits cannot be
	 * persisted from this portal at all. Rows are kept; MaintenanceAgent cleans them up later.
	 *
	 * @return int the number of closed sessions.
	 */
	public static function abandonActiveSessions(
		?TerminalSessionFinalizerInterface $finalizer = null,
		?Closure $clock = null,
	): int
	{
		$finalizer ??= new TerminalSessionFinalizer();
		$clock ??= static fn(): float => microtime(true);
		$startedAt = $clock();
		$lastSessionId = self::getFloor();
		$visitedHashes = [];
		$closed = 0;
		$failed = 0;

		while ($clock() - $startedAt < self::RUN_TIME_BUDGET_SECONDS)
		{
			$sessions = self::getActiveSessions($lastSessionId, self::FLOOR_PAGE_SIZE, $lastScannedId);
			if ($lastScannedId === null)
			{
				break;
			}
			$lastSessionId = $lastScannedId;

			foreach ($sessions as $session)
			{
				$documentHash = (string)$session->getExternalHash();
				if (isset($visitedHashes[$documentHash]))
				{
					continue;
				}
				if ($clock() - $startedAt >= self::RUN_TIME_BUDGET_SECONDS)
				{
					break 2;
				}

				$visitedHashes[$documentHash] = true;
				$result = $finalizer->abandonDocument($documentHash);
				if ($result->isSuccess())
				{
					$closed += count($result->getData()['sessionIds'] ?? []);
				}
				else
				{
					$failed++;
				}
			}
		}

		(new LoggerFactory())
			->createById(self::LOGGER_ID, isCheckEnabledFromRegistry: false)
			?->error(
				'Vibeoffice drain: platform integration is not configured, {closed} active sessions closed'
				. ' without saving, {failed} documents failed.',
				[
					'closed' => $closed,
					'failed' => $failed,
				],
			)
		;

		return $closed;
	}

	private static function logUndrainedRun(Result $result): void
	{
		$codes = array_unique(array_map(
			static fn (Error $error): string => (string)$error->getCode(),
			$result->getErrors(),
		));

		(new LoggerFactory())
			->createById(self::LOGGER_ID, isCheckEnabledFromRegistry: false)
			?->warning(
				'Vibeoffice drain: {errors} errors ({codes}), the active sessions are retried on the next run.',
				[
					'errors' => count($result->getErrors()),
					'codes' => implode(', ', $codes),
				],
			)
		;
	}

	/**
	 * Whether any vibeoffice session is still active, to avoid building a protocol client (and
	 * re-running the drain) when there is nothing to do.
	 *
	 * The shared table has no index by SERVICE/STATUS, so it is read by primary-key pages above the
	 * stored floor and the service and status are checked here. The floor moves right below the first
	 * active session (which stays in the next `ID > floor` probe) or to the last row looked at.
	 *
	 * @return bool|null null when the run budget ended before an answer; the next run resumes from the floor.
	 */
	private static function probeActiveSessions(float $startedAt, Closure $clock): ?bool
	{
		$storedFloor = self::getFloor();
		$floor = $storedFloor;
		$hasActiveSessions = null;

		while ($hasActiveSessions === null && $clock() - $startedAt < self::RUN_TIME_BUDGET_SECONDS)
		{
			$rows = DocumentSessionTable::getList([
				'select' => ['ID', 'SERVICE', 'STATUS'],
				'filter' => ['>ID' => $floor],
				'order' => ['ID' => 'ASC'],
				'limit' => self::FLOOR_PAGE_SIZE,
			]);
			$count = 0;
			while ($row = $rows->fetch())
			{
				$count++;
				$id = (int)$row['ID'];
				if (
					$row['SERVICE'] === DocumentService::Vibeoffice->value
					&& (int)$row['STATUS'] === DocumentSessionTable::STATUS_ACTIVE
				)
				{
					$floor = $id - 1;
					$hasActiveSessions = true;

					break;
				}

				$floor = $id;
			}

			if ($hasActiveSessions === null && $count < self::FLOOR_PAGE_SIZE)
			{
				$hasActiveSessions = false;
			}
		}

		if ($floor !== $storedFloor)
		{
			Option::set(Driver::INTERNAL_MODULE_ID, self::FLOOR_OPTION, (string)$floor);
		}

		return $hasActiveSessions;
	}

	private static function getFloor(): int
	{
		return max(0, (int)Option::get(Driver::INTERNAL_MODULE_ID, self::FLOOR_OPTION, 0));
	}

	/**
	 * Runs the full drain. Returns a {@see Result} aggregating any per-session errors
	 * (the drain is best-effort across sessions: a failure on one session does not abort
	 * the rest, but every unsaved-edit loss is surfaced as an error).
	 *
	 * A refused disable ends the drain before any session is touched: while the registry keeps vibeoffice
	 * on, new opens still route to it, so the sessions are not the last ones yet.
	 */
	public function drain(): Result
	{
		// Step 1: stop routing new opens to vibeoffice.
		try
		{
			$this->configuration->disableOnPortal();
		}
		catch (ConfigurationException $exception)
		{
			return (new Result())->addError(
				new Error($exception->getMessage(), 'vibeoffice_feature_change_failed'),
			);
		}

		return $this->drainActiveSessions();
	}

	/**
	 * The drain of the sessions themselves, after the flag is off; the agent starts here.
	 */
	private function drainActiveSessions(): Result
	{
		$result = new Result();
		$startedAt = ($this->clock)();
		$this->pruneParticipantProgress();
		$this->drainPendingSharedRevokes($result, $startedAt);

		// Step 2: drain primary-key pages within the run budget without starting new work past it.
		// No active session lies at or below the floor, so the cursor never goes under it.
		$floor = self::getFloor();
		$storedCursor = $this->getCursor();
		$lastSessionId = max($storedCursor, $floor);
		$rewound = false;
		$cursorBlocked = false;
		$drainedDocumentHashes = [];
		while (!$cursorBlocked && $this->hasTimeBudget($startedAt))
		{
			$sessions = self::getActiveSessions($lastSessionId, self::FLOOR_PAGE_SIZE, $lastScannedId);
			if ($lastScannedId === null)
			{
				// The table end: the rows between the floor and the cursor are looked at once more per run.
				if ($rewound || $lastSessionId <= $floor)
				{
					break;
				}
				$lastSessionId = $floor;
				$rewound = true;

				continue;
			}

			foreach ($sessions as $session)
			{
				if (!$this->hasTimeBudget($startedAt))
				{
					$cursorBlocked = true;

					break;
				}

				$documentHash = $session->getExternalHash();
				if (!array_key_exists($documentHash, $drainedDocumentHashes))
				{
					$drainedDocumentHashes[$documentHash] = $this->drainSession($session, $result, $startedAt);
				}

				// Retry failures at the start of the next run. A trash save already has its own
				// retry in DS, so the scan can continue and revisit its sessions on wraparound.
				$cursorBlocked = $cursorBlocked || $drainedDocumentHashes[$documentHash] === false;
				if ($cursorBlocked)
				{
					continue;
				}

				$lastSessionId = (int)$session->getId();
			}

			// A page without active sessions after the filter is not the table end: go on past it.
			if (!$cursorBlocked)
			{
				$lastSessionId = $lastScannedId;
			}
		}

		if ($lastSessionId !== $storedCursor)
		{
			$this->saveCursor($lastSessionId);
		}
		if (self::hasPendingSharedRevokes())
		{
			$result->addError(new Error('Vibeoffice drain: shared grant revocation is pending.', 'drain_revoke_pending'));
		}

		return $result;
	}

	/** The revoke-state index answers completion independently of the local session status and floor. */
	private static function hasPendingSharedRevokes(): bool
	{
		if (!SharedEditingUsage::hasBeenUsed() || !SharedEditingSchema::hasColumns()) { return false; }
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return (bool)PlatformSessionTable::query()->setSelect(['ID'])
				->where('ACCESS_REVOKE_STATE', 1)->setLimit(1)->fetch();
		}
		finally { $pool->useMasterOnly(false); }
	}

	/** A fixed primary-key page keeps retries fair even when an earlier subject never acknowledges. */
	private function drainPendingSharedRevokes(Result $result, float $startedAt): void
	{
		if (!$this->hasTimeBudget($startedAt) || !self::hasPendingSharedRevokes()) { return; }
		$cursor = max(0, (int)Option::get('disk', self::SHARED_REVOKE_CURSOR_OPTION, '0'));
		$query = PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->setOrder(['ID' => 'ASC'])->setLimit(self::SHARED_REVOKE_PAGE_SIZE);
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = (clone $query)->where('ID', '>', $cursor)->fetchAll();
			if (!$rows && $cursor > 0)
			{
				$cursor = 0;
				$rows = (clone $query)->where('ID', '>', 0)->fetchAll();
			}
		}
		finally { $pool->useMasterOnly(false); }
		$visited = [];
		foreach ($rows as $row)
		{
			if (!$this->hasTimeBudget($startedAt)) { break; }
			$cursor = (int)$row['ID'];
			if ((int)$row['ACCESS_REVOKE_STATE'] !== 1) { continue; }
			$session = DocumentSession::loadById((int)$row['DOCUMENT_SESSION_ID']);
			if ($session && SharedSessionScope::matchesBinding($session, $row))
			{
				if (isset($visited[$row['HOST_DOC_KEY']])) { continue; }
				$visited[$row['HOST_DOC_KEY']] = true;
				// Inactive API carriers still own unsaved content: retain the normal save-before-revoke path.
				$this->drainSession($session, $result, $startedAt);
			}
			else
			{
				// Missing or unknown receipts cannot confirm a revoke; the final debt probe keeps the drain open.
				$deadline = hrtime(true) / 1e9 + max(0, self::RUN_TIME_BUDGET_SECONDS - (($this->clock)() - $startedAt));
				$retry = (new AccessRevocation(protocolClient: $this->protocolClient))->processBinding($cursor, $deadline);
				$result->addErrors($retry->getErrors());
			}
		}
		Option::set('disk', self::SHARED_REVOKE_CURSOR_OPTION, (string)$cursor);
	}

	private function hasTimeBudget(float $startedAt): bool
	{
		return ($this->clock)() - $startedAt < self::RUN_TIME_BUDGET_SECONDS;
	}

	/**
	 * @return bool|null true if drained, false on retryable failure, null while DS retries a trash save
	 */
	private function drainSession(DocumentSession $session, Result $result, ?float $startedAt = null): ?bool
	{
		$documentHash = $session->getExternalHash();
		$startedAt ??= ($this->clock)();
		$sessionsByKey = [];
		foreach ($this->getSessionsByHash($documentHash) as $participant)
		{
			$sessionsByKey[HostDocumentKey::resolve($participant)][] = $participant;
		}

		$saved = true;
		$deferred = false;
		$keysToRevoke = [];
		foreach (array_keys($sessionsByKey) as $docKey)
		{
			$repository = new DocumentStateRepository($this->configuration);
			$state = $repository->getByKey($docKey);
			if ($state && SharedSessionScope::version($state) === 1 && !$repository->isInCurrentNamespace($state))
			{
				$result->addError(new Error('Vibeoffice drain: the shared room belongs to a previous platform.',
					'vibeoffice_namespace_changed'));
				return false;
			}
			if (!$this->hasTimeBudget($startedAt))
			{
				$result->addError(new Error('Vibeoffice drain: run budget exhausted.', 'drain_budget_exhausted'));

				return false;
			}

			$saveResult = $this->saveDocumentScope($docKey);
			if (!$saveResult->isSuccess())
			{
				$result->addErrors($saveResult->getErrors());
				$saved = false;
			}
			elseif ($saveResult->getData()['deferred'] ?? false)
			{
				$deferred = true;
			}
			elseif ($saveResult->getData()['requiresRevoke']
				|| SharedSessionScope::version((new DocumentStateRepository())->getByKey($docKey) ?? []) === 1)
			{
				$keysToRevoke[] = $docKey;
			}
		}
		if (!$saved)
		{
			return false;
		}

		if ($deferred)
		{
			return null;
		}

		foreach ($keysToRevoke as $docKey)
		{
			if (!$this->revokeAllGrants($documentHash, $docKey, $sessionsByKey[$docKey], $startedAt))
			{
				$result->addError(new Error(
					"Vibeoffice drain: run budget exhausted while revoking grants for {$docKey}.",
					'drain_budget_exhausted',
				));

				return false;
			}
		}

		return $this->finalizeDocument($documentHash, $result);
	}

	private function saveDocumentScope(string $docKey): Result
	{
		$result = new Result();

		// Capture the monotonic ledger boundary before forcesave so stale same-second
		// saved deliveries cannot confirm this drain attempt.
		$savedDeliveryIdBoundary = $this->savedDeliveryWaiter->getProcessedDeliveryIdBoundary();

		// Step 2a: ask the platform to persist the current state.
		$forcesaveResult = $this->protocolClient->forcesave($docKey, null);
		if (!$forcesaveResult->isSuccess())
		{
			if ($this->isNotActive($forcesaveResult))
			{
				$deferred = SavedDownloadSynchronizer::readOnPrimary(
					static fn() => DeliveryTable::queryRetainingSessions(MaintenanceAgent::getRetentionThreshold(new DateTime()))
						->setSelect(['ID'])
						->where('HOST_DOC_KEY', $docKey)
						->setLimit(1)
						->fetch(),
				);
				if ($deferred)
				{
					return $result->setData(['deferred' => true]);
				}

				return $result->setData(['requiresRevoke' => false]);
			}

			// A real forcesave failure: do NOT delete the local row. That would risk
			// dropping a session whose edits were never persisted.
			return $result->addError(new Error(
				"Vibeoffice drain: forcesave failed for {$docKey}.",
				'forcesave_failed',
				['errors' => $forcesaveResult->getErrors()],
			));
		}

		// Step 2b: wait until the document.saved(source=forcesave) webhook has landed and
		// uploadVersion was applied (signalled by a fresh applied saved-delivery for the key).
		if (
			$this->savedDeliveryWaiter->wait($docKey, $savedDeliveryIdBoundary)
			!== SavedDeliveryWaiterInterface::OUTCOME_SAVED
		)
		{
			return $result->addError(new Error(
				"Vibeoffice drain: timed out waiting for the saved webhook for {$docKey}.",
				'saved_timeout',
			));
		}

		return $result->setData(['requiresRevoke' => true]);
	}

	/**
	 * Revokes the grants of every participant of the document key. Participants are the
	 * distinct subjects of the scope, including registered sessions with another local hash.
	 * Shared grants require confirmation; legacy grants remain best-effort on deactivation.
	 *
	 * Progress is written once per document instead of once per participant: an option write
	 * drops the whole option cache of the module.
	 */
	private function revokeAllGrants(
		string $documentHash,
		string $docKey,
		array $participants,
		float $startedAt,
	): bool
	{
		$repository = new DocumentStateRepository();
		$scope = SharedSessionScope::version($repository->getByKey($docKey) ?? []);
		if ($scope !== 0)
		{
			return $scope === 1 && $this->revokeSharedGrants($repository, $documentHash, $docKey, $startedAt);
		}
		$processedUserIds = array_fill_keys($this->getParticipantProgress($documentHash, $docKey), true);
		$userIds = $this->getParticipantUserIds($docKey, $participants);
		$revoked = false;
		foreach ($userIds as $userId)
		{
			if (isset($processedUserIds[$userId]))
			{
				continue;
			}

			if (!$this->hasTimeBudget($startedAt))
			{
				if ($revoked)
				{
					$this->saveParticipantProgress($documentHash, $docKey, array_keys($processedUserIds));
				}

				return false;
			}

			$this->protocolClient->revokeGrant($docKey, (string)$userId);
			$processedUserIds[$userId] = true;
			$revoked = true;
		}

		if ($revoked)
		{
			$this->saveParticipantProgress($documentHash, $docKey, array_keys($processedUserIds));
		}

		return true;
	}

	/** Shared subjects include anonymous visitors; only the exact acknowledged revoke ends their grant. */
	private function revokeSharedGrants(
		DocumentStateRepository $repository,
		string $documentHash,
		string $docKey,
		float $startedAt,
	): bool
	{
		// A separate scope cannot interpret a previous version's numeric user IDs as registry progress.
		$progressKey = $docKey . ':shared-revoke';
		$cursor = $initialCursor = max(0, (int)($this->getParticipantProgress($documentHash, $progressKey)[0] ?? 0));
		$revocation = new AccessRevocation($repository, $this->protocolClient);
		try
		{
			do
			{
				if (!$this->hasTimeBudget($startedAt)) { return false; }
				$deadline = hrtime(true) / 1e9 + max(0, self::RUN_TIME_BUDGET_SECONDS - (($this->clock)() - $startedAt));
				$prepared = $repository->withLockedDocument($docKey, function (array $state) use ($repository, $cursor): Result {
					if (SharedSessionScope::version($state) !== 1)
					{
						return (new Result())->addError(new Error('Unknown shared revoke scope.', 'drain_revoke_pending'));
					}
					$rows = DocumentStateRepository::fetchAllForUpdate(PlatformSessionTable::query()
						->setSelect(SharedEditingSchema::sessionFields())->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])
						->where('ID', '>', $cursor)->setOrder(['ID' => 'ASC'])->setLimit(100));
					$sessionIds = array_values(array_unique(array_filter(
						array_map(static fn(array $row): int => (int)($row['DOCUMENT_SESSION_ID'] ?? 0), $rows),
						static fn(int $id): bool => $id > 0,
					)));
					if ($sessionIds !== [])
					{
						sort($sessionIds, SORT_NUMERIC);
						$localRows = DocumentStateRepository::fetchAllForUpdate(DocumentSessionTable::query()
							->setSelect(['ID', 'CONTEXT'])->whereIn('ID', $sessionIds)->setOrder(['ID' => 'ASC']));
						foreach ($localRows as $localRow)
						{
							$localSession = DocumentSession::buildFromArray($localRow);
							if (!DocumentSessionManager::hasAbandonedSavePending($localSession))
							{
								continue;
							}
							$clearedContext = DocumentSessionManager::withAbandonedSavePending(
								is_string($localRow['CONTEXT'] ?? null) ? $localRow['CONTEXT'] : null,
								false,
							);
							if ($clearedContext === null)
							{
								return (new Result())->addError(new Error('Could not clear abandoned save debt.', 'drain_revoke_pending'));
							}
							$cleared = DocumentSessionTable::update((int)$localRow['ID'], ['CONTEXT' => $clearedContext]);
							if (!$cleared->isSuccess())
							{
								return (new Result())->addErrors($cleared->getErrors());
							}
						}
					}
					$registry = new SessionRegistry($repository);
					$ids = [];
					foreach ($rows as $row)
					{
						if ((int)$row['ACCESS_REVOKE_STATE'] === 2
							&& in_array($row['STATUS'], [PlatformSessionTable::STATUS_TERMINATED, PlatformSessionTable::STATUS_REFUSED], true))
						{
							continue;
						}
						$result = $registry->markRevokeLocked($row);
						if (!$result->isSuccess()) { return $result; }
						if ($result->getData()['pending']) { $ids[] = (int)$row['ID']; }
					}
					return (new Result())->setData(['ids' => $ids, 'count' => count($rows),
						'lastId' => $rows ? (int)end($rows)['ID'] : $cursor]);
				}, deadline: $deadline);
				if (!$prepared->isSuccess()) { return false; }
				$confirmed = true;
				foreach ($prepared->getData()['ids'] as $id)
				{
					if (!$this->hasTimeBudget($startedAt)) { return false; }
					$result = $revocation->processBinding($id, $deadline);
					$confirmed = $confirmed && $result->isSuccess() && ($result->getData()['confirmed'] ?? false);
				}
				if (!$confirmed) { return false; }
				$cursor = $prepared->getData()['lastId'];
			}
			while ($prepared->getData()['count'] === 100);
			return true;
		}
		finally
		{
			if ($cursor !== $initialCursor) { $this->saveParticipantProgress($documentHash, $progressKey, [$cursor]); }
		}
	}

	/** @param DocumentSession[] $participants */
	private function getParticipantUserIds(string $docKey, array $participants): array
	{
		$userIds = [];
		foreach ($participants as $session)
		{
			$userId = $session->getUserId();
			if ($userId > 0)
			{
				$userIds[$userId] = true;
			}
		}

		$sessionIds = (new SessionRegistry())->getSessionIds($docKey);
		foreach (array_chunk($sessionIds, 300) as $chunk)
		{
			$rows = DocumentSessionTable::query()
				->setSelect(['USER_ID'])
				->where('SERVICE', DocumentService::Vibeoffice->value)
				->whereIn('ID', $chunk)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$userId = (int)$row['USER_ID'];
				if ($userId > 0)
				{
					$userIds[$userId] = true;
				}
			}
		}

		$userIds = array_keys($userIds);
		sort($userIds, SORT_NUMERIC);

		return $userIds;
	}

	private function finalizeDocument(string $documentHash, Result $result): bool
	{
		$finalizationResult = $this->terminalSessionFinalizer->finalizeDrainDocument($documentHash);
		if (!$finalizationResult->isSuccess())
		{
			$result->addErrors($finalizationResult->getErrors());

			return false;
		}

		$this->clearParticipantProgress($documentHash);

		return true;
	}

	/**
	 * Detects the platform's "session is not active" outcome: forcesave requires an active
	 * session, so this means there is nothing to save and the local row can be dropped.
	 *
	 * The signal is the STRUCTURAL platform error code `not_active` from the response body, which
	 * {@see \Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClient::mapError()} surfaces in the
	 * error message ("... Code: not_active."). Detection is deliberately independent of the HTTP
	 * status: on the wire {@see Error::getCode()} carries the HTTP status (e.g. 409), and 409 is a
	 * general conflict, "operation in progress or document is full" (doc_full), not not_active.
	 * Treating a bare 409 as not_active would delete a session whose in-flight edits were never
	 * persisted. An ambiguous 409 without the not_active marker is therefore reported
	 * as an ordinary forcesave failure by {@see self::drainSession()}: the row is kept and the
	 * next hourly drain retries it (the drain is idempotent).
	 */
	private function isNotActive(Result $forcesaveResult): bool
	{
		foreach ($forcesaveResult->getErrors() as $error)
		{
			if (!($error instanceof Error))
			{
				continue;
			}

			if (mb_stripos($error->getMessage(), 'not_active') !== false)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The active vibeoffice sessions of the next primary-key page of b_disk_document_session.
	 *
	 * SERVICE/STATUS are not indexed in the shared table, and a filter by them in SQL lets the planner sort a full
	 * scan, so the page is the bare range `ID > last ORDER BY ID LIMIT N` and the service and status are checked
	 * here. CONTEXT is read only for the group being drained.
	 *
	 * @param int|null $lastScannedId the ID of the last row of the page, null when no row lies above $lastSessionId.
	 *
	 * @return DocumentSession[] in the order of ID; an empty list does not mean the table end.
	 */
	private static function getActiveSessions(int $lastSessionId, int $limit, ?int &$lastScannedId = null): array
	{
		$lastScannedId = null;
		$sessions = [];
		$rows = DocumentSession::getModelList([
			'select' => ['ID', 'EXTERNAL_HASH', 'SERVICE', 'STATUS'],
			'filter' => ['>ID' => $lastSessionId],
			'order' => ['ID' => 'ASC'],
			'limit' => $limit,
		]);
		foreach ($rows as $session)
		{
			$lastScannedId = (int)$session->getId();
			if ($session->getService() === DocumentService::Vibeoffice && $session->isActive())
			{
				$sessions[] = $session;
			}
		}

		return $sessions;
	}

	private function getCursor(): int
	{
		return max(0, (int)Option::get(Driver::INTERNAL_MODULE_ID, self::CURSOR_OPTION, 0));
	}

	private function saveCursor(int $sessionId): void
	{
		Option::set(Driver::INTERNAL_MODULE_ID, self::CURSOR_OPTION, $sessionId);
	}

	/** @return int[] */
	private function getParticipantProgress(string $documentHash, string $docKey): array
	{
		$progress = $this->getParticipantProgressMap();
		$scopes = $this->getDocumentProgress($progress, $documentHash);

		return array_map('intval', $scopes[$docKey] ?? []);
	}

	/** @param int[] $userIds */
	private function saveParticipantProgress(string $documentHash, string $docKey, array $userIds): void
	{
		$progress = $this->getParticipantProgressMap();
		$scopes = $this->getDocumentProgress($progress, $documentHash);
		$scopes[$docKey] = array_values(array_unique(array_map('intval', $userIds)));
		$progress[$documentHash] = $scopes;
		$this->saveParticipantProgressMap($progress);
	}

	private function getDocumentProgress(array $progress, string $documentHash): array
	{
		$scopes = $progress[$documentHash] ?? [];

		return array_is_list($scopes) ? [$documentHash => $scopes] : $scopes;
	}

	private function clearParticipantProgress(string $documentHash): void
	{
		$progress = $this->getParticipantProgressMap();
		if (!isset($progress[$documentHash]))
		{
			return;
		}

		unset($progress[$documentHash]);
		$this->saveParticipantProgressMap($progress);
	}

	private function pruneParticipantProgress(): void
	{
		$progress = $this->getParticipantProgressMap();
		if ($progress === [])
		{
			return;
		}

		$activeHashes = [];
		foreach ($progress as $hash => $scopes)
		{
			foreach (array_keys($this->getDocumentProgress($progress, $hash)) as $key)
			{
				if (str_ends_with($key, ':shared-revoke')) { $activeHashes[$hash] = true; }
			}
		}
		foreach (array_chunk(array_keys($progress), 100) as $hashes)
		{
			$rows = DocumentSessionTable::query()
				->setSelect(['EXTERNAL_HASH'])
				->where('SERVICE', DocumentService::Vibeoffice->value)
				->where('STATUS', DocumentSessionTable::STATUS_ACTIVE)
				->whereIn('EXTERNAL_HASH', $hashes)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$activeHashes[(string)$row['EXTERNAL_HASH']] = true;
			}
		}

		$activeProgress = array_intersect_key($progress, $activeHashes);
		if ($activeProgress !== $progress)
		{
			$this->saveParticipantProgressMap($activeProgress);
		}
	}

	private function getParticipantProgressMap(): array
	{
		$value = Option::get(Driver::INTERNAL_MODULE_ID, self::PARTICIPANT_PROGRESS_OPTION, '{}');
		$progress = json_decode((string)$value, true);

		return is_array($progress) ? $progress : [];
	}

	private function saveParticipantProgressMap(array $progress): void
	{
		if ($progress === [])
		{
			Option::delete(Driver::INTERNAL_MODULE_ID, ['name' => self::PARTICIPANT_PROGRESS_OPTION]);

			return;
		}

		Option::set(
			Driver::INTERNAL_MODULE_ID,
			self::PARTICIPANT_PROGRESS_OPTION,
			json_encode($progress, JSON_THROW_ON_ERROR),
		);
	}

	/**
	 * Local sessions are selected by the indexed hash; their saved context resolves platform scopes.
	 *
	 * @return DocumentSession[]
	 */
	private function getSessionsByHash(string $externalHash): array
	{
		$sessions = DocumentSession::getModelList([
			'select' => ['*'],
			'filter' => [
				'=EXTERNAL_HASH' => $externalHash,
				'=SERVICE' => DocumentService::Vibeoffice->value,
			],
			'order' => ['ID' => 'ASC'],
		]);
		$selected = $seen = [];
		foreach ($sessions as $session)
		{
			$key = HostDocumentKey::resolve($session);
			if (isset($seen[$key]))
			{
				continue;
			}
			$seen[$key] = true;
			$state = (new DocumentStateRepository())->getByKey($key);
			if ($state && SharedSessionScope::version($state) !== 0)
			{
				if (SharedSessionScope::version($state) === 1)
				{
					$resolver = new Webhook\WebhookScopeResolver();
					foreach ($resolver->iterateSessions($key, $state) as $member)
					{
						$selected[(int)$member->getId()] = $member;
					}
				}
			}
			else
			{
				foreach ($sessions as $member)
				{
					if (HostDocumentKey::resolve($member) === $key)
					{
						$selected[(int)$member->getId()] = $member;
					}
				}
			}
		}

		return array_values($selected);
	}
}
