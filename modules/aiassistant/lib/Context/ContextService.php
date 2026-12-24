<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context;

use Bitrix\AiAssistant\Context\Dto\ContextEntityDescriptorDto;

class ContextService
{
	public const CRM = 'CRM';

	public function addEntities(ContextProvider $contextProvider, array $entities): ContextProvider
	{
		foreach ($entities as $entityKey)
		{
			$entity = $this->getEntityByKey($entityKey);
			if ($entity)
			{
				$contextProvider->addEntity($entity);
			}
		}

		return $contextProvider;
	}

	private function getEntityByKey(string $entityKey): ?ContextEntityDescriptorDto
	{
		return match ($entityKey)
		{
			$this::CRM => new ContextEntityDescriptorDto('CRM', '', ['DEAL']),
			default => null,
		};
	}
}
