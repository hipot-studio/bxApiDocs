<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateBlock;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\DependencyCollector;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\IdReservationRegistry;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\TemplateBlockMaterializer;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\TransitionGuard;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\WriteBoundary;
use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Public\Service\Template\ExpressionReferenceScanner;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class TemplateBlockWriteService
{
	public function reserveId(int $templateId, string $definitionId, string $family): Result
	{
		if ($templateId <= 0 || $definitionId === '' || !in_array($family, ['In', 'Out', 'i', 'o'], true))
		{
			return (new Result())->addError(\Bitrix\Bizproc\Api\Enum\ErrorMessage::INVALID_PARAM_ARG->getCodedError([
				'#PARAM#' => $templateId <= 0 ? 'templateId' : ($definitionId === '' ? 'definitionId' : 'family'),
				'#VALUE#' => '',
			]));
		}

		return $this->withinLockedTemplate($templateId, static function (array $old) use (
			$templateId, $definitionId, $family,
		): Result {
			if (!isset($old[0]['Properties']['TemplateBlocks'][$definitionId]))
			{
				return (new Result())->addError(\Bitrix\Bizproc\Api\Enum\ErrorMessage::INVALID_PARAM_ARG->getCodedError([
					'#PARAM#' => 'definitionId', '#VALUE#' => '',
				]));
			}

			$id = (new IdReservationRegistry($templateId, $old))->reserve($definitionId, $family);

			return (new Result())->setData(['id' => $id]);
		});
	}

	public function withinLockedTemplate(int $templateId, \Closure $operation): Result
	{
		return (new WriteBoundary())->withinLockedTemplate($templateId, $operation);
	}

	/** The caller owns the transaction and holds the template row until its write ends. */
	public function prepare(
		int $templateId,
		array $candidate,
		bool $structuralDraft = true,
		bool $restoring = false,
		array $context = [],
		bool $mergeRegistry = true,
		bool $pilotPromotion = false,
	): Result
	{
		$result = new Result();
		$warnings = [];
		$old = $templateId > 0 ? (new WriteBoundary())->read($templateId) : [];
		try
		{
			if ($pilotPromotion)
			{
				$pilot = (new \Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository())
					->getExecutableFields($templateId)
				;
				if ($structuralDraft || !is_array($pilot['TEMPLATE'] ?? null) || $candidate !== $pilot['TEMPLATE'])
				{
					throw new \Bitrix\Main\ArgumentException('Pilot publication snapshot changed', 'TemplateBlocks');
				}
				$old = $pilot['TEMPLATE'];
			}
			$candidate = (new \Bitrix\Bizproc\Internal\Service\TemplateBlock\TemplateBlockCarryOver())
				->carryOver($candidate, $old, $structuralDraft ? 'structuralDraft' : 'publication')
			;
			$shape = $this->validateUsageValues($candidate);
			if (!$shape->isSuccess())
			{
				return $shape;
			}
			$transition = (new TransitionGuard())->checkTransition($old, $candidate, $restoring);
			if (!$transition->isSuccess())
			{
				return $transition;
			}
			$warnings = $transition->getData()['warnings'] ?? [];
			$definitions = TemplateBlockDefinitionCollection::fromTemplate(
				$candidate, $structuralDraft ? 'structuralDraft' : 'publication',
			);
			$outputAvailability = TemplateBlockOutputService::validateAvailability($candidate);
			foreach ($outputAvailability->getErrors() as $error)
			{
				$issue = $error->getCustomData();
				$contract = $definitions->get($issue['definitionId'])?->getContract() ?? [];
				$explicit = array_filter($contract['ControlOutputs'] ?? [],
					static fn(array $port): bool => array_key_exists('Outputs', $port)) !== [];
				if ($explicit && (!$structuralDraft || $issue['reason'] === 'UNKNOWN_FIELD'))
				{
					$result->addError($error);
				}
			}
			if (!$result->isSuccess())
			{
				return $result;
			}
			$candidate = $this->refresh($candidate, $definitions, $old);
			$shape = $this->validateUsageValues($candidate, $definitions);
			if (!$shape->isSuccess())
			{
				return $shape;
			}
			$hasUsages = array_filter(
				ActivityUsageAnalyzer::collectTemplateActivities($candidate),
				static fn(array $activity): bool => ($activity['Type'] ?? '') === 'NodeSubWorkflowActivity',
			) !== [];
			if (count($definitions) === 0 && !$hasUsages
				&& ($old[0]['Properties']['TemplateBlocks'] ?? []) === [])
			{
				if ($templateId > 0 && $mergeRegistry)
				{
					new IdReservationRegistry($templateId, $old, false);
				}

				return $result->setData(['template' => $candidate, 'warnings' => $warnings]);
			}
			// A structural draft reads the template context only to check an explicit output source.
			$valueContext = $structuralDraft ? null : $this->valueContext($templateId, $candidate, $context);
			$valueServices = [];
			foreach ($definitions as $definition)
			{
				$service = null;
				$draftLookup = null;
				if (!$structuralDraft)
				{
					$service = $this->buildValueService($valueContext, $definition->toArray());
					$valueServices[$definition->getId()] = $service;
				}
				foreach ($definition->getContract()['ControlOutputs'] as $port)
				{
					foreach (TemplateBlockOutputService::forPort($definition->getContract(), $port['Id']) as $id => $descriptor)
					{
						if ($structuralDraft && (!array_key_exists('Outputs', $port) || ($descriptor['Source'] ?? '') === ''))
						{
							continue;
						}
						if ($structuralDraft)
						{
							$valueContext ??= $this->valueContext($templateId, $candidate, $context);
							$draftLookup ??= $this->buildSourceLookup($valueContext, $definition->toArray(), true);
						}
						$resolved = $structuralDraft
							? $this->validateDraftOutputSource($descriptor['Source'], $id, $draftLookup)
							: $service->resolve($descriptor, [$id => $descriptor['Source']], $id);
						foreach ($resolved->getErrors() as $error)
						{
							$parameter = array_key_exists('Outputs', $port)
								? 'ControlOutputs.' . $port['Id'] . '.Outputs.' . $id . '.Source'
								: 'Outputs.' . $id . '.Source';
							$data = array_replace((array)$error->getCustomData(), [
								'definitionId' => $definition->getId(), 'portId' => $port['Id'],
								'fieldId' => $id, 'parameter' => $parameter,
							]);
							$result->addError(new Error($error->getMessage(), $error->getCode(), $data));
						}
					}
				}
			}
			if (!$result->isSuccess())
			{
				return $result;
			}
			$outerScope = $candidate;
			unset($outerScope[0]['Properties']['TemplateBlocks']);
			$scopeResult = $this->validateInputReferences($this->collectScopeActivities($outerScope), []);
			foreach ($definitions as $definition)
			{
				$scopeResult->addErrors($this->validateInputReferences(
					$this->collectScopeActivities($definition->getChildren()),
					$definition->getContract()['Inputs'],
				)->getErrors());
				$current = $definition->toArray();
				$previous = $old[0]['Properties']['TemplateBlocks'][$definition->getId()] ?? [];
				unset($current['Title'], $current['Description'], $previous['Title'], $previous['Description']);
				if ($structuralDraft && $current === $previous)
				{
					continue;
				}
				$availability = TemplateBlockInputService::validateAvailability($definition->toArray());
				foreach ($availability->getErrors() as $error)
				{
					if (!$structuralDraft || ($error->getCustomData()['reason'] ?? '') === 'UNKNOWN_FIELD')
					{
						$scopeResult->addError($error);
					}
				}
			}
			if (!$scopeResult->isSuccess())
			{
				return $scopeResult;
			}
			if (!$structuralDraft)
			{
				$service = $this->buildValueService($valueContext);
				$valueServices[''] = $service;
				foreach (ActivityUsageAnalyzer::collectTemplateActivities($candidate) as $usage)
				{
					if (($usage['Type'] ?? '') !== 'NodeSubWorkflowActivity')
					{
						continue;
					}
					foreach ($usage['Properties']['ConnectedInputPorts'] as $portId)
					{
						$values = TemplateBlockUsageValueService::forPort($usage['Properties'], $portId);
						$descriptors = TemplateBlockInputService::forMaterializedPort(
							$usage['Properties']['InputTypes'], $usage['Properties']['InputRules'], $portId,
						);
						foreach ($descriptors as $id => $descriptor)
						{
							$resolved = $service->resolve($descriptor, $values, $id);
							foreach ($resolved->getErrors() as $error)
							{
								$data = array_replace((array)$error->getCustomData(), [
									'usageId' => $usage['Name'], 'activityName' => $usage['Name'],
									'definitionId' => $usage['Properties']['DefinitionId'],
									'portId' => $portId, 'fieldId' => $id,
									'parameter' => TemplateBlockUsageValueService::parameter($usage['Properties'], $portId, $id),
								]);
								$result->addError(new Error($error->getMessage(), $error->getCode(), $data));
							}
						}
					}
				}
			}
			if (!$structuralDraft && count($definitions) > 0)
			{
				$result->addErrors($this->validateConsumers($candidate, $valueContext, $valueServices)->getErrors());
			}

			if ($result->isSuccess() && $templateId > 0 && $mergeRegistry
				&& (($old[0]['Properties']['TemplateBlocks'] ?? []) !== []
					|| ($candidate[0]['Properties']['TemplateBlocks'] ?? []) !== []))
			{
				(new IdReservationRegistry($templateId, $old))->merge($old, $candidate, $restoring);
			}
		}
		catch (\Throwable $exception)
		{
			if (!$exception instanceof \Bitrix\Main\ArgumentException)
			{
				throw $exception;
			}
			if (method_exists($exception, 'getErrors'))
			{
				foreach ($exception->getErrors() as $issue)
				{
					$result->addError(new Error($issue['message'], $issue['code'], $issue));
				}

				return $result;
			}
			$code = in_array($exception->getParameter(), ['Sources', 'Targets', 'Source'], true)
				? 'TemplateBlockEndpoint' : ($exception->getParameter() === 'Id'
					? 'TemplateBlockIdReservation' : 'TemplateBlockDefinition');
			$result->addError(new Error($exception->getMessage(), $code, [
				'code' => $code, 'parameter' => $exception->getParameter(),
			]));
		}

		return $result->setData(['template' => $candidate, 'warnings' => $warnings]);
	}

	/** Checks only the existence of shared inputs in the activity's own definition scope. */
	public function validateInputReferences(array $activities, array $inputs): Result
	{
		$result = new Result();
		foreach ($activities as &$activity)
		{
			unset($activity['Children']);
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity')
			{
				unset($activity['Properties']['InputRules']);
				if (isset($activity['Properties']['OutputRules'])
					&& !in_array(null, $activity['Properties']['OutputRules'], true))
				{
					unset($activity['Properties']['Outputs']);
				}
			}
		}
		unset($activity);
		foreach ((new DependencyCollector())->collectInputReferences($activities) as $reference)
		{
			$field = $reference['fieldId'];
			if (str_ends_with($field, '_printable'))
			{
				$field = substr($field, 0, -10);
			}
			$base = strstr($field, '.', true);
			if (!isset($inputs[$field]) && ($base === false || !isset($inputs[$base])))
			{
				$result->addError(new Error('Shared input is outside the activity scope',
					'TemplateBlockType', ['activityName' => $reference['activityName'],
						'fieldId' => $reference['fieldId'], 'parameter' => 'Properties', 'reason' => 'SCOPE']));
			}
		}

		return $result;
	}

	// Output IDs hold no dot, so a reference reads the output its field path starts with, as matchesField() does.
	private function readsOutput(array $references, array $outputs): bool
	{
		foreach ($references as [$object, $field])
		{
			$field = strtolower($field);
			if (str_ends_with($field, '_printable'))
			{
				$field = substr($field, 0, -10);
			}
			if (isset($outputs[strtolower($object)][explode('.', $field, 2)[0]]))
			{
				return true;
			}
		}

		return false;
	}

	private function validateConsumers(array $template, array $valueContext, array $valueServices): Result
	{
		$result = new Result();
		$references = [];
		$usages = [];
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $usage)
		{
			if (($usage['Type'] ?? '') === 'NodeSubWorkflowActivity')
			{
				foreach ($usage['Properties']['Outputs'] ?? [] as $id => $output)
				{
					$references[] = [$usage['Name'], $id, $usage['Properties']['DefinitionId'] ?? null];
				}
				$definitionId = $usage['Properties']['DefinitionId'] ?? null;
				if (is_string($definitionId) && $definitionId !== '')
				{
					$usages[$usage['Name']] = [$definitionId, array_keys($usage['Properties']['Outputs'] ?? [])];
				}
			}
		}
		$outputs = [];
		foreach ($references as [$object, $id])
		{
			$outputs[strtolower($object)][strtolower((string)$id)] = true;
		}
		$groups = [['activities' => $template, 'definition' => null]];
		foreach ($template[0]['Properties']['TemplateBlocks'] ?? [] as $definition)
		{
			$groups[] = ['activities' => $definition['Children'], 'definition' => $definition];
		}
		foreach ($groups as $group)
		{
			$service = $valueServices[$group['definition']['Id'] ?? ''];
			$authored = array_column($this->collectScopeActivities($group['activities']), 'Name');
			foreach (ActivityUsageAnalyzer::collectTemplateActivities($group['activities']) as $activity)
			{
				$properties = $activity['Properties'] ?? [];
				$affected = $group['definition'] !== null
					|| $this->readsOutput(ExpressionReferenceScanner::collectReferences($properties), $outputs);
				if (in_array($activity['Type'], ['NodeWorkflowActivity', 'NodeSubWorkflowActivity'], true))
				{
					continue;
				}
				$address = ['activityName' => $activity['Name']];
				if ($group['definition'] !== null)
				{
					$address['definitionId'] = $group['definition']['Id'];
				}
				// A materialized copy reads the inputs of its own usage; its authored original is checked in its group.
				$missing = in_array($activity['Name'], $authored, true)
					? $this->validateUsageFields($properties, $usages, $service, $address) : new Result();
				$result->addErrors($missing->getErrors());
				if (!$affected)
				{
					continue;
				}
				$configurator = \CBPActivity::createConfigurator($activity['Type'], $activity['Properties'] ?? [],
					$valueContext['documentType']);
				foreach ($configurator->getPropertiesMap() as $field => $descriptor)
				{
					$value = $activity['Properties'][$field] ?? null;
					if (!is_string($descriptor['Type'] ?? null) || $this->expressionValues($value) === []
						|| in_array((string)$field, $missing->getData(), true))
					{
						continue;
					}
					$errors = [];
					foreach ($this->expressionValues($value) as $expressionValue)
					{
						$consumerDescriptor = $descriptor;
						if (is_array($value) && is_string($expressionValue)
							&& !isset($value['object']))
						{
							$consumerDescriptor['Multiple'] = false;
						}
						$resolved = $service->resolve($consumerDescriptor, [$field => $expressionValue], $field);
						if (is_array($expressionValue) && !($resolved->getData()['isDynamic'] ?? false))
						{
							continue;
						}
						foreach ($resolved->getErrors() as $error)
						{
							$errors[] = [$error, $expressionValue];
						}
					}
					foreach ($errors as [$error, $expressionValue])
					{
						$data = ['activityName' => $activity['Name'], 'parameter' => $field,
							'code' => $error->getCode()];
						if ($group['definition'] !== null)
						{
							$data['definitionId'] = $group['definition']['Id'];
						}
						$owners = [];
						foreach ($references as [$object, $outputId, $definitionId])
						{
							if (ExpressionReferenceScanner::hasExactReference($expressionValue, $object, $outputId))
							{
								$owners[$object] = ['usageId' => $object, 'definitionId' => $definitionId];
							}
						}
						foreach ($owners === [] ? [[]] : $owners as $owner)
						{
							$result->addError(new Error($error->getMessage(), $error->getCode(), $owner + $data));
						}
					}
				}
			}
		}

		return $result;
	}

	/**
	 * A usage returns only the outputs of its definition, see ADDITIONAL_RESULT of NodeSubWorkflowActivity.
	 * Data: the parameters already refused, so the type check does not refuse them once more.
	 */
	private function validateUsageFields(
		array $properties, array $usages, TemplateBlockValueService $service, array $address,
	): Result
	{
		$result = new Result();
		$refused = [];
		foreach ($properties as $parameter => $value)
		{
			$parameter = (string)$parameter;
			foreach ($this->expressionValues($value) as $expressionValue)
			{
				// A reference pair is told from a literal list only by its type, which the type check knows.
				$expressions = is_string($expressionValue) ? \CBPActivity::findExpressions($expressionValue) : [];
				foreach ($expressions as $expression)
				{
					$object = (string)$expression['object'];
					$field = (string)$expression['field'];
					foreach ($usages as $usageId => [$definitionId, $outputs])
					{
						$declared = false;
						foreach ($outputs as $id)
						{
							$declared = $declared || ExpressionReferenceScanner::matchesField($field, (string)$id);
						}
						if ($declared || strcasecmp($object, (string)$usageId) !== 0
							|| isset($refused[$parameter][$usageId]))
						{
							continue;
						}
						$refused[$parameter][$usageId] = true;
						$binding = $service->resolve(['Type' => FieldType::STRING],
							[$parameter => '{=' . $object . ':' . $field . '}'], $parameter);
						foreach ($binding->getErrors() as $error)
						{
							$result->addError(new Error($error->getMessage(), $error->getCode(),
								['usageId' => $usageId, 'definitionId' => $definitionId]
								+ $address + ['parameter' => $parameter, 'code' => $error->getCode()]));
						}
					}
				}
			}
		}

		return $result->setData(array_map('strval', array_keys($refused)));
	}

	public function createValueService(
		int $templateId, array $template, array $context = [], ?array $definition = null,
	): TemplateBlockValueService
	{
		return $this->buildValueService($this->valueContext($templateId, $template, $context), $definition);
	}

	private function buildValueService(array $valueContext, ?array $definition = null): TemplateBlockValueService
	{
		return new TemplateBlockValueService($this->buildSourceLookup($valueContext, $definition),
			$valueContext['documentType']);
	}

	private function buildSourceLookup(
		array $valueContext, ?array $definition = null, bool $includeActivityProperties = false,
	): \Closure
	{
		$context = $valueContext['context'];
		$documentType = $valueContext['documentType'];
		$allActivities = $valueContext['universe'];
		$activities = $definition === null ? $valueContext['activities'] : array_column(
			ActivityUsageAnalyzer::collectTemplateActivities(
				$definition['Children']), null, 'Name');

		$documentFields = null;
		$activityProperties = [];
		$lookup = static function (array $source) use (
			$context, $documentType, $activities, $allActivities, $definition, $includeActivityProperties,
			&$documentFields, &$activityProperties,
		): array|false|null {
			$kind = $source[0];
			$maps = ['Variable' => 'VARIABLES', 'Constant' => 'CONSTANTS', 'Parameter' => 'PARAMETERS'];
			if (isset($maps[$kind]))
			{
				$descriptor = $context[$maps[$kind]][$source[1]] ?? false;
				// The engine knows the starter undeclared, see CBPActivity::getTemplatePropertyType().
				if ($descriptor === false && $kind === 'Parameter' && $source[1] === \CBPDocument::PARAM_TAGRET_USER)
				{
					return ['Type' => 'user'];
				}

				return $descriptor;
			}
			if ($kind === 'Document')
			{
				$documentFields ??= \CBPRuntime::getRuntime()->getService('DocumentService')->getDocumentFields($documentType);

				return TemplateBlockValueService::findDocumentField((array)$documentFields, $source[1]);
			}
			if ($kind === 'GlobalConst' || $kind === 'GlobalVar')
			{
				$class = $kind === 'GlobalConst' ? \Bitrix\Bizproc\Workflow\Type\GlobalConst::class
					: \Bitrix\Bizproc\Workflow\Type\GlobalVar::class;

				return $class::getVisibleById($source[1], $documentType) ?: false;
			}
			if ($kind === 'Activity')
			{
				if ($source[1] === 'TemplateBlockInput' && $definition !== null)
				{
					return $definition['Contract']['Inputs'][$source[2]] ?? false;
				}
				$activity = $activities[$source[1]] ?? null;
				if ($activity === null)
				{
					return isset($allActivities[$source[1]]) ? false : null;
				}
				$fields = ($activity['Type'] ?? '') === 'NodeSubWorkflowActivity'
					? $activity['Properties']['Outputs'] : \CBPRuntime::getRuntime()->getActivityReturnProperties($activity);

				// A returned property wins over a declared one, so the declarations are built only when it is absent.
				if ($includeActivityProperties && !isset($fields[$source[2]]))
				{
					if (!isset($activityProperties[$source[1]]))
					{
						$map = \CBPActivity::createConfigurator($activity['Type'], $activity['Properties'] ?? [], $documentType)
							->getPropertiesMap();
						// Read constructor declarations before any client properties can introduce arbitrary keys.
						$native = \CBPActivity::createInstance($activity['Type'], $activity['Name'], $activity);
						$activityProperties[$source[1]] = $map + ($native?->getPropertiesTypes() ?? [])
							+ array_fill_keys($native?->getRawPropertyNames() ?? [], []);
					}
					$fields += $activityProperties[$source[1]];
				}

				return $fields[$source[2]] ?? false;
			}
			if ($kind === 'System')
			{
				return \Bitrix\Bizproc\Workflow\Template\SystemValueCatalog::getValueType($source[1], $source[2])
					?? false;
			}

			return false;
		};
		$descriptors = [];

		return static function (array $source) use ($lookup, &$descriptors): array|false|null {
			$key = serialize($source);
			if (!array_key_exists($key, $descriptors))
			{
				$descriptors[$key] = $lookup($source);
			}

			return $descriptors[$key];
		};
	}

	private function validateDraftOutputSource(string $value, string $id, \Closure $lookup): Result
	{
		$expression = \CBPActivity::parseExpression($value);
		$source = SourceType::getObjectSourceType($expression['object'], $expression['field']);
		try
		{
			$descriptor = $lookup($source);
			if (!is_array($descriptor) && $source[0] === SourceType::Activity && str_contains($source[2], '.'))
			{
				[$base, $field] = explode('.', $source[2], 2);
				$descriptor = $lookup([$source[0], $source[1], $base]);
				if (is_array($descriptor) && ($descriptor['Type'] ?? '') === FieldType::DOCUMENT
					&& !\CBPHelper::getBool($descriptor['Multiple'] ?? false))
				{
					$documentType = is_array($descriptor['Default'] ?? null)
						? \CBPHelper::normalizeComplexDocumentId($descriptor['Default']) : null;
					$fields = $documentType === null ? [] : \CBPRuntime::getRuntime()->getService('DocumentService')
						->getDocumentFields($documentType);
					if (is_array($fields) && $fields !== [])
					{
						$descriptor = $fields[$field] ?? false;
					}
				}
			}
		}
		catch (\Throwable)
		{
			$descriptor = false;
		}
		$result = new Result();
		if (!is_array($descriptor))
		{
			$result->addError(new Error(Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_VALUE_BINDING', ['#INPUT#' => $id]),
				'TemplateBlockType', ['source' => 'present']));
		}

		return $result;
	}

	private function valueContext(int $templateId, array $template, array $context): array
	{
		$row = $templateId > 0
			? \Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable::getByPrimary($templateId, [
				'select' => ['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'PARAMETERS', 'VARIABLES', 'CONSTANTS'],
			])->fetch() ?: []
			: [];
		$draft = $templateId > 0
			? (new WriteBoundary())->readDraft($templateId)
			: [];
		$context += ($draft['TEMPLATE_DATA'] ?? []) + $row;
		$document = $row ?: $context;
		$documentType = is_array($document['DOCUMENT_TYPE'] ?? null) ? $document['DOCUMENT_TYPE'] : [];
		if (is_string($document['MODULE_ID'] ?? null) && is_string($document['ENTITY'] ?? null)
			&& is_string($document['DOCUMENT_TYPE'] ?? null))
		{
			$documentType = [$document['MODULE_ID'], $document['ENTITY'], $document['DOCUMENT_TYPE']];
		}
		$activities = array_column($this->collectScopeActivities($template), null, 'Name');
		$universe = array_column(
			ActivityUsageAnalyzer::collectTemplateActivities($template), null, 'Name');
		foreach ($template[0]['Properties']['TemplateBlocks'] ?? [] as $definition)
		{
			$universe += array_column(
				ActivityUsageAnalyzer::collectTemplateActivities(
					$definition['Children']), null, 'Name');
		}
		$universe['TemplateBlockInput'] = [];

		return compact('context', 'documentType', 'activities', 'universe');
	}

	private function collectScopeActivities(array $activities): array
	{
		$collected = [];
		foreach ($activities as $activity)
		{
			$collected[] = $activity;
			if (($activity['Type'] ?? '') !== 'NodeSubWorkflowActivity')
			{
				$collected = array_merge($collected, $this->collectScopeActivities($activity['Children'] ?? []));
			}
		}

		return $collected;
	}

	private function expressionValues(mixed $value): array
	{
		if (is_array($value))
		{
			if (array_is_list($value) && count($value) === 2
				&& is_string($value[0]) && is_string($value[1])
				&& !str_contains($value[0], '{=') && !str_contains($value[1], '{='))
			{
				return [$value];
			}
			if (is_string($value['object'] ?? null)
				&& is_string($value['fieldId'] ?? $value['field'] ?? null))
			{
				return ['{=' . $value['object'] . ':' . ($value['fieldId'] ?? $value['field']) . '}'];
			}
			$expressions = [];
			foreach ($value as $key => $item)
			{
				$expressions = array_merge($expressions,
					$this->expressionValues((string)$key), $this->expressionValues($item));
			}

			return $expressions;
		}

		return is_string($value) && \CBPActivity::findExpressions($value) !== [] ? [$value] : [];
	}

	private function validateUsageValues(
		array $template,
		?TemplateBlockDefinitionCollection $definitions = null,
	): Result
	{
		$result = new Result();
		$scopes = [$template];
		foreach ($template[0]['Properties']['TemplateBlocks'] ?? [] as $definition)
		{
			$scopes[] = $definition['Children'] ?? [];
		}
		foreach ($scopes as $activities)
		{
			foreach ($this->collectScopeActivities($activities) as $usage)
			{
				if (($usage['Type'] ?? '') !== 'NodeSubWorkflowActivity')
				{
					continue;
				}
				$properties = $usage['Properties'] ?? [];
				$id = $properties['DefinitionId'] ?? '';
				// A usage of a missing definition keeps its values for MaterializationError; no catalog to check them.
				$contract = $definitions?->get($id)?->getContract();
				$validation = $contract === null
					? TemplateBlockUsageValueService::validateShape($properties)
					: TemplateBlockUsageValueService::validate($properties, $contract);
				foreach ($validation->getErrors() as $error)
				{
					$result->addError(new Error($error->getMessage(), $error->getCode(), [
						'usageId' => $usage['Name'], 'activityName' => $usage['Name'], 'definitionId' => $id,
					] + $error->getCustomData()));
				}
			}
		}

		return $result;
	}

	private function refresh(
		array $activities,
		TemplateBlockDefinitionCollection $definitions,
		array $old,
		?array $ownerLinks = null,
	): array
	{
		foreach ($activities as &$activity)
		{
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity')
			{
				$id = $activity['Properties']['DefinitionId'] ?? '';
				$definition = $definitions->get($id);
				$oldContract = $old[0]['Properties']['TemplateBlocks'][$id]['Contract'] ?? [];
				$deleted = array_diff(array_keys($oldContract['Inputs'] ?? []),
					array_keys($definition?->getContract()['Inputs'] ?? []));
				foreach ($deleted as $field)
				{
					unset($activity['Properties']['InputValues'][$field]);
					foreach ($activity['Properties']['InputValuesByPort'] ?? [] as $portId => $values)
					{
						unset($activity['Properties']['InputValuesByPort'][$portId][$field]);
					}
				}
				$deletedPorts = array_diff(array_column($oldContract['ControlInputs'] ?? [], 'Id'),
					array_column($definition?->getContract()['ControlInputs'] ?? [], 'Id'));
				foreach ($deletedPorts as $portId)
				{
					unset($activity['Properties']['InputValuesByPort'][$portId]);
				}
				$connectedPorts = $ownerLinks === null
					? array_column($definition?->getContract()['ControlInputs'] ?? [], 'Id')
					: TemplateBlockInputService::connectedPorts($ownerLinks, $activity['Name']);
				$activity = (new TemplateBlockMaterializer())->materialize($activity, $definition, $connectedPorts);
			}
			elseif (is_array($activity['Children'] ?? null))
			{
				$activity['Children'] = $this->refresh(
					$activity['Children'], $definitions, $old, $activity['Properties']['Links'] ?? null,
				);
			}
		}
		unset($activity);

		return $activities;
	}
}
