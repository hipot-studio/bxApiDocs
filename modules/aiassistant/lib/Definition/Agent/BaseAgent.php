<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Agent;

use Bitrix\AiAssistant\Definition\Common\BaseDefinition;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;

abstract class BaseAgent extends BaseDefinition
{
	public function getMetadataType(): MetadataType
	{
		return MetadataType::Agent;
	}
}
