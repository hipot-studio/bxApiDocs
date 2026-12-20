<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Service;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Security\SecurityContext;
use InvalidArgumentException;

final readonly class ObjectSelector
{
	public function __construct(
		public ?int $id = null,
		public ?string $uniqueCode = null,
	)
	{
		if (($id === null) === ($uniqueCode === null) || $uniqueCode === '')
		{
			throw new InvalidArgumentException('Specify exactly one ID or non-empty unique code.');
		}
	}

	/**
	 * @template TObject of File|Folder
	 * @param class-string<TObject> $objectClass
	 * @return TObject|null
	 */
	public function load(string $objectClass, array $with = []): ?BaseObject
	{
		if ($this->uniqueCode === null)
		{
			return $objectClass::loadById($this->id, $with);
		}

		$object = $objectClass::loadByUniqueCode($this->uniqueCode, $with);

		return $object?->getStoredUniqueCode() === $this->uniqueCode ? $object : null;
	}

	/**
	 * @template TObject of BaseObject
	 * @param class-string<TObject> $objectClass
	 * @param list<string> $uniqueCodes
	 * @return array<array-key, TObject>
	 */
	public static function loadByUniqueCodes(string $objectClass, array $uniqueCodes, array $with = []): array
	{
		if (!$uniqueCodes)
		{
			return [];
		}

		$requestedCodes = array_fill_keys($uniqueCodes, true);
		$objectsByCode = [];
		$tableClass = $objectClass::getTableClassName();
		$objects = $objectClass::getModelList([
			'filter' => ['=TYPE' => $tableClass::TYPE, '@UNIQUE_CODE' => array_values(array_unique($uniqueCodes))],
			'with' => $with,
		]);
		foreach ($objects as $object)
		{
			$code = $object->getStoredUniqueCode();
			if ($code !== null && isset($requestedCodes[$code]))
			{
				$objectsByCode[$code] = $object;
			}
		}

		return $objectsByCode;
	}

	public function usesUniqueCode(): bool
	{
		return $this->uniqueCode !== null;
	}

	public function getSecurityContext(BaseObject $object, int $userId): SecurityContext
	{
		return $object->getStorage()->getSecurityContext($userId, $this->usesUniqueCode());
	}
}
