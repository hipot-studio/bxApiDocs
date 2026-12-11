<?php

namespace Bitrix\Rest\V3\Realisation\Controller\Field;

use Bitrix\Main\Request;
use Bitrix\Main\UserFieldLangTable;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\CacheManager;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Exception\EntityAlreadyExistsException;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\DeleteRequest;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Request\UpdateRequest;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Realisation\Dto\Field\CustomDto;
use Bitrix\Rest\V3\Realisation\Dto\Mapping\CustomMapper;
use Bitrix\Rest\V3\Realisation\Field\ApplicationErrors;
use Bitrix\Rest\V3\Realisation\Field\ListQuery;
use CUserTypeEntity;

final class Custom extends AbstractCustom
{
	private const LABEL_FIELDS = [
		'EDIT_FORM_LABEL',
		'LIST_COLUMN_LABEL',
		'LIST_FILTER_LABEL',
		'ERROR_MESSAGE',
		'HELP_MESSAGE',
	];

	/** DTO properties by the field codes main puts in its errors about invalid input */
	private const PROPERTY_BY_ERROR_CODE = [
		'ENTITY_ID' => 'entityId',
		'FIELD_NAME' => 'name',
		'USER_TYPE_ID' => 'userTypeId',
		'XML_ID' => 'xmlId',
		'SETTINGS' => 'settings',
	];

	private CUserTypeEntity $userTypeEntity;

	public function __construct(Request $request = null)
	{
		$this->userTypeEntity = new CUserTypeEntity();
		return parent::__construct($request);
	}

	public function listAction(ListRequest $request, string $entityId): ListResponse
	{
		$selectedFields = $request->select ? $request->select->getList() : [];
		$customFields = $this->getCustomFieldsByFieldId($entityId, $this->getCurrentUser()->getId(), $this->getResponseLanguage());

		$mapper = $this->getDtoMapper();
		$rows = [];
		foreach ($customFields as $fieldId => $customField)
		{
			$rows[$fieldId] = $mapper->mapOne($customField)->toArray();
		}

		$listedFields = [];
		foreach (ListQuery::apply($rows, $request->filter, $request->order, $request->pagination) as $fieldId)
		{
			$listedFields[] = $customFields[$fieldId];
		}

		return new ListResponse($mapper->mapCollection($listedFields, $selectedFields));
	}

	public function addAction(AddRequest $request): GetResponse
	{
		/** @var CustomDto $dto */
		$dto = $request->fields->convertToDto((RequiredGroup::Add)->value);

		$customFieldsByName = $this->getCustomFieldsByFieldName($dto->entityId, $this->getCurrentUser()->getId(), $this->getResponseLanguage());
		if (isset($customFieldsByName[$dto->name]))
		{
			throw new EntityAlreadyExistsException($dto->name);
		}

		/** @var CustomMapper $mapper */
		$mapper = $this->getDtoMapper();
		$valuesForAdd = $mapper->getValuesForAdd($dto, $this->getResponseLanguage());
		ApplicationErrors::reset();
		$fieldId = $this->userTypeEntity->Add($valuesForAdd);
		if ($fieldId === false)
		{
			throw $this->createApplicationErrorException('Cannot add custom field.');
		}
		$this->unsetFieldsByEntityId($dto->entityId);
		$this->cleanResourceDtoDescription();

		return $this->getResponseWithOneField($dto->entityId, (int)$fieldId);
	}

	public function getAction(GetRequest $request, string $entityId): GetResponse
	{
		$id = $this->requireIntegerId($request->id);
		$selectedFields = $request->select ? $request->select->getList() : [];

		return $this->getResponseWithOneField($entityId, $id, $selectedFields);
	}

