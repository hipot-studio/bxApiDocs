<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\NodeFilterCheck;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Internal\Service\NodeFilterCheck\ExpressionClassifier;
use Bitrix\Bizproc\Internal\Service\NodeFilterCheck\InMemoryWorkflowBuilder;
use Bitrix\Bizproc\Public\Activity\BaseComplexActivity;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\ProcessData\Service\ProcessDataCatalogService;
use Bitrix\Bizproc\Public\ProcessData\Service\ProcessDataMechanicsResolver;
use Bitrix\Bizproc\Public\Service\NodeFilterCheck\Dto\CheckRequest;
use Bitrix\Main\Result;

/**
 * Runs the selection of one node filter on a process built in memory from the given scheme: nothing is started,
 * executed or written. Access rights are not checked here, the caller does it.
 */
final class NodeFilterCheckService
{
	private const CHAINED_SOURCE_MODE = 'filter';

	public function __construct(
		private readonly InMemoryWorkflowBuilder $workflowBuilder = new InMemoryWorkflowBuilder(),
	)
	{
	}

	/**
	 * Runs against the virtual document of the process, so the selection is not narrowed by a document.
	 * Data: `documentIds` - what the selection found, in its order; `substitutions` - the expressions of the
	 * conditions with their values.
	 */
	public function check(CheckRequest $request): Result
	{
		$template = is_array($request->templateFields['TEMPLATE'] ?? null) ? $request->templateFields['TEMPLATE'] : [];
		if (!is_array(\CBPWorkflowTemplateLoader::findActivityByName($template, $request->nodeName)))
		{
			return (new Result())->addError(ErrorCode::NodeNotSaved->createError());
		}

		if (($request->filterSettings['sourceMode'] ?? '') === self::CHAINED_SOURCE_MODE)
		{
			return (new Result())->addError(ErrorCode::FilterChained->createError());
		}

		$parameters = (array)($request->templateFields['PARAMETERS'] ?? []);
		$pairedVariables = (new ProcessDataMechanicsResolver())->isNewMechanics($request->templateId)
			? (new ProcessDataCatalogService())->findStartValuePairs(
				$parameters,
				(array)($request->templateFields['VARIABLES'] ?? []),
			)
			: []
		;
		$conditions = (array)($request->filterSettings['conditions'] ?? []);

		$workflow = $this->workflowBuilder->build(
			$request->templateId,
			$request->templateFields,
			null,
			Workflow::getComplexType(),
		);
		$node = $workflow->getActivityByName($request->nodeName);

		$classifier = new ExpressionClassifier(
			$parameters,
			$pairedVariables,
			$request->templateDocumentType,
			$node,
		);
		$filterId = (string)($request->filterSettings['id'] ?? '');
		$evaluatedConditions = $classifier->evaluate($conditions);

		$node->setProperties([
			BaseComplexActivity::FILTER_SETTINGS => [['conditions' => $evaluatedConditions] + $request->filterSettings],
			BaseComplexActivity::FILTER_RETURN_PROPERTIES_MAP => [
				$filterId . BaseComplexActivity::FILTER_RESULT_ALL_SUFFIX => ['Type' => 'document', 'Multiple' => true],
			],
		]);

		if (Container::instance()->getFilterResultPropertyResolverRegistry()->resolve($node) === null)
		{
			return (new Result())->addError(ErrorCode::SourceUnavailable->createError());
		}

		BaseComplexActivity::initializeFilterResultPropertiesOf($node);

		return (new Result())->setData([
			'documentIds' => array_values(
				(array)$node->getRawPropertyValue($filterId . BaseComplexActivity::FILTER_RESULT_ALL_SUFFIX)
			),
			'substitutions' => $this->buildSubstitutions($node, $classifier, $conditions, $evaluatedConditions),
		]);
	}

	/**
	 * @return list<array{
	 *     condition: int,
	 *     expressions: list<array{expression: string, value: string, evaluated: bool}>,
	 *     value: string,
	 *     empty: bool,
	 * }>
	 */
	private function buildSubstitutions(
		\CBPActivity $node,
		ExpressionClassifier $classifier,
		array $conditions,
		array $evaluatedConditions,
	): array
	{
		$substitutions = [];
		foreach ($classifier->classify($conditions) as ['condition' => $index, 'expressions' => $expressions])
		{
			$value = $evaluatedConditions['items'][$index][0]['value'] ?? '';

			$substitutions[] = [
				'condition' => $index,
				'expressions' => array_map(
					static fn(array $item) => [
						'expression' => $item['expression'],
						'value' => $item['evaluable']
							? \CBPHelper::stringify($node->parseValue($item['expression']))
							: ''
						,
						'evaluated' => $item['evaluable'],
					],
					$expressions,
				),
				'value' => \CBPHelper::stringify($value),
				'empty' => \CBPHelper::isEmptyValue($value),
			];
		}

		return $substitutions;
	}
}
