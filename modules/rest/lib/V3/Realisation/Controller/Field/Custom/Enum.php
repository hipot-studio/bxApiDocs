<?php

namespace Bitrix\Rest\V3\Realisation\Controller\Field\Custom;

use Bitrix\Main\Request;
use Bitrix\Main\Security\Random;
use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\Internal\InternalException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\UpdateRequest;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Realisation\Controller\Field\AbstractCustom;
use Bitrix\Rest\V3\Realisation\Dto\Field\Custom\EnumDto;
use Bitrix\Rest\V3\Realisation\Dto\Mapping\EnumMapper;
use Bitrix\Rest\V3\Realisation\Exception\FieldNotFoundException;
use Bitrix\Rest\V3\Realisation\Field\ApplicationErrors;
use Bitrix\Rest\V3\Realisation\Field\ListQuery;
use Bitrix\Rest\V3\Realisation\Request\Field\Custom\Enum\DeleteRequest;
use Bitrix\Rest\V3\Realisation\Request\Field\Custom\Enum\GetRequest;
use Bitrix\Rest\V3\Realisation\Request\Field\Custom\Enum\ListRequest;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use CUserFieldEnum;

final class Enum extends AbstractCustom
{
	private const USER_TYPE_ID = 'enumeration';
	private const NEW_VALUE_KEY = 'n0';
	/** main gives its messages about a repeated xml id without an id, so they are addressed to xmlId by the call */
	private const FIELD_BY_CODE = ['XML_ID' => 'xmlId'];

	private CUserFieldEnum $userFieldEnum;
	private EnumMapper $mapper;

	public function __construct(Request $request = null)
	{
		$this->userFieldEnum = new CUserFieldEnum();
		$this->mapper = new EnumMapper();

		parent::__construct($request);
	}

	public function listAction(ListRequest $request): ListResponse
	{
		if (!$request->filter)
		{
			throw new RequiredFieldInRequestException('filter');
		}
		if (!$this->containsOnlyFieldIdEquality($request->filter))
		{
			throw new InvalidFilterException($request->filter->getList());
		}

		$conditions = $request->filter->getSimpleFilterConditions();
		if (!isset($conditions['fieldId']))
		{
			throw new RequiredFieldInRequestException('filter');
		}

		$fieldId = $conditions['fieldId'];
		$enumValues = $this->getEnumFields($request->entityId, $fieldId);
		if (empty($enumValues))
		{
			return new ListResponse(new DtoCollection(EnumDto::class));
		}

		$rows = array_map(fn(array $enumValue): array => $this->mapper->mapOne($enumValue)->toArray(), $enumValues);
		$keys = ListQuery::apply($rows, null, $request->order, $request->pagination);
		$pageValues = array_map(static fn(int $key): array => $enumValues[$key], $keys);

		$selectedFields = $request->select ? $request->select->getList() : [];

		$result = $this->mapper->mapCollection($pageValues, $selectedFields);

		return new ListResponse($result);
	}

	/**
	 * The values are taken by the field id alone, so a filter holding anything else is refused instead of
	 * being partly ignored. A group around the single condition changes nothing and is looked into.
	 */
	private function containsOnlyFieldIdEquality(FilterStructure $filter): bool
	{
		if ($filter->isNegative() || $filter->logic() !== Logic::And)
		{
			return false;
		}

		$conditions = $filter->getConditions();
		if (count($conditions) !== 1)
		{
			return false;
		}

		$condition = $conditions[0];
		if ($condition instanceof FilterStructure)
		{
			return $this->containsOnlyFieldIdEquality($condition);
		}

		return $condition instanceof Condition
			&& $condition->getLeftOperand() === 'fieldId'
			&& $condition->getOperator() === Operator::Equal;
	}

