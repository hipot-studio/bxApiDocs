<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Model;

use Bitrix\Main\ORM\Data\AddStrategy\AddedData;
use Bitrix\Main\ORM\Data\AddStrategy\AddedMultiData;
use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\Merge;
use Bitrix\Main\ORM\Entity;

final class AppLangMergeStrategy implements AddStrategy
{
	private readonly Merge $merge;

	public function __construct(Entity $entity)
	{
		$this->merge = new Merge($entity, ['APP_ID', 'LANGUAGE_ID']);
	}

	public function add(array $dbFields): AddedData
	{
		return $this->merge->add($dbFields + ['MENU_NAME' => null]);
	}

	public function addMulti(array $multiDbFields): AddedMultiData
	{
		foreach ($multiDbFields as &$dbFields)
		{
			$dbFields += ['MENU_NAME' => null];
		}
		unset($dbFields);

		return $this->merge->addMulti($multiDbFields);
	}
}
