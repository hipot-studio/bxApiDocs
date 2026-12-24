<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Approval;

use Bitrix\Bizproc\Internal\Repository\Approval\AutoDecisionRepository;
use Bitrix\Bizproc\Internal\Repository\Approval\RunRepository;
use Bitrix\Bizproc\Internal\Service\Approval\AutoDecisionScope;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * The single answer to "whose decision is this" for a performer of an approval task. The activity asks it
 * under the lock of the process, before it changes anything of its own state.
 *
 * A decision inside the area of the automation for a performer who still waits is automatic: the activity
 * stores the answer as Yes or No and right after it asks the service to write the mark,
 * see {@see self::markAutomatic()}. A decision inside the area for a performer who already answered is late and
 * changes nothing. Outside the area a decision is the person's own, unless the automation already decided for
 * them: then the person is late.
 *
 * Whether the automation is switched on is not asked: a mark written earlier keeps its meaning after it is
 * switched off.
 */
class AutoDecisionService
{
	private const LOGGER_ID = 'bizproc.approval_auto';

	public function __construct(
		private readonly AutoDecisionRepository $repository = new AutoDecisionRepository(),
		private readonly RunRepository $runs = new RunRepository(),
	)
	{
	}

	public function resolve(int $taskId, int $userId, bool $approve): AutoDecisionResolution
	{
		$verdict = $approve ? \CBPTaskUserStatus::Yes : \CBPTaskUserStatus::No;
		$performer = $this->repository->findPerformer($taskId, $userId);

		if (AutoDecisionScope::matches($taskId, $userId, $verdict))
		{
			$resolution =
				$performer !== null && $performer['STATUS'] === \CBPTaskUserStatus::Waiting
					? AutoDecisionResolution::Automatic
					: AutoDecisionResolution::Discard
			;
			AutoDecisionScope::record($resolution);

			return $resolution;
		}

		if (
			$performer !== null
			&& $performer['STATUS'] !== \CBPTaskUserStatus::Waiting
			&& $performer['AUTO_STATUS'] !== null
		)
		{
			return AutoDecisionResolution::Discard;
		}

		return AutoDecisionResolution::Manual;
	}

	/**
	 * Writes the mark of the automatic decision the area of the hit is waiting for. A failed write leaves the
	 * decision a manual one: the area forgets it and the failure goes to the log.
	 *
	 * @return bool whether the mark is written
	 */
	public function markAutomatic(int $taskId, int $userId, string $workflowId, bool $approve): bool
	{
		$status = $approve ? \CBPTaskUserStatus::Yes : \CBPTaskUserStatus::No;
		$pending = AutoDecisionScope::getPendingDecision();

		if ($pending !== ['taskId' => $taskId, 'userId' => $userId, 'status' => $status])
		{
			return false;
		}

		$context = [
			'taskId' => $taskId,
			'userId' => $userId,
			'workflowId' => $workflowId,
			'status' => $status,
		];

		try
		{
			$written = $this->repository->add($taskId, $userId, $workflowId, $status);
		}
		catch (\Exception $exception)
		{
			$written = false;
			$context['message'] = $exception->getMessage();
		}

		AutoDecisionScope::recordWritten($written);

		if (!$written)
		{
			$this->getLogger()?->error(
				'Bizproc: the mark of an automatic decision of an approval task was not written',
				$context,
			);
		}

		return $written;
	}

	/**
	 * Removes the marks and the outcomes of the review of a task that goes away before its process does.
	 */
	public function forgetTask(int $taskId): void
	{
		$this->repository->deleteByTaskId($taskId);
		$this->runs->deleteByTaskId($taskId);
	}

	/**
	 * Null while the logger is switched off in the registry. The only member of the diagnostics a test replaces.
	 */
	protected function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
