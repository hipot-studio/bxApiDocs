<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query\LaunchedCopyQuery;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * The launch of an AI agent from the setup wizard: a copy made by copyAndStart stays unconfirmed
 * ({@see AiAgentRepository::markLaunchPending()}) until the setup activity accepts the input of the wizard. An
 * explicit exit of the wizard deletes the copy at once, a copy nobody reported about is deleted by the cleanup when
 * its marker expires.
 *
 * Every transition of a launch is the atomic claim of its waiting marker: the confirmation deletes the row
 * ({@see AiAgentRepository::claimLaunchPending()}), the abandonment, the user limit and the cleanup take it for the
 * deletion of the copy ({@see AiAgentRepository::claimLaunchDiscard()}), and only the one that changed the row
 * goes on. Nothing waits for anything else. A taken marker stays until the copy is gone, so a fill running at the
 * same time still sees an unconfirmed copy and fails instead of reporting a success for a copy about to go.
 *
 * The marker alone decides the outcome, never the state of the process: a claim of a deletion won means the copy
 * goes, even when the setup activity has accepted the input meanwhile. Only the claim of the setup (or of the
 * check after the fill) confirms a launch, and only it lets the fill report a success, so the answer of the fill
 * and what is left of the copy always agree: a fill that failed on a lost claim, or on a claim that could not be
 * made, leaves an unconfirmed copy for the abandonment or the cleanup to delete.
 *
 * An unconfirmed copy is inactive, so neither its schedules nor its triggers start it before the wizard is done
 * ({@see self::holdUntilConfirmed()}). Every confirmation switches the copy on first and claims the marker only
 * then: a copy that failed to go active stays unconfirmed, and an active copy whose claim was lost goes with the
 * deletion that won it.
 */
final class LaunchConfirmationService
{
	/**
	 * Unconfirmed launches of one user kept by {@see self::enforceUserLimit()}: as many wizards in other tabs.
	 */
	public const USER_PENDING_KEEP = 2;

	private const AUDIT_TYPE = 'bizproc_ai_agent_abandoned_launch';

	/**
	 * The copies whose marker the setup activity claimed in this request, until the fill takes the outcome.
	 *
	 * @var array<int, true>
	 */
	private array $confirmedBySetup = [];

	/**
	 * Every dependency is required: the service locator builds the service with its dependencies by their types,
	 * and keeps the one instance the setup activity and the fill of a request share.
	 */
	public function __construct(
		private readonly AiAgentRepository $aiAgentRepository,
		private readonly TemplateDeleteService $templateDeleteService,
	) {}

	/**
	 * Confirms a launch that needs no wizard at all: the agent works from this moment, so it is switched on and
	 * only then confirmed. A copy that failed to go active, or whose marker another transition took, is no launch:
	 * the error is returned and the copy is left unconfirmed for the abandonment or the cleanup.
	 */
	public function confirmStartedWithoutSetup(int $templateId): Result
	{
		$result = (new Result())->setData(['confirmedNow' => false]);
		$pending = $this->aiAgentRepository->findLaunchPending($templateId);
		if ($pending === null)
		{
			return $result;
		}

		$reason = $pending['discarding'] ? 'the marker is claimed by another transition' : $this->confirm($templateId);
		if ($reason === null)
		{
			return $result->setData(['confirmedNow' => true]);
		}

		$this->log(
			$templateId,
			sprintf('Started AI-agent launch is not confirmed: templateId=%d reason=%s', $templateId, $reason),
		);

		return $result->addError(ErrorMessage::CREATE_WORKFLOW->getCodedError());
	}

