<?php

namespace Bitrix\Crm\Field;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Operation\FieldAfterSaveResult;

final class PersonTitle extends Title
{
	private ?Item $placeholderItem = null;

	public function prepareTitle(Item $item, string $format): void
	{
		$fields = [];
		foreach ([
			Item::FIELD_NAME_HONORIFIC,
			Item::FIELD_NAME_NAME,
			Item::FIELD_NAME_SECOND_NAME,
			Item::FIELD_NAME_LAST_NAME,
		] as $fieldName)
		{
			if ($item->hasField($fieldName))
			{
				$fields[$fieldName] = $item->get($fieldName);
			}
		}
		$title = \CCrmContact::PrepareFormattedName($fields, $format, false);
		$this->placeholderItem = $title === '' ? $item : null;
		$item->set(Item::FIELD_NAME_TITLE, $title === '' ? null : mb_substr($title, 0, 255));
	}

	public function processAfterSave(Item $itemBeforeSave, Item $item, ?Context $context = null): FieldAfterSaveResult
	{
		$result = parent::processAfterSave($itemBeforeSave, $item, $context);
		if ($this->placeholderItem === $item && !$item->isNew())
		{
			$this->placeholderItem = null;
			$placeholder = $item->getTitlePlaceholder();
			if ($placeholder !== null && $placeholder !== '')
			{
				$result->setNewValue($this->getName(), $placeholder);
			}
		}

		return $result;
	}
}