	public function getAction(GetRequest $request): GetResponse
	{
		$enumValues = $this->getEnumValuesByFilterData(['ID' => $request->id]);
		if (empty($enumValues))
		{
			throw new EntityNotFoundException($request->id);
		}
		$enumData = $enumValues[0];
		$this->assertEnumValueBelongsToEntity($enumData, $request->entityId);
		$selectedFields = $request->select ? $request->select->getList() : [];
		$enumDto = $this->mapper->mapOne($enumData, $selectedFields);

		return new GetResponse($enumDto);
	}

	public function addAction(AddRequest $request): GetResponse
	{
		/** @var EnumDto $dto */
		$dto = $request->fields->convertToDto((RequiredGroup::Add)->value);

		$customFields = $this->getCustomFieldsByFieldId($dto->entityId, $this->getCurrentUser()->getId(), $this->getResponseLanguage());
		if (!isset($customFields[$dto->fieldId]))
		{
			throw new FieldNotFoundException($dto->fieldId);
		}
		$customField = $customFields[$dto->fieldId];
		$userFieldId = (int)$customField['ID'];

		$valueForAdd = $this->mapper->getValuesForAdd($dto);
		// main would generate the xml id on its own, but the created value is found by it
		if (empty($valueForAdd['XML_ID']))
		{
			$valueForAdd['XML_ID'] = md5(Random::getString(8) . $dto->value);
		}

		$valuesForAdd = [
			self::NEW_VALUE_KEY => $valueForAdd,
		];
		if ($this->isExclusiveDefault($valueForAdd, $dto->entityId, $userFieldId))
		{
			$valuesForAdd += $this->getValuesLosingDefault($userFieldId);
		}

		ApplicationErrors::reset();
		$result = $this->userFieldEnum->SetEnumValues($userFieldId, $valuesForAdd);
		if (!$result)
		{
			throw ApplicationErrors::toException(self::FIELD_BY_CODE, 'xmlId', 'Cannot add enum value.');
		}

		$filter = ['USER_FIELD_ID' => $userFieldId, 'XML_ID' => $valueForAdd['XML_ID']];
		$addedValue = $this->userFieldEnum->GetList([], $filter, false)->Fetch();
		if (!$addedValue)
		{
			throw new InternalException(new SystemException('Cannot find the added enum value.'));
		}

		return new GetResponse($this->mapper->mapOne($addedValue));
	}

	public function deleteAction(DeleteRequest $request): BooleanResponse
	{
		$id = $this->requireIntegerId($request->id);
		$enumData = $this->getEnumValuesByFilterData(['ID' => $id]);
		if (empty($enumData))
		{
			throw new EntityNotFoundException($id);
		}
		$enumValue = $enumData[0];
		$this->assertEnumValueBelongsToEntity($enumValue, $request->entityId);

		$valuesForDelete = [
			$id => ['DEL' => 'Y']
		];
		ApplicationErrors::reset();
		$result = $this->userFieldEnum->SetEnumValues($enumValue['USER_FIELD_ID'], $valuesForDelete);
		if (!$result)
		{
			throw ApplicationErrors::toException(self::FIELD_BY_CODE, null, 'Cannot delete enum value.');
		}

		return new BooleanResponse(true);
	}


	public function updateAction(UpdateRequest $request): GetResponse
	{
		$id = $this->requireIntegerId($request->id);
		/** @var EnumDto $dto */
		$dto = $request->fields->convertToDto((RequiredGroup::Update)->value);
		$updateData = $this->mapper->getValuesForAdd($dto);
		$enumValues = $this->getEnumValuesByFilterData(['ID' => $id]);
		if (empty($enumValues))
		{
			throw new EntityNotFoundException($id);
		}
		$enumData = $enumValues[0];
		$this->assertEnumValueBelongsToEntity($enumData, $dto->entityId);
		if (empty($updateData))
		{
			return new GetResponse($this->mapper->mapOne($enumData));
		}
		$userFieldId = (int)$enumData['USER_FIELD_ID'];
		$enumValues = array_merge($enumValues[0], $updateData);
		$valuesForUpdate = [
			$id => $enumValues,
		];
		unset($valuesForUpdate[$id]['ID']);
		unset($valuesForUpdate[$id]['USER_FIELD_ID']);

		if ($this->isExclusiveDefault($updateData, $dto->entityId, $userFieldId))
		{
			$valuesForUpdate += $this->getValuesLosingDefault($userFieldId, $id);
		}

		ApplicationErrors::reset();
		$result = $this->userFieldEnum->SetEnumValues($userFieldId, $valuesForUpdate);
		if (!$result)
		{
			throw ApplicationErrors::toException(self::FIELD_BY_CODE, 'xmlId', 'Cannot update enum value.');
		}

		return new GetResponse($this->mapper->mapOne($enumValues));
	}

