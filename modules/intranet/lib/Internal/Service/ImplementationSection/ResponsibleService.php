<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\ImplementationSection;

use Bitrix\Intranet\Contract;
use Bitrix\Intranet\Enum\InvitationStatus;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Progress;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\PortalState;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Section;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\StepUpdate;
use Bitrix\Intranet\Internal\Integration\Im\Entity\ImplementationSection\ChatUpdate;
use Bitrix\Intranet\Internal\Integration\Im\Service\ImplementationSection\ResponsiblesChatService;
use Bitrix\Intranet\Internal\Repository\ImplementationSection\PortalStateRepository;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\Result;
use Bitrix\Intranet\Internal\Integration\Pull\ImplementationSection\StepUpdateNotifier;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\InvalidResponsibleUserException;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\SectionNotFoundException;

class ResponsibleService
{
	public function __construct(
		private readonly Contract\Repository\UserRepository $userRepository = new UserRepository(),
		private readonly PortalStateRepository $storage = new PortalStateRepository(),
		private readonly ResponsiblesChatService $responsiblesChatService = new ResponsiblesChatService(),
		private readonly AutomaticStepCompletion $automaticStepCompletion = new AutomaticStepCompletion(),
		private readonly StepUpdateNotifier $stepUpdateNotifier = new StepUpdateNotifier(),
	)
	{
	}

	public function assign(string $moduleId, string $sectionCode, int $responsibleId, int $initiatorId): Result
	{
		return $this->changeResponsible($moduleId, $sectionCode, $responsibleId, $initiatorId);
	}

	public function remove(string $moduleId, string $sectionCode, int $initiatorId): Result
	{
		return $this->changeResponsible($moduleId, $sectionCode, null, $initiatorId);
	}

	private function changeResponsible(
		string $moduleId,
		string $sectionCode,
		?int $responsibleId,
		int $initiatorId,
	): Result
	{
		$state = $this->storage->load();
		$section = $state->findSection($moduleId, $sectionCode) ?? throw new SectionNotFoundException();

		if ($responsibleId !== null)
		{
			$this->assertEligibleResponsible($responsibleId);
		}

		$previousResponsibleId = $section->getResponsibleId();
		$previousChatId = $state->getHeader()->getChatId();
		$chatUpdate = $this->applyResponsibleChange(
			$state,
			$section,
			$responsibleId,
			$previousResponsibleId,
			$initiatorId,
		);
		$stepUpdates = $this->completeStepsForNewResponsible($section, $previousResponsibleId);

		$this->storage->save($state);

		$this->sendStepUpdates($state, $section, $stepUpdates);
		$this->responsiblesChatService->sendSystemMessages(
			update: $chatUpdate,
			section: $section,
			initiatorId: $initiatorId,
			removedResponsibleId: $previousChatId !== null && $previousResponsibleId !== $responsibleId
				? $previousResponsibleId
				: null,
		);

		return (new Result())->setData(['section' => $section, 'chatId' => $state->getHeader()->getChatId()]);
	}

	private function applyResponsibleChange(
		PortalState $state,
		Section $section,
		?int $responsibleId,
		?int $previousResponsibleId,
		int $initiatorId,
	): ChatUpdate
	{
		$section->setResponsibleId($responsibleId);

		try
		{
			$chatUpdate = $this->responsiblesChatService->syncResponsible(
				$section,
				$state->getHeader()->getChatId(),
				$initiatorId,
				$previousResponsibleId,
			);
		}
		catch (\Throwable $exception)
		{
			$section->setResponsibleId($previousResponsibleId);

			throw $exception;
		}

		$state->getHeader()->setChatId($chatUpdate->chatId);

		return $chatUpdate;
	}

	/** @return list<StepUpdate> */
	private function completeStepsForNewResponsible(Section $section, ?int $previousUserId): array
	{
		$responsibleId = $section->getResponsibleId();

		if ($responsibleId === null || $responsibleId === $previousUserId)
		{
			return [];
		}

		return $this->automaticStepCompletion->completeMatchingSteps($section);
	}

	private function sendStepUpdates(PortalState $state, Section $section, array $stepUpdates): void
	{
		$overall = $state->getProgress();
		$sectionCompleted = $section->getProgress()->completed;

		foreach ($stepUpdates as $update)
		{
			$this->stepUpdateNotifier->sendStepUpdate(
				$section,
				$update->step,
				$update->sectionProgress,
				new Progress($overall->completed - $sectionCompleted + $update->sectionProgress->completed, $overall->total),
			);
		}
	}

	private function assertEligibleResponsible(int $responsibleId): void
	{
		$user = $this->userRepository->getUserById($responsibleId);

		if ($user?->getInviteStatus() !== InvitationStatus::ACTIVE || $user->isExternal() || !$user->isIntranet())
		{
			throw new InvalidResponsibleUserException();
		}
	}
}
