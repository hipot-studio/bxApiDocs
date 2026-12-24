<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Trigger\Service\ChatExistenceChecker;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Trigger\Action\Service\TriggerService;

class FirstMsgMobileAction extends BaseAction
{
	public static function getCode(): string
	{
		return 'aiassistant.first-msg-mobile';
	}

	protected FirstMsgAction $firstMsgAction;
	private bool $retryAfterFailure = false;

	public function __construct(
		protected ChatManager $chatManager,
		protected TriggerService $triggerService,
		protected ChatExistenceChecker $chatExistenceChecker,
	)
	{
	}

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		if ($this->isWelcomeRun())
		{
			// V2 mirror of the web action: an existing copilot conversation means
			// the first touch already happened; the legacy Marta chat check below
			// would pass vacuously on V2 and let a duplicate welcome through.
			if ($this->chatExistenceChecker->hasCopilotConversation($triggerInitDto->userId))
			{
				$this->rejectTriggerForUser($triggerInitDto);
				return false;
			}
		}
		elseif (!$this->chatManager->isEmptyChat($triggerInitDto->userId))
		{
			$this->rejectTriggerForUser($triggerInitDto);
			return false;
		}

		if ($this->triggerService->getCountProgressForUser($triggerInitDto->userId) >= 1)
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		$firstMsgAction = $this->getFirstMsgAction();
		$firstMsgAction->setWelcomeRun($this->isWelcomeRun());

		try
		{
			if ($firstMsgAction->shouldRunAction($triggerInitDto))
			{
				$this->rejectTriggerForUser($triggerInitDto);

				return false;
			}

			return true;
		}
		finally
		{
			$firstMsgAction->setWelcomeRun(false);
		}
	}

	protected function needCompleteAfterRun(): bool
	{
		return false;
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		$this->retryAfterFailure = false;
		$firstMsgAction = $this->getFirstMsgAction();
		$firstMsgAction->setWelcomeRun($this->isWelcomeRun());
		$firstMsgAction->setContext(isset($this->context) ? $this->context : null);

		try
		{
			$result = $firstMsgAction->runAction($userId, $progressId);
			$this->retryAfterFailure = !$result && $firstMsgAction->shouldRetryAfterFailure();

			return $result;
		}
		finally
		{
			$firstMsgAction->setContext(null);
			$firstMsgAction->setWelcomeRun(false);
		}
	}

	public function shouldRetryAfterFailure(): bool
	{
		return $this->retryAfterFailure;
	}


	protected function getFirstMsgAction(): FirstMsgAction
	{
		if (empty($this->firstMsgAction))
		{
			$this->firstMsgAction = ServiceLocator::getInstance()->get(FirstMsgAction::class);
		}

		return $this->firstMsgAction;
	}
}
