<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template\Task\Add;

final class TaskOverrideFieldPolicy
{
	private const REST_TO_ENTITY_FIELD = [
		'title' => 'title',
		'description' => 'description',
		'responsibleId' => 'responsible',
		'deadline' => 'deadlineTs',
		'needsControl' => 'needsControl',
		'startPlan' => 'startPlanTs',
		'endPlan' => 'endPlanTs',
		'fileIds' => 'fileIds',
		'checklist' => 'checklist',
		'groupId' => 'group',
		'stageId' => 'stage',
		'epicId' => 'epicId',
		'storyPoints' => 'storyPoints',
		'flowId' => 'flow',
		'priority' => 'priority',
		'parentId' => 'parentId',
		'plannedDuration' => 'plannedDuration',
		'durationType' => 'durationType',
		'estimatedTime' => 'estimatedTime',
		'allowsChangeDeadline' => 'allowsChangeDeadline',
		'allowsTimeTracking' => 'allowsTimeTracking',
		'matchesWorkTime' => 'matchesWorkTime',
		'addInReport' => 'addInReport',
		'isMultitask' => 'isMultitask',
		'siteId' => 'siteId',
		'crmItemIds' => 'crmItemIds',
		'reminders' => 'reminders',
		'requireResult' => 'requireResult',
		'checklistAutonumbering' => 'checklistAutonumbering',
		'matchesSubTasksTime' => 'matchesSubTasksTime',
		'autocompleteSubTasks' => 'autocompleteSubTasks',
		'allowsChangeDatePlan' => 'allowsChangeDatePlan',
		'maxDeadlineChangeDate' => 'maxDeadlineChangeDate',
		'maxDeadlineChanges' => 'maxDeadlineChanges',
		'requireDeadlineChangeReason' => 'requireDeadlineChangeReason',
		'dependsOn' => 'dependsOn',
	];
	private const ADDITIONAL_ENTITY_FIELDS = [
		'creator',
		'accomplices',
		'auditors',
		'tags',
		'userFields',
		'multiResponsibles',
		'ganttLinks',
		'stageId',
		'parent',
	];
	private const FORM_PROTECTED_ENTITY_FIELDS = [
		'id',
		'rights',
	];

	public static function getUnsupportedRestFields(array $fields, array $userFields = []): array
	{
		$requestedFields = array_merge(array_keys($fields), array_keys($userFields));

		return array_values(array_diff($requestedFields, array_keys(self::REST_TO_ENTITY_FIELD)));
	}

	public static function filterEntityFields(array $fields): array
	{
		$allowedFields = array_flip(array_merge(
			array_values(self::REST_TO_ENTITY_FIELD),
			self::ADDITIONAL_ENTITY_FIELDS,
		));

		$fields = array_values(array_filter(
			$fields,
			static fn (mixed $field): bool => is_string($field) && isset($allowedFields[$field]),
		));

		if (in_array('parentId', $fields, true) && !in_array('parent', $fields, true))
		{
			$fields[] = 'parent';
		}

		return $fields;
	}

	public static function filterFormEntityFields(array $fields): array
	{
		return array_values(array_diff($fields, self::FORM_PROTECTED_ENTITY_FIELDS));
	}
}
