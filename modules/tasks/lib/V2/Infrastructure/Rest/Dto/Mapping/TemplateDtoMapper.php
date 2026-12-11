<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\GroupDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TagDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TaskDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\PermissionDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\ReplicateParamsDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TemplateDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\UserDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\UserFieldDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\FieldNotSupportedException;
use Bitrix\Tasks\V2\Internal\Access\Template\PermissionType;
use Bitrix\Tasks\V2\Internal\Entity\Priority;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Entity\UF\UserField;
use Bitrix\Tasks\V2\Internal\Entity\User;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Entity\UserFieldCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\PriorityMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\TypeMapper;

class TemplateDtoMapper
{
	private const SUPPORTED_TAG_FIELDS = [
		'id',
		'name',
		'ownerId',
	];

	private const SUPPORTED_TASK_FIELDS = [
		'id',
		'title',
	];

	private const EXPANDED_TAG_FIELDS = [
		'id',
		'name',
		'ownerId',
		'groupId',
		'taskId',
	];

	public const DEFAULT_LIST_FIELDS = [
		'id',
	];

	public const DEFAULT_DIRECT_FIELDS = [
		'id',
		'title',
		'description',
		'descriptionInBbcode',
		'creatorId',
		'responsibleId',
		'responsibleCollection',
		'responsibleLastName',
		'accomplices',
		'auditors',
		'groupId',
		'taskId',
		'parentId',
		'baseTemplateId',
		'templateChildrenCount',
		'stageId',
		'xmlId',
		'status',
		'addInReport',
		'priority',
		'tParamType',
		'deadlineAfterTs',
		'startDatePlanTs',
		'endDatePlanTs',
		'allowsChangeDeadline',
		'allowsTimeTracking',
		'matchesWorkTime',
		'needsControl',
		'requireResult',
		'checklistAutonumbering',
		'estimatedTime',
		'multitask',
		'siteId',
		'replicate',
		'tParamReplicationCount',
		'dependsOn',
		'fileIds',
		'crmItemIds',
		'checklist',
		'subTemplateIds',
	];

	private const READ_ONLY_FIELDS = [
		'parent',
		'responsibleLastName',
		'templateChildrenCount',
		'status',
		'xmlId',
		'stageId',
		'addInReport',
		'descriptionInBbcode',
		'checklist',
		'subTemplateIds',
	];

	private const ENTITY_FIELD_MAP = [
		'deadlineAfterTs' => 'deadlineAfter',
		'startDatePlanTs' => 'startDatePlanAfter',
		'endDatePlanTs' => 'endDatePlanAfter',
		'tParamType' => 'type',
		'tParamReplicationCount' => 'replicateCount',
	];

	/**
	 * Projection fields whose values are entity enum cases rather than stored column values.
	 */
	private const ENUM_FIELDS = [
		'priority',
		'tParamType',
	];

	/**
	 * @throws SystemException
	 */
	public function mapByTemplateAndRequest(?Template $template, ?Request $request = null): ?TemplateDto
	{
		return $this->mapTemplate($template, $request, self::DEFAULT_DIRECT_FIELDS);
	}

	/**
	 * @param string[] $defaultFields Fields returned when the request select is empty.
	 *
	 * @throws SystemException
	 */
	public function mapTemplateList(
		Template\TemplateCollection $templateList,
		?Request $request = null,
		array $defaultFields = self::DEFAULT_DIRECT_FIELDS,
	): DtoCollection
	{
		$result = new DtoCollection(TemplateDto::class);

		foreach ($templateList as $template)
		{
			$dto = $this->mapTemplate($template, $request, $defaultFields);
			if ($dto !== null)
			{
				$result->add($dto);
			}
		}

		return $result;
	}

	/**
	 * @param string[] $defaultFields
	 *
	 * @throws SystemException
	 */
	private function mapTemplate(?Template $template, ?Request $request, array $defaultFields): ?TemplateDto
	{
		if (!$template)
		{
			return null;
		}
		self::checkNestedSelectIsSupported($request?->select);

		$dto = new TemplateDto();
		$selected = $this->getSelectedFields($request, $defaultFields);

		$this->fillScalarFields($dto, $template, $selected);
		$this->fillMemberFields($dto, $template, $selected);
		$this->fillNestedObjects($dto, $template, $selected, $request);
		$this->fillRelatedObjects($dto, $template, $request);

		return $dto;
	}

