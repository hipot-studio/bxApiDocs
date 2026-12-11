<?php

namespace Bitrix\Crm\Service\Operation\Action;

use Bitrix\Crm\BirthdayReminder;
use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Field;
use Bitrix\Crm\Format\PersonNameFormatter;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;

final class PreparePersonFields
{
	private bool $enabled = false;
	private bool $updateTitle = false;
	private string $format = '';

	public function __construct(private readonly ?Field\Collection $fields)
	{
	}

	public function prepare(Item $item, bool $restore): void
	{
		if ($restore)
		{
			return;
		}
		$factory = Container::getInstance()->getFactory($item->getEntityTypeId());
		if (!SmartProcessPerson::isEnabled())
		{
			$this->restorePersonFieldsForDisabledFeature($item);

			return;
		}
		if (!$factory instanceof Factory\Dynamic || !$factory->isPersonAvailable())
		{
			return;
		}
		if (!$factory->isPersonEnabled())
		{
			$this->restorePersonFieldsForDisabledFeature($item);

			return;
		}
		$this->enabled = true;
		$this->format = PersonNameFormatter::getPortalFormat();
		$this->updateTitle = $item->isNew() || $this->hasChangedPersonName($item)
			|| (mb_stripos($this->format, '#TITLE#') !== false
				&& $item->hasField(Item::FIELD_NAME_HONORIFIC) && $item->isChanged(Item::FIELD_NAME_HONORIFIC));
	}

	public function process(Item $item): void
	{
		if ($this->enabled && $this->updateTitle)
		{
			$title = $this->fields?->getField(Item::FIELD_NAME_TITLE);
			if ($title instanceof Field\PersonTitle)
			{
				$title->prepareTitle($item, $this->format);
			}
		}
	}

	public static function getFieldNames(): array
	{
		return array_merge([Item::FIELD_NAME_TITLE], self::getPersonDataFieldNames());
	}

	private function restorePersonFieldsForDisabledFeature(Item $item): void
	{
		foreach (self::getPersonDataFieldNames() as $fieldName)
		{
			if (!$item->hasField($fieldName))
			{
				continue;
			}

			$value = $item->isNew()
				? $this->getDefaultPersonFieldValue($item, $fieldName)
				: $item->remindActual($fieldName);
			$item->set($fieldName, $value);
		}
	}

	private function getDefaultPersonFieldValue(Item $item, string $fieldName): mixed
	{
		if ($fieldName === Item::FIELD_NAME_BIRTHDAY_SORT)
		{
			return BirthdayReminder::prepareSorting('');
		}

		return $item->getDefaultValue($fieldName);
	}

	private function hasChangedPersonName(Item $item): bool
	{
		foreach ([Item::FIELD_NAME_LAST_NAME, Item::FIELD_NAME_NAME, Item::FIELD_NAME_SECOND_NAME] as $fieldName)
		{
			if ($item->hasField($fieldName) && $item->isChanged($fieldName))
			{
				return true;
			}
		}

		return false;
	}

	public static function getPersonDataFieldNames(): array
	{
		return [
			Item::FIELD_NAME_LAST_NAME,
			Item::FIELD_NAME_NAME,
			Item::FIELD_NAME_SECOND_NAME,
			Item::FIELD_NAME_HONORIFIC,
			Item::FIELD_NAME_BIRTHDATE,
			Item::FIELD_NAME_BIRTHDAY_SORT,
		];
	}
}
