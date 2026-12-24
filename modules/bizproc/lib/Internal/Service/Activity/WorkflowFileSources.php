<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Activity;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main\FileTable;

/**
 * Files of `b_file` a workflow instance came by itself, as opposed to ids the author of the template wrote
 * into it: what a trusted activity has written while executing, and what the start of the instance passed
 * into its file parameters.
 */
final class WorkflowFileSources
{
	/**
	 * Ids of `b_file` an activity has read by itself from the file fields of an element during this execution.
	 * It is trusted only for the classes of {@see self::TRUSTED_FILE_OUTPUTS}.
	 */
	public const TRUSTED_FILE_IDS_PROPERTY = 'TrustedFileIds';

	private const TASK_ANSWER = 'taskAnswer';
	private const TASK_REQUEST_PROPERTY = 'RequestedInformation';
	private const TASK_ANSWER_PROPERTY = 'ResponcedInformation';
	private const TASK_ID_PROPERTY = 'TaskId';

	/**
	 * Activity class => file properties the activity writes from its own result. An entry is added only after
	 * checking that the property is not a copy of an input of the template: an activity passing its input
	 * through (ForEach, ReadDataStorage, SetVariable, sign activities) does not belong here. The classes are
	 * compared exactly, a descendant is not trusted.
	 * The crm and lists info activities: only the service property, not the dynamic outputs of the fields.
	 */
	private const TRUSTED_FILE_OUTPUTS = [
		'CBPCrmGenerateEntityDocumentActivity' => ['DocumentPdf', 'DocumentDocx'],
		'CBPCrmGetProductInfoActivity' => ['Images'],
		'CBPCrmGetDynamicInfoActivity' => [self::TRUSTED_FILE_IDS_PROPERTY],
		'CBPCrmGetDataEntityActivity' => [self::TRUSTED_FILE_IDS_PROPERTY],
		'CBPGetListsDocumentActivity' => [self::TRUSTED_FILE_IDS_PROPERTY],
		'CBPBIConnectorDashboardResultActivity' => ['BI_DASHBOARD_RESULT_FILE'],
		'CBPAiAssistantAgentActivity' => ['generatedFiles'],
		'CBPRequestInformationActivity' => self::TASK_ANSWER,
		'CBPRequestInformationOptionalActivity' => self::TASK_ANSWER,
	];

	/**
	 * Files written by trusted activities of the instance that have closed successfully. A value preset in the
	 * template is subtracted: at the start it is hoisted into the read-only data of the root, and only what
	 * the activity wrote over it is trusted. An answer to a task is trusted without the values its task showed
	 * the performer: they are set by the author and come back unchanged when the task is completed as it is.
	 *
	 * @return list<int>
	 */
	public function collectActivityOutputFileIds(\CBPActivity $rootActivity): array
	{
		$trustedOutputs = array_change_key_case(self::TRUSTED_FILE_OUTPUTS);
		$readOnlyData = method_exists($rootActivity, 'getReadOnlyData') ? $rootActivity->getReadOnlyData() : [];

		$fileIds = [];
		$answeredActivities = [];
		foreach ($rootActivity->walkRecursive() as $activity)
		{
			$outputs = $trustedOutputs[strtolower(get_class($activity))] ?? null;
			if ($outputs === null || !$this->isSucceeded($activity))
			{
				continue;
			}

			$preset = $readOnlyData[$activity->getName()] ?? [];
			$preset = is_array($preset) ? $preset : [];

			if ($outputs === self::TASK_ANSWER)
			{
				$answeredActivities[] = [$activity, $preset];

				continue;
			}

			foreach ($outputs as $property)
			{
				array_push(
					$fileIds,
					...$this->subtract($activity->getRawPropertyValue($property), $preset[$property] ?? null),
				);
			}
		}

		if ($answeredActivities)
		{
			$shownFields = $this->loadTaskShownFields($rootActivity, array_column($answeredActivities, 0));
			foreach ($answeredActivities as [$activity, $preset])
			{
				$taskId = $this->getTaskId($activity);
				if (isset($shownFields[$taskId]))
				{
					array_push(
						$fileIds,
						...$this->collectTaskAnswerFileIds($activity, $preset, $shownFields[$taskId]),
					);
				}
			}
		}

		return $this->normalize($fileIds);
	}

	/**
	 * The ids among $fileIds the start passed into the file parameters of the instance. The default of
	 * a parameter is set by the author and is not trusted, and only a file uploaded through bizproc counts.
	 *
	 * The parameter is read as the start left it, without evaluating expressions: a parameter not passed holds
	 * its default as the author wrote it. The default is taken from the types the instance was started with,
	 * the template may have been changed since, and it is subtracted both as written and as evaluated.
	 *
	 * @return list<int>
	 */
	public function filterStartFileIds(\CBPActivity $rootActivity, array $fileIds): array
	{
		$fileIds = $this->normalize($fileIds);
		$templateId = (int)$rootActivity->getWorkflowTemplateId();
		if (!$fileIds || $templateId <= 0)
		{
			return [];
		}

		$documentType = $rootActivity->getDocumentType();
		$startFileIds = [];
		foreach ($rootActivity->getPropertiesTypes() as $name => $type)
		{
			if (!is_array($type) || !$this->isFileType($documentType, $type))
			{
				continue;
			}

			$default = $type['Default'] ?? null;
			$evaluatedDefault = $default === null ? null : $rootActivity->parseValue($default);
			array_push(
				$startFileIds,
				...$this->subtract($rootActivity->getRawPropertyValue($name), [$default, $evaluatedDefault]),
			);
		}

		$candidates = array_values(array_intersect($fileIds, $startFileIds));
		if (!$candidates || !$this->isTemplateExists($templateId))
		{
			return [];
		}

		$bizprocFileIds = FileTable::getList([
			'select' => ['ID'],
			'filter' => [
				'@ID' => $candidates,
				'=MODULE_ID' => 'bizproc',
			],
		])->fetchAll();
		$bizprocFileIds = array_flip(array_map('intval', array_column($bizprocFileIds, 'ID')));

		return array_values(array_filter($candidates, static fn(int $id) => isset($bizprocFileIds[$id])));
	}

