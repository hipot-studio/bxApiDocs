<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Mapper;

use Bitrix\Tasks\Internals\Task\Template\TemplateObject;
use Bitrix\Tasks\Replication\Template\Enum\RegularityType;
use Bitrix\Tasks\V2\Internal\Entity\Group;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\UF\UserField;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\ReplicateParamsMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\SubTemplateMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\TemplateTagMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\TypeMapper;

class TemplateMapper
{
	public function __construct(
		private readonly PriorityMapper $priorityMapper,
		private readonly UserFieldMapper $userFieldMapper,
		private readonly ReplicateParamsMapper $replicateParamsMapper,
		private readonly TypeMapper $typeMapper,
		private readonly TemplateTagMapper $tagMapper,
		private readonly SubTemplateMapper $subTemplateMapper,
	)
	{

	}

	public function mapFromTemplateObject(
		TemplateObject $templateObject,
		?Template\TagCollection $tags = null,
		?Group $group = null,
		?UserCollection $members = null,
		?array $crmItemIds = null,
		?array $checkListIds = null,
		?array $aggregates = null,
		?Template\PermissionCollection $permissions = null,
		?array $fileIds = null,
		null|Task|Template $parent = null,
		?array $params = null,
		?array $dependsOn = null,
	): Template
	{
		return new Template(
			id: $templateObject->getId(),
			task: $templateObject->getTaskId() > 0 ? new Task($templateObject->getTaskId()) : null,
			taskId: $templateObject->getTaskId(),
			title: $templateObject->getTitle(),
			description: $templateObject->getDescription(),
			descriptionInBbcode: $templateObject->getDescriptionInBbcode(),
			creator: $members?->findOneById($templateObject->getCreatedBy()),
			responsibleCollection: $members?->findAllByIds((array)$templateObject->getMembers()?->getResponsibleIds()),
			deadlineAfter: $templateObject->getDeadlineAfter(),
			startDatePlanAfter: $templateObject->getStartDatePlanAfter(),
			endDatePlanAfter: $templateObject->getEndDatePlanAfter(),
			allowsChangeDeadline: $templateObject->getAllowChangeDeadline(),
			allowsTimeTracking: $templateObject->getAllowTimeTracking(),
			matchesWorkTime: $templateObject->getMatchWorkTime(),
			needsControl: $templateObject->getTaskControl(),
			multitask: $templateObject->getMultitask(),
			replicate: $templateObject->getReplicate(),
			replicateParams: $this->replicateParamsMapper->mapToValueObject($templateObject->getReplicateParams()),
			replicateCount: $templateObject->getTparamReplicationCount(),
			regularityType: RegularityType::fromValue($templateObject->getReplicateType()),
			group: $group,
			estimatedTime: $templateObject->getTimeEstimate(),
			dependsOn: $dependsOn,
			tags: $tags,
			parent: $parent instanceof Task ? $parent : null,
			base: $parent instanceof Template ? $parent : null,
			type: $this->typeMapper->mapToEnum((int)$templateObject->getTparamType()),
			fileIds: $fileIds,
			checklist: $checkListIds,
			priority: $this->priorityMapper->mapToEnum((int)$templateObject->getPriority()),
			accomplices: $members?->findAllByIds((array)$templateObject->getMembers()?->getAccompliceIds()),
			auditors: $members?->findAllByIds((array)$templateObject->getMembers()?->getAuditorIds()),
			siteId: $templateObject->getSiteId(),
			status: $templateObject->getStatus(),
			xmlId: $templateObject->getXmlId(),
			addInReport: $templateObject->getAddInReport(),
			stageId: $templateObject->getStageId(),
			parentId: $parent instanceof Task ? $parent->id : null,
			baseTemplateId: $parent instanceof Template ? $parent->id : null,
			permissions: $permissions,
			userFields: $this->userFieldMapper->mapToCollection($templateObject->collectValues()),
			crmItemIds: $crmItemIds,
			containsRelatedTasks: $aggregates['containsRelatedTasks'] ?? null,
			containsChecklist: $aggregates['containsCheckList'] ?? null,
			containsSubTemplates: $aggregates['containsSubTemplates'] ?? null,
			groupId: $templateObject->getGroupId(),
			requireResult: $params['requireResult'] ?? null,
			checklistAutonumbering: $params['checklistAutonumbering'] ?? null,
		);
	}

	public function mapListItem(
		TemplateObject $templateObject,
		?UserCollection $members = null,
		?array $dependsOn = null,
		?array $subTemplates = null,
	): Template
	{
		$values = $templateObject->collectValues();
		$creatorId = $templateObject->getMembers()?->getOriginatorId();
		$subTemplates ??= $templateObject->getSubTemplatesArray();

		return new Template(
			id: $templateObject->getId(),
			title: $templateObject->getTitle(),
			description: $templateObject->getDescription(),
			creator: $creatorId === null ? null : $members->findOneById($creatorId),
			responsibleCollection: $members?->findAllByIds((array)$templateObject->getMembers()?->getResponsibleIds()),
			deadlineAfter: $templateObject->getDeadlineAfter(),
			startDatePlanAfter: $templateObject->getStartDatePlanAfter(),
			endDatePlanAfter: $templateObject->getEndDatePlanAfter(),
			allowsChangeDeadline: $templateObject->getAllowChangeDeadline(),
			allowsTimeTracking: $templateObject->getAllowTimeTracking(),
			matchesWorkTime: $templateObject->getMatchWorkTime(),
			needsControl: $templateObject->getTaskControl(),
			replicate: $templateObject->getReplicate(),
			replicateParams: $this->replicateParamsMapper->mapToValueObject($templateObject->getReplicateParams()),
			estimatedTime: $templateObject->getTimeEstimate(),
			dependsOn: $dependsOn,
			tags: $this->tagMapper->mapToCollection($templateObject->getTags()),
			type: $this->typeMapper->mapToEnum($templateObject->getTparamType()),
			fileIds: $templateObject->get(UserField::TASK_ATTACHMENTS),
			priority: $this->priorityMapper->mapToEnum((int)$templateObject->getPriority()),
			accomplices: $members?->findAllByIds((array)$templateObject->getMembers()?->getAccompliceIds()),
			auditors: $members?->findAllByIds((array)$templateObject->getMembers()?->getAuditorIds()),
			siteId: $templateObject->getSiteId(),
			userFields: $this->userFieldMapper->mapToCollection($values),
			containsSubTemplates: count($subTemplates) > 0,
			multitask: $templateObject->getMultitask(),
			baseTemplateId: $templateObject->getBaseTemplateId(),
			groupId: $templateObject->getGroupId(),
			subTemplates: $this->subTemplateMapper->mapToCollection($subTemplates),
			status: $templateObject->getStatus(),
			xmlId: $templateObject->getXmlId(),
			addInReport: $templateObject->getAddInReport(),
			replicationCount: $templateObject->getTparamReplicationCount(),
			templateChildrenCount: count(array_filter(
				$subTemplates,
				static fn (array $subTemplate): bool => (int)$subTemplate['DIRECT'] === 1,
			)),
			scenario: $templateObject->getScenario()?->getScenario(),
			taskId: $templateObject->getTaskId(),
			parentId: $templateObject->getParentId(),
			descriptionInBbcode: $templateObject->getDescriptionInBbcode(),
			stageId: $templateObject->getStageId(),
			responsibleLastName: $templateObject->getResponsible()?->getLastName(),
		);
	}
}