	public function getTemplateByDto(TemplateDto $dto): Template
	{
		$data = $dto->toArray(true);

		foreach (self::READ_ONLY_FIELDS as $field)
		{
			unset($data[$field]);
		}

		return Template::mapFromArray($this->mapWritableFields($this->renameFields($data)));
	}

	public static function isEnumField(string $field): bool
	{
		return in_array($field, self::ENUM_FIELDS, true);
	}

	/**
	 * @throws FieldNotSupportedException
	 */
	public static function checkNestedSelectIsSupported(?SelectStructure $select): void
	{
		$tagFields = self::getNestedFields($select, 'tags');
		if ($tagFields !== null)
		{
			$unsupported = array_values(array_diff($tagFields, self::SUPPORTED_TAG_FIELDS));
			// A bare "tags" select is expanded to every scalar field of the shared TagDto.
			if ($unsupported !== [] && !self::hasSameFields($tagFields, self::EXPANDED_TAG_FIELDS))
			{
				throw new FieldNotSupportedException('tags.' . $unsupported[0]);
			}
		}

		$taskFields = self::getNestedFields($select, 'task');
		if ($taskFields === null)
		{
			return;
		}

		$unsupported = array_values(array_diff($taskFields, self::SUPPORTED_TASK_FIELDS));
		if ($unsupported !== [])
		{
			throw new FieldNotSupportedException('task.' . $unsupported[0]);
		}
	}

	/**
	 * Maps a projected enum value to storage through the entity enum case and the domain column mapper.
	 *
	 * @return string|null Null when the enum contains no matching value.
	 */
	public static function mapEnumValueToStorage(string $field, string $value): ?string
	{
		$stored = match ($field)
		{
			'priority' => self::mapPriorityToStorage($value),
			'tParamType' => self::mapTypeToStorage($value),
			default => null,
		};

		return $stored === null ? null : (string)$stored;
	}

	private static function mapPriorityToStorage(string $value): ?int
	{
		$priority = Priority::tryFrom($value);

		return $priority === null ? null : (new PriorityMapper())->mapFromEnum($priority);
	}

	private static function mapTypeToStorage(string $value): ?int
	{
		$type = Template\Type::tryFrom($value);

		return $type === null ? null : (new TypeMapper())->mapFromEnum($type);
	}

	private function fillScalarFields(TemplateDto $dto, Template $template, array $selected): void
	{
		$this->fillField($dto, $selected, 'id', $template->id);
		$this->fillField($dto, $selected, 'title', $template->title);
		$this->fillField($dto, $selected, 'description', $template->description);
		$this->fillField($dto, $selected, 'descriptionInBbcode', $template->descriptionInBbcode);
		$this->fillField($dto, $selected, 'creatorId', $template->creator?->id);
		$this->fillField($dto, $selected, 'groupId', $template->group?->id ?? $template->groupId);
		$this->fillField($dto, $selected, 'taskId', $template->task?->id ?? $template->taskId);
		$this->fillField($dto, $selected, 'parentId', $template->parent?->id ?? $template->parentId);
		$this->fillField($dto, $selected, 'baseTemplateId', $template->base?->id ?? $template->baseTemplateId);
		$this->fillField($dto, $selected, 'templateChildrenCount', $template->templateChildrenCount);
		$this->fillField($dto, $selected, 'stageId', $template->stageId);
		$this->fillField($dto, $selected, 'xmlId', $template->xmlId);
		$this->fillField($dto, $selected, 'status', $template->status);
		$this->fillField($dto, $selected, 'addInReport', $template->addInReport);
		$this->fillField($dto, $selected, 'priority', $template->priority?->value);
		$this->fillField($dto, $selected, 'tParamType', $template->type?->value);
		$this->fillField($dto, $selected, 'deadlineAfterTs', $template->deadlineAfter);
		$this->fillField($dto, $selected, 'startDatePlanTs', $template->startDatePlanAfter);
		$this->fillField($dto, $selected, 'endDatePlanTs', $template->endDatePlanAfter);
		$this->fillField($dto, $selected, 'allowsChangeDeadline', $template->allowsChangeDeadline);
		$this->fillField($dto, $selected, 'allowsTimeTracking', $template->allowsTimeTracking);
		$this->fillField($dto, $selected, 'matchesWorkTime', $template->matchesWorkTime);
		$this->fillField($dto, $selected, 'needsControl', $template->needsControl);
		$this->fillField($dto, $selected, 'requireResult', $template->requireResult);
		$this->fillField($dto, $selected, 'checklistAutonumbering', $template->checklistAutonumbering);
		$this->fillField($dto, $selected, 'estimatedTime', $template->estimatedTime);
		$this->fillField($dto, $selected, 'multitask', $template->multitask);
		$this->fillField($dto, $selected, 'siteId', $template->siteId);
		$this->fillField($dto, $selected, 'replicate', $template->replicate);
		$this->fillField(
			$dto,
			$selected,
			'tParamReplicationCount',
			$template->replicateCount ?? $template->replicationCount,
		);
		$this->fillField($dto, $selected, 'dependsOn', $template->dependsOn);
		$this->fillField($dto, $selected, 'fileIds', $template->fileIds);
		$this->fillField($dto, $selected, 'crmItemIds', $template->crmItemIds);
		$this->fillField($dto, $selected, 'checklist', $template->checklist);
		$this->fillField($dto, $selected, 'subTemplateIds', $this->getSubTemplateIds($template));
	}

