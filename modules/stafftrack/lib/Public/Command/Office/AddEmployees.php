<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeEmployeeErrorCode;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\IdNormalizer;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\SelectorEntityNormalizer;
use Bitrix\StaffTrack\Internal\Integration\Intranet\ProfileVisibility;
use Bitrix\StaffTrack\Internal\Service\Office\EmployeeSetResolver;
use Bitrix\StaffTrack\Internal\Service\Office\StaffPlanService;
use Bitrix\StaffTrack\Internal\Service\Office\StaffWriter;
use Bitrix\StaffTrack\Internals\Exception\InvalidDtoException;
use Bitrix\StaffTrack\Item\OfficeStaffPlan;
use Bitrix\StaffTrack\Item\OfficeStaffSelection;
use Bitrix\StaffTrack\Public\Provider\OfficeStaffPreviewProvider;

/**
 * Puts a set of people, named by the codes of the entity selector, on the staff of an office. An
 * employee belongs to one office, so assigning somebody who is on the staff of another one moves them
 * rather than refuses: the set says where these people are now, not where they have never been.
 *
 * The set is streamed in chunks and written chunk by chunk, so the call is not atomic and does not
 * pretend to be. A refusal of the whole call is only possible before the first row is written, and the
 * grounds for it are five: no right, too many codes, no structure to take every employee from, no
 * office, and an office held by another operation. Past that point everything is a report: how many
 * were assigned, which offices they were taken from and who was not accepted.
 *
 * The circle of custody moves anyone, while an office manager of the office moves only the people whose
 * profile he may see: anybody else of another office stays there and is left out of the report, as if he was
 * not named - the plan of an edit treats him the same way.
 *
 * Whoever the call assigns to the office sees its staff anyway, so their pending requests to see it are
 * annulled past the answer: every requester costs a call to the messenger and one to the push channel, and
 * neither the answer nor the lock of the office waits on them.
 */
class AddEmployees extends AbstractStaffAssignment
{
	public const ERROR_TOO_MANY_CODES = OfficeEmployeeErrorCode::TOO_MANY_CODES;

	protected EmployeeSetResolver $employeeSetResolver;
	protected ProfileVisibility $profileVisibility;
	protected StaffPlanService $staffPlanService;
	protected OfficeStaffPreviewProvider $staffPreviewProvider;

	protected function init(): void
	{
		parent::init();

		$this->employeeSetResolver = new EmployeeSetResolver();
		$this->profileVisibility = new ProfileVisibility();
		$this->staffPlanService = new StaffPlanService(officeEmployeeRepository: $this->officeEmployeeRepository);
		$this->staffPreviewProvider = new OfficeStaffPreviewProvider(
			staffPlanService: $this->staffPlanService,
			officeRepository: $this->officeRepository,
		);
	}

	/**
	 * @param array $entities codes of the entity selector: a person, a department, every employee
	 * @return Result Data of a success: {
	 *     assigned: int,
	 *     moved: array<int, array{fromOfficeId: int, count: int}>,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 * }
	 */
	public function execute(
		OfficeDto $officeDto,
		array $entities = [],
		?string $expectedMovesFingerprint = null,
	): Result
	{
		$result = new Result();

		if (!$this->hasAccess(OfficeAction::UPDATE, $officeDto->id))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		try
		{
			$officeDto->validatePrimary();
		}
		catch (InvalidDtoException $exception)
		{
			return $result->addError($this->getInvalidDtoError($exception));
		}

		// The raw codes are counted before the parse, which truncates past the same limit without a word:
		// counted after it, an excess would come back as a success with the lost codes never mentioned.
		if (count($entities) > SelectorEntityNormalizer::MAX_SELECTOR_ENTITIES)
		{
			return $result->addError($this->getTooManyCodesError());
		}

		$viewerId = $this->isCustodyMember($this->userId) ? 0 : $this->userId;

		if ($expectedMovesFingerprint !== null)
		{
			$selectionResult = $this->staffPreviewProvider->parseSelection($entities);
			if (!$selectionResult->isSuccess())
			{
				return $result->addErrors($selectionResult->getErrors());
			}

			return $this->assignByPlan(
				$officeDto->id,
				$selectionResult->getData()['selection'],
				$expectedMovesFingerprint,
				$viewerId,
			);
		}

		$setResult = $this->employeeSetResolver->resolve($entities);
		if (!$setResult->isSuccess())
		{
			return $result->addErrors($setResult->getErrors());
		}

		$set = $setResult->getData();

		return $this->assign($officeDto->id, $set['employees'], $set['rejected'], $viewerId);
	}

