<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Entities;

use Bitrix\Main\Entity\EntityCollection;

/** @extends EntityCollection<InstalledApplication> */
final class InstalledApplicationCollection extends EntityCollection
{
	protected static function getEntityClass(): string
	{
		return InstalledApplication::class;
	}
}