	private function isSucceeded(\CBPActivity $activity): bool
	{
		return
			$activity->executionStatus === \CBPActivityExecutionStatus::Closed
			&& $activity->executionResult === \CBPActivityExecutionResult::Succeeded
		;
	}

	private function getTaskId(\CBPActivity $activity): int
	{
		$taskId = $activity->getRawPropertyValue(self::TASK_ID_PROPERTY);

		return is_scalar($taskId) ? (int)$taskId : 0;
	}

	/**
	 * The fields the tasks of the activities showed their performers, by the id of the task. A task is taken
	 * only if it was created by that very activity of the instance.
	 *
	 * @param list<\CBPActivity> $activities
	 * @return array<int, array<string, mixed>> task id => field name => the value shown
	 */
	private function loadTaskShownFields(\CBPActivity $rootActivity, array $activities): array
	{
		$activityNames = [];
		foreach ($activities as $activity)
		{
			$taskId = $this->getTaskId($activity);
			if ($taskId > 0)
			{
				$activityNames[$taskId] = $activity->getName();
			}
		}

		if (!$activityNames)
		{
			return [];
		}

		$tasks = TaskTable::getList([
			'select' => ['ID', 'ACTIVITY_NAME', 'PARAMETERS'],
			'filter' => [
				'@ID' => array_keys($activityNames),
				'=WORKFLOW_ID' => (string)$rootActivity->getWorkflowInstanceId(),
			],
		])->fetchAll();

		$shownFields = [];
		foreach ($tasks as $task)
		{
			$taskId = (int)$task['ID'];
			if (($activityNames[$taskId] ?? null) !== $task['ACTIVITY_NAME'])
			{
				continue;
			}

			$request = $task['PARAMETERS']['REQUEST'] ?? [];
			$shownFields[$taskId] = [];
			foreach (is_array($request) ? $request : [] as $field)
			{
				$name = is_array($field) ? (string)($field['Name'] ?? '') : '';
				if ($name !== '')
				{
					$shownFields[$taskId][$name] = $field['Default'] ?? null;
				}
			}
		}

		return $shownFields;
	}

	/** @return list<int> */
	private function collectTaskAnswerFileIds(\CBPActivity $activity, array $preset, array $shownFields): array
	{
		$requested = $activity->getRawPropertyValue(self::TASK_REQUEST_PROPERTY);
		$answer = $activity->getRawPropertyValue(self::TASK_ANSWER_PROPERTY);
		if (!is_array($requested) || !is_array($answer))
		{
			return [];
		}

		$presetAnswer = $preset[self::TASK_ANSWER_PROPERTY] ?? [];
		$presetAnswer = is_array($presetAnswer) ? $presetAnswer : [];
		$documentType = $activity->getDocumentType();

		$fileIds = [];
		foreach ($requested as $field)
		{
			$name = is_array($field) ? (string)($field['Name'] ?? '') : '';
			if ($name === '' || !array_key_exists($name, $answer) || !$this->isFileType($documentType, $field))
			{
				continue;
			}

			array_push(
				$fileIds,
				...$this->subtract($answer[$name], [$presetAnswer[$name] ?? null, $shownFields[$name] ?? null]),
			);
		}

		return $fileIds;
	}

	private function isFileType(mixed $documentType, array $property): bool
	{
		if (!is_array($documentType) || (string)($property['Type'] ?? '') === '')
		{
			return false;
		}

		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$fieldType = $documentService->getFieldTypeObject($documentType, FieldType::normalizeProperty($property));

		return $fieldType?->getBaseType() === FieldType::FILE;
	}

	private function isTemplateExists(int $templateId): bool
	{
		$template = \CBPWorkflowTemplateLoader::getList([], ['ID' => $templateId], false, false, ['ID'])->fetch();

		return (bool)$template;
	}

	/** @return list<int> */
	private function subtract(mixed $value, mixed $excludedValue): array
	{
		return array_values(array_diff($this->extractFileIds($value), $this->extractFileIds($excludedValue)));
	}

	/**
	 * Ids of a file value in any of its shapes: a scalar, a list, or an associative array keyed by ids,
	 * the way {@see \Bitrix\Bizproc\BaseType\File::toSingleValue()} reads it.
	 *
	 * @return list<int>
	 */
	private function extractFileIds(mixed $value): array
	{
		if (is_array($value))
		{
			if (\CBPHelper::isAssociativeArray($value))
			{
				$value = array_keys($value);
			}

			$fileIds = [];
			foreach ($value as $item)
			{
				array_push($fileIds, ...$this->extractFileIds($item));
			}

			return $this->normalize($fileIds);
		}

		return is_scalar($value) ? $this->normalize([(int)$value]) : [];
	}

	/** @return list<int> */
	private function normalize(array $fileIds): array
	{
		$result = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = is_scalar($fileId) ? (int)$fileId : 0;
			if ($fileId > 0)
			{
				$result[$fileId] = $fileId;
			}
		}

		return array_values($result);
	}
}
