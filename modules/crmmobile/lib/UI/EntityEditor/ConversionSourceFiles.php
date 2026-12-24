<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\UI\EntityEditor;

use Bitrix\Crm\Conversion\EntityConversionWizard;
use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\UserField\FileViewer;

/**
 * The files of the source of a conversion in the file fields of the new item: the form shows them before the new
 * item exists, and the new item gets copies of them on save.
 */
final class ConversionSourceFiles
{
	/**
	 * @param array<string, string> $sourceFieldNames the file field of the new item => the field of the source
	 */
	private function __construct(
		private readonly Item $source,
		private readonly array $sourceFieldNames,
	)
	{
	}

	public static function fromWizard(Factory $destinationFactory, EntityConversionWizard $wizard): ?self
	{
		$sourceTypeId = (int)$wizard->getEntityTypeID();
		$sourceId = (int)$wizard->getEntityID();
		$container = Container::getInstance();
		if (
			!$wizard->isConvertingTo($destinationFactory->getEntityTypeId())
			|| !$container->getUserPermissions()->item()->canRead($sourceTypeId, $sourceId)
		)
		{
			return null;
		}

		$source = $container->getFactory($sourceTypeId)?->getItem($sourceId);
		if (!$source)
		{
			return null;
		}

		// only the file fields are read: a stale item of the map may name a field the source no longer has
		$map = Container::getInstance()->getConversionMapper()->getMap(
			new RelationIdentifier($sourceTypeId, $destinationFactory->getEntityTypeId()),
		);
		$fieldCollection = $destinationFactory->getFieldsCollection();
		$sourceFieldNames = [];
		foreach ($map->getItems() as $mapItem)
		{
			$destinationField = $fieldCollection->getField($mapItem->getDestinationField());
			if (
				$destinationField?->getType() === Field::TYPE_FILE
				&& $source->hasField($mapItem->getSourceField())
			)
			{
				$sourceFieldNames[$destinationField->getName()] = $mapItem->getSourceField();
			}
		}

		return new self($source, $sourceFieldNames);
	}

	/**
	 * @return array<string, mixed> the file field of the new item => the value of its field in the source
	 */
	public function getValues(): array
	{
		return array_map(
			fn (string $sourceFieldName): mixed => $this->source->get($sourceFieldName),
			$this->sourceFieldNames,
		);
	}

	/**
	 * The url a file of the form is opened by, as a file of the source: the new item does not hold it yet.
	 * Null for a file the source does not hold in the field.
	 */
	public function getUrl(string $destinationFieldName, int $fileId): ?string
	{
		$sourceFieldName = $this->sourceFieldNames[$destinationFieldName] ?? null;
		if ($sourceFieldName === null)
		{
			return null;
		}

		$sourceFileIds = array_map('intval', (array)$this->source->get($sourceFieldName));
		if (!in_array($fileId, $sourceFileIds, true))
		{
			return null;
		}

		return (new FileViewer($this->source->getEntityTypeId()))
			->getUrl($this->source->getId(), $sourceFieldName, $fileId)
		;
	}
}
