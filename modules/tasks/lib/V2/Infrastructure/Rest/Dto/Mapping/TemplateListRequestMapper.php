<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\Order;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\FieldNotSupportedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\List\FilterStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\ListRequest;
use Bitrix\Tasks\V2\Internal\Entity\Priority;
use Bitrix\Tasks\V2\Internal\Entity\Template\Type;
use Bitrix\Tasks\V2\Public\Provider\Params\FilterOperator;
use Bitrix\Tasks\V2\Public\Provider\Params\SortDirection;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\Field;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\List\Filter;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\List\Select;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\List\Sort;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\ListParams;

class TemplateListRequestMapper
{
	/**
	 * @throws ArgumentException
	 * @throws FieldNotSupportedException
	 */
	public static function mapToListParams(ListRequest $request, int $userId): ListParams
	{
		if ($request->pagination !== null && $request->pagination->getLimit() < 1)
		{
			throw new InvalidPaginationException(['limit' => $request->pagination->getLimit()]);
		}

		if ($request->pagination !== null && $request->pagination->getOffset() < 0)
		{
			throw new InvalidPaginationException(['offset' => $request->pagination->getOffset()]);
		}

		$pager = $request->pagination === null
			? new Pager()
			: new Pager($request->pagination->getLimit(), $request->pagination->getOffset());
		$filter = self::createFilter($request->filter, $userId);

		return new ListParams(
			select: Select::createFromArray(self::mapSelect($request->select), throwOnError: true),
			filter: $filter,
			sort: Sort::createFromArray(self::mapOrder($request->order), throwOnError: true),
			pager: $pager,
		);
	}

	/**
	 * @throws FieldNotSupportedException
	 * @throws InvalidFilterException
	 */
	private static function createFilter(?FilterStructure $filter, int $userId): Filter
	{
		try
		{
			return Filter::createFromArray(self::mapFilter($filter, $userId), throwOnError: true);
		}
		catch (ArgumentException $exception)
		{
			throw new InvalidFilterException($exception->getMessage());
		}
	}

	/**
	 * @return Field[]
	 *
	 * @throws FieldNotSupportedException
	 */
	private static function mapSelect(?SelectStructure $select): array
	{
		TemplateDtoMapper::checkNestedSelectIsSupported($select);

		$map = [
			'id' => Field::Id,
			'title' => Field::Title,
			'description' => Field::Description,
			'descriptionInBbcode' => Field::DescriptionInBbcode,
			'creatorId' => Field::Creator,
			'creator' => Field::Creator,
			'responsibleId' => Field::ResponsibleCollection,
			'responsibleCollection' => Field::ResponsibleCollection,
			'responsibleLastName' => Field::ResponsibleLastName,
			'accomplices' => Field::Accomplices,
			'auditors' => Field::Auditors,
			'groupId' => Field::GroupId,
			'taskId' => Field::TaskId,
			'parentId' => Field::ParentId,
			'baseTemplateId' => Field::BaseTemplateId,
			'templateChildrenCount' => Field::TemplateChildrenCount,
			'stageId' => Field::StageId,
			'xmlId' => Field::XmlId,
			'status' => Field::Status,
			'addInReport' => Field::AddInReport,
			'priority' => Field::Priority,
			'tParamType' => Field::TParamType,
			'deadlineAfterTs' => Field::DeadlineAfter,
			'startDatePlanTs' => Field::StartDatePlanAfter,
			'endDatePlanTs' => Field::EndDatePlanAfter,
			'allowsChangeDeadline' => Field::AllowChangeDeadline,
			'allowsTimeTracking' => Field::AllowTimeTracking,
			'matchesWorkTime' => Field::MatchWorkTime,
			'needsControl' => Field::TaskControl,
			'estimatedTime' => Field::EstimatedTime,
			'multitask' => Field::Multitask,
			'siteId' => Field::SiteId,
			'replicate' => Field::Replicate,
			'replicateParams' => Field::ReplicateParams,
			'tParamReplicationCount' => Field::TParamReplicationCount,
			'dependsOn' => Field::DependsOn,
			'fileIds' => Field::Files,
			'tags' => Field::Tags,
			'userFields' => Field::UserFields,
			'subTemplateIds' => Field::SubTemplates,
		];

		$requestedFields = self::getRequestedFields($select);
		if ($requestedFields === [])
		{
			$requestedFields = TemplateDtoMapper::DEFAULT_LIST_FIELDS;
		}

		$mappedSelect = [];
		foreach ($requestedFields as $field)
		{
			if (!isset($map[$field]))
			{
				throw new FieldNotSupportedException($field);
			}

			$mappedSelect[] = $map[$field];
		}

		return $mappedSelect;
	}

	/**
	 * @return array<int, array{0: Field, 1: SortDirection}>
	 *
	 * @throws FieldNotSupportedException
	 */
	private static function mapOrder(?OrderStructure $order): array
	{
		$map = [
			'id' => Field::Id,
			'title' => Field::Title,
			'groupId' => Field::GroupId,
			'stageId' => Field::StageId,
			'taskId' => Field::TaskId,
			'responsibleLastName' => Field::ResponsibleLastName,
			'dependsOn' => Field::DependsOn,
			'tParamType' => Field::TParamType,
			'templateChildrenCount' => Field::TemplateChildrenCount,
			'baseTemplateId' => Field::BaseTemplateId,
		];

		$mappedSort = [];
		foreach ($order?->getItems() ?? [] as $item)
		{
			$field = $map[$item->getProperty()] ?? null;
			if ($field === null)
			{
				throw new FieldNotSupportedException($item->getProperty());
			}

			$mappedSort[] = [$field, self::mapDirection($item->getOrder())];
		}

		if ($mappedSort === [])
		{
			$mappedSort[] = [Field::Id, SortDirection::Asc];
		}

		return $mappedSort;
	}

