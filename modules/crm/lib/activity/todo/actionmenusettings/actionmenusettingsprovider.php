<?php

namespace Bitrix\Crm\Activity\ToDo\ActionMenuSettings;

use Bitrix\Crm\Service\Container;

final class ActionMenuSettingsProvider
{
	public function __construct(private readonly int $entityTypeId)
	{

	}

	public function fetchForJsComponent(): array
	{
		$hiddenActionItems = [];
		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($this->entityTypeId))
		{
			$factory = Container::getInstance()->getFactory($this->entityTypeId);
			if ($factory && !$factory->isClientEnabled())
			{
				$hiddenActionItems[] = 'client';
			}
		}

		return [
			'hiddenActionItems' => $hiddenActionItems,
		];
	}
}
