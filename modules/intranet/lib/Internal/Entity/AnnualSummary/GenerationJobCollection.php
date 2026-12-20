<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\AnnualSummary;

use Bitrix\Main\Entity\EntityCollection;

/**
 * @method \ArrayIterator<int, GenerationJob> getIterator()
 */
final class GenerationJobCollection extends EntityCollection
{
	protected static function getEntityClass(): string
	{
		return GenerationJob::class;
	}
}