	/**
	 * The launch waits for the wizard, and until the wizard is done the copy must not work on its own: it is
	 * switched off, which takes its trigger rows and schedules away. The copy is active while it is added and
	 * started, since its first start runs by the trigger row the activation writes; it is switched off right
	 * after that start. A copy confirmed meanwhile is switched on again. A copy that cannot be switched off is
	 * not left working unconfirmed: it is deleted as an abandoned launch, and the launch fails.
	 */
	public function holdUntilConfirmed(int $templateId): Result
	{
		$result = new Result();
		$pending = $this->aiAgentRepository->findLaunchPending($templateId);
		if ($pending === null || $pending['discarding'])
		{
			return $result;
		}

		try
		{
			$this->aiAgentRepository->setCopyActive($templateId, false);
		}
		catch (\Throwable $exception)
		{
			$this->log(
				$templateId,
				sprintf(
					'Unconfirmed AI-agent launch is not switched off, discarded: templateId=%d reason=%s',
					$templateId,
					$exception->getMessage(),
				),
			);
			$this->discard($templateId, $pending['since']);

			return $result->addError(ErrorMessage::CREATE_WORKFLOW->getCodedError());
		}

		if ($this->aiAgentRepository->findLaunchPending($templateId) === null)
		{
			// confirmed between the check and the switch: a confirmed agent works
			$this->activateConfirmedSafe($templateId);
		}

		return $result;
	}

	/**
	 * The claim of the setup activity as it accepts the input of the wizard: the copy is switched on, then the
	 * marker is claimed. A win is remembered for the fill of this request ({@see self::ensureConfirmedAfterFill()}).
	 * A template without a waiting marker is not touched at all, and a copy that failed to go active keeps its
	 * marker for the check after the fill.
	 */
	public function confirmBySetup(int $templateId): bool
	{
		$pending = $this->aiAgentRepository->findLaunchPending($templateId);
		if ($pending === null || $pending['discarding'])
		{
			return false;
		}

		if ($this->confirm($templateId) !== null)
		{
			return false;
		}

		$this->confirmedBySetup[$templateId] = true;

		return true;
	}

	/**
	 * The check of the final step of the wizard: the setup activity claims the marker itself, so after a successful
	 * fill it is normally gone. A waiting marker left means the claim of the activity failed; it is claimed once
	 * more, and the fill is not reported as a success while the copy stays unconfirmed. A marker taken for
	 * a deletion - by the abandonment, the user limit or the cleanup, before the fill or during it - means the
	 * copy goes: the fill fails. So does a marker gone although the activity has not claimed it. A failed fill
	 * leaves the copy unconfirmed whatever its process did with the input, so the exit of the wizard or the cleanup
	 * deletes it, in agreement with the answer.
	 *
	 * @param bool $pendingBeforeFill whether the copy carried the marker, in either state, before the fill; a copy
	 *   without it has no launch to confirm
	 */
	public function ensureConfirmedAfterFill(int $templateId, bool $pendingBeforeFill): Result
	{
		$result = (new Result())->setData(['confirmedNow' => false]);
		$confirmedBySetup = isset($this->confirmedBySetup[$templateId]);
		unset($this->confirmedBySetup[$templateId]);

		$pending = $this->aiAgentRepository->findLaunchPending($templateId);
		if ($pending === null || $pending['discarding'])
		{
			if ($pending === null && ($confirmedBySetup || !$pendingBeforeFill))
			{
				return $result->setData(['confirmedNow' => $confirmedBySetup && $pendingBeforeFill]);
			}

			$this->log(
				$templateId,
				sprintf(
					'Filled AI-agent launch is not confirmed: templateId=%d reason=the marker is claimed by another transition',
					$templateId,
				),
			);

			return $result->addError(ErrorMessage::BP_NOT_FOUND->getCodedError());
		}

		$reason = $this->confirm($templateId);
		if ($reason === null)
		{
			return $result->setData(['confirmedNow' => true]);
		}

		$this->log(
			$templateId,
			sprintf('Filled AI-agent launch is not confirmed: templateId=%d reason=%s', $templateId, $reason),
		);

		return $result->addError(ErrorMessage::BP_NOT_FOUND->getCodedError());
	}

	/**
	 * Whether the launch of the copy is unconfirmed - its marker waits or is taken for a deletion -, read by the
	 * fill before it passes the input on.
	 */
	public function isLaunchPending(int $templateId): bool
	{
		return $this->aiAgentRepository->findLaunchPending($templateId) !== null;
	}