	/**
	 * The lock is taken once for the whole call and only on the office being assigned to: the offices
	 * people are taken from are never locked, so a call never holds more than one of them and two mass
	 * assignments in opposite directions cannot wedge on them.
	 *
	 * The office is looked up once, under the lock, and is not looked up again: the removal of an office
	 * takes this very lock, so it cannot happen while the set is being written.
	 *
	 * @param \Generator<int, int[]> $employees
	 * @param array<int, array{userId: int, code: string}> $rejected
	 * @param int $viewerId the caller outside the circle of custody, 0 for the circle
	 */
	private function assign(int $officeId, \Generator $employees, array $rejected, int $viewerId): Result
	{
		$result = new Result();

		if (!$this->officeRepository->lock($officeId))
		{
			$this->logFailureQuietly(__FUNCTION__, 'office ' . $officeId . ' is held by another operation');

			return $result->addError($this->getBusyError());
		}

		try
		{
			$office = $this->officeRepository->getById($officeId);
			if ($office === null)
			{
				return $result->addError($this->getNotFoundError());
			}

			$report = $this->writeSet($officeId, $employees, $rejected, $viewerId);
		}
		finally
		{
			$this->officeRepository->unlock($officeId);
		}

		return $result->setData($this->finishAssignment($officeId, (string)$office->getTitle(), $report));
	}

	/**
	 * @param array{
	 *     assigned: int,
	 *     moved: array<int, array{fromOfficeId: int, count: int}>,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 *     assignedUserIds: int[],
	 * } $report
	 * @return array{
	 *     assigned: int,
	 *     moved: array<int, array{fromOfficeId: int, count: int}>,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 * }
	 */
	private function finishAssignment(int $officeId, string $officeTitle, array $report): array
	{
		$this->notifyStaffAssigned($officeId, $officeTitle, $report['assignedUserIds']);
		unset($report['assignedUserIds']);

		if ($report['assigned'] > 0)
		{
			$this->addBackgroundJob(fn () => $this->settleAccessRequests($officeId));
		}

		return $report;
	}

	private function assignByPlan(
		int $officeId,
		OfficeStaffSelection $selection,
		string $expectedMovesFingerprint,
		int $viewerId,
	): Result
	{
		$result = new Result();

		if (!$this->officeRepository->lock($officeId))
		{
			$this->logFailureQuietly(__FUNCTION__, 'office ' . $officeId . ' is held by another operation');

			return $result->addError($this->getBusyError());
		}

		try
		{
			$office = $this->officeRepository->getById($officeId);
			if ($office === null)
			{
				return $result->addError($this->getNotFoundError());
			}

			$writeResult = $this->writePlan($officeId, $selection, $expectedMovesFingerprint, $viewerId);
			if (!$writeResult->isSuccess())
			{
				return $result->addErrors($writeResult->getErrors());
			}
		}
		finally
		{
			$this->officeRepository->unlock($officeId);
		}

		$written = $writeResult->getData();
		$report = $this->buildPlanReport($selection->userIds, $written['expandedUserIds'], $written['plan']);

		return $result->setData($this->finishAssignment($officeId, (string)$office->getTitle(), $report));
	}

	private function writePlan(
		int $officeId,
		OfficeStaffSelection $selection,
		string $expectedMovesFingerprint,
		int $viewerId,
	): Result
	{
		$expandResult = $this->staffPlanService->expandForOffice($selection);
		if (!$expandResult->isSuccess())
		{
			return $expandResult;
		}

		$expandedUserIds = $expandResult->getData()['userIds'];

		$planResult = $this->planMoves($officeId, $expandedUserIds, $expectedMovesFingerprint, $viewerId);
		if (!$planResult->isSuccess())
		{
			return $planResult;
		}

		/** @var OfficeStaffPlan $plan */
		$plan = $planResult->getData()['plan'];

		$connection = Application::getConnection();
		$connection->startTransaction();

		$writeResult = (new StaffWriter($this->officeEmployeeRepository))
			->write($officeId, $this->userId, [], $plan->moves, $plan->addedUserIds)
		;
		if (!$writeResult->isSuccess())
		{
			$connection->rollbackTransaction();
			$this->logFailureQuietly(__FUNCTION__, implode('; ', $writeResult->getErrorMessages()));

			if ($writeResult->getErrorCollection()->getErrorByCode(StaffWriter::CONFLICT) === null)
			{
				return (new Result())->addError($this->getSaveFailedError());
			}

			$freshResult = $this->planMoves($officeId, $expandedUserIds, $plan->fingerprint, $viewerId);

			return $freshResult->isSuccess()
				? (new Result())->addError($this->getSaveFailedError())
				: $freshResult
			;
		}

		$connection->commitTransaction();

		return (new Result())->setData(['plan' => $plan, 'expandedUserIds' => $expandedUserIds]);
	}

