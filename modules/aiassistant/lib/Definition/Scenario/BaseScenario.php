<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Scenario;

use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Enum\ScenarioCompletedStatus;
use Bitrix\AiAssistant\Definition\Common\BaseDefinition;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;

abstract class BaseScenario extends BaseDefinition
{
	public function getMetadataType(): MetadataType
	{
		return MetadataType::Scenario;
	}

	public function onScenarioCompleted(ChatContextDto $chatContextDto, ScenarioCompletedStatus $status): void
	{
		// Default implementation does nothing.
		// Override this method in subclasses to handle scenario completion.
		// Example: sending notifications, updating user interface, etc.
	}
}
