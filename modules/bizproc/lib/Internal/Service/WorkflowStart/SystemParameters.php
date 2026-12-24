<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowStart;

/**
 * Start parameters that only the server may set. User input (UI forms, REST) and template defaults
 * must never reach these keys.
 */
final class SystemParameters
{
	public const NAMES = [
		\CBPDocument::PARAM_TAGRET_USER,
		\CBPDocument::PARAM_MODIFIED_DOCUMENT_FIELDS,
		\CBPDocument::PARAM_USE_FORCED_TRACKING,
		\CBPDocument::PARAM_IGNORE_SIMULTANEOUS_PROCESSES_LIMIT,
		\CBPDocument::PARAM_DOCUMENT_EVENT_TYPE,
		\CBPDocument::PARAM_DOCUMENT_TYPE,
		\CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID,
		\CBPDocument::PARAM_USED_DOCUMENT_FIELDS,
		\CBPDocument::PARAM_TRIGGER_EVENT,
		\CBPDocument::PARAM_AGENT_RUN_KIND,
		\CBPDocument::PARAM_TRIGGER_EVENT_DATA,
		\CBPDocument::PARAM_MANUAL_START_SURFACE,
		\CBPDocument::PARAM_START_WORKFLOW_DELAY,
		\CBPDocument::PARAM_AUTOMATION_INITIATOR,
		\CBPDocument::PARAM_AUTOMATION_INITIATOR_TRUSTED,
		\CBPDocument::PARAM_PROCESS_CONTROL_GUARD,
	];

	public static function isSystem(string|int $name): bool
	{
		return in_array((string)$name, self::NAMES, true);
	}

	/**
	 * Declared template parameters without the system-named ones, e.g. to validate user input.
	 */
	public static function withoutSystem(array $templateParameters): array
	{
		return array_filter(
			$templateParameters,
			static fn($name): bool => !self::isSystem($name),
			ARRAY_FILTER_USE_KEY,
		);
	}

	/**
	 * Drops user-supplied system keys. A template parameter with a system name gets an explicit null
	 * so that neither the user value nor the template Default takes its place. TargetUser is the exception:
	 * its null would mean "no initiator" to CBPDocument::startWorkflow(), without the key the server puts
	 * the current user there.
	 */
	public static function shield(array $values, array $templateParameters): array
	{
		foreach (self::NAMES as $name)
		{
			unset($values[$name]);
		}

		foreach (array_keys($templateParameters) as $name)
		{
			if (self::isSystem($name) && (string)$name !== \CBPDocument::PARAM_TAGRET_USER)
			{
				$values[$name] = null;
			}
		}

		return $values;
	}
}
