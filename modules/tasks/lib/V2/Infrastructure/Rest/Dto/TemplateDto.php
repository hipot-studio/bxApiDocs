<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\RelationToMany;
use Bitrix\Rest\V3\Attribute\RelationToOne;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\TemplateDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\PermissionDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\ReplicateParamsDto;
use Bitrix\Tasks\V2\Internal\Entity\Template;

class TemplateDto extends Dto
{
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $id;

	#[Editable]
	#[Required(['add'])]
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TITLE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TITLE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $title;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DESCRIPTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DESCRIPTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $description;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DESCRIPTION_IN_BBCODE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DESCRIPTION_IN_BBCODE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $descriptionInBbcode;

	#[Required(['add'])]
	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CREATOR_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CREATOR_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $creatorId;

	#[RelationToOne('creatorId', 'id')]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CREATOR_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CREATOR_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?UserDto $creator;

	#[Editable]
	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_RESPONSIBLE_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_RESPONSIBLE_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $responsibleId;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_RESPONSIBLE_COLLECTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_RESPONSIBLE_COLLECTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $responsibleCollection;

	#[Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_RESPONSIBLE_LAST_NAME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_RESPONSIBLE_LAST_NAME_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $responsibleLastName;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ACCOMPLICES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ACCOMPLICES_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $accomplices;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_AUDITORS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_AUDITORS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $auditors;

	#[Editable]
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_GROUP_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_GROUP_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $groupId;

	#[RelationToOne('groupId', 'id')]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_GROUP_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_GROUP_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?GroupDto $group;

	#[Editable]
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TASK_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TASK_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $taskId;

	#[RelationToOne('taskId', 'id')]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TASK_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TASK_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?TaskDto $task;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PARENT_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PARENT_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $parentId;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PARENT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PARENT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?self $parent;

	#[Editable]
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_BASE_TEMPLATE_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_BASE_TEMPLATE_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $baseTemplateId;

	#[Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TEMPLATE_CHILDREN_COUNT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TEMPLATE_CHILDREN_COUNT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $templateChildrenCount;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_STAGE_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_STAGE_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $stageId;

	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_XML_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_XML_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $xmlId;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_STATUS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_STATUS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $status;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ADD_IN_REPORT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ADD_IN_REPORT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $addInReport;

	#[Editable]
	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PRIORITY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PRIORITY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $priority;

	#[Editable(['add'])]
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_T_PARAM_TYPE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_T_PARAM_TYPE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $tParamType;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DEADLINE_AFTER_TS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DEADLINE_AFTER_TS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $deadlineAfterTs;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_START_DATE_PLAN_TS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_START_DATE_PLAN_TS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $startDatePlanTs;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_END_DATE_PLAN_TS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_END_DATE_PLAN_TS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $endDatePlanTs;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ALLOWS_CHANGE_DEADLINE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ALLOWS_CHANGE_DEADLINE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $allowsChangeDeadline;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ALLOWS_TIME_TRACKING_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ALLOWS_TIME_TRACKING_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $allowsTimeTracking;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_MATCHES_WORK_TIME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_MATCHES_WORK_TIME_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $matchesWorkTime;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_NEEDS_CONTROL_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_NEEDS_CONTROL_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $needsControl;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REQUIRE_RESULT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REQUIRE_RESULT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $requireResult;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CHECKLIST_AUTONUMBERING_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CHECKLIST_AUTONUMBERING_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $checklistAutonumbering;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ESTIMATED_TIME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_ESTIMATED_TIME_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $estimatedTime;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_MULTITASK_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_MULTITASK_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $multitask;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_SITE_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_SITE_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $siteId;

	#[Editable]
	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $replicate;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?ReplicateParamsDto $replicateParams;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_T_PARAM_REPLICATION_COUNT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_T_PARAM_REPLICATION_COUNT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $tParamReplicationCount;

	#[Editable]
	#[Sortable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DEPENDS_ON_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_DEPENDS_ON_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $dependsOn;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_FILE_IDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_FILE_IDS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $fileIds;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CRM_ITEM_IDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CRM_ITEM_IDS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $crmItemIds;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CHECKLIST_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_CHECKLIST_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $checklist;

	#[Editable]
	#[Filterable]
	#[ElementType(TagDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TAGS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_TAGS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DtoCollection $tags;

	#[Editable]
	#[ElementType(PermissionDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSIONS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_PERMISSIONS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DtoCollection $permissions;

	#[Editable]
	#[ElementType(UserFieldDto::class)]
	#[RelationToMany('id', 'id', ['id' => 'ASC'])]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_USER_FIELDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_USER_FIELDS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DtoCollection $userFields;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_SUB_TEMPLATE_IDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_SUB_TEMPLATE_IDS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $subTemplateIds;

	public static function fromEntity(?Template $template, ?Request $request = null): ?self
	{
		if (!$template)
		{
			return null;
		}

		return (new TemplateDtoMapper())->mapByTemplateAndRequest($template, $request);
	}
}
