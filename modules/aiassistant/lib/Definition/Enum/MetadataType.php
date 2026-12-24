<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Enum;

enum MetadataType: string
{
	case Agent = 'agent';
	case Scenario = 'scenario';
	case ToolSet = 'tool_set';
}
