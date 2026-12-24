<?php

declare(strict_types=1);

namespace Bitrix\MessageService\Integration;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Loader;

final class Crm
{
	/**
	 * @return int|null The responsible of the element, null when there is no such element or nobody is responsible.
	 */
	public static function getResponsibleId(int $entityTypeId, int $entityId): ?int
	{
		if ($entityTypeId <= 0 || $entityId <= 0 || !Loader::includeModule('crm'))
		{
			return null;
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		$item = $factory?->getItem($entityId, ['ID', 'ASSIGNED_BY_ID']);
		$responsibleId = (int)$item?->getAssignedById();

		return $responsibleId > 0 ? $responsibleId : null;
	}
}
