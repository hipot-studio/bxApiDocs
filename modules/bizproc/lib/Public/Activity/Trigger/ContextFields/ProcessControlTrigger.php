<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

/**
 * Common contract of the process control trigger nodes: the fields every node returns, the properties of the
 * condition «Шаблоны», the keys of the event payload, the refusal and exclusion codes and the log channel.
 */
final class ProcessControlTrigger
{
	public const FIELD_WORKFLOW_ID = 'WorkflowId';
	public const FIELD_WORKFLOW_URL = 'WorkflowUrl';
	public const FIELD_WORKFLOW_STATUS = 'WorkflowStatus';
	public const FIELD_WORKFLOW_STATUS_NAME = 'WorkflowStatusName';
	public const FIELD_TEMPLATE_ID = 'TemplateId';
	public const FIELD_TEMPLATE_NAME = 'TemplateName';
	public const FIELD_DOCUMENT_ID = 'DocumentId';
	public const FIELD_DOCUMENT_TYPE = 'DocumentType';
	public const FIELD_STARTED_BY = 'StartedBy';
	public const FIELD_STARTED_AT = 'StartedAt';
	public const FIELD_EVENT_AT = 'EventAt';

	public const PROPERTY_TEMPLATE_SCOPE = 'TemplateScope';
	public const PROPERTY_TEMPLATE_IDS = 'TemplateIds';

	public const SCOPE_THIS = 'this';
	public const SCOPE_LIST = 'list';
	public const SCOPE_ANY = 'any';

	public const PAYLOAD_FAULT = 'fault';
	public const PAYLOAD_OUTCOME = 'outcome';

	public const REFUSAL_ACCESS_DENIED = 'access_denied';
	public const REFUSAL_PUBLISHER_INACTIVE = 'publisher_inactive';
	public const REFUSAL_LOOP_PROTECTION = 'loop_protection';
	/** The refusal of a deferred start whose handler is gone, switched off or no longer listens by its moment. */
	public const REFUSAL_HANDLER_UNAVAILABLE = 'handler_unavailable';

	public const EXCLUSION_DEBUG = 'debug';

	public const LOG_CHANNEL = 'bizproc.process_control';

	/**
	 * The common fields that describe the run of the event; a node of an event without a run
	 * (the publication of a template) has none of them.
	 *
	 * @return list<string>
	 */
	public static function getRunFieldNames(): array
	{
		return [
			self::FIELD_WORKFLOW_ID,
			self::FIELD_WORKFLOW_URL,
			self::FIELD_WORKFLOW_STATUS,
			self::FIELD_WORKFLOW_STATUS_NAME,
			self::FIELD_DOCUMENT_ID,
			self::FIELD_DOCUMENT_TYPE,
			self::FIELD_STARTED_BY,
			self::FIELD_STARTED_AT,
		];
	}

	/**
	 * @param bool $withRunFields false leaves out the fields of the run ({@see self::getRunFieldNames()})
	 * @return list<string>
	 */
	public static function getCommonFieldNames(bool $withRunFields = true): array
	{
		$names = [
			self::FIELD_WORKFLOW_ID,
			self::FIELD_WORKFLOW_URL,
			self::FIELD_WORKFLOW_STATUS,
			self::FIELD_WORKFLOW_STATUS_NAME,
			self::FIELD_TEMPLATE_ID,
			self::FIELD_TEMPLATE_NAME,
			self::FIELD_DOCUMENT_ID,
			self::FIELD_DOCUMENT_TYPE,
			self::FIELD_STARTED_BY,
			self::FIELD_STARTED_AT,
			self::FIELD_EVENT_AT,
		];

		return $withRunFields ? $names : array_values(array_diff($names, self::getRunFieldNames()));
	}

	/**
	 * The condition «Шаблоны» of the properties of a node, read the one way the node and the registry of the
	 * subscribers share: no scope is «этот шаблон», an unknown one is kept as it is.
	 *
	 * @return array{0: string, 1: list<int>} the scope and the ids of the templates of the scope «list»
	 */
	public static function readTemplateScope(array $properties): array
	{
		$scope = $properties[self::PROPERTY_TEMPLATE_SCOPE] ?? null;
		$scope = is_string($scope) && $scope !== '' ? $scope : self::SCOPE_THIS;

		$templateIds = [];
		$values = $properties[self::PROPERTY_TEMPLATE_IDS] ?? [];
		foreach (is_array($values) ? $values : [$values] as $value)
		{
			$value = is_array($value) ? ($value['id'] ?? null) : $value;
			if (is_numeric($value) && (int)$value > 0)
			{
				$templateIds[(int)$value] = (int)$value;
			}
		}

		return [$scope, array_values($templateIds)];
	}
}
