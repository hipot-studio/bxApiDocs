<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Public\Provider\TemplateAccessProvider;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ORM\Query\Query;

/**
 * The templates of the catalogue the user may edit: the area of TemplateAccessProvider::getEntityFilter(), the
 * one the list of the templates is narrowed by. Only the empty filter is the whole catalogue and only the
 * fail-closed one is nothing; any other form, an unknown one included, restricts the area. The rights are read
 * anew for every scope - nothing of them is cached.
 */
final class TemplateScope
{
	private const INLINE_IDS_KEY = '@ID';

	private function __construct(
		private readonly array $filter,
	)
	{
	}

	public static function forUser(int $userId, TemplateAccessProvider $provider = new TemplateAccessProvider()): self
	{
		return self::fromEntityFilter(
			$provider->getEntityFilter($userId, PermissionDictionary::BIZPROC_TEMPLATE_EDIT),
		);
	}

	/** @param array $filter the result of TemplateAccessProvider::getEntityFilter() */
	public static function fromEntityFilter(array $filter): self
	{
		return new self($filter);
	}

	public function isAll(): bool
	{
		return $this->filter === [];
	}

	public function isNone(): bool
	{
		return $this->filter === TemplateAccessProvider::FAIL_CLOSED_FILTER;
	}

	/**
	 * The IDs of the area when the filter enumerates them; null for any other form of the area.
	 *
	 * @return list<int>|null
	 */
	public function getInlineIds(): ?array
	{
		if (array_keys($this->filter) !== [self::INLINE_IDS_KEY] || !is_array($this->filter[self::INLINE_IDS_KEY]))
		{
			return null;
		}

		$ids = [];
		foreach ($this->filter[self::INLINE_IDS_KEY] as $id)
		{
			if (is_int($id) || (is_string($id) && preg_match('/^\d+$/', $id)))
			{
				$ids[(int)$id] = (int)$id;

				continue;
			}

			return null;
		}

		return array_values($ids);
	}

	/**
	 * The query of the IDs of the templates of the catalogue (the new editor, not system, active) in the area,
	 * narrowed the way the list of the templates is narrowed by it.
	 */
	public function templateIdQuery(): Query
	{
		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->where('ACTIVE', true)
		;

		foreach ($this->filter as $filterKey => $filterValue)
		{
			if ($filterKey === TemplateAccessProvider::SCOPE_CONDITION_KEY)
			{
				$query->where($filterValue);

				continue;
			}

			$query->addFilter($filterKey, $filterValue);
		}

		return $query;
	}
}