	/**
	 * An explicit exit of the wizard: the copy goes at once, whatever its age. Only a pending copy launched by
	 * $userId, and only if this call wins the claim of its marker. Everything else - a copy of somebody else, a
	 * copy confirmed meanwhile, a copy another request is deleting - is answered deleted: false, not an error,
	 * since an exit is reported more than once.
	 *
	 * @return Result with data ['deleted' => bool]
	 */
	public function abandon(int $templateId, int $userId): Result
	{
		if ($templateId <= 0 || $userId <= 0)
		{
			return self::notDeleted();
		}

		$pending = $this->aiAgentRepository->findLaunchPending($templateId);
		if ($pending === null || $pending['discarding'] || $pending['activatedBy'] !== $userId)
		{
			return self::notDeleted();
		}

		return $this->discard($templateId, $pending['since']);
	}

	/**
	 * Deletes the unconfirmed launches of $userId beyond the {@see self::USER_PENDING_KEEP} newest ones, as an
	 * abandonment of each: a copy stuck after a closed tab does not pile up until the cleanup.
	 *
	 * @return int the number of deleted copies
	 */
	public function enforceUserLimit(int $userId): int
	{
		$deleted = 0;

		$launches = array_slice(
			$this->aiAgentRepository->findPendingLaunchesOfUser($userId),
			self::USER_PENDING_KEEP,
		);
		foreach ($launches as $launch)
		{
			if (self::isDeleted($this->discard($launch['templateId'], $launch['since'])))
			{
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Deletes the unconfirmed launches of $userId copied from the catalogue template $originSystemCode, as an
	 * abandonment of each: a new launch of the same agent replaces the wizard left behind in a closed tab instead
	 * of doubling the agent. A copy knows its catalogue template by the origin code stored when it was made
	 * ({@see AiAgentRepository::saveOriginSystemCode()}); a copy of an agent the user built himself carries none
	 * and is left to the limit and the cleanup. Confirmed copies carry no marker and are never selected.
	 *
	 * @return int the number of deleted copies
	 */
	public function discardPendingLaunchesFrom(int $userId, string $originSystemCode): int
	{
		if ($originSystemCode === '')
		{
			return 0;
		}

		$launches = $this->aiAgentRepository->findPendingLaunchesOfUser($userId);
		if ($launches === [])
		{
			return 0;
		}

		$origins = $this->aiAgentRepository->getOriginSettings(array_column($launches, 'templateId'));

		$deleted = 0;
		foreach ($launches as $launch)
		{
			if (($origins[$launch['templateId']]['code'] ?? null) !== $originSystemCode)
			{
				continue;
			}

			if (self::isDeleted($this->discard($launch['templateId'], $launch['since'])))
			{
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Takes up to $batch copies marked earlier than $before, in no particular order, one by one until the moment
	 * $deadline; a copy is never taken after it. Then, within the same budget, the copies whose marker was taken
	 * for a deletion earlier than $before and never came back: the request that took it died before the copy went.
	 * An orphan marker - its template is gone or is no copy of an AI agent - is dropped and nothing else is
	 * touched. The activation time of a copy is no sign of an orphan: it is written after the synchronous start,
	 * which may outlast any tolerance, and the settings of a template, the marker among them, go with the template
	 * itself. A copy that failed to go is postponed by a fresh marker, so it leaves the selection of the next pass.
	 *
	 * @param float $deadline a moment of hrtime(true), in nanoseconds
	 *
	 * @return int the number of deleted copies
	 */
	public function cleanupExpired(DateTime $before, float $deadline, int $batch = 50): int
	{
		$deleted = 0;

		$passes = [
			[
				fn(): array => $this->aiAgentRepository->findExpiredPendingLaunches($before, $batch),
				fn(int $id): bool => $this->aiAgentRepository->claimExpiredLaunchDiscard($id, $before),
			],
			[
				fn(): array => $this->aiAgentRepository->findStuckDiscardedLaunches($before, $batch),
				fn(int $id): bool => $this->aiAgentRepository->claimStuckLaunchDiscard($id, $before),
			],
		];

		foreach ($passes as [$select, $claim])
		{
			foreach ($select() as $templateId)
			{
				if (hrtime(true) >= $deadline)
				{
					return $deleted;
				}

				if ($this->isOrphanMarker($templateId))
				{
					$this->dropOrphanMarker($templateId, $before);

					continue;
				}

				if (!$claim($templateId))
				{
					continue;
				}

				if (self::isDeleted($this->discardClaimed($templateId, new DateTime())))
				{
					$deleted++;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Switches the copy on and claims its waiting marker, in this order.
	 *
	 * @return string|null why the launch is not confirmed; null when this call confirmed it
	 */
	private function confirm(int $templateId): ?string
	{
		try
		{
			$this->aiAgentRepository->setCopyActive($templateId, true);
		}
		catch (\Throwable $exception)
		{
			return 'the copy is not switched on: ' . $exception->getMessage();
		}

		try
		{
			return $this->aiAgentRepository->claimLaunchPending($templateId) ? null : 'the marker is not claimed';
		}
		catch (\Throwable $exception)
		{
			return $exception->getMessage();
		}
	}

	private function activateConfirmedSafe(int $templateId): void
	{
		try
		{
			$this->aiAgentRepository->setCopyActive($templateId, true);
		}
		catch (\Throwable $exception)
		{
			$this->log(
				$templateId,
				sprintf(
					'Confirmed AI-agent launch is not switched on: templateId=%d reason=%s',
					$templateId,
					$exception->getMessage(),
				),
			);
		}
	}

	private function discard(int $templateId, int $since): Result
	{
		if (!$this->aiAgentRepository->claimLaunchDiscard($templateId))
		{
			return self::notDeleted();
		}

		return $this->discardClaimed($templateId, DateTime::createFromTimestamp($since));
	}

	/**
	 * Deletes a copy whose marker this very call has taken for the deletion; the taken marker goes with the copy.
	 * The process is not asked where it stands: a setup that completed after the take confirmed nothing, and its
	 * fill has failed ({@see self::ensureConfirmedAfterFill()}), so a copy kept here would show an agent the wizard
	 * reported as not launched. A copy that failed to go gets its waiting marker back, marked at $restoreSince.
	 */
	private function discardClaimed(int $templateId, DateTime $restoreSince): Result
	{
		$result = self::notDeleted();

		try
		{
			$errors = $this->templateDeleteService->deleteAbandonedLaunch($templateId)->getErrors();
		}
		catch (\Throwable $exception)
		{
			$errors = [new Error($exception->getMessage())];
		}

		if (empty($errors))
		{
			return $result->setData(['deleted' => true]);
		}

		$this->restoreClaimed($templateId, $restoreSince);
		$this->log(
			$templateId,
			sprintf(
				'Abandoned AI-agent launch is not deleted, postponed: templateId=%d errors=%s',
				$templateId,
				implode('; ', array_map(static fn(Error $error): string => $error->getMessage(), $errors)),
			),
		);

		return $result->addErrors($errors);
	}

	/**
	 * A failure of the store here would leave the marker taken, and the cleanup takes such a marker anew after
	 * the TTL; the copy stays hidden meanwhile.
	 */
	private function restoreClaimed(int $templateId, DateTime $since): void
	{
		try
		{
			$this->aiAgentRepository->restoreLaunchPending($templateId, $since);
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * The orphan marker is dropped in the state it was selected in: a waiting one older than $before, or one taken
	 * for a deletion that never ended.
	 */
	private function dropOrphanMarker(int $templateId, DateTime $before): void
	{
		if (!$this->aiAgentRepository->claimExpiredLaunchPending($templateId, $before))
		{
			$this->aiAgentRepository->releaseLaunchDiscard($templateId);
		}
	}

	private function isOrphanMarker(int $templateId): bool
	{
		$pending = $this->aiAgentRepository->findLaunchPending($templateId);
		if ($pending === null)
		{
			// claimed meanwhile: the claim of the caller loses and touches nothing
			return false;
		}

		return !LaunchedCopyQuery::isAiAgentCopy($templateId);
	}

	private function log(int $templateId, string $message): void
	{
		try
		{
			\CEventLog::Log('WARNING', self::AUDIT_TYPE, 'bizproc', (string)$templateId, $message);
		}
		catch (\Throwable)
		{
			// Observability is best-effort.
		}
	}

	private static function notDeleted(): Result
	{
		return (new Result())->setData(['deleted' => false]);
	}

	private static function isDeleted(Result $result): bool
	{
		return (bool)($result->getData()['deleted'] ?? false);
	}
}
