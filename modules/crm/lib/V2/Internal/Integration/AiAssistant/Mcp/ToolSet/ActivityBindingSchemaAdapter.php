<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure\ActivityBindingParentStructure;
use Bitrix\Rest\V3\Mcp\Schema\ToolInputSchema;

final class ActivityBindingSchemaAdapter
{
	public function adapt(ToolDescriptionDto $description): ToolDescriptionDto
	{
		$properties = match ($description->name)
		{
			'crm_activity_binding_bind',
			'crm_activity_binding_unbind' => ['parent'],
			'crm_activity_binding_move' => ['from', 'to'],
			default => [],
		};
		if ($properties === [])
		{
			return $description;
		}

		$schema = $description->inputSchema instanceof ToolInputSchema
			? $description->inputSchema->toArray()
			: (array)$description->inputSchema
		;
		foreach ($properties as $property)
		{
			$schema['properties'][$property] = ActivityBindingParentStructure::getInputSchema();
		}

		return new ToolDescriptionDto(
			$description->name,
			$description->description,
			new ToolInputSchema($schema),
			$description->annotations,
		);
	}
}