	private function fillMemberFields(TemplateDto $dto, Template $template, array $selected): void
	{
		$responsible = $template->responsibleCollection?->getFirstEntity();

		$this->fillField($dto, $selected, 'responsibleId', $responsible instanceof User ? $responsible->id : null);
		$this->fillField(
			$dto,
			$selected,
			'responsibleLastName',
			$responsible instanceof User ? $responsible->lastName : $template->responsibleLastName,
		);
		$this->fillField($dto, $selected, 'responsibleCollection', $this->mapMemberIds($template->responsibleCollection));
		$this->fillField($dto, $selected, 'accomplices', $this->mapMemberIds($template->accomplices));
		$this->fillField($dto, $selected, 'auditors', $this->mapMemberIds($template->auditors));
	}

	/**
	 * @throws SystemException
	 */
	private function fillNestedObjects(
		TemplateDto $dto,
		Template $template,
		array $selected,
		?Request $request,
	): void
	{
		if ($template->tags !== null && $this->isSelected('tags', $selected))
		{
			$dto->tags = $this->mapTagCollection(
				$template->tags,
				$this->getNestedSelectedFields($request, 'tags'),
			);
		}

		if ($template->permissions !== null && $this->isSelected('permissions', $selected))
		{
			$dto->permissions = $this->mapPermissionCollection(
				$template->permissions,
				$this->getNestedSelectedFields($request, 'permissions'),
			);
		}

		if ($template->replicateParams !== null && $this->isSelected('replicateParams', $selected))
		{
			$dto->replicateParams = $this->mapReplicateParams(
				$template->replicateParams,
				$this->getNestedSelectedFields($request, 'replicateParams'),
			);
		}
	}

	/**
	 * @throws SystemException
	 */
	private function fillRelatedObjects(TemplateDto $dto, Template $template, ?Request $request): void
	{
		if ($request?->getRelation('creator') !== null && $template->creator !== null)
		{
			$dto->creator = UserDto::fromEntity($template->creator, $request->getRelation('creator')?->getRequest());
		}

		if ($request?->getRelation('group') !== null && $template->group !== null)
		{
			$dto->group = GroupDto::fromEntity($template->group, $request->getRelation('group')?->getRequest());
		}

		if ($request?->getRelation('task') !== null && $template->task?->title !== null)
		{
			$dto->task = TaskDto::fromEntity($template->task, $request->getRelation('task')?->getRequest());
		}

		if ($request?->getRelation('userFields') !== null)
		{
			$dto->userFields = $this->mapUserFieldCollection(
				$template->userFields,
				$request->getRelation('userFields')?->getRequest(),
			);
		}
	}

	/**
	 * @throws SystemException
	 */
	private function mapTagCollection(Template\TagCollection $tags, ?array $selected): DtoCollection
	{
		$collection = new DtoCollection(TagDto::class);

		/** @var Template\Tag $tag */
		foreach ($tags->getIterator() as $tag)
		{
			$tagDto = new TagDto();
			$this->fillNestedField($tagDto, $selected, 'id', $tag->id);
			$this->fillNestedField($tagDto, $selected, 'name', $tag->name);
			$this->fillNestedField($tagDto, $selected, 'ownerId', $tag->owner?->id);

			$collection->add($tagDto);
		}

		return $collection;
	}