	public function deleteAction(DeleteRequest $request, string $entityId): BooleanResponse
	{
		$customField = $this->getCustomField($entityId, $this->requireIntegerId($request->id));
		ApplicationErrors::reset();
		if (!$this->userTypeEntity->Delete($customField['ID']))
		{
			throw $this->createApplicationErrorException('Cannot delete custom field.');
		}
		$this->cleanResourceDtoDescription();

		return new BooleanResponse(true);
	}

	public function updateAction(UpdateRequest $request): GetResponse
	{
		$id = $this->requireIntegerId($request->id);
		/** @var CustomDto $dto */
		$dto = $request->fields->convertToDto((RequiredGroup::Update)->value);

		/** @var CustomMapper $mapper */
		$mapper = $this->getDtoMapper();
		$valuesForUpdate = $mapper->getValuesForUpdate($dto, $this->getResponseLanguage());
		if (empty($valuesForUpdate))
		{
			return $this->getResponseWithOneField($dto->entityId, $id);
		}
		$customField = $this->getCustomField($dto->entityId, $id);
		$fieldId = (int)$customField['ID'];
		$valuesForUpdate = $this->addStoredLabels($fieldId, $valuesForUpdate);
		ApplicationErrors::reset();
		if (!$this->userTypeEntity->Update($fieldId, $valuesForUpdate))
		{
			throw $this->createApplicationErrorException('Cannot update custom field.');
		}
		$this->unsetFieldsByEntityId($dto->entityId);
		$this->cleanResourceDtoDescription();

		return $this->getResponseWithOneField($dto->entityId, $fieldId);
	}

	/**
	 * main replaces the labels of every language with the labels it is given, so the labels and languages
	 * the request leaves out are taken from the stored ones and all five labels are passed on.
	 */
	private function addStoredLabels(int $fieldId, array $values): array
	{
		$givenLabels = array_filter(
			array_intersect_key($values, array_flip(self::LABEL_FIELDS)),
			static fn(mixed $labels): bool => is_array($labels),
		);
		if (empty($givenLabels))
		{
			return $values;
		}

		$storedLabels = array_fill_keys(self::LABEL_FIELDS, []);
		$rows = UserFieldLangTable::getList([
			'select' => array_merge(['LANGUAGE_ID'], self::LABEL_FIELDS),
			'filter' => ['=USER_FIELD_ID' => $fieldId],
		]);
		while ($row = $rows->fetch())
		{
			foreach (self::LABEL_FIELDS as $labelField)
			{
				$storedLabels[$labelField][$row['LANGUAGE_ID']] = $row[$labelField];
			}
		}

		foreach (self::LABEL_FIELDS as $labelField)
		{
			$values[$labelField] = array_replace($storedLabels[$labelField], $givenLabels[$labelField] ?? []);
		}

		return $values;
	}

	/**
	 * The cached description of the resource DTO lists its custom fields, so a changed field has to be
	 * described anew by the next field.list or field.get of the resource.
	 */
	private function cleanResourceDtoDescription(): void
	{
		$resourceDtoFqcn = $this->getMethodDescription()?->resourceDtoFqcn;
		if (!empty($resourceDtoFqcn))
		{
			CacheManager::delete(Dto::CONFIGS_CACHE_KEY . $resourceDtoFqcn);
		}
	}

	private function createApplicationErrorException(string $failure): RestException
	{
		return ApplicationErrors::toException(self::PROPERTY_BY_ERROR_CODE, null, $failure);
	}

	private function getResponseWithOneField(string $entityId, int $id, array $selectedFields = []): GetResponse
	{
		$customField = $this->getCustomField($entityId, $id);
		$dto = $this->getDtoMapper()->mapOne($customField, $selectedFields);

		return new GetResponse($dto);
	}

	private function getCustomField(string $entityId, int $id): array
	{
		$customFields = $this->getCustomFieldsByFieldId($entityId, $this->getCurrentUser()->getId(), $this->getResponseLanguage());
		if (!isset($customFields[$id]))
		{
			throw new EntityNotFoundException($id);
		}

		return $customFields[$id];
	}
}