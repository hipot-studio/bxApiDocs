<?php

namespace Bitrix\BIConnector\Public\Provider\RowRule;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Internal\Services\RowRule\RowRuleService;
use Bitrix\BIConnector\Internal\Services\RowRule\RowRuleTextBuilder;
use Bitrix\Main\Result;

/**
 * Reads row rules for the grid and the card in the model of the API.
 */
class RowRuleProvider
{
	public const PRESET_MY = 'my';
	public const PRESET_ACTIVE = 'active';
	public const PRESET_INACTIVE = 'inactive';

	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT = 100;
	public const TABLE_RULES_LIMIT = 1000;

	private const ORDER_FIELDS = ['id', 'dateCreate', 'dateModify', 'tableCode'];
	private const DEFAULT_ORDER = ['field' => 'dateModify', 'direction' => 'desc'];

	private readonly RowRuleService $service;
	private readonly \Closure $tableRightsChecker;

	/**
	 * @param RowRuleService|null $service
	 * @param \Closure|null $canEditTableRights Takes a user id: whether the user sets up the rights on tables.
	 */
	public function __construct(?RowRuleService $service = null, ?\Closure $canEditTableRights = null)
	{
		$this->service = $service ?? new RowRuleService();
		$this->tableRightsChecker = $canEditTableRights ?? self::canEditTableRights(...);
	}

	/**
	 * A used rule is changed and deleted only by those who set up the rights on tables; the administrator of the
	 * portal passes the check as any right of BI Builder.
	 */
	public static function canEditTableRights(int $userId): bool
	{
		return $userId > 0
			&& AccessController::getInstance($userId)->check(ActionDictionary::ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS)
		;
	}

	/**
	 * @param array $request `filter` (`presetId`, `tableCode`, `createdById`, `updatedById`, `isUsed`), `order`,
	 *     `offset`, `limit` of the API `list` request.
	 * @param int $userId The current user: the author for the preset `my`.
	 *
	 * @return array{items: array[], total: int}
	 */
	public function getList(array $request, int $userId): array
	{
		$filter = $this->buildFilter(is_array($request['filter'] ?? null) ? $request['filter'] : [], $userId);
		if ($filter === null)
		{
			return ['items' => [], 'total' => 0];
		}

		$list = $this->service->getList(
			$filter,
			$this->buildOrder(is_array($request['order'] ?? null) ? $request['order'] : []),
			$this->normalizeOffset($request['offset'] ?? null),
			$this->normalizeLimit($request['limit'] ?? null),
		);
		$list['items'] = $this->markReadOnly($list['items'], $userId);

		return $list;
	}

	/**
	 * @param int $id
	 * @param int $userId The current user: whether a used rule is read only for them.
	 *
	 * @return Result Data: `rule` - the model of the API; ROW_RULE_NOT_FOUND when there is no such rule.
	 */
	public function get(int $id, int $userId = 0): Result
	{
		$result = $this->service->get($id);
		if (!$result->isSuccess())
		{
			return $result;
		}

		[$model] = $this->markReadOnly([$result->getData()['rule']], $userId);

		return (new Result())->setData(['rule' => $model]);
	}

	/**
	 * @param array[] $models Models of the API.
	 * @param int $userId
	 *
	 * @return array[]
	 */
	public function markReadOnly(array $models, int $userId): array
	{
		$canEditTableRights = null;
		foreach ($models as &$model)
		{
			if (empty($model['isUsed']))
			{
				$model['isReadOnly'] = false;

				continue;
			}

			$canEditTableRights ??= (bool)($this->tableRightsChecker)($userId);
			$model['isReadOnly'] = !$canEditTableRights;
		}
		unset($model);

		return $models;
	}

	/**
	 * @param int[] $ids No more than MAX_LIMIT are read.
	 *
	 * @return array[] Models of the API of the rules found, by ID ascending; a missing rule is left out.
	 */
	public function getByIds(array $ids): array
	{
		return $this->service->getByIds(array_slice(array_values($ids), 0, self::MAX_LIMIT));
	}

	/**
	 * @param string $tableCode
	 * @param string $fieldPart A part of the code of the field, in any case; an empty part finds nothing.
	 * @param int $limit Cut to MAX_LIMIT.
	 *
	 * @return array[] Models of the API of the rules of the table, by ID ascending.
	 */
	public function searchByField(string $tableCode, string $fieldPart, int $limit = self::MAX_LIMIT): array
	{
		if ($tableCode === '' || $fieldPart === '')
		{
			return [];
		}

		return $this->service->searchByField($tableCode, $fieldPart, $this->normalizeLimit($limit));
	}