	/**
	 * @throws SystemException
	 */
	private function mapPermissionCollection(Template\PermissionCollection $permissions, ?array $selected): DtoCollection
	{
		$collection = new DtoCollection(PermissionDto::class);

		/** @var Template\Permission $permission */
		foreach ($permissions->getIterator() as $permission)
		{
			$permissionDto = new PermissionDto();
			$this->fillNestedField($permissionDto, $selected, 'id', $permission->id);
			$this->fillNestedField($permissionDto, $selected, 'accessCode', $permission->accessCode);
			$this->fillNestedField(
				$permissionDto,
				$selected,
				'permission',
				$permission->permissionType?->value,
			);

			$collection->add($permissionDto);
		}

		return $collection;
	}

	/**
	 * @throws SystemException
	 */
	private function mapUserFieldCollection(?UserFieldCollection $userFields, ?Request $request): DtoCollection
	{
		$collection = new DtoCollection(UserFieldDto::class);
		if ($userFields === null)
		{
			return $collection;
		}

		foreach ($userFields->getIterator() as $userField)
		{
			if (in_array($userField->key, UserField::TASK_SYSTEM_USER_FIELDS, true))
			{
				continue;
			}

			$userFieldDto = UserFieldDto::fromEntity($userField, $request);
			if ($userFieldDto !== null)
			{
				$collection->add($userFieldDto);
			}
		}

		return $collection;
	}

	private function mapReplicateParams(Template\ReplicateParams $params, ?array $selected): ReplicateParamsDto
	{
		$dto = new ReplicateParamsDto();

		$this->fillNestedField($dto, $selected, 'period', $params->period?->value);
		$this->fillNestedField($dto, $selected, 'everyDay', $this->mapToString($params->everyDay));
		$this->fillNestedField($dto, $selected, 'workdayOnly', $params->workdayOnly);
		$this->fillNestedField(
			$dto,
			$selected,
			'dailyMonthInterval',
			$this->mapToString($params->dailyMonthInterval),
		);
		$this->fillNestedField($dto, $selected, 'everyWeek', $this->mapToString($params->everyWeek));
		$this->fillNestedField($dto, $selected, 'monthlyType', $this->mapToString($params->monthlyType?->value));
		$this->fillNestedField($dto, $selected, 'monthlyDayNum', $this->mapToString($params->monthlyDayNum));
		$this->fillNestedField(
			$dto,
			$selected,
			'monthlyMonthNum1',
			$this->mapToString($params->monthlyMonthNum1),
		);
		$this->fillNestedField(
			$dto,
			$selected,
			'monthlyWeekDayNum',
			$this->mapToString($params->monthlyWeekDayNum),
		);
		$this->fillNestedField(
			$dto,
			$selected,
			'monthlyWeekDay',
			$this->mapToString($params->monthlyWeekDay),
		);
		$this->fillNestedField(
			$dto,
			$selected,
			'monthlyMonthNum2',
			$this->mapToString($params->monthlyMonthNum2),
		);
		$this->fillNestedField($dto, $selected, 'yearlyType', $this->mapToString($params->yearlyType?->value));
		$this->fillNestedField($dto, $selected, 'yearlyDayNum', $this->mapToString($params->yearlyDayNum));
		$this->fillNestedField($dto, $selected, 'yearlyMonth1', $this->mapToString($params->yearlyMonth1));
		$this->fillNestedField(
			$dto,
			$selected,
			'yearlyWeekDayNum',
			$this->mapToString($params->yearlyWeekDayNum),
		);
		$this->fillNestedField(
			$dto,
			$selected,
			'yearlyWeekDay',
			$this->mapToString($params->yearlyWeekDay),
		);
		$this->fillNestedField($dto, $selected, 'yearlyMonth2', $this->mapToString($params->yearlyMonth2));
		$this->fillNestedField($dto, $selected, 'time', $params->time);
		$this->fillNestedField($dto, $selected, 'timezoneOffset', $params->timezoneOffset);
		$this->fillNestedField($dto, $selected, 'startDate', $params->startDate);
		$this->fillNestedField($dto, $selected, 'repeatTill', $params->repeatTill?->value);
		$this->fillNestedField($dto, $selected, 'endDate', $params->endDate);
		$this->fillNestedField($dto, $selected, 'times', $this->mapToString($params->times));
		$this->fillNestedField($dto, $selected, 'weekDays', $params->weekDays);
		$this->fillNestedField($dto, $selected, 'deadlineOffset', $params->deadlineOffset);
		$this->fillNestedField($dto, $selected, 'nextExecutionTime', $params->nextExecutionTime);

		return $dto;
	}

