<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Enum\UserActionEnum;
use Bitrix\AiAssistant\Trigger\Repository\ProgressRepository;
use Bitrix\AiAssistant\Trigger\Repository\RestartRepository;
use Bitrix\AiAssistant\Trigger\Repository\TriggerRepository;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;

class ChangeStatusService extends BaseService
{
	public function __construct(
		protected TriggerRepository $triggerRepository,
		protected ProgressRepository $progressRepository,
		protected RestartRepository $restartRepository
	)
	{
	}

	public function completedWithValidation(int $userId, int $progressId, UserActionEnum $userActionEnum): ?int
	{
		if (empty($userId) || empty($progressId) || !$this->isActiveAiAssistant())
		{
			return null;
		}

		$triggerInitDto = $this->getTriggerInitDtoByProgressId(
			$progressId
		);

		if ($triggerInitDto === null || $userId !== $triggerInitDto->userId)
		{
			return null;
		}

		if (
			in_array(
				$triggerInitDto->getStatusEnum(),
				[
					ProgressStatusEnum::Completed,
					ProgressStatusEnum::Click,
					ProgressStatusEnum::Cancelled,
					ProgressStatusEnum::Rejected,
				],
				true
			)
		)
		{
			return null;
		}

		return $this->completed($triggerInitDto, $progressId, $userActionEnum);
	}

	public function inProgressWithValidation(int $userId, int $progressId): bool
	{
		if (empty($userId) || empty($progressId) || !$this->isActiveAiAssistant())
		{
			return false;
		}

		$triggerInitDto = $this->getTriggerInitDtoByProgressId($progressId);

		if (
			$triggerInitDto !== null
			&& $userId === $triggerInitDto->userId
			&& $triggerInitDto->getStatusEnum() === ProgressStatusEnum::Started
		)
		{
			$this->toProgress($triggerInitDto, $progressId);

			return true;
		}

		return false;
	}

	public function toProgress(TriggerInitDto $triggerInitDto, int $progressId): void
	{
		$triggerAction = $this->getTriggerActionByClassName(
			$triggerInitDto->classAction,
			$triggerInitDto->moduleName
		);

		if ($triggerAction === null)
		{
			return;
		}

		$triggerAction->start($progressId, $triggerInitDto);
	}

	public function completed(TriggerInitDto $triggerInitDto, int $progressId, ?UserActionEnum $action): ?int
	{
		$triggerAction = $this->getTriggerActionByClassName(
			$triggerInitDto->classAction,
			$triggerInitDto->moduleName
		);

		if ($triggerAction === null)
		{
			return null;
		}

		if ($action === UserActionEnum::Click)
		{
			$triggerAction->click($progressId, $triggerInitDto);

			return $progressId;
		}

		$triggerAction->complete($triggerInitDto, $progressId);

		return $progressId;
	}

	public function cancelled(TriggerInitDto $triggerInitDto, int $progressId): void
	{
		$triggerAction = $this->getTriggerActionByClassName(
			$triggerInitDto->classAction,
			$triggerInitDto->moduleName
		);

		if ($triggerAction === null)
		{
			return;
		}

		$triggerAction->cancel($progressId, $triggerInitDto);
	}

	public function rejected(TriggerInitDto $triggerInitDto, int $progressId): void
	{
		$triggerAction = $this->getTriggerActionByClassName(
			$triggerInitDto->classAction,
			$triggerInitDto->moduleName
		);

		if ($triggerAction === null)
		{
			return;
		}

		$triggerAction->reject($progressId, $triggerInitDto);
	}
}
