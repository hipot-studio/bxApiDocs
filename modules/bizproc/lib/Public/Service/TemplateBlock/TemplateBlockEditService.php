<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateBlock;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\CollapseAnalyzer;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\CollapseBuilder;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\ExpandBuilder;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\TemplateBlockNames;
use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Result;

final class TemplateBlockEditService
{
	/** @param ?\Closure(string): bool $hasDataViews Checks bindings in the caller's authorized template. */
	public function __construct(
		private readonly ?\Closure $hasDataViews = null,
		private readonly ?\Closure $resolveSource = null,
		private readonly array $documentType = [],
		private readonly ?TemplateBlockValueService $valueService = null,
		private readonly ?string $purpose = null,
	)
	{}

	/**
	 * Prepares a collapse without persisting the template.
	 *
	 * @return Result Data contains definition, usage, blocks and connections; refusals retain P5 codes.
	 */
	public function prepareCollapse(
		array $blocks,
		array $connections,
		array $templateBlocks,
		array $selectedIds,
		string $title,
	): Result
	{
		$result = new Result();
		try
		{
			$this->validateDefinitions($templateBlocks, $this->purpose);
			$bindings = [];
			$checker = $this->hasDataViews === null ? null : function (string $name) use (&$bindings): bool {
				return $bindings[$name] ??= ($this->hasDataViews)($name);
			};
			$analyzer = new CollapseAnalyzer($checker);
			$analysis = $analyzer->analyze($blocks, $connections, $selectedIds);
			if (!$analysis->isSuccess())
			{
				return $result->addErrors($analysis->getErrors());
			}
			do
			{
				$data = (new CollapseBuilder($analyzer))->build($blocks, $connections, $selectedIds, $title, $analysis);
			}
			while (isset($templateBlocks[$data['definition']['id']]));

			return $result->setData($data);
		}
		catch (ArgumentException $exception)
		{
			return $this->invalidArgument($result, $exception);
		}
	}

	/**
	 * Replaces one usage with independent copies of its definition without removing the definition.
	 *
	 * @return Result Data contains blocks and connections.
	 */
	public function prepareExpand(
		array $blocks,
		array $connections,
		array $templateBlocks,
		string $usageId,
	): Result
	{
		$result = new Result();
		try
		{
			$this->validateDefinitions($templateBlocks, 'publication');
			$byId = array_column($blocks, null, 'id');
			if (($byId[$usageId]['activity']['Type'] ?? '') !== 'NodeSubWorkflowActivity')
			{
				throw new ArgumentException('Template block usage does not exist', 'usageId');
			}
			$id = $byId[$usageId]['activity']['Properties']['DefinitionId'] ?? '';
			if (!is_string($id) || !isset($templateBlocks[$id]))
			{
				throw new ArgumentException('Template block definition does not exist', 'templateBlocks');
			}

			return $result->setData((new ExpandBuilder())->build(
				$blocks, $connections, $templateBlocks[$id], $usageId,
				$this->valueService ?? ($this->resolveSource !== null
					? new TemplateBlockValueService($this->resolveSource, $this->documentType)
					: (new TemplateBlockWriteService())->createValueService(0,
						(new NodesToTemplate($blocks, $connections, $templateBlocks, purpose: 'publication'))->convert(),
						['DOCUMENT_TYPE' => $this->documentType])),
			));
		}
		catch (ArgumentException $exception)
		{
			if (method_exists($exception, 'getErrors')
				&& in_array($exception->getErrors()[0]['code'] ?? '',
					['TemplateBlockInputAmbiguous', 'TemplateBlockOutputAmbiguous'], true))
			{
				foreach ($exception->getErrors() as $issue)
				{
					$result->addError(new \Bitrix\Main\Error($issue['message'], $issue['code'], $issue));
				}

				return $result->setData(['issues' => $exception->getErrors()]);
			}

			return $this->invalidArgument($result, $exception);
		}
	}

	/** Returns an unmaterialized inner activity; explicit scope resolves only exact names in that definition. */
	public function findInnerActivity(array $template, string $name, ?string $definitionId = null): ?array
	{
		$definitions = TemplateBlockDefinitionCollection::fromTemplate($template, 'transition');
		if ($definitionId !== null)
		{
			$definition = $definitions->get($definitionId);
			if ($definition === null)
			{
				return null;
			}
			foreach (ActivityUsageAnalyzer::collectTemplateActivities($definition->getChildren()) as $activity)
			{
				if ($activity['Name'] === $name)
				{
					return $activity;
				}
			}

			return null;
		}
		$located = $this->locateUsage($template, $name);
		$found = null;
		foreach ($definitions as $definition)
		{
			if ($located !== null && $definition->getId() !== $this->usageDefinitionId($template, $located['usage']))
			{
				continue;
			}
			foreach (ActivityUsageAnalyzer::collectTemplateActivities($definition->getChildren()) as $activity)
			{
				if ($activity['Name'] === ($located['inner'] ?? $name))
				{
					if ($found !== null)
					{
						return null;
					}
					$found = $activity;
				}
			}
		}

		return $found;
	}

