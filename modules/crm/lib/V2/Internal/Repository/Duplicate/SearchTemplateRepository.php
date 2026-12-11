<?php

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTemplateTable;

final class SearchTemplateRepository
{
	public function add(array $template): int
	{
		$result = SearchTemplateTable::add($template);

		return (int)$result->getId();
	}

	public function getListByUserAndType(int $userId, int $entityTypeId): array
	{
		return SearchTemplateTable::query()
			->addSelect('*')
			->where('USER_ID', $userId)
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->addOrder('ID', 'DESC')
			->fetchAll()
		;
	}

	public function getById(int $templateId): ?array
	{
		return SearchTemplateTable::getRowById($templateId);
	}

	public function delete(int $templateId): void
	{
		SearchTemplateTable::delete($templateId);
	}
}

