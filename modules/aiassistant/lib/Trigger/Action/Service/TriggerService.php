<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action\Service;

use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Repository\ProgressRepository;

class TriggerService extends BaseService
{
	/** @var int[] */
	protected array $countsStartsByTriggerId = [];
	protected int $countProgressForUser;
	/** @var bool[]  */
	protected array $hasProgressForUserInStatus;

	public function __construct(
		protected ProgressRepository $progressRepository
	)
	{
	}

	public function getTriggerStartCount(int $triggerId, int $userId): int
	{
		if (!isset($this->countsStartsByTriggerId[$userId]))
		{
			$this->countsStartsByTriggerId[$userId] = $this->progressRepository->getTriggerStartCount(
				$triggerId,
				$userId
			);
		}

		return $this->countsStartsByTriggerId[$userId];
	}

	public function getCountProgressForUser(int $userId): int
	{
		if (!isset($this->countProgressForUser))
		{
			$this->countProgressForUser = $this->progressRepository->getCountProgressForUser($userId);
		}

		return $this->countProgressForUser;
	}

	public function hasProgressForUserInStatus(int $userId, string $actionName, ProgressStatusEnum $statusEnum): bool
	{
		$key = $this->getKeyForProgressStatus($actionName, $statusEnum);

		if (!isset($this->hasProgressForUserInStatus[$key]))
		{
			$this->hasProgressForUserInStatus[$key] = $this->progressRepository->hasProgressForUserInStatus(
				$userId, $actionName, $statusEnum
			);
		}

		return $this->hasProgressForUserInStatus[$key];
	}

	protected function getKeyForProgressStatus(string $actionName, ProgressStatusEnum $statusEnum): string
	{
		return $actionName . '_' . $statusEnum->value;
	}
}