	/** @return iterable<array> Top-level activities of all definitions or one uniquely scoped definition. */
	public function definitionActivities(array $template, ?string $activityName = null): iterable
	{
		$definitions = TemplateBlockDefinitionCollection::fromTemplate($template, 'transition');
		if ($activityName !== null)
		{
			$definition = $this->findDefinitionForActivity($template, $definitions, $activityName);
			if ($definition !== null)
			{
				yield from $definition->getChildren();
			}

			return;
		}
		foreach ($definitions as $definition)
		{
			yield from $definition->getChildren();
		}
	}

	/**
	 * Returns inputs by definition ID, or the flat descriptors of a uniquely resolved inner activity.
	 * Unknown and ambiguous activity names have no input context.
	 *
	 * @return array
	 */
	public function definitionInputs(array $template, ?string $activityName = null): array
	{
		$definitions = TemplateBlockDefinitionCollection::fromTemplate($template, 'transition');
		$byId = [];
		foreach ($definitions as $definition)
		{
			$byId[$definition->getId()] = $definition->getContract()['Inputs'];
		}
		if ($activityName === null)
		{
			return $byId;
		}
		$definition = $this->findDefinitionForActivity($template, $definitions, $activityName);

		return $definition === null ? [] : $definition->getContract()['Inputs'];
	}

	public function checkNodesTransition(
		array $oldTemplate, array $blocks, array $connections, array $templateBlocks,
	): Result
	{
		try
		{
			$candidate = (new NodesToTemplate($blocks, $connections, $templateBlocks, purpose: 'transition'))->convert();

			return $this->checkTransition($oldTemplate, $candidate);
		}
		catch (ArgumentException $exception)
		{
			if (method_exists($exception, 'getErrors'))
			{
				$result = new Result();
				foreach ($exception->getErrors() as $issue)
				{
					$result->addError(new \Bitrix\Main\Error($issue['message'], $issue['code'], $issue));
				}

				return $result->setData(['issues' => $exception->getErrors()]);
			}
			if (in_array($exception->getParameter(), ['Sources', 'Targets', 'Source'], true))
			{
				return (new Result())->addError(new \Bitrix\Main\Error(
					$exception->getMessage(), 'TemplateBlockEndpoint', ['parameter' => $exception->getParameter()],
				));
			}

			return $this->invalidArgument(new Result(), $exception);
		}
	}

	public function checkTransition(array $oldTemplate, array $candidateTemplate): Result
	{
		return (new \Bitrix\Bizproc\Internal\Service\TemplateBlock\TransitionGuard())
			->checkTransition($oldTemplate, $candidateTemplate);
	}

	private function findDefinitionForActivity(
		array $template,
		TemplateBlockDefinitionCollection $definitions,
		string $activityName,
	): ?TemplateBlockDefinition
	{
		$located = $this->locateUsage($template, $activityName);
		$matched = [];
		foreach ($definitions as $definition)
		{
			if ($located !== null && $definition->getId() !== $this->usageDefinitionId($template, $located['usage']))
			{
				continue;
			}
			foreach (ActivityUsageAnalyzer::collectTemplateActivities($definition->getChildren()) as $activity)
			{
				if ($activity['Name'] === ($located['inner'] ?? $activityName))
				{
					$matched[$definition->getId()] = $definition;
				}
			}
		}

		return count($matched) === 1 ? reset($matched) : null;
	}

	/** @return array{usage: string, inner: string}|null The known usage with the longest matching prefix. */
	public function locateUsage(array $template, string $name): ?array
	{
		$usageNames = [];
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $activity)
		{
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity')
			{
				$usageNames[] = $activity['Name'];
			}
		}

		return TemplateBlockNames::locate($name, $usageNames);
	}

	private function usageDefinitionId(array $template, string $usageName): ?string
	{
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $activity)
		{
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity' && $activity['Name'] === $usageName)
			{
				return $activity['Properties']['DefinitionId'] ?? null;
			}
		}

		return null;
	}

	private function validateDefinitions(array $templateBlocks, ?string $purpose): void
	{
		(new NodesToTemplate([], [], $templateBlocks, purpose: $purpose))->convert();
	}

	private function invalidArgument(Result $result, ArgumentException $exception): Result
	{
		return $result->addError(ErrorMessage::INVALID_PARAM_ARG->getCodedError([
			'#PARAM#' => $exception->getParameter(), '#VALUE#' => '',
		]));
	}
}
