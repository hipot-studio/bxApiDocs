<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Integration\BizProc\NodeFilter;

use Bitrix\Bizproc\Automation\Helper;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterSourceProvider;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\UserField\Types\ElementType;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Integration\Bizproc\Document\Task;
use Bitrix\Tasks\Internals\TaskTable;

final class CrmTaskSourceProvider implements NodeFilterSourceProvider
{
	private const RESOLUTION_ORDER = ['ID' => 'DESC'];
	private const CRM_FIELD_ID = 'UF_CRM_TASK';
	private const DEAL_NORMALIZED_OPERATORS = ['=', '!=', 'in', '!in'];
	private const DEAL_ANCHOR_OPERATORS = ['=', 'in'];
	private const MULTI_VALUE_OPERATORS = ['in', '!in'];

	public function getMetadata(array $contextDocumentType): ?array
	{
		if (!Loader::includeModule('tasks'))
		{
			return null;
		}

		Loc::loadMessages(__FILE__);

		$fields = FilterFields::forDocumentType(Resolver::DOCUMENT_TYPE);
		$dealField = self::getDealField();
		if ($dealField !== null)
		{
			$fields[] = $dealField;
		}

		return [
			'title' => Loc::getMessage('TASKS_NODE_FILTER_SOURCE_TASK_TITLE') ?? '',
			'documentType' => Resolver::DOCUMENT_TYPE,
			'fields' => $fields,
		];
	}

	public function resolveDocumentIds(array $conditions, array $rootDocumentId, int $limit): array
	{
		if (!Loader::includeModule('crm') || !Loader::includeModule('tasks'))
		{
			return [];
		}

		$conditions = self::normalizeDealConditions($conditions);

		$anchor = self::buildAnchorFilter($rootDocumentId, $conditions);
		if (!$anchor)
		{
			return [];
		}

		$filter = [...$anchor, '=ZOMBIE' => 'N'];
		$conditionsFilter = Resolver::buildConditionsFilter($conditions);
		if ($conditionsFilter)
		{
			$filter = ['LOGIC' => 'AND', $filter, $conditionsFilter];
		}

		$rows = TaskTable::getList([
			'select' => ['ID'],
			'filter' => $filter,
			'limit' => $limit,
			'order' => self::RESOLUTION_ORDER,
		])->fetchAll();

		$documentIds = [];
		foreach ($rows as $row)
		{
			$taskId = (int)($row['ID'] ?? 0);
			if ($taskId > 0)
			{
				$documentIds[] = Task::resolveDocumentId($taskId);
			}
		}

		return $documentIds;
	}

	private static function getDealField(): ?array
	{
		if (!Loader::includeModule('crm'))
		{
			return null;
		}

		$field = Helper::getDocumentFields(Resolver::DOCUMENT_TYPE)[self::CRM_FIELD_ID] ?? null;
		if (!is_array($field))
		{
			return null;
		}

		return [
			...$field,
			'Name' => \CCrmOwnerType::GetDescription(\CCrmOwnerType::Deal),
			'Type' => FieldType::INT,
			'BaseType' => FieldType::INT,
			'Multiple' => false,
			'Options' => null,
		];
	}

	private static function buildAnchorFilter(array $rootDocumentId, array $normalizedConditions): array
	{
		$binding = self::resolveBindingValue($rootDocumentId);
		if ($binding !== null)
		{
			return ['=' . self::CRM_FIELD_ID => $binding];
		}

		$dealBindings = self::extractDealBindings($normalizedConditions);

		return $dealBindings ? ['@' . self::CRM_FIELD_ID => $dealBindings] : [];
	}

	private static function normalizeDealConditions(array $conditions): array
	{
		foreach (self::getConditionItems($conditions) as $index => $item)
		{
			$condition = $item[0] ?? null;
			if (!self::isDealCondition($condition, self::DEAL_NORMALIZED_OPERATORS))
			{
				continue;
			}

			$value = self::unserializeMultiValue($condition['operator'], $condition['value'] ?? null);
			$conditions['items'][$index][0]['value'] =
				is_array($value)
					? array_map(self::normalizeDealValue(...), $value)
					: self::normalizeDealValue($value)
			;
		}

		return $conditions;
	}

	private static function getConditionItems(array $conditions): array
	{
		$items = $conditions['items'] ?? null;

		return is_array($items) ? $items : [];
	}

	private static function isDealCondition(mixed $condition, array $operators): bool
	{
		return
			is_array($condition)
			&& ($condition['field'] ?? null) === self::CRM_FIELD_ID
			&& in_array($condition['operator'] ?? null, $operators, true)
		;
	}

	private static function unserializeMultiValue(string $operator, mixed $value): mixed
	{
		if (!in_array($operator, self::MULTI_VALUE_OPERATORS, true) || !is_string($value))
		{
			return $value;
		}

		$decoded = json_decode($value, true);

		return is_array($decoded) && array_is_list($decoded) ? $decoded : $value;
	}

	private static function normalizeDealValue(mixed $value): mixed
	{
		$isDealId = is_int($value) ? $value > 0 : is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1;

		return $isDealId ? self::toDealBinding((int)$value) : $value;
	}

	/**
	 * @return string[]
	 */
	private static function extractDealBindings(array $normalizedConditions): array
	{
		$bindings = [];
		foreach (self::getConditionItems($normalizedConditions) as $item)
		{
			$condition = $item[0] ?? null;
			if (!self::isDealCondition($condition, self::DEAL_ANCHOR_OPERATORS))
			{
				continue;
			}

			foreach ((array)($condition['value'] ?? []) as $value)
			{
				if (self::isDealBinding($value))
				{
					$bindings[$value] = $value;
				}
			}
		}

		return array_values($bindings);
	}

	private static function isDealBinding(mixed $value): bool
	{
		if (!is_string($value) || !preg_match('/_([1-9]\d*)$/', $value, $matches))
		{
			return false;
		}

		return $value === self::toDealBinding((int)$matches[1]);
	}

	private static function toDealBinding(int $dealId): string
	{
		return ElementType::getValueByIdentifier(new ItemIdentifier(\CCrmOwnerType::Deal, $dealId));
	}

	private static function resolveBindingValue(array $rootDocumentId): ?string
	{
		if (($rootDocumentId[0] ?? null) !== 'crm')
		{
			return null;
		}

		try
		{
			$resolved = \CCrmBizProcHelper::resolveEntityId($rootDocumentId);
		}
		catch (\Throwable)
		{
			return null;
		}

		$entityTypeId = (int)($resolved[0] ?? 0);
		$entityId = (int)($resolved[1] ?? 0);
		if ($entityTypeId <= 0 || $entityId <= 0)
		{
			return null;
		}

		return ElementType::getValueByIdentifier(new ItemIdentifier($entityTypeId, $entityId));
	}
}