	/**
	 * A field with a single value keeps one default value, while main marks as default every value it is told to.
	 */
	private function isExclusiveDefault(array $value, string $entityId, int $userFieldId): bool
	{
		if (($value['DEF'] ?? null) !== 'Y')
		{
			return false;
		}

		$customFields = $this->getCustomFieldsByFieldId(
			$entityId,
			$this->getCurrentUser()->getId(),
			$this->getResponseLanguage(),
		);

		return ($customFields[$userFieldId]['MULTIPLE'] ?? 'N') !== 'Y';
	}

	/**
	 * Rows that take the default mark off the other values of the field in the same call to main. The rows are
	 * whole: main deletes an existing value given without a text and replaces an empty xml id with a new one.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getValuesLosingDefault(int $userFieldId, ?int $keptValueId = null): array
	{
		$values = [];
		$defaultValues = $this->userFieldEnum->GetList([], ['USER_FIELD_ID' => $userFieldId, 'DEF' => 'Y'], false);
		while ($defaultValue = $defaultValues->Fetch())
		{
			$valueId = (int)$defaultValue['ID'];
			if ($valueId === $keptValueId)
			{
				continue;
			}

			$values[$valueId] = [
				'VALUE' => $defaultValue['VALUE'],
				'DEF' => 'N',
				'SORT' => $defaultValue['SORT'],
				'XML_ID' => $defaultValue['XML_ID'],
			];
		}

		return $values;
	}

	/**
	 * A list value is addressed by its own id, whose numbering is independent of the user fields,
	 * so the field that owns it has to be checked against the entity of the route: otherwise the
	 * route picks the access check and the caller picks the object of the operation.
	 *
	 * A value of another entity is refused exactly as a value that does not exist, the way the sibling
	 * field methods answer an id of another entity: the answer must tell nothing about the values and
	 * the owning fields that live outside the entity of the route.
	 */
	private function assertEnumValueBelongsToEntity(array $enumValue, string $entityId): void
	{
		$owningFieldIsVisible = $this->isCustomFieldVisibleInEntity(
			$entityId,
			(int)$enumValue['USER_FIELD_ID'],
			$this->getCurrentUser()->getId(),
			$this->getResponseLanguage(),
		);
		if (!$owningFieldIsVisible)
		{
			throw new EntityNotFoundException((int)$enumValue['ID']);
		}
	}

	private function getEnumFields(string $entityId, string $fieldId, ?int $enumId = null): array
	{
		$customFields = $this->getCustomFieldsByFieldId($entityId, $this->getCurrentUser()->getId(), $this->getResponseLanguage());
		if (!isset($customFields[$fieldId]))
		{
			throw new FieldNotFoundException($fieldId);
		}

		$customField = $customFields[$fieldId];
		if ($customField['USER_TYPE_ID'] !== self::USER_TYPE_ID)
		{
			throw new FieldNotFoundException($fieldId);
		}

		$filterData = ['USER_FIELD_ID' => $customField['ID']];
		if ($enumId !== null)
		{
			$filterData['ID'] = $enumId;
		}

		return $this->getEnumValuesByFilterData($filterData);
	}

	private function getEnumValuesByFilterData(array $filterData): array
	{
		$enumList = $this->userFieldEnum->GetList([], $filterData);
		$enumValues = [];

		while ($enum = $enumList->Fetch())
		{
			$enumValues[] = $enum;
		}

		return $enumValues;
	}
}
