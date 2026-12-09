<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Trigger;

use Bitrix\Bizproc\Internal\Entity\BaseEntityCollection;

/**
 * @method TriggerSelectionKey|null getFirstCollectionItem()
 * @method \ArrayIterator<TriggerSelectionKey> getIterator()
 */
class TriggerSelectionKeyCollection extends BaseEntityCollection
{
	public function __construct(TriggerSelectionKey ...$keys)
	{
		foreach ($keys as $key)
		{
			$this->collectionItems[] = $key;
		}
	}
}