	/**
	 * @param int[] $namedUserIds
	 * @param int[] $expandedUserIds
	 * @return array{
	 *     assigned: int,
	 *     moved: array<int, array{fromOfficeId: int, count: int}>,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 *     assignedUserIds: int[],
	 * }
	 */
	private function buildPlanReport(array $namedUserIds, array $expandedUserIds, OfficeStaffPlan $plan): array
	{
		return [
			'assigned' => count($plan->addedUserIds),
			'moved' => $this->buildMoved(array_count_values($plan->moves)),
			'rejected' => $this->rejectOutsiders($namedUserIds, $expandedUserIds),
			'assignedUserIds' => $plan->addedUserIds,
		];
	}

	/**
	 * @param int[] $expandedUserIds
	 */
	private function planMoves(
		int $officeId,
		array $expandedUserIds,
		string $expectedMovesFingerprint,
		int $viewerId,
	): Result
	{
		$planResult = $this->staffPlanService->planFor($expandedUserIds, $officeId, [], $viewerId);
		if (!$planResult->isSuccess())
		{
			return $planResult;
		}

		/** @var OfficeStaffPlan $plan */
		$plan = $planResult->getData()['plan'];

		if ($plan->fingerprint !== $expectedMovesFingerprint)
		{
			return (new Result())->addError($this->getMovesChangedError($plan));
		}

		return $planResult;
	}

	/**
	 * @param int[] $namedUserIds
	 * @param int[] $expandedUserIds
	 * @return array<int, array{userId: int, code: string}>
	 */
	private function rejectOutsiders(array $namedUserIds, array $expandedUserIds): array
	{
		$outsiders = array_diff(IdNormalizer::normalize($namedUserIds), $expandedUserIds);

		return array_map(
			static fn (int $userId): array => ['userId' => $userId, 'code' => OfficeEmployeeErrorCode::NOT_FOUND],
			array_values($outsiders),
		);
	}

	/**
	 * The set walked chunk by chunk: the summary of the moves grows by a counter per office touched rather
	 * than by the people behind it. The ids of the assigned are kept whole, for the notification of the
	 * staff that follows the write.
	 *
	 * @param \Generator<int, int[]> $employees
	 * @param array<int, array{userId: int, code: string}> $rejected
	 * @return array{
	 *     assigned: int,
	 *     moved: array<int, array{fromOfficeId: int, count: int}>,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 *     assignedUserIds: int[],
	 * }
	 */
	private function writeSet(int $officeId, \Generator $employees, array $rejected, int $viewerId): array
	{
		$assigned = 0;
		$assignedUserIds = [];
		$movedByOffice = [];

		foreach ($employees as $chunk)
		{
			$report = $this->writeChunk($officeId, $chunk, $viewerId);

			$assigned += $report['assigned'];
			array_push($assignedUserIds, ...$report['assignedUserIds']);
			$rejected = array_merge($rejected, $report['rejected']);

			foreach ($report['movedByOffice'] as $fromOfficeId => $count)
			{
				$movedByOffice[$fromOfficeId] = ($movedByOffice[$fromOfficeId] ?? 0) + $count;
			}
		}

		return [
			'assigned' => $assigned,
			'moved' => $this->buildMoved($movedByOffice),
			'rejected' => array_values($rejected),
			'assignedUserIds' => $assignedUserIds,
		];
	}

	/**
	 * The moves as a client is told about them: a line per office people were taken from, and never the
	 * people themselves - moving a whole company would make that list as long as the company is.
	 *
	 * @param array<int, int> $movedByOffice
	 * @return array<int, array{fromOfficeId: int, count: int}>
	 */
	private function buildMoved(array $movedByOffice): array
	{
		$moved = [];

		foreach ($movedByOffice as $fromOfficeId => $count)
		{
			$moved[] = [
				'fromOfficeId' => (int)$fromOfficeId,
				'count' => $count,
			];
		}

		return $moved;
	}

	protected function keepMovers(array $movers, int $viewerId): array
	{
		if ($viewerId === 0 || $movers === [])
		{
			return $movers;
		}

		$visibleUserIds = $this->profileVisibility->filterVisible($viewerId, array_keys($movers));

		return array_intersect_key($movers, array_flip($visibleUserIds));
	}

	private function getMovesChangedError(OfficeStaffPlan $plan): Error
	{
		return new Error(
			'The moves of the staff changed since they were shown',
			OfficeEmployeeErrorCode::MOVES_CHANGED,
			$this->staffPreviewProvider->buildPreview($plan),
		);
	}

	private function getTooManyCodesError(): Error
	{
		return new Error('Too many codes of the selector', self::ERROR_TOO_MANY_CODES);
	}
}
