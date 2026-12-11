<?php

namespace Bitrix\Crm\Item;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;

class Dynamic extends Item
{
	public function getTitlePlaceholder(): ?string
	{
		return $this->entityObject->getDefaultTitle();
	}

	protected function getInternalizableFieldNames(): array
	{
		// HAS_* are calculated from FM by Field\Has*, compatible data must not overwrite them
		$fieldsToExclude = [
			$this->getEntityFieldNameByMap(static::FIELD_NAME_HAS_PHONE),
			$this->getEntityFieldNameByMap(static::FIELD_NAME_HAS_EMAIL),
			$this->getEntityFieldNameByMap(static::FIELD_NAME_HAS_IMOL),
		];

		return array_diff(parent::getInternalizableFieldNames(), $fieldsToExclude);
	}

	protected function getItemReferenceFieldNameInProduct(): string
	{
		return \CCrmOwnerType::ResolveName($this->getEntityTypeId());
	}

	protected function disableCheckUserFields(): void
	{
		$factory = Container::getInstance()->getFactory($this->getEntityTypeId());
		if ($factory)
		{
			$dataClass = $factory->getDataClass();
			$dataClass::disableUserFieldsCheck();
		}
	}
}
