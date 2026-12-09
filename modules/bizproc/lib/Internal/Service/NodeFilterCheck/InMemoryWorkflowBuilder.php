<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\NodeFilterCheck;

use Bitrix\Bizproc\Public\Entity\Document\Workflow;

/**
 * Repeats {@see \CBPRuntime::createWorkflow()} up to the state record: neither OnCreateWorkflow
 * nor addWorkflow run, so the built process lives in memory only.
 */
final class InMemoryWorkflowBuilder
{
	public function build(int $templateId, array $templateFields, ?array $documentId, array $documentType): \CBPWorkflow
	{
		$workflowId = \CBPRuntime::generateWorkflowId();

		[$rootActivity, $variablesTypes, $parametersTypes] = \CBPWorkflowTemplateLoader::getLoader()
			->loadWorkflowFromArray(
				['ID' => $templateId] + $templateFields,
				withAnalyticsContext: false,
			)
		;
		$variablesTypes = is_array($variablesTypes) ? $variablesTypes : [];
		$parametersTypes = is_array($parametersTypes) ? $parametersTypes : [];

		$parameters = [\CBPDocument::PARAM_DOCUMENT_TYPE => $documentType];
		foreach ($parametersTypes as $name => $property)
		{
			$parameters[$name] = $property['Default'] ?? null;
		}

		$constants = $templateFields['CONSTANTS'] ?? [];
		$rootActivity->setConstantsTypes(is_array($constants) ? $constants : []);

		$workflow = new \CBPWorkflow($workflowId, \CBPRuntime::getRuntime());
		$workflow->initialize(
			$rootActivity,
			$documentId ?? Workflow::getComplexId($workflowId),
			$parameters,
			$variablesTypes,
			$parametersTypes,
			$templateId,
		);

		return $workflow;
	}
}
