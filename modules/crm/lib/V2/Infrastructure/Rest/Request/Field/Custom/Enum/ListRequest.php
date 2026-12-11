<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Field\Custom\Enum;

use Bitrix\Crm\V2\Infrastructure\Rest\Request\Field\Custom\CustomFieldReference;
use Bitrix\Main\HttpRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest as BaseListRequest;
use Bitrix\Rest\V3\Structure\Filtering\Attribute\FilterRequired;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;

/**
 * The field of the values is named in `filter.fieldId` by its ID or by its code (`UF_...`).
 *
 * The DTO types `fieldId` as an integer, and the code is resolved only by the controller, which knows the entity
 * of the route. So a filter naming codes is validated with a stand-in ID in place of each code and is built anew
 * once the controller hands the IDs of the codes over ({@see self::resolveFieldCodes()}).
 */
final class ListRequest extends BaseListRequest
{
	private const FIELD_ID = 'fieldId';
	private const STAND_IN_FIELD_ID = 1;
	private const GROUP_KEYS = ['type', 'logic', 'conditions', 'negative'];

	#[FilterRequired(['fieldId'])]
	public ?FilterStructure $filter = null;

	/** The filter as the client sent it, codes included. */
	private array $codedFilter = [];

	/** @var list<string> */
	private array $fieldCodes = [];

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): self
	{
		$input = $httpRequest->getJsonList()->getValues();
		$filter = $input['filter'] ?? null;

		$fieldCodes = [];
		$standInFilter = is_array($filter)
			? self::mapFieldIdOperands($filter, static function (string $value) use (&$fieldCodes): int {
				$fieldCodes[] = CustomFieldReference::toCode($value, self::FIELD_ID);

				return self::STAND_IN_FIELD_ID;
			})
			: $filter
		;

		if ($fieldCodes === [])
		{
			return parent::create($httpRequest, $dtoClass, $options);
		}

		$input['filter'] = $standInFilter;
		/** @var self $request */
		$request = parent::create(
			new HttpRequest($httpRequest->getServer(), [], [], [], [], $input),
			$dtoClass,
			$options,
		);
		$request->codedFilter = $filter;
		$request->fieldCodes = array_values(array_unique($fieldCodes));

		return $request;
	}

	/**
	 * @return list<string> codes the filter names the field by, until they are resolved
	 */
	public function getFieldCodes(): array
	{
		return $this->fieldCodes;
	}

	/**
	 * @param array<string, int> $fieldIds IDs of the fields keyed by the codes of {@see self::getFieldCodes()}
	 */
	public function resolveFieldCodes(array $fieldIds): void
	{
		if ($this->fieldCodes === [])
		{
			return;
		}

		$filter = self::mapFieldIdOperands(
			$this->codedFilter,
			static fn (string $code): int => $fieldIds[$code],
		);
		$this->filter = FilterStructure::create($filter, $this->getDtoClass(), $this);
		$this->fieldCodes = [];
	}

	/**
	 * Applies the map to every string operand of a `fieldId` condition, walking the filter the way
	 * {@see FilterStructure} reads it.
	 *
	 * @param callable(string): mixed $map
	 */
	private static function mapFieldIdOperands(mixed $node, callable $map): mixed
	{
		if (!is_array($node) || $node === [])
		{
			return $node;
		}

		if (array_intersect(self::GROUP_KEYS, array_keys($node)) !== [])
		{
			if (($node['type'] ?? null) === 'condition')
			{
				if (($node['leftOperand'] ?? null) === self::FIELD_ID && array_key_exists('rightOperand', $node))
				{
					$node['rightOperand'] = self::mapOperand($node['rightOperand'], $map);
				}

				return $node;
			}

			if (isset($node['conditions']) && is_array($node['conditions']))
			{
				foreach ($node['conditions'] as $key => $condition)
				{
					$node['conditions'][$key] = self::mapFieldIdOperands($condition, $map);
				}
			}

			return $node;
		}

		if (is_array($node[0] ?? null) && !isset($node[0]['expression']))
		{
			foreach ($node as $key => $condition)
			{
				$node[$key] = self::mapFieldIdOperands($condition, $map);
			}

			return $node;
		}

		$valueKey = count($node) - 1;
		if (
			($node[0] ?? null) === self::FIELD_ID
			&& in_array($valueKey, [1, 2], true)
			&& array_key_exists($valueKey, $node)
		)
		{
			$node[$valueKey] = self::mapOperand($node[$valueKey], $map);
		}

		return $node;
	}

	private static function mapOperand(mixed $operand, callable $map): mixed
	{
		if (is_string($operand))
		{
			return $map($operand);
		}

		if (is_array($operand))
		{
			return array_map(
				static fn (mixed $item): mixed => is_string($item) ? $map($item) : $item,
				$operand,
			);
		}

		return $operand;
	}
}
