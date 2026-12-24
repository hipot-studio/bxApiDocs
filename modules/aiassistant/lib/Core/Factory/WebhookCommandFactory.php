<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Factory;

use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Service\Command\BaseCommand;
use Bitrix\AiAssistant\Core\Service\Command\CompleteScenario;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\Command\SendStatusMessage;
use Bitrix\AiAssistant\Core\Service\Command\SetMessageClassifier;
use Bitrix\AiAssistant\Core\Service\Command\ShowCopilotMessage;
use Bitrix\AiAssistant\Core\Service\Command\ShowSupportMessage;

class WebhookCommandFactory
{
	private array $commandRegistry = [];

	public function __construct(
		private readonly AiBot $aiBot
	)
	{
		$this->registerCommand('setMessageClassifier', SetMessageClassifier::class);
		$this->registerCommand('sendStatusMessage', SendStatusMessage::class);
		$this->registerCommand('sendContextualStatus', SendContextualStatus::class);
		$this->registerCommand('showSupportMessage', ShowSupportMessage::class);
		$this->registerCommand('showCopilotMessage', ShowCopilotMessage::class);
		$this->registerCommand('completeScenario', CompleteScenario::class);
	}

	public function registerCommand(string $name, string $class): void
	{
		if (!is_subclass_of($class, BaseCommand::class))
		{
			throw new \LogicException("Command class ({$class}) must extend BaseCommand, $class does not");
		}
		$this->commandRegistry[$name] = $class;
	}

	public function create(
		ChatContextDto $chatContextDto,
		string $commandName,
		array $commandData,
	): BaseCommand
	{
		$className = $this->commandRegistry[$commandName] ?? null;

		if ($className === null)
		{
			throw new \InvalidArgumentException("Unknown command: {$commandName}");
		}

		return new $className($this->aiBot, $chatContextDto, $commandData);
	}
}
