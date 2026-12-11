<?php

namespace Bitrix\Crm\Field;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Context;
use Bitrix\Main\Result;

class Industry extends Field
{
	protected function processLogic(Item $item, ?Context $context = null): Result
	{
		$result = parent::processLogic($item, $context);

		if (!$item->isNew())
		{
			return $result;
		}

		$value = $item->get($this->getName());
		if (
			is_string($value)
			&& $value !== ''
			&& !array_key_exists($value, \CCrmStatus::GetStatusList('INDUSTRY'))
		)
		{
			$item->set($this->getName(), null);
		}

		return $result;
	}
}
