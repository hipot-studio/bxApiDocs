<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\FieldDescription;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Internal\Model\SystemField\FieldDescriptionTable;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * The single point {@see FieldDescriptionTable} is read and written through. Every write goes through
 * the model, so the ORM cache of the table is purged by the write itself; a raw query would leave a
 * description shown in its previous wording until the cache expires.
 *
 * @internal
 */
class DescriptionRepository implements DescriptionRepositoryInterface
{
	public function getDescriptions(EntityType $entityType): array
	{
		$rows = FieldDescriptionTable::query()
			->setSelect([
				'CATEGORY_ID',
				'FIELD_NAME',
				'LANGUAGE_ID',
				'DESCRIPTION',
				'HELP_ARTICLE_CODE',
				'UPDATED_TIME',
				'UPDATED_BY',
			])
			->where('ENTITY_TYPE_ID', $entityType->getId())
			->fetchAll()
		;

		$descriptions = [];
		foreach ($rows as $row)
		{
			$helpArticleCode = (string)($row['HELP_ARTICLE_CODE'] ?? '');

			// A mark of an edit that cannot be read stands for the oldest moment there is, and never for
			// "now": the last step of the chain of the language (ALG-02) takes the freshest record of a
			// field, so a record substituted with "now" would beat every record whose mark is readable and
			// show a reader the text of a language nobody chose. The record itself is kept - a description
			// is absent only when not a single language of it is filled.
			$updatedTime = $row['UPDATED_TIME'] instanceof DateTime
				? $row['UPDATED_TIME']
				: DateTime::createFromTimestamp(0)
			;

			$descriptions[] = new FieldDescription(
				key: new SystemFieldKey($entityType, (string)$row['FIELD_NAME']),
				categoryId: (int)$row['CATEGORY_ID'],
				languageId: (string)$row['LANGUAGE_ID'],
				text: (string)($row['DESCRIPTION'] ?? ''),
				helpArticleCode: $helpArticleCode === '' ? null : $helpArticleCode,
				updatedTime: $updatedTime,
				updatedBy: (int)$row['UPDATED_BY'],
			);
		}

		return $descriptions;
	}

	public function hasAnyDescription(EntityType $entityType): bool
	{
		return (bool)FieldDescriptionTable::query()
			->setSelect(['ID'])
			->where('ENTITY_TYPE_ID', $entityType->getId())
			->setLimit(1)
			->fetch()
		;
	}

	/**
	 * One statement that adds the row of the language or replaces the text of the row already there, a row a
	 * parallel write added a moment ago included. A lookup followed by an insert failing on the unique key
	 * would leave the transaction of the caller unusable on PostgreSQL, with nothing left to recover by.
	 */
	public function saveDescription(FieldDescription $description): Result
	{
		$helpArticleCode = (string)$description->helpArticleCode;

		return FieldDescriptionTable::addMerge(
			$this->buildAddress($description->key, $description->categoryId, $description->languageId)
			+ [
				'DESCRIPTION' => $description->text,
				'HELP_ARTICLE_CODE' => $helpArticleCode === '' ? null : $helpArticleCode,
				'UPDATED_TIME' => $description->updatedTime,
				'UPDATED_BY' => $description->updatedBy,
			],
		);
	}

	public function deleteDescription(SystemFieldKey $key, int $categoryId, string $languageId): void
	{
		FieldDescriptionTable::deleteByFilter(
			$this->buildFilter($this->buildAddress($key, $categoryId, $languageId)),
		);
	}

	public function deleteByCategory(EntityType $entityType, int $categoryId): void
	{
		FieldDescriptionTable::deleteByFilter([
			'=ENTITY_TYPE_ID' => $entityType->getId(),
			'=CATEGORY_ID' => $categoryId,
		]);
	}

	public function deleteByEntityType(EntityType $entityType): void
	{
		FieldDescriptionTable::deleteByFilter(['=ENTITY_TYPE_ID' => $entityType->getId()]);
	}

	/**
	 * The columns of the unique key of the table, which is also the whole address of a text: one
	 * language of one field of one pipeline.
	 *
	 * @return array<string, int|string>
	 */
	private function buildAddress(SystemFieldKey $key, int $categoryId, string $languageId): array
	{
		return [
			'ENTITY_TYPE_ID' => $key->entityType->getId(),
			'CATEGORY_ID' => $categoryId,
			'FIELD_NAME' => $key->canonicalName,
			'LANGUAGE_ID' => $languageId,
		];
	}

	/**
	 * @param array<string, int|string> $address
	 * @return array<string, int|string>
	 */
	private function buildFilter(array $address): array
	{
		$filter = [];
		foreach ($address as $column => $value)
		{
			$filter['=' . $column] = $value;
		}

		return $filter;
	}
}
