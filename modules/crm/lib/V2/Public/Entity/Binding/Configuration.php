<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Entity\Binding;

use Bitrix\Crm\V2\Public\OwnerType;

final readonly class Configuration
{
	public string $title;

	/** @var list<ObjectConfiguration> */
	public array $objects;

	/** @var list<OwnerType> */
	public array $connectedTypes;

	/**
	 * Creates a complete configuration snapshot, including empty lists.
	 *
	 * @param string $title
	 * @param list<ObjectConfiguration> $objects
	 * @param list<OwnerType> $connectedTypes
	 */
	public function __construct(string $title, array $objects, array $connectedTypes)
	{
		if (!array_is_list($objects))
		{
			throw new \TypeError('Objects must be a list of ObjectConfiguration');
		}
		$objectSnapshot = [];
		foreach ($objects as $object)
		{
			if (!$object instanceof ObjectConfiguration)
			{
				throw new \TypeError('Objects must contain only ObjectConfiguration');
			}
			$objectSnapshot[] = $object;
		}
		if (!array_is_list($connectedTypes))
		{
			throw new \TypeError('Connected types must be a list of OwnerType');
		}
		$typeSnapshot = [];
		foreach ($connectedTypes as $type)
		{
			if (!$type instanceof OwnerType)
			{
				throw new \TypeError('Connected types must contain only OwnerType');
			}
			$typeSnapshot[] = $type;
		}

		$this->title = $title;
		$this->objects = $objectSnapshot;
		$this->connectedTypes = $typeSnapshot;
	}
}