	/**
	 * @return array<int, array{0: Field, 1: FilterOperator, 2: mixed}>
	 *
	 * @throws FieldNotSupportedException
	 */
	private static function mapFilter(?FilterStructure $filter, int $userId): array
	{
		$map = [
			'id' => Field::Id,
			'title' => Field::Title,
			'xmlId' => Field::XmlId,
			'taskId' => Field::TaskId,
			'groupId' => Field::GroupId,
			'stageId' => Field::StageId,
			'responsibleId' => Field::ResponsibleId,
			'creatorId' => Field::CreatedBy,
			'tags' => Field::Tags,
			'priority' => Field::Priority,
			'replicate' => Field::Replicate,
			'tParamType' => Field::TParamType,
			'baseTemplateId' => Field::BaseTemplateId,
		];

		$mappedFilter = [];
		foreach ($filter?->getConditions() ?? [] as [$field, $operator, $value])
		{
			$mappedField = $map[$field] ?? null;
			if ($mappedField === null)
			{
				throw new FieldNotSupportedException($field);
			}

			if ($operator === FilterOperator::Like && TemplateDtoMapper::isEnumField($field))
			{
				array_push($mappedFilter, ...self::mapEnumLikeCondition($mappedField, $field, $value));
			}
			else
			{
				$mappedFilter[] = [
					$mappedField,
					$operator,
					self::mapValue($field, $value),
				];
			}
		}

		$mappedFilter[] = [Field::AccessUserId, FilterOperator::Equal, $userId];
		$mappedFilter[] = [Field::Zombie, FilterOperator::Equal, false];

		return $mappedFilter;
	}

	/**
	 * The client sends an enum value in projection form, while the domain filters by its storage form.
	 *
	 * @throws FieldNotSupportedException
	 */
	private static function mapValue(string $field, mixed $value): mixed
	{
		if (!TemplateDtoMapper::isEnumField($field))
		{
			return $value;
		}

		if (is_array($value))
		{
			return array_map(static fn (mixed $item): mixed => self::mapEnumValue($field, $item), $value);
		}

		return self::mapEnumValue($field, $value);
	}

	/**
	 * @throws FieldNotSupportedException
	 */
	private static function mapEnumValue(string $field, mixed $value): mixed
	{
		if (!is_string($value))
		{
			return $value;
		}

		return TemplateDtoMapper::mapEnumValueToStorage($field, $value)
			?? throw new FieldNotSupportedException($field);
	}

	/**
	 * @return array<int, array{0: Field, 1: FilterOperator, 2: mixed}>
	 *
	 * @throws FieldNotSupportedException
	 */
	private static function mapEnumLikeCondition(Field $mappedField, string $field, mixed $pattern): array
	{
		if (!is_string($pattern))
		{
			return [[$mappedField, FilterOperator::Like, $pattern]];
		}

		$values = match ($field)
		{
			'priority' => array_map(static fn (Priority $priority): string => $priority->value, Priority::cases()),
			'tParamType' => array_map(static fn (Type $type): string => $type->value, Type::cases()),
			default => [],
		};
		$matchedValues = array_values(array_filter(
			$values,
			static fn (string $value): bool => self::matchesLikePattern($value, $pattern),
		));

		if ($matchedValues !== [])
		{
			return [[
				$mappedField,
				FilterOperator::In,
				array_map(static fn (string $value): mixed => self::mapEnumValue($field, $value), $matchedValues),
			]];
		}

		// The domain rejects an empty IN, so two mutually exclusive predicates express no matches.
		$impossibleValues = array_slice($values, 0, 2);

		return array_map(
			static fn (string $value): array => [
				$mappedField,
				FilterOperator::Equal,
				self::mapEnumValue($field, $value),
			],
			$impossibleValues,
		);
	}

	private static function matchesLikePattern(string $value, string $pattern): bool
	{
		$expression = '';
		$isEscaped = false;
		foreach (str_split($pattern) as $character)
		{
			if ($isEscaped)
			{
				$expression .= preg_quote($character, '~');
				$isEscaped = false;

				continue;
			}

			if ($character === '\\')
			{
				$isEscaped = true;

				continue;
			}

			$expression .= match ($character)
			{
				'%' => '.*',
				'_' => '.',
				default => preg_quote($character, '~'),
			};
		}

		if ($isEscaped)
		{
			$expression .= preg_quote('\\', '~');
		}

		return preg_match('~^' . $expression . '$~iu', $value) === 1;
	}

	private static function mapDirection(Order $order): SortDirection
	{
		return SortDirection::tryFrom(strtolower($order->value)) ?? SortDirection::Asc;
	}

	/**
	 * @return string[]
	 */
	private static function getRequestedFields(?SelectStructure $select): array
	{
		if ($select === null)
		{
			return [];
		}

		$fields = [];
		foreach ($select->getStructuredList() as $field => $value)
		{
			$name = is_string($field) ? $field : $value;
			if (is_string($name))
			{
				$fields[] = $name;
			}
		}

		return array_unique(array_merge($fields, $select->getRelationFields()));
	}
}
