<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;

class ShowSupportMessage extends BaseCommand
{
	private string $langId;

	private MessageSender $messageSender;

	protected function validate(): bool
	{
		return isset($this->args['messageId'], $this->args['summary']);
	}

	protected function process(): void
	{
		$this->langId = User::getUserLanguage();
		$this->messageSender = ServiceLocator::getInstance()->get(MessageSender::class);

		if (User::supportIsAvailable($this->chatContext->userId))
		{
			$this->sendSupportMessage();
		}
		else
		{
			$this->sendErrorMessage();
		}
	}

	protected function resolveButtonText(): string
	{
		$buttonText = $this->args['buttonText'] ?? null;
		if (
			!is_string($buttonText)
			|| trim($buttonText) === ''
			|| preg_match('/^[\s\p{Z}]+$/u', $buttonText) === 1
		)
		{
			return $this->getFallbackButtonText();
		}

		return trim($buttonText);
	}

	protected function getFallbackButtonText(): string
	{
		return Loc::getMessage('AIASSISTANT_GO_TO_SUPPORT_CHAT', null, $this->langId) ?? '';
	}

	private function sendSupportMessage(): void
	{
		$message = $this->args['message'] ?? Loc::getMessage('AIASSISTANT_YOU_QUESTION_TOO_COMPLEX_CREATE_SUPPORT_CHAT', null, $this->langId);
		$buttonText = $this->resolveButtonText();
		$messageId = $this->sendCommandMessage(
			$this->messageSender,
			(new DefaultMessage($message))
				->addButton(
					$buttonText,
					$buttonText,
					null,
					'createSupportMessage',
					['messageId' => $this->args['messageId'], 'message' => $this->args['summary']],
				),
		);

		$chatAnalytics = $this->getAnalyticsService()->getChatAnalytics((int)$this->args['messageId']);
		if ($chatAnalytics !== null)
		{
			if ($messageId > 0)
			{
				$this->getAnalyticsService()->saveChatAnalytics(
					$messageId,
					$this->chatContext->chatId,
					$chatAnalytics,
				);
			}
		}
		$this->getAnalyticsService()->sendReceivedResultEventWithSupportButton($chatAnalytics);
	}

	private function sendErrorMessage(): void
	{
		$this->sendCommandMessage(
			$this->messageSender,
			new DefaultMessage(Loc::getMessage('AIASSISTANT_CAN_NOT_HELP_MSGVER_1', null, $this->langId)),
		);
	}

	protected function getAnalyticsService(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}
}
