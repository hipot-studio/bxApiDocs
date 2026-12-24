<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\HintButton;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Dto\HintHandlerDto;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Core\Helper\DialogIdHelper;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Service\Hint\HintMessageFactory;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpServerInternalCode;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpHintStateRepository;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class McpSelectionHintService
{
	private const V2_KEY_SUFFIX = '_V2';

	public function __construct(
		private ChatManager $chatManager,
		private AuthorizationService $authorizationService,
		private McpServerService $mcpServerService,
		private MessageSender $messageSender,
		private HintMessageFactory $hintMessageFactory,
		private Feature $feature,
		private McpHintStateRepository $hintStateRepository,
	)
	{
	}

	public function sendSelectionHintOnce(int $authId, int $userId, ?string $dialogId = null): Result
	{
		$result = new Result();

		if ($userId <= 0)
		{
			$result->addError(new Error('You need to be authorised to get the hint'));

			return $result;
		}

		$authorization = $this->getAuthorizationOrAddError($result, $authId, $userId);
		$server = $authorization ? $this->getServerOrAddError($result, $authorization->mcpServerId) : null;
		if (!$result->isSuccess() || !$authorization || !$server)
		{
			return $result;
		}

		if ($this->hintStateRepository->isShown($userId, $authId))
		{
			$result->setData([
				'alreadyShown' => true,
				'hintShown' => false,
			]);

			return $result;
		}

		$isBitrixGptV2 = $this->feature->isBitrixGptV2Available();
		$hasDialogId = $dialogId !== null && $dialogId !== '';
		$copilotChatId = ($isBitrixGptV2 && $hasDialogId)
			? $this->resolveCopilotChatId($dialogId, $userId)
			: null;

		if ($isBitrixGptV2 && $hasDialogId && $copilotChatId === null)
		{
			$result->setData([
				'hintShown' => false,
				'alreadyShown' => false,
			]);

			return $result;
		}

		$internalCode = $server->internalCode ?? '';
		$hintMessageCodes = McpServerInternalCode::tryFrom($internalCode)?->getHintCodes() ?? [];

		$welcomeCode = $this->resolveLocalizedCode(
			$hintMessageCodes['welcome'] ?? 'AIASSISTANT_MCP_HINT_DEFAULT_WELCOME',
			$isBitrixGptV2,
		);

		$messageText = $this->getMessageTextOrAddError(
			$result,
			messageCode: $welcomeCode,
			replacements: [
				'#MCP_NAME#' => $server->name,
				'#ACCOUNT_NAME#' => (string)$authorization->name,
			],
			errorText: 'No translation for hint message',
		);

		if (!$result->isSuccess() || $messageText === null)
		{
			return $result;
		}

		$buttonText = Loc::getMessage('AIASSISTANT_MCP_HINT_DEFAULT_BUTTON', [
			'#MCP_NAME#' => $server->name,
			'#ACCOUNT_NAME#' => (string)$authorization->name,
		]) ?? '';

		$hintMessageButtonCodes = $hintMessageCodes['buttons'] ?? [];

		$buttons = $this->buildHintButtons(
			hintMessageCodes: $hintMessageButtonCodes,
			defaultButtonText: $buttonText,
			isBitrixGptV2: $isBitrixGptV2,
		);

		$hintDto = new HintDto(
			$userId,
			"mcp-selection-$authId",
			'',
			'',
			$messageText,
			true,
			(string)$authId,
			'',
			[
				'mcpAuthId' => $authId,
				'mcpServerId' => $authorization->mcpServerId,
			],
			30,
			buttons: $buttons,
		);

		$sent = $copilotChatId !== null
			? $this->sendHintToCopilotChat($copilotChatId, $hintDto)
			: $this->sendHintToMartaChat($hintDto);

		if ($sent)
		{
			$this->hintStateRepository->markShown($userId, $authId);
		}

		$result->setData([
			'hintShown' => $sent,
			'alreadyShown' => false,
		]);

		return $result;
	}

	private function getAuthorizationOrAddError(Result $result, int $authId, int $userId): ?McpUserAuthDto
	{
		$authorization = $this->authorizationService->getAuthorizationWithShared($authId, $userId);
		if (!$authorization)
		{
			$result->addError(new Error('The connection (authorization) was not found or is not available'));
		}

		return $authorization;
	}

	private function getServerOrAddError(Result $result, int $mcpServerId): ?McpServerDto
	{
		$server = $this->mcpServerService->getServer($mcpServerId);
		if (($server === null) || ($server->name === ''))
		{
			$result->addError(new Error('The connection (server) was not found or is not available'));
		}

		return $server;
	}

	private function getMessageTextOrAddError(
		Result $result,
		string $messageCode,
		array $replacements,
		string $errorText,
	): ?string
	{
		$messageText = Loc::getMessage($messageCode, $replacements);
		if (empty($messageText))
		{
			$result->addError(new Error($errorText));

			return null;
		}

		return $messageText;
	}

	private function sendHintToCopilotChat(int $chatId, HintDto $hintDto): bool
	{
		$copilotBotId = Loader::includeModule('imbot') ? CopilotChatBot::getBotId() : 0;
		if ($copilotBotId <= 0)
		{
			return false;
		}

		$message = $this->buildHintMessage($hintDto);

		$messageId = $this->messageSender->sendMessage($chatId, $message, $copilotBotId);

		return $messageId > 0;
	}

	private function sendHintToMartaChat(HintDto $hintDto): bool
	{
		$chatId = $this->chatManager->getChatId($hintDto->userId);
		if ($chatId <= 0)
		{
			return false;
		}

		$message = $this->buildHintMessage($hintDto);

		$messageId = $this->messageSender->sendMessage($chatId, $message);

		return $messageId > 0;
	}

	private function buildHintMessage(HintDto $hintDto): DefaultMessage
	{
		$message = $this->hintMessageFactory->createFromHintHandlerDto(
			new HintHandlerDto(
				userId: $hintDto->userId,
				hintId: $hintDto->hintId,
				message: $hintDto->message,
				triggerProgressId: $hintDto->triggerProgressId,
				scenarioId: $hintDto->scenarioId,
				context: $hintDto->context,
				buttons: $hintDto->buttons,
			),
		);
		$message->setNotify(!$hintDto->skipNotifyMessage);

		return $message;
	}

	private function resolveCopilotChatId(?string $dialogId, int $userId): ?int
	{
		if ($dialogId === null || $dialogId === '')
		{
			return null;
		}

		$chatId = DialogIdHelper::extractChatId($dialogId);
		if ($chatId === null || $chatId <= 0 || !Loader::includeModule('im'))
		{
			return null;
		}

		$chat = Chat::getInstance($chatId);
		if (!$chat instanceof CopilotChat || !$chat->checkAccess($userId)->isSuccess())
		{
			return null;
		}

		return $chatId;
	}

	private function resolveLocalizedCode(string $baseCode, bool $isBitrixGptV2): string
	{
		if (!$isBitrixGptV2)
		{
			return $baseCode;
		}

		$v2Code = $baseCode . self::V2_KEY_SUFFIX;

		return Loc::getMessage($v2Code) !== null ? $v2Code : $baseCode;
	}

	private function buildHintButtons(array $hintMessageCodes, string $defaultButtonText, bool $isBitrixGptV2): array
	{
		$buttons = [];
		$used = [];

		$style = $isBitrixGptV2 ? ButtonStyle::AiAssistant : ButtonStyle::Base;

		if (!empty($hintMessageCodes))
		{
			foreach ($hintMessageCodes as $messageCode)
			{
				if (!is_string($messageCode) || !preg_match('/^[A-Z0-9_.]+$/', $messageCode))
				{
					continue;
				}

				$hintLocalized = Loc::getMessage($messageCode);
				if (empty($hintLocalized))
				{
					continue;
				}

				$buttons[] = new HintButton(
					title: $hintLocalized,
					text: $hintLocalized,
					style: $style,
				);

				$used[$hintLocalized] = true;
			}
		}

		if ($defaultButtonText !== '' && !isset($used[$defaultButtonText]))
		{
			$buttons[] = new HintButton(
				title: $defaultButtonText,
				text: $defaultButtonText,
				style: $style,
			);
		}

		return $buttons;
	}
}
