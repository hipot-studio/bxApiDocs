<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Internal\Model\SystemField\FieldAvailabilityTable;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Access\Permission\PermissionDictionary;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * The single point {@see FieldAvailabilityTable} is read and written through. Every write goes
 * through the model, so the ORM cache of the table is purged by the write itself; a raw query would
 * leave the setting answering with the old value until the cache expires.
 *
 * @internal
 */
class AvailabilityRepository implements AvailabilityRepositoryInterface, RuledEntityTypesRepositoryInterface
{
	public function getRules(EntityType $entityType, array $categoryIds, string $permissionId): array
	{
		if ($categoryIds === [])
		{
			return [];
		}

		$rows = FieldAvailabilityTable::query()
			->setSelect(['CATEGORY_ID', 'FIELD_NAME', 'PERMISSION_ID', 'ACCESS_CODE', 'VALUE'])
			->where('ENTITY_TYPE_ID', $entityType->getId())
			->whereIn('CATEGORY_ID', array_unique($categoryIds))
			->where('PERMISSION_ID', $permissionId)
			->fetchAll()
		;

		$rules = [];
		foreach ($rows as $row)
		{
			$rules[] = new AvailabilityRule(
				key: new SystemFieldKey($entityType, (string)$row['FIELD_NAME']),
				categoryId: (int)$row['CATEGORY_ID'],
				permissionId: (string)$row['PERMISSION_ID'],
				accessCode: (string)$row['ACCESS_CODE'],
				value: (int)$row['VALUE'],
			);
		}

		return $rules;
	}

	public function hasAnyRule(EntityType $entityType): bool
	{
		return (bool)FieldAvailabilityTable::query()
			->setSelect(['ID'])
			->where('ENTITY_TYPE_ID', $entityType->getId())
			->setLimit(1)
			->fetch()
		;
	}

	public function getEntityTypeIdsWithRules(): array
	{
		$rows = FieldAvailabilityTable::query()
			->setSelect(['ENTITY_TYPE_ID'])
			->setDistinct()
			->fetchAll()
		;

		return array_values(array_unique(array_map('intval', array_column($rows, 'ENTITY_TYPE_ID'))));
	}

	/**
	 * Rows that already say what the caller asks for are left untouched, so a repeated write neither
	 * changes the storage nor renews the creation time of a rule nobody edited.
	 */
	public function replaceRules(
		SystemFieldKey $key,
		int $categoryId,
		string $permissionId,
		array $accessCodes,
	): Result
	{
		$result = new Result();
		$wantedCodes = array_values(array_unique($accessCodes));

		$storedCodes = $this->getStoredAccessCodes($key, $categoryId, $permissionId);

		$obsoleteCodes = array_diff($storedCodes, $wantedCodes);
		if ($obsoleteCodes !== [])
		{
			FieldAvailabilityTable::deleteByFilter(
				$this->buildAddressFilter($key, $categoryId, $permissionId)
				+ ['@ACCESS_CODE' => array_values($obsoleteCodes)],
			);
		}

		$createdTime = new DateTime();
		foreach (array_diff($wantedCodes, $storedCodes) as $accessCode)
		{
			// A row a parallel write inserted after the read above says what this write means to say anyway, and
			// the statement itself leaves it alone: a statement failing on it would leave the transaction of the
			// caller unusable on PostgreSQL.
			$addResult = FieldAvailabilityTable::addInsertIgnore([
				'ENTITY_TYPE_ID' => $key->entityType->getId(),
				'CATEGORY_ID' => $categoryId,
				'FIELD_NAME' => $key->canonicalName,
				'PERMISSION_ID' => $permissionId,
				'ACCESS_CODE' => $accessCode,
				'VALUE' => PermissionDictionary::VALUE_YES,
				'CREATED_TIME' => $createdTime,
			]);

			if (!$addResult->isSuccess())
			{
				$result->addErrors($addResult->getErrors());
			}
		}

		return $result;
	}

	public function deleteRules(SystemFieldKey $key, int $categoryId, string $permissionId): void
	{
		FieldAvailabilityTable::deleteByFilter($this->buildAddressFilter($key, $categoryId, $permissionId));
	}

	public function deleteRulesOfPipelines(SystemFieldKey $key, string $permissionId): void
	{
		FieldAvailabilityTable::deleteByFilter([
			'=ENTITY_TYPE_ID' => $key->entityType->getId(),
			'=FIELD_NAME' => $key->canonicalName,
			'=PERMISSION_ID' => $permissionId,
			'!=CATEGORY_ID' => AvailabilityRule::CATEGORY_ID_ALL,
		]);
	}

	public function deleteByCategory(EntityType $entityType, int $categoryId): void
	{
		FieldAvailabilityTable::deleteByFilter([
			'=ENTITY_TYPE_ID' => $entityType->getId(),
			'=CATEGORY_ID' => $categoryId,
		]);
	}

	public function deleteByEntityType(EntityType $entityType): void
	{
		FieldAvailabilityTable::deleteByFilter(['=ENTITY_TYPE_ID' => $entityType->getId()]);
	}

	public function deleteByAccessCodes(array $accessCodes): void
	{
		$codes = [];
		foreach ($accessCodes as $accessCode)
		{
			$accessCode = (string)$accessCode;
			// The service code of a lifted restriction addresses nobody, so it never stops existing; purged, it
			// would hand every pipeline that lifted the level "all pipelines" back to that level.
			if ($accessCode !== '' && $accessCode !== AvailabilityRule::ACCESS_CODE_ALL)
			{
				$codes[$accessCode] = $accessCode;
			}
		}

		if ($codes === [])
		{
			return;
		}

		FieldAvailabilityTable::deleteByFilter(['@ACCESS_CODE' => array_values($codes)]);
	}

	/**
	 * The addressees one field already has, asked for by the full address of a rule rather than by the
	 * pipeline: a write of one field has no use for the rules of its neighbours.
	 *
	 * @return string[]
	 */
	private function getStoredAccessCodes(SystemFieldKey $key, int $categoryId, string $permissionId): array
	{
		$rows = FieldAvailabilityTable::query()
			->setSelect(['ACCESS_CODE'])
			->setFilter($this->buildAddressFilter($key, $categoryId, $permissionId))
			->fetchAll()
		;

		$accessCodes = [];
		foreach ($rows as $row)
		{
			$accessCodes[] = (string)$row['ACCESS_CODE'];
		}

		return $accessCodes;
	}

	/**
	 * @return array<string, int|string>
	 */
	private function buildAddressFilter(SystemFieldKey $key, int $categoryId, string $permissionId): array
	{
		return [
			'=ENTITY_TYPE_ID' => $key->entityType->getId(),
			'=CATEGORY_ID' => $categoryId,
			'=FIELD_NAME' => $key->canonicalName,
			'=PERMISSION_ID' => $permissionId,
		];
	}
}