	/**
	 * The first rules of a table for a selector of rules, in one read.
	 *
	 * @param string $tableCode
	 * @param int $limit Cut to TABLE_RULES_LIMIT.
	 *
	 * @return array[] Models of the API of the rules of the table, by ID ascending.
	 */
	public function getTableRules(string $tableCode, int $limit = self::TABLE_RULES_LIMIT): array
	{
		if ($tableCode === '')
		{
			return [];
		}

		return $this->service->getTableRules($tableCode, min(self::TABLE_RULES_LIMIT, max(1, $limit)));
	}

	/**
	 * @param array $rule The model of the API.
	 *
	 * @return string The rule in one line: the field and the values it lets through; not escaped.
	 */
	public function getText(array $rule): string
	{
		return (new RowRuleTextBuilder())->build($rule);
	}

	/**
	 * @param array $filter
	 * @param int $userId
	 *
	 * @return array|null Filter of the repository; null when no rule can match.
	 */
	private function buildFilter(array $filter, int $userId): ?array
	{
		$presetId = (string)($filter['presetId'] ?? '');

		// the presets of the activity are the same filter as the column "In use"
		$isUsed = $this->normalizeBool($filter['isUsed'] ?? null);
		$presetIsUsed = match ($presetId)
		{
			self::PRESET_ACTIVE => true,
			self::PRESET_INACTIVE => false,
			default => null,
		};
		if ($presetIsUsed !== null && $isUsed !== null && $presetIsUsed !== $isUsed)
		{
			return null;
		}
		$isUsed ??= $presetIsUsed;

		$tableCodes = $this->normalizeList(
			$filter['tableCode'] ?? null,
			'strval',
			static fn(string $code): bool => $code !== '',
		);
		$authorIds = $this->normalizeList(
			$filter['createdById'] ?? null,
			'intval',
			static fn(int $id): bool => $id > 0,
		);

		$editorIds = $this->normalizeList(
			$filter['updatedById'] ?? null,
			'intval',
			static fn(int $id): bool => $id > 0,
		);

		if ($presetId === self::PRESET_MY)
		{
			if ($userId <= 0 || ($authorIds !== [] && !in_array($userId, $authorIds, true)))
			{
				return null;
			}

			$authorIds = [$userId];
		}

		return [
			'tableCode' => $tableCodes,
			'createdById' => $authorIds,
			'updatedById' => $editorIds,
			'isUsed' => $isUsed,
		];
	}

	private function normalizeList(mixed $value, callable $cast, callable $isValid): array
	{
		if ($value === null || $value === '' || $value === [])
		{
			return [];
		}

		$list = [];
		foreach ((array)$value as $item)
		{
			if (!is_scalar($item))
			{
				continue;
			}

			$item = $cast($item);
			if ($isValid($item))
			{
				$list[] = $item;
			}
		}

		return array_values(array_unique($list));
	}

	/**
	 * Values of a form post come as strings, so `"false"` and `"N"` mean false.
	 */
	private function normalizeBool(mixed $value): ?bool
	{
		if (is_bool($value))
		{
			return $value;
		}

		if (!is_scalar($value))
		{
			return null;
		}

		return match (strtolower((string)$value))
		{
			'1', 'true', 'y' => true,
			'0', 'false', 'n' => false,
			default => null,
		};
	}

	private function buildOrder(array $order): array
	{
		$field = $order['field'] ?? null;
		if (!in_array($field, self::ORDER_FIELDS, true))
		{
			return self::DEFAULT_ORDER;
		}

		$direction = is_string($order['direction'] ?? null) ? strtolower($order['direction']) : '';

		return [
			'field' => $field,
			'direction' => in_array($direction, ['asc', 'desc'], true) ? $direction : self::DEFAULT_ORDER['direction'],
		];
	}

	private function normalizeOffset(mixed $offset): int
	{
		return is_numeric($offset) ? max(0, (int)$offset) : 0;
	}

	private function normalizeLimit(mixed $limit): int
	{
		if (!is_numeric($limit))
		{
			return self::DEFAULT_LIMIT;
		}

		return min(self::MAX_LIMIT, max(1, (int)$limit));
	}
}
