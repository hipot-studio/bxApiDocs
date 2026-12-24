<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Hint;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\HintHandlerDto;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Repository\TriggerRepository;
use Bitrix\AiAssistant\Trigger\Service\Exception\AccessDeniedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\ChatResolutionLockException;
use Bitrix\AiAssistant\Trigger\Service\Exception\TriggerInactiveException;
use Bitrix\AiAssistant\Trigger\Service\Exception\TriggerNotFoundException;
use Bitrix\AiAssistant\Trigger\Service\TriggerExecutor;
use Bitrix\AiAssistant\Widget\Service\HintService;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class HintEventHandler
{
	public function __construct(
		private readonly MessageSender $messageSender,
		private readonly HintService $hintService,
		private readonly HintMessageFactory $messageFactory,
		private readonly ChatManager $chatManager,
		private readonly Feature $feature,
		private readonly TriggerRepository $triggerRepo,
		private readonly TriggerExecutor $triggerExecutor,
	)
	{
	}

	public function handle(HintHandlerDto $hintHandlerDto): ?int
	{
		$this->hintService->clear($hintHandlerDto->userId, (int)$hintHandlerDto->triggerProgressId);
		$message = $this->messageFactory->createFromHintHandlerDto($hintHandlerDto);
		if ($message->getContent() === '')
		{
			return null;
		}

		if ($this->feature->isCopilotTriggersEnabled())
		{
			$triggerData = $this->triggerRepo->getBasicDataByProgressId((int)$hintHandlerDto->triggerProgressId);
			if (!empty($triggerData['CLASS_FOR_WORK']))
			{
				try
				{
					$result = $this->triggerExecutor->executeByClass(
						triggerClass: (string)$triggerData['CLASS_FOR_WORK'],
						userId: $hintHandlerDto->userId,
						entityId: null,
						context: new ChatContextDto(),
						// The hint message (with its scenario classifier) is sent below;
						// skip the action's own initial message to avoid a duplicate.
						postInitialMessage: false,
					);
					if (Loader::includeModule('imbot'))
					{
						$copilotBotId = CopilotChatBot::getBotId();
						if ($copilotBotId > 0)
						{
							$this->messageSender->sendMessage($result->chatId, $message, $copilotBotId);
						}
					}

					return $result->chatId;
				}
				catch (TriggerInactiveException|AccessDeniedException|TriggerNotFoundException|ChatResolutionLockException $e)
				{
					$this->getLogger()->warning(sprintf(
						'Hint trigger failed on new path: %s (%s) user=%d trigger=%s progressId=%d',
						$e::class,
						$e->getMessage(),
						$hintHandlerDto->userId,
						(string)$triggerData['CLASS_FOR_WORK'],
						(int)$hintHandlerDto->triggerProgressId,
					));

					return null;
				}
			}
		}

		$chatId = $this->chatManager->getChatId($hintHandlerDto->userId);
		$this->messageSender->sendMessage($chatId, $message);

		return $chatId;
	}

	private function getLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