	private function mapMemberIds(?UserCollection $members): ?array
	{
		if ($members === null)
		{
			return null;
		}

		$result = [];
		foreach ($members->getEntities() as $member)
		{
			if ($member instanceof User && $member->id !== null)
			{
				$result[] = ['id' => $member->id];
			}
		}

		return $result;
	}

	private function getSubTemplateIds(Template $template): ?array
	{
		$ids = $template->subTemplateIds ?? $this->collectSubTemplateIds($template);
		if ($ids === null)
		{
			return null;
		}

		// The subtree contains the template itself, which must not be exposed as its own child.
		$selfId = $template->id;

		return array_values(
			array_filter($ids, static fn (mixed $id): bool => $selfId === null || (int)$id !== $selfId),
		);
	}

	private function collectSubTemplateIds(Template $template): ?array
	{
		if ($template->subTemplates === null)
		{
			return null;
		}

		$result = [];
		/** @var Template\SubTemplate $subTemplate */
		foreach ($template->subTemplates->getIterator() as $subTemplate)
		{
			if ($subTemplate->templateId !== null)
			{
				$result[] = $subTemplate->templateId;
			}
		}

		return $result;
	}

	private function renameFields(array $data): array
	{
		$result = [];
		foreach ($data as $field => $value)
		{
			$result[self::ENTITY_FIELD_MAP[$field] ?? $field] = $value;
		}

		return $result;
	}

	private function mapWritableFields(array $data): array
	{
		$this->mapRelationId($data, 'creatorId', 'creator');
		$this->mapRelationId($data, 'groupId', 'group');
		$this->mapRelationId($data, 'taskId', 'task');
		$this->mapRelationId($data, 'parentId', 'parent');
		$this->mapRelationId($data, 'baseTemplateId', 'base');

		if (!empty($data['responsibleCollection']))
		{
			$data['responsibleCollection'] = $this->mapMemberList($data['responsibleCollection']);
		}
		elseif (!empty($data['responsibleId']))
		{
			$data['responsibleCollection'] = [['id' => $data['responsibleId']]];
		}

		foreach (['accomplices', 'auditors'] as $field)
		{
			if (array_key_exists($field, $data))
			{
				$data[$field] = $this->mapMemberList($data[$field]);
			}
		}

		if (array_key_exists('tags', $data))
		{
			$data['tags'] = $this->mapTagList($data['tags']);
		}

		if (array_key_exists('permissions', $data))
		{
			$data['permissions'] = $this->mapPermissionList($data['permissions']);
		}

		if (array_key_exists('userFields', $data))
		{
			$data['userFields'] = $this->mapUserFieldList($data['userFields']);
		}

		foreach (['monthlyType' => Template\MonthlyType::class, 'yearlyType' => Template\YearlyType::class] as $field => $enum)
		{
			$value = $data['replicateParams'][$field] ?? null;
			if ($value === null)
			{
				continue;
			}

			$code = (int)$value;
			if ((string)$code !== $value || $enum::tryFrom($code) === null)
			{
				throw new InvalidRequestFieldTypeException("replicateParams.{$field}", $enum);
			}

			$data['replicateParams'][$field] = $code;
		}

		return $data;
	}

	private function mapRelationId(array &$data, string $idField, string $relationField): void
	{
		if (!array_key_exists($idField, $data))
		{
			return;
		}

		$data[$relationField] = ['id' => (int)($data[$idField] ?? 0)];
	}

	private function mapMemberList(mixed $members): array
	{
		$result = [];
		foreach ($this->iterate($members) as $member)
		{
			$id = match (true)
			{
				$member instanceof Dto => $member->toArray(true)['id'] ?? null,
				is_array($member) => $member['id'] ?? null,
				is_scalar($member) => $member,
				default => null,
			};

			if ($id !== null)
			{
				$result[] = ['id' => $id];
			}
		}

		return $result;
	}

	private function mapTagList(mixed $tags): array
	{
		$result = [];
		foreach ($this->getElementList($tags) as $tag)
		{
			$result[] = ['name' => $tag['name'] ?? null];
		}

		return $result;
	}

