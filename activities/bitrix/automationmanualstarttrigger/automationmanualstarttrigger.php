<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

if (!CBPRuntime::getRuntime()->includeActivityFile('ManualStartTrigger'))
{
	return;
}

/**
 * The manual start of a template from the "Start processes" slider of the Automation section. The node has no
 * settings and no document of its own: the event runs on the service document Workflow.
 */
class CBPAutomationManualStartTrigger extends \CBPManualStartTrigger
{
	public function execute(): int
	{
		return CBPActivityExecutionStatus::Closed;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [];
	}
}