	/**
	 * @throws InvalidRequestFieldTypeException
	 * @throws RequiredFieldInRequestException
	 */
	private function mapPermissionList(mixed $permissions): array
	{
		$result = [];
		foreach ($this->getElementList($permissions) as $index => $permission)
		{
			$accessCode = $permission['accessCode'] ?? null;
			if ($accessCode === null || $accessCode === '')
			{
				throw new RequiredFieldInRequestException("permissions.{$index}.accessCode");
			}

			if (!is_string($accessCode))
			{
				throw new InvalidRequestFieldTypeException("permissions.{$index}.accessCode", 'string');
			}

			$permissionType = $permission['permission'] ?? null;
			if (!is_string($permissionType) || PermissionType::tryFrom($permissionType) === null)
			{
				throw new InvalidRequestFieldTypeException("permissions.{$index}.permission", PermissionType::class);
			}

			$result[] = [
				'accessCode' => $accessCode,
				'permissionType' => $permissionType,
			];
		}

		return $result;
	}

	private function mapUserFieldList(mixed $userFields): array
	{
		$result = [];
		foreach ($this->getElementList($userFields) as $userField)
		{
			$key = $userField['key'] ?? null;
			if ($key === null || in_array($key, UserField::TASK_SYSTEM_USER_FIELDS, true))
			{
				continue;
			}

			$result[] = [
				'key' => $key,
				'value' => $userField['value'] ?? null,
			];
		}

		return $result;
	}

	private function getElementList(mixed $collection): array
	{
		$result = [];
		foreach ($this->iterate($collection) as $element)
		{
			if ($element instanceof Dto)
			{
				$result[] = $element->toArray(true);
			}
			elseif (is_array($element))
			{
				$result[] = $element;
			}
		}

		return $result;
	}

	private function iterate(mixed $collection): iterable
	{
		return is_iterable($collection) ? $collection : [];
	}

	/**
	 * @param string[] $defaultFields
	 *
	 * @return string[]
	 */
	private function getSelectedFields(?Request $request, array $defaultFields): array
	{
		if ($request === null)
		{
			return [];
		}

		$select = $request?->select;
		if (!$select instanceof SelectStructure)
		{
			return $defaultFields;
		}

		$structuredList = $select->getStructuredList();
		if ($structuredList === [])
		{
			return $defaultFields;
		}

		$fields = [];
		foreach ($structuredList as $field => $value)
		{
			$name = is_string($field) ? $field : $value;
			if (is_string($name))
			{
				$fields[] = $name;
			}
		}

		return $fields;
	}

	/**
	 * @return string[]|null Null means that every nested field is selected.
	 */
	private function getNestedSelectedFields(?Request $request, string $field): ?array
	{
		if ($request === null)
		{
			return null;
		}

		return self::getNestedFields($request->select, $field) ?? [];
	}

	/**
	 * @return string[]|null
	 */
	private static function getNestedFields(?SelectStructure $select, string $field): ?array
	{
		$nested = $select?->getStructuredList()[$field] ?? null;
		if (!is_array($nested))
		{
			return null;
		}

		$fields = [];
		foreach ($nested as $nestedField => $value)
		{
			$name = is_string($nestedField) ? $nestedField : $value;
			if (is_string($name))
			{
				$fields[] = $name;
			}
		}

		return $fields;
	}

	private static function hasSameFields(array $left, array $right): bool
	{
		return count($left) === count($right)
			&& array_diff($left, $right) === []
			&& array_diff($right, $left) === [];
	}

	private function isSelected(string $field, array $selected): bool
	{
		return $selected === [] || in_array($field, $selected, true);
	}

	private function fillField(Dto $dto, array $selected, string $field, mixed $value): void
	{
		if ($this->isSelected($field, $selected))
		{
			$this->setValue($dto, $field, $value);
		}
	}

	private function fillNestedField(Dto $dto, ?array $selected, string $field, mixed $value): void
	{
		if ($selected === null || in_array($field, $selected, true))
		{
			$this->setValue($dto, $field, $value);
		}
	}

	private function setValue(Dto $dto, string $field, mixed $value): void
	{
		if ($value !== null)
		{
			$dto->{$field} = $value;
		}
	}

	private function mapToString(?int $value): ?string
	{
		return $value === null ? null : (string)$value;
	}
}
