<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Command\Activity\Complex;

use Bitrix\Bizproc\Activity\ReturnPropertiesResolver;
use Bitrix\Bizproc\Automation\Helper;
use Bitrix\Bizproc\Internal\Entity\Port\PortType;
use Bitrix\Bizproc\Internal\Service\Activity\ComplexActivityService;
use Bitrix\Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider;
use Bitrix\Bizproc\Internal\Service\Container as BizprocContainer;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterAdditionalResultProvider;
use Bitrix\Bizproc\Public\Activity\Structure\FlowDirectedActivity;
use Bitrix\Bizproc\Public\Service\Activity\ActivityNameGeneratorService;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\PortRuleDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\ActionExpressionDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\BaseSettingsExpressionDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\ConditionExpressionDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\ConstructionDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\LoopExpressionDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\OutputExpressionDto;
use Bitrix\BizprocDesigner\Infrastructure\Enum\ConstructionType;
use Bitrix\BizprocDesigner\Internal\Command\AbstractCommand;
use Bitrix\BizprocDesigner\Internal\Entity\ActivityData;
use Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsPayload;
use Bitrix\BizprocDesigner\Internal\Service\Activity\ConditionConstructionConverter;
use Bitrix\BizprocDesigner\Internal\Service\Activity\LoopActivityData;
use Bitrix\BizprocDesigner\Internal\Service\NodeFilter\FilterSettingsBuilder;
use Bitrix\BizprocDesigner\Internal\Trait\NodeActionResolver;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Error;
use Bitrix\Main\DI;

class ConvertRuleCommand extends AbstractCommand
{
	use NodeActionResolver;

	/**
	 * Codes of the two refusals that say a container was left unfinished. The save path answers them by
	 * marking the node with the block they name, which is what the publication then reports
	 * ({@see \Bitrix\Bizproc\Public\Activity\BaseComplexActivity::validateProperties()}).
	 */
	public const ERR_RULES_NOT_FILLED = 'ERR-RULES-NOT-FILLED';
	public const ERR_RELATION_RULES_NOT_FILLED = 'ERR-RELATION-RULES-NOT-FILLED';

	private const FILTER_RETURN_PROPERTIES_MAP = 'FilterReturnPropertiesMap';
	private const RELATION_RETURN_PROPERTIES_MAP = 'RelationReturnPropertiesMap';
	private const TARGET_FILTER_ID_PROPERTY = 'TargetFilterId';
	private const FILTER_RESULT_ALL_SUFFIX = '_all';
	private const RELATION_PACKAGE_SETTING = 'relationPackage';
	private const RELATION_SOURCE_ACTIVITY = 'SourceActivity';
	private const RELATION_SOURCE_PROPERTY = 'SourceProperty';

	/**
	 * C-OUTCOMES: the service check a rule of a node choosing its exit by the outcome starts with, the
	 * returns of the node it reads, and the outcome of a step closed without any executor.
	 */
	private const OUTCOME_CHECK_TITLE = 'TaskNodeOutcomeCheck';
	private const OUTCOME_SELECTED_BUTTON_FIELD = 'SelectedButtonId';
	private const OUTCOME_NO_EXECUTORS_FIELD = 'NoExecutors';
	private const OUTCOME_NO_EXECUTORS = '@noExecutors';
	// the code of the equality operator of a bizproc condition (Bitrix\Bizproc\Activity\Enum\Operator::Equal)
	private const OPERATOR_EQUAL = '=';

	private ActivityNameGeneratorService $nameGeneratorService;
	private ConditionConstructionConverter $conditionConverter;

	private array $childrenActivities = [];
	private array $inputNames = [];
	private array $outputNames = [];
	private array $links = [];
	private array $filterSettings = [];
	private array $filterReturnProperties = [];
	private array $relationReturnProperties = [];

	/**
	 * Relation package entries in the order the traversal reached them, before their ids are handed out.
	 * Every entry carries the kind of its source, the one ALG-03 selects by
	 * ({@see self::selectRelationReturnPropertySources()}).
	 *
	 * @var list<array{
	 *     portId: string,
	 *     fromBaseSettings: bool,
	 *     sourceActivity: string,
	 *     sourceProperty: string,
	 *     property: array,
	 * }>
	 */
	private array $pendingRelationReturnProperties = [];
	private array $occupiedReturnPropertyIds = [];
	private array $nextReturnPropertySuffixes = [];

	/**
	 * The filter projections of this conversion as a wire list, each entry carrying its `Id`. Only the
	 * filters - the package the node publishes is composed in {@see self::composeReturnProperties()}.
	 */
	private array $filterReturnPropertyList = [];
	private array $filterReturnPropertyIndexes = [];

	/**
	 * Accumulated Properties from BASE_SETTINGS constructions.
	 * Merged into the host activity's Properties during execute().
	 * Variant A: base-settings are not a child activity and do not appear in Links.
	 */
	private array $baseSettingsProperties = [];

	/**
	 * Condition entries of a node that keeps its condition in a property of its own instead of a child
	 * branching activity. Written into the host Properties during execute().
	 *
	 * A single condition group fills it, from wherever among the containers and cards of the node that
	 * group arrived: the property is one flat list and holds no alternatives, so a second group - a second
	 * `condition:if`, in the same card or in another one - is rejected by
	 * {@see self::validateSingleConditionGroup()} instead of being accumulated into the first.
	 */
	private array $nodeConditionEntries = [];

	private ?bool $conditionBelongsToNodeProperty = null;

	private ?bool $outputByOutcome = null;

	private ?LoopActivityData $loopActivityData = null;

	/**
	 * @param ActivityData $activity
	 * @param array<string, PortRuleDto> $portRuleDtoDictionary
	 * @param array $documentType
	 * @param array<string, PortRuleDto> $relationPortRuleDtoDictionary
	 */
	public function __construct(
		public ActivityData $activity,
		public array $portRuleDtoDictionary,
		public array $documentType,
		public array $relationPortRuleDtoDictionary = [],
	) {
		$this->nameGeneratorService = DI\ServiceLocator::getInstance()
			->get('bizproc.service.activity.nameGenerator')
		;
		$this->conditionConverter = new ConditionConstructionConverter();
	}

	protected function beforeRun(): void
	{
		Loader::requireModule('bizproc');
		parent::beforeRun();
	}

	protected function validate(): bool
	{
		$containerDuplicateError = $this->findSecondBaseSettingsOfAContainer();
		if ($containerDuplicateError !== null)
		{
			$this->errors[] = $containerDuplicateError;

			return false;
		}

		// TEMPORARY, and deleted as a whole: this block and the method it calls go together, and nothing
		// else has to move with them. See the docblock of the method for the condition of the removal.
		$nodeRulesDuplicateError = $this->findSecondBaseSettingsOfTheNodeRules();
		if ($nodeRulesDuplicateError !== null)
		{
			$this->errors[] = $nodeRulesDuplicateError;

			return false;
		}

		foreach ($this->portRuleDtoDictionary as $containerKey => $portRule)
		{
			// The portless container is bound by the allowlist on top of the usual catalog-based checks.
			$allowedConstructionTypes = $this->isPortlessRuleContainer($containerKey, $portRule)
				? ValidateSingleRuleCommand::PORTLESS_RULE_CONSTRUCTION_TYPES
				: null;

			$result = (new ValidateSingleRuleCommand(
				portRuleDto: $portRule,
				activityType: $this->activity->type,
				documentType: $this->documentType,
				allowedConstructionTypes: $allowedConstructionTypes,
				activityProperties: $this->activity->properties,
			))->run();
			if (!$result instanceof ValidateSingleRuleCommandResult)
			{
				return false;
			}

			if (!$result->isFilled)
			{
				$this->errors[] = new Error(
					'Rules are not filled for port: ' . $containerKey,
					self::ERR_RULES_NOT_FILLED,
				);
				// The refusals of the rules themselves, each addressed to its construction, go along with it.
				array_push($this->errors, ...$result->getErrors());

				return false;
			}
		}

		foreach ($this->relationPortRuleDtoDictionary as $portId => $portRule)
		{
			// No activityType: the relation action lives outside the node's actionDictionary, so the
			// capability catalog would reject valid relation cards with ERR-ACTION-NOT-IN-CATALOG.
			// The construction-type allowlist stands in for the catalog block check, and the action
			// itself is matched against the node's declared relation action in the controller.
			$result = (new ValidateSingleRuleCommand(
				portRuleDto: $portRule,
				allowedConstructionTypes: ValidateSingleRuleCommand::RELATION_PORT_CONSTRUCTION_TYPES,
				isRelationPort: true,
			))->run();
			if (!$result instanceof ValidateSingleRuleCommandResult)
			{
				return false;
			}

			if (!$result->isFilled)
			{
				$this->errors[] = new Error(
					'Rules are not filled for relation port: ' . $portId,
					self::ERR_RELATION_RULES_NOT_FILLED,
				);
				// The refusals of the rules themselves, each addressed to its construction, go along with it.
				array_push($this->errors, ...$result->getErrors());

				return false;
			}
		}

		return $this->validateSingleConditionGroup();
	}

	/**
	 * A node that keeps its condition in a property of its own carries exactly one condition group there.
	 * A complex node gives every `condition:if` a branching activity of its own, and their chain is the
	 * conjunction of the groups; the property is one flat list ({@see \CBPMixedCondition}), where a run
	 * joined by `1` is a disjunct, so a conjunction of two groups has no faithful form in it. Rejected and
	 * not merged: merging holds only while no group carries a `condition:or`.
	 */
	private function validateSingleConditionGroup(): bool
	{
		$conditionGroupCount = 0;
		foreach ([$this->portRuleDtoDictionary, $this->relationPortRuleDtoDictionary] as $portRuleDictionary)
		{
			foreach ($portRuleDictionary as $portRule)
			{
				if (!$portRule instanceof PortRuleDto)
				{
					continue;
				}

				foreach ($portRule->rules as $rule)
				{
					foreach ($rule->constructions as $construction)
					{
						if ($construction->constructionType === ConstructionType::IF_CONDITION)
						{
							$conditionGroupCount++;
						}
					}
				}
			}
		}

		// The descriptor is asked only when there is a second group to judge: a node without one is not
		// affected by the address of its condition at all.
		if ($conditionGroupCount < 2 || !$this->conditionBelongsToNodeProperty())
		{
			return true;
		}

		$this->errors[] = new Error(
			Loc::getMessage('BIZPROCDESIGNER_COMMAND_CONVERT_RULE_NODE_CONDITION_SECOND_GROUP')
				?? 'Only one condition group is allowed for this node.',
			'ERR-NODE-CONDITION-SECOND-GROUP',
		);

		return false;
	}

	/**
	 * @return Result|ConvertRuleCommandResult
	 */
	protected function execute(): Result|ConvertRuleCommandResult
	{
		$this->initializeOccupiedReturnPropertyIds();
		$this->loopActivityData = new LoopActivityData(
			$this->nameGeneratorService,
			[...$this->portRuleDtoDictionary, ...$this->relationPortRuleDtoDictionary],
			[$this->activity->name],
		);

		foreach ($this->portRuleDtoDictionary as $containerKey => $portRule)
		{
			if (!$portRule instanceof PortRuleDto)
			{
				continue;
			}

			$this->processRuleCollection(
				$portRule,
				containerKey: $containerKey,
				isPortless: $this->isPortlessRuleContainer($containerKey, $portRule),
			);
		}

		foreach ($this->relationPortRuleDtoDictionary as $containerKey => $portRule)
		{
			if (!$portRule instanceof PortRuleDto)
			{
				continue;
			}

			$this->processRuleCollection(
				$portRule,
				containerKey: $containerKey,
				isPortless: false,
				relationPortId: (string)$portRule->portId,
			);
		}

		// Deferred until every filter of the node has claimed its own id: a relation id is derived from the
		// identity of its source and must not take an id the node already publishes.
		$this->assignRelationReturnPropertyIds();

		$activity = $this->activity->toArray();

		$activity['Children'] = $this->childrenActivities;
		$activity['Properties'] = [
			...$activity['Properties'],
			// Merge base-settings properties before standard routing keys (Variant A).
			// BASE_SETTINGS constructions are host-merged: no child activity, no Links entry.
			...$this->baseSettingsProperties,
			...[
				'InputNames' => $this->inputNames,
				'OutputNames' => $this->outputNames,
				'Links' => $this->links,
			],
		];

		if (!empty($this->filterSettings))
		{
			$activity['Properties']['FilterSettings'] = $this->filterSettings;
		}
		else
		{
			unset($activity['Properties']['FilterSettings']);
		}

		if (!empty($this->filterReturnProperties))
		{
			$activity['Properties'][self::FILTER_RETURN_PROPERTIES_MAP] = $this->filterReturnProperties;
		}
		else
		{
			unset($activity['Properties'][self::FILTER_RETURN_PROPERTIES_MAP]);
		}

		if (!empty($this->relationReturnProperties))
		{
			$activity['Properties'][self::RELATION_RETURN_PROPERTIES_MAP] = $this->relationReturnProperties;
		}
		else
		{
			unset($activity['Properties'][self::RELATION_RETURN_PROPERTIES_MAP]);
		}

		// After the properties are assembled: the package of the node is read from them.
		$activity['ReturnProperties'] = $this->composeReturnProperties($activity);

		// An empty condition removes the key instead of storing an empty list, so a node whose condition was
		// cleared stays indistinguishable from a node that never had one.
		if ($this->nodeConditionEntries !== [])
		{
			$activity['Properties'][UnifiedPanelDescriptorProvider::CONDITION_PROPERTY]
				= $this->unConvertNodeCondition();
		}
		else
		{
			unset($activity['Properties'][UnifiedPanelDescriptorProvider::CONDITION_PROPERTY]);
		}

		return new ConvertRuleCommandResult(ActivityData::createFromArray($activity));
	}

	/**
	 * Assemble one rules container: the child activities its constructions become, the links chaining them,
	 * the properties of the host node the childless constructions serialize into, and the start of every
	 * rule chain of the container.
	 *
	 * One assembly serves both kinds of container. Being portless changes only two things: what the
	 * constructions of a node the unified panel serves are allowed to become - its base settings are
	 * host-merged and never a proxy child, its condition is always the property of the node - and how the
	 * starts of its chains are addressed ({@see self::registerInputNames()}).
	 *
	 * @param string|int $containerKey Key the container arrived under, the fallback of a container naming no
	 *     `portId` ({@see self::resolveLogicalInputKey()}).
	 * @param bool $isPortless Whether this is the reserved container of a node without input ports.
	 */
	private function processRuleCollection(
		PortRuleDto $portRuleCollection,
		string|int $containerKey,
		bool $isPortless,
		?string $relationPortId = null,
	): void
	{
		/** @var list<ActivityData> $inputActivities */
		$inputActivities = [];

		foreach ($portRuleCollection->rules as $rule)
		{
			$hostChain = new RuleChildChain();
			// Every construction below the loop of the group is a child of the loop instead of the host.
			$chain = $hostChain;
			$loop = null;
			$previousFilterId = null;

			$constructions = $rule->constructions;
			if ($relationPortId === null)
			{
				$outcomes = $this->findRuleOutcomes($constructions);
				if ($outcomes !== [])
				{
					$hostChain->append($this->makeOutcomeCheck($outcomes));
				}
			}

			foreach ($constructions as $position => $construction)
			{
				/** @var ?ActivityData $currentActivity */
				$currentActivity = null;

				$expression = $construction->expression;
				if (
					$construction->constructionType === ConstructionType::FILTER
					&& $expression instanceof ActionExpressionDto
				)
				{
					$previousFilterId
						= $this->processFilterConstruction($construction, $expression, $previousFilterId)
						?? $previousFilterId;

					continue;
				}

				if (
					$construction->constructionType === ConstructionType::BASE_SETTINGS
					&& $expression instanceof BaseSettingsExpressionDto
				)
				{
					$backingActivityType = (string)($expression->activityData['Type'] ?? '');
					// Whose form it is comes first: a class able to serve as an action is still the node
					// itself when the payload carries the very class of the host.
					$isNodeActionBaseSettings =
						!$this->isHostOwnBaseSettings($expression, $backingActivityType, $this->activity->type)
						&& $this->isNodeActionBaseSettings($expression, $backingActivityType)
					;

					// The base settings of a node the unified panel serves arrive bound to no node-action,
					// and those are the only ones the reserved container carries: a construction bound to
					// one describes the settings of another activity, and merging its Properties into the
					// host would overwrite properties of the node itself (Document of a field-changed
					// trigger, say). It is dropped here, exactly as before the container started building
					// children.
					if ($isPortless && $isNodeActionBaseSettings)
					{
						continue;
					}

					// Node-action proxy: base-settings bound to a node-action is converted into a
					// CHILD activity, exactly like an ActionExpressionDto. It sets $currentActivity
					// and falls through to the shared child-linking block below.
					if ($isNodeActionBaseSettings)
					{
						// A form the user never filled carries nothing but the host-metadata keys, and the
						// child built from it would reject the node on its own validateProperties().
						if (BaseSettingsPayload::isFormEmpty($expression))
						{
							continue;
						}

						$currentActivity = ActivityData::createFromArray(
							$this->prepareActionActivityData(
								$expression->activityData ?? [],
								$expression->document,
								$expression->auxPortId,
							),
						);
					}
					else
					{
						// Host-merged construction (Variant A): extract Properties from activityData and
						// merge into host activity Properties. Does NOT create a child activity, does NOT
						// add to Links, does NOT set inputActivity.
						$this->mergeBaseSettingsProperties($expression);

						continue;
					}
				}

				if ($expression instanceof ActionExpressionDto)
				{
					$currentActivity = ActivityData::createFromArray(
						$this->prepareActionActivityData(
							$expression->activityData ?? [],
							$expression->document,
							$expression->auxPortId,
						),
					);
				}

				if (
					$construction->constructionType === ConstructionType::IF_CONDITION
					&& $expression instanceof ConditionExpressionDto
				)
				{
					// Same entries either way, only the address they are put at differs. The address stays
					// the descriptor's to decide for the reserved container too: its key is matched against
					// no port, so it may arrive for a complex node as well, whose property would gate the
					// node together with its children (isNodeConditionMet()).
					if ($this->conditionBelongsToNodeProperty())
					{
						$this->collectNodeCondition((int)$position, $constructions);

						continue;
					}

					// The condition of a node owning the reserved container is that property and nothing
					// else, so a group arriving here is one of a node of another kind - dropped instead of
					// becoming a branch of its own, exactly as before the container started building
					// children.
					if ($isPortless)
					{
						continue;
					}

					$currentActivity = $this->processIfConditionExpression((int)$position, $constructions);
				}

				if ($construction->constructionType === ConstructionType::LOOP && $expression instanceof LoopExpressionDto)
				{
					// A second loop of a group is refused by the validation; a payload bypassing it gets one.
					if ($loop === null)
					{
						$loop = $this->startLoop($expression, $hostChain);
						$chain = $loop['body'];
					}

					continue;
				}

				if ($expression instanceof OutputExpressionDto)
				{
					$outputActivity = $loop['activity'] ?? $hostChain->getLast();
					if (!$outputActivity)
					{
						$outputActivity = $this->makeStubOutputActivity();
						$hostChain->add($outputActivity);
					}

					$this->processOutputExpression($expression, $outputActivity);

					break;
				}

				if ($currentActivity)
				{
					if ($relationPortId !== null)
					{
						$this->registerRelationReturnProperties(
							$relationPortId,
							$currentActivity,
							fromBaseSettings: $construction->constructionType === ConstructionType::BASE_SETTINGS,
						);
					}

					$chain->append($currentActivity);
				}
			}

			if ($loop !== null)
			{
				$this->finishLoop($loop, $hostChain);
			}

			$this->childrenActivities = [...$this->childrenActivities, ...$hostChain->getChildren()];
			$this->links = [...$this->links, ...$hostChain->getLinks()];

			if ($hostChain->getFirst())
			{
				$inputActivities[] = $hostChain->getFirst();
			}
		}

		$this->registerInputNames(
			$this->resolveLogicalInputKey($containerKey, $portRuleCollection, $isPortless),
			$inputActivities,
		);
	}

	/**
	 * TPL-02: the start of every rule chain of the container, written into `InputNames` of the host node.
	 *
	 * A container addressed to an input port names its chains by the number of that port; the reserved
	 * container of a node without input ports has no such number and keeps them under its own reserved key
	 * ({@see ComplexActivityService::PORTLESS_RULES_KEY}), the very key that addresses the container itself.
	 * A container that built no chain writes no entry at all: an absent key is what "no children" is.
	 *
	 * @param string|int $inputKey Logical input the container names ({@see self::resolveLogicalInputKey()}).
	 * @param list<ActivityData> $inputActivities First activity of every rule chain of the container.
	 */
	private function registerInputNames(
		string|int $inputKey,
		array $inputActivities,
	): void
	{
		$inputNameRefs = [];
		foreach ($inputActivities as $inputActivity)
		{
			// Every rule chain is entered through input port 0 of its own first activity, so the suffix
			// is a fixed i0 and never repeats the number of the outer host port.
			$inputNameRefs[] = $inputActivity->name
				. FlowDirectedActivity::LINK_DELIMITER
				. PortType::Input->value
				. '0';
		}

		if ($inputNameRefs === [])
		{
			return;
		}

		// Wire the input of every rule of the container, not just the first one, so multi-rule switch nodes
		// and multi-rule CRM-complex inputs do not lose part of their input binding on assembly and
		// round-trip. A single-rule container keeps a scalar entry and a multi-rule one carries the list of
		// all rule inputs; both the complex-node runtime (BaseComplexActivity::getStartActivityNames) and
		// the one of a node served by the unified panel (CBPActivity::getStartActivityNames) normalise
		// either shape.
		$this->inputNames[$inputKey] = count($inputNameRefs) === 1
			? $inputNameRefs[0]
			: $inputNameRefs;
	}

	/**
	 * The logical input a rules container names, and the single answer both the checks of ALG-01 and the
	 * routing of the conversion ask for. Containers are never resolved against the real ports of the node,
	 * so one and the same input arrives spelled in more than one way - `i0`, `port-0`, the bare key of the
	 * dictionary - and only a canonical key makes the uniqueness of an input and the addressing of its chain
	 * agree.
	 *
	 * The reserved container of a node without input ports keeps its own key instead of a number: it is not
	 * a port at all, and canonicalising `n0` into a number would merge it with input `0`.
	 *
	 * Which container is that reserved one is the caller's answer and not this method's: reading it off the
	 * spelling ({@see self::isPortlessRuleContainer()}) is sound for the containers of the rules alone. A
	 * relation is an input of its own however it is spelled, so a relation naming the reserved key would
	 * otherwise be given it and take the chain of the container of the node away from it.
	 *
	 * @param bool $isPortless Whether the container is the reserved one of a node without input ports.
	 */
	private function resolveLogicalInputKey(
		string|int $containerKey,
		mixed $portRule,
		bool $isPortless,
	): string|int
	{
		if ($isPortless)
		{
			return ComplexActivityService::PORTLESS_RULES_KEY;
		}

		$portId = $portRule instanceof PortRuleDto ? $portRule->portId : '';

		return (int)preg_replace('/\D+/', '', $portId === '' ? (string)$containerKey : $portId);
	}

	/**
	 * ALG-01, the permanent half: one input carries at most one general-settings block. An input is an input
	 * whichever kind it is - a rules port, a relation port, the reserved container of a node without input
	 * ports - and the rule is one and the same for all of them. Branching by the kind of container here is
	 * what would turn the future rules fix from deleting {@see self::findSecondBaseSettingsOfTheNodeRules()}
	 * into rewriting this.
	 *
	 * The node as a whole is none of this rule's business: two inputs each carrying a block are valid.
	 * Uniqueness inside one card is answered before this, by
	 * {@see ValidateSingleRuleCommand::validateConstructions()}; this is the answer for a card and its
	 * neighbours in one container.
	 *
	 * The containers of the rules answer by the logical input they name and not by the key or the spelling
	 * they arrived under ({@see self::resolveLogicalInputKey()}): two keys carrying the same `portId`, and
	 * two spellings of one port alike, are one and the same input, and the blocks they hold are the blocks
	 * of that input. Relation containers are keyed by their own port and keep being counted one by one.
	 */
	private function findSecondBaseSettingsOfAContainer(): ?Error
	{
		$counts = [];
		foreach ($this->collectOrdinaryBaseSettingsByPortId() as $blocksOfInput)
		{
			$counts[] = count($blocksOfInput);
		}

		foreach ($this->relationPortRuleDtoDictionary as $portRule)
		{
			$counts[] = $this->countBaseSettingsConstructions($portRule);
		}

		foreach ($counts as $count)
		{
			if ($count > 1)
			{
				return new Error(
					'Only one base-settings construction is allowed per input.',
					'ERR-BASE-SETTINGS-CONTAINER-DUPLICATE',
				);
			}
		}

		return null;
	}

	/**
	 * ALG-01, the temporary half: the host-merged blocks of the rules of a node share one place to be
	 * written to, so a second one of them is refused.
	 *
	 * It exists because of how the rules store such a block and for no other reason: a host-merged block
	 * goes into the properties of the node ({@see self::mergeBaseSettingsProperties()}), and those are one
	 * flat set - a second block would write over the first instead of living beside it. A block bound to a
	 * node-action is written nowhere near them: it becomes a child activity of its own input, entered
	 * through the `InputNames` entry of that input ({@see self::processRuleCollection()}), exactly the way a
	 * block of a relation input already works. Blocks that are all bound therefore collide over nothing, and
	 * the restriction has nothing to say about them.
	 *
	 * The binding is read by the very resolver the conversion reads it by
	 * ({@see self::isNodeActionBaseSettings()}), so the two never disagree about which route a block takes.
	 * Whether the action a block names is one this node may carry is not answered here at all: the payload
	 * guard and the node catalog answer it right after, in {@see ValidateSingleRuleCommand}, and a forged
	 * binding is refused there instead of being admitted by this relaxation.
	 *
	 * Relations store their blocks inside the relation record, one per input, which is why this must not
	 * look at them at all: seeing a block of a relation here would let it forbid the block of the rules
	 * (AC-013).
	 *
	 * The reserved container of a node without input ports is the one place where being bound buys nothing:
	 * such a block is dropped by the conversion instead of becoming a child of anything, so it is never the
	 * block that lives beside the others and a set holding it keeps the refusal it had before.
	 *
	 * **Condition of removal:** the rules start storing the host-merged block per input, the way relations
	 * already do. Then this method and its call are deleted, along with the error code and the phrase behind
	 * it, and nothing else on the server changes - {@see self::findSecondBaseSettingsOfAContainer()} already
	 * says everything that remains true.
	 */
	private function findSecondBaseSettingsOfTheNodeRules(): ?Error
	{
		$blocksByInput = $this->collectOrdinaryBaseSettingsByPortId();

		$total = 0;
		foreach ($blocksByInput as $blocksOfInput)
		{
			$total += count($blocksOfInput);
		}

		if ($total <= 1)
		{
			return null;
		}

		foreach ($blocksByInput as $inputKey => $blocksOfInput)
		{
			// A block of the reserved container is never routed anywhere: bound to a node-action it is
			// dropped by the conversion ({@see self::processRuleCollection()}), so it cannot be the block
			// that lives beside the others, and a set holding it keeps the refusal it has always had.
			$isRoutedInput = (string)$inputKey !== ComplexActivityService::PORTLESS_RULES_KEY;

			foreach ($blocksOfInput as $block)
			{
				$backingActivityType = (string)($block?->activityData['Type'] ?? '');

				// Whose form it is comes first, exactly as the conversion reads it
				// ({@see self::processRuleCollection()}): a payload carrying the class of the host is the
				// node's own form and is host-merged, so it stays the block this refusal is about however
				// its class is able to serve as an action.
				if (
					$isRoutedInput
					&& $block !== null
					&& !$this->isHostOwnBaseSettings($block, $backingActivityType, $this->activity->type)
					&& $this->isNodeActionBaseSettings($block, $backingActivityType)
				)
				{
					continue;
				}

				return new Error(
					Loc::getMessage(
						'BIZPROCDESIGNER_COMMAND_CONVERT_RULE_BASE_SETTINGS_NODE_DUPLICATE',
					) ?? 'Only one base-settings construction is allowed across the rules of a node.',
					'ERR-BASE-SETTINGS-NODE-DUPLICATE',
				);
			}
		}

		return null;
	}

	/**
	 * The general-settings blocks of the rules of the node, grouped by the logical input their container
	 * names ({@see self::resolveLogicalInputKey()}) - the very key the conversion routes that input by, so
	 * two spellings of one port are one input here as well as there.
	 *
	 * An entry is the expression of a block, or null when the construction carries no base-settings
	 * expression at all - such a payload names no binding and is read as bound to nothing.
	 *
	 * @return array<string|int, list<BaseSettingsExpressionDto|null>>
	 */
	private function collectOrdinaryBaseSettingsByPortId(): array
	{
		$blocksByPortId = [];
		foreach ($this->portRuleDtoDictionary as $containerKey => $portRule)
		{
			if (!$portRule instanceof PortRuleDto)
			{
				continue;
			}

			// Containers of the rules alone are walked here, and the reserved one of a node without input
			// ports is among them: its own spelling is what names it, exactly as before.
			$inputKey = $this->resolveLogicalInputKey(
				$containerKey,
				$portRule,
				$this->isPortlessRuleContainer($containerKey, $portRule),
			);

			foreach ($portRule->rules as $rule)
			{
				foreach ($rule->constructions as $construction)
				{
					if ($construction->constructionType !== ConstructionType::BASE_SETTINGS)
					{
						continue;
					}

					$expression = $construction->expression;
					$blocksByPortId[$inputKey][] = $expression instanceof BaseSettingsExpressionDto
						? $expression
						: null
					;
				}
			}
		}

		return $blocksByPortId;
	}

	private function countBaseSettingsConstructions(mixed $portRule): int
	{
		if (!$portRule instanceof PortRuleDto)
		{
			return 0;
		}

		$count = 0;
		foreach ($portRule->rules as $rule)
		{
			foreach ($rule->constructions as $construction)
			{
				if ($construction->constructionType === ConstructionType::BASE_SETTINGS)
				{
					$count++;
				}
			}
		}

		return $count;
	}

	/**
	 * Whether a rules container is the reserved one of a node without input ports. The key and the `portId`
	 * of the payload carry the same name, so either answers; neither is resolved against the real ports.
	 */
	private function isPortlessRuleContainer(string|int $containerKey, mixed $portRule): bool
	{
		if ((string)$containerKey === ComplexActivityService::PORTLESS_RULES_KEY)
		{
			return true;
		}

		return $portRule instanceof PortRuleDto
			&& $portRule->portId === ComplexActivityService::PORTLESS_RULES_KEY;
	}

	/**
	 * Serialize one filter construction into the host-level filter settings and its return properties.
	 *
	 * @return string|null Id of the registered filter, becoming the source of the next filter of the
	 *     chain; the id of the previous filter when the registered one draws on an external source and
	 *     stays out of the chain; null when the construction carries no filter backing activity and
	 *     registers nothing.
	 */
	private function processFilterConstruction(
		ConstructionDto $construction,
		ActionExpressionDto $expression,
		?string $previousFilterId,
	): ?string
	{
		$filterSettings = (new FilterSettingsBuilder())->build(
			$expression->activityData ?? [],
			$construction->id,
			$previousFilterId,
		);
		if ($filterSettings === null)
		{
			return null;
		}

		$this->filterSettings[] = $filterSettings;

		$filterReturnProperty = $this->extractFilterReturnProperty($expression, $filterSettings['id']);
		if ($filterReturnProperty !== null)
		{
			$this->registerFilterReturnProperty($filterSettings['id'], $filterReturnProperty);
		}

		return isset($filterSettings['targetEntityKey']) ? $previousFilterId : $filterSettings['id'];
	}

	/**
	 * Merge Properties from a BASE_SETTINGS expression into the host activity's Properties accumulator.
	 * Called during processPortRuleCollection(); the merged result is applied in execute().
	 * Variant A invariant: no child activity is created, Links are not updated.
	 */
	private function mergeBaseSettingsProperties(BaseSettingsExpressionDto $expression): void
	{
		$this->baseSettingsProperties = [
			...$this->baseSettingsProperties,
			...BaseSettingsPayload::extractHostMergedProperties($expression),
		];
	}

	private function extractFilterReturnProperty(ActionExpressionDto $expression, string $filterId): ?array
	{
		$activityData = $expression->activityData ?? [];
		$returnProperties = is_array($activityData['ReturnProperties'] ?? null)
			? $activityData['ReturnProperties']
			: [];

		$documentProperty = null;
		foreach ($returnProperties as $property)
		{
			if (
				is_array($property)
				&& ($property['Id'] ?? null) === 'Document'
				&& is_array($property['Default'] ?? null)
			)
			{
				$documentProperty = $property;

				break;
			}
		}

		if ($documentProperty === null)
		{
			return null;
		}

		$documentTitle = trim((string)($documentProperty['Name'] ?? ''));
		$filterTitle = trim((string)($activityData['Properties']['Title'] ?? ''));

		$buildProperty = fn(string $messageId, bool $multiple): array => [
			'Name' => $this->composeFilterResultTitle($messageId, $documentTitle, $filterTitle, $filterId),
			'Type' => \Bitrix\Bizproc\FieldType::DOCUMENT,
			'Multiple' => $multiple,
			'Default' => $documentProperty['Default'],
		];

		return [
			'single' => $buildProperty('BIZPROCDESIGNER_CONVERT_RULE_FILTER_RESULT_FIRST', false),
			'all' => $buildProperty('BIZPROCDESIGNER_CONVERT_RULE_FILTER_RESULT_ALL', true),
			'additional' => $this->extractAdditionalFilterResults(
				(string)($activityData['Type'] ?? ''),
				$filterTitle,
				$filterId,
			),
		];
	}

	/** The key becomes a part of a property id, and `all` is taken by the collection result of the filter. */
	private static function isValidAdditionalFilterResultKey(string $key): bool
	{
		return preg_match('/^[A-Za-z0-9_]+$/D', $key) === 1
			&& '_' . $key !== self::FILTER_RESULT_ALL_SUFFIX
		;
	}

	/**
	 * Documents of another module the node publishes beside the ones its filter finds: they are offered as
	 * ordinary documents of their own type, which is what lets a neighbour node act on one.
	 *
	 * @return array<string, array>
	 */
	private function extractAdditionalFilterResults(
		string $activityType,
		string $filterTitle,
		string $filterId,
	): array
	{
		$activityClass = 'CBP' . $activityType;
		if (!is_subclass_of($activityClass, NodeFilterAdditionalResultProvider::class, true))
		{
			return [];
		}

		$results = [];
		foreach ($activityClass::getNodeFilterAdditionalResults() as $key => $descriptor)
		{
			$key = (string)$key;
			if (!self::isValidAdditionalFilterResultKey($key) || !is_array($descriptor['Default'] ?? null))
			{
				continue;
			}

			$results[$key] = [
				'Name' => $this->composeFilterResultTitle(
					'BIZPROCDESIGNER_CONVERT_RULE_FILTER_RESULT_RELATED',
					trim((string)($descriptor['Name'] ?? '')),
					$filterTitle,
					$filterId,
				),
				'Type' => \Bitrix\Bizproc\FieldType::DOCUMENT,
				'Multiple' => false,
				'Default' => $descriptor['Default'],
			];
		}

		return $results;
	}

	private function composeFilterResultTitle(
		string $messageId,
		string $documentTitle,
		string $filterTitle,
		string $filterId,
	): string
	{
		return (string)Loc::getMessage(
			$messageId,
			[
				'#DOCUMENT#' => $documentTitle !== '' ? $documentTitle : $filterId,
				'#FILTER#' => $filterTitle,
			],
		);
	}

	private function registerFilterReturnProperty(string $filterId, array $properties): void
	{
		if (is_array($properties['single'] ?? null))
		{
			$this->putFilterReturnProperty($filterId, $properties['single']);
		}

		if (is_array($properties['all'] ?? null))
		{
			$this->putFilterReturnProperty($filterId . self::FILTER_RESULT_ALL_SUFFIX, $properties['all']);
		}

		foreach ((array)($properties['additional'] ?? []) as $key => $property)
		{
			$this->putFilterReturnProperty($filterId . '_' . $key, $property);
		}
	}

	private function putFilterReturnProperty(string $propertyId, array $property): void
	{
		$this->filterReturnProperties[$propertyId] = $property;
		$this->occupiedReturnPropertyIds[$propertyId] = true;

		$returnProperty = ['Id' => $propertyId, ...$property];
		if (isset($this->filterReturnPropertyIndexes[$propertyId]))
		{
			$this->filterReturnPropertyList[$this->filterReturnPropertyIndexes[$propertyId]] = $returnProperty;

			return;
		}

		$this->filterReturnPropertyIndexes[$propertyId] = count($this->filterReturnPropertyList);
		$this->filterReturnPropertyList[] = $returnProperty;
	}

	/**
	 * @param bool $fromBaseSettings Whether the child comes from the general-settings block of the input
	 *     rather than from one of its actions. ALG-03 selects by that kind alone.
	 */
	private function registerRelationReturnProperties(
		string $portId,
		ActivityData $sourceActivity,
		bool $fromBaseSettings,
	): void
	{
		foreach (ReturnPropertiesResolver::resolve($sourceActivity->toArray()) as $property)
		{
			if (!$this->isRelationPackageProperty($property))
			{
				continue;
			}

			$sourcePropertyId = (string)($property['Id'] ?? '');
			if ($sourcePropertyId === '')
			{
				continue;
			}

			unset($property['Id']);

			$this->pendingRelationReturnProperties[] = [
				'portId' => $portId,
				'fromBaseSettings' => $fromBaseSettings,
				'sourceActivity' => (string)$sourceActivity->name,
				'sourceProperty' => $sourcePropertyId,
				'property' => $property,
			];
		}
	}

	/**
	 * ALG-03: one relation input publishes the package of exactly one kind of source. The general-settings
	 * block is the head block of the input and speaks for the input as a whole, so an input carrying one
	 * publishes its package and the packages of the actions of that input are not published at all; an
	 * input without a block publishes the packages of its actions, exactly as before. Never both, never a
	 * mix.
	 *
	 * The selection is made per input: an input with a block does not silence a neighbouring input without
	 * one. And it is made here, after every container has been walked - while the constructions of an input
	 * are being read it is not yet known whether a block will turn up among them.
	 *
	 * A block nobody filled never reaches this point: {@see self::processRuleCollection()} drops such a
	 * construction by {@see BaseSettingsPayload::isFormEmpty()} before a child is built for it, so the
	 * emptiness of a form is decided in one place and not in two.
	 *
	 * @return list<array{
	 *     portId: string,
	 *     fromBaseSettings: bool,
	 *     sourceActivity: string,
	 *     sourceProperty: string,
	 *     property: array,
	 * }>
	 */
	private function selectRelationReturnPropertySources(): array
	{
		$portsPublishingTheirBlock = [];
		foreach ($this->pendingRelationReturnProperties as $pending)
		{
			if ($pending['fromBaseSettings'])
			{
				$portsPublishingTheirBlock[$pending['portId']] = true;
			}
		}

		return array_values(array_filter(
			$this->pendingRelationReturnProperties,
			static fn(array $pending): bool => $pending['fromBaseSettings']
				|| !isset($portsPublishingTheirBlock[$pending['portId']]),
		));
	}

	/**
	 * The package is published in the order of the traversal - that is what the node offers in the value
	 * selector - while every id is derived from the identity of its source alone. The order of this loop
	 * therefore decides nothing but who claims the base id among sources of one and the same identity.
	 */
	private function assignRelationReturnPropertyIds(): void
	{
		foreach ($this->selectRelationReturnPropertySources() as $pending)
		{
			$propertyId = $this->makeRelationReturnPropertyId(
				$pending['portId'],
				$pending['sourceProperty'],
				$pending['sourceActivity'],
			);

			$this->relationReturnProperties[$propertyId] = [
				...$pending['property'],
				self::RELATION_SOURCE_ACTIVITY => $pending['sourceActivity'],
				self::RELATION_SOURCE_PROPERTY => $pending['sourceProperty'],
			];
		}
	}

	private function isRelationPackageProperty(array $property): bool
	{
		$settings = $property['Settings'] ?? null;

		return is_array($settings)
			&& is_array($settings[self::RELATION_PACKAGE_SETTING] ?? null);
	}

	/**
	 * The id is a published output of the host node, so downstream blocks reference it by an expression
	 * saved in the template. It is therefore composed of the identity of the source alone - its port, its
	 * property and the name of its activity, all three kept by the construction across saves - so that
	 * adding, removing or reordering the other relation actions of the port cannot hand an already-saved id
	 * to another action. The numeric series stays as the last resort for two sources of the very same
	 * identity and for a collision with an id the node already publishes.
	 */
	private function makeRelationReturnPropertyId(
		string $portId,
		string $sourcePropertyId,
		string $sourceActivityName,
	): string
	{
		$baseId = $this->sanitizeReturnPropertyId(
			'Relation_' . $portId . '_' . $sourcePropertyId . '_' . $sourceActivityName,
		);
		if (!isset($this->occupiedReturnPropertyIds[$baseId]))
		{
			$this->occupiedReturnPropertyIds[$baseId] = true;

			return $baseId;
		}

		$index = $this->nextReturnPropertySuffixes[$baseId] ?? 2;
		do
		{
			$candidate = $baseId . '_' . $index;
			$index++;
		}
		while (isset($this->occupiedReturnPropertyIds[$candidate]));

		$this->nextReturnPropertySuffixes[$baseId] = $index;
		$this->occupiedReturnPropertyIds[$candidate] = true;

		return $candidate;
	}

	private function sanitizeReturnPropertyId(string $rawId): string
	{
		$sanitized = preg_replace('/[^A-Za-z0-9_]/', '_', $rawId);

		return is_string($sanitized) && $sanitized !== '' ? $sanitized : 'Relation';
	}

	private function initializeOccupiedReturnPropertyIds(): void
	{
		foreach (ReturnPropertiesResolver::resolve($this->activity->type) as $property)
		{
			$propertyId = $property['Id'] ?? null;
			if (is_string($propertyId) && $propertyId !== '')
			{
				$this->occupiedReturnPropertyIds[$propertyId] = true;
			}
		}
	}

	/**
	 * The whole output package of the converted node, the same one the template load publishes for it.
	 *
	 * The answer of a save replaces the activity of the block on the canvas outright, so a package narrower
	 * than the one the load computes is not a smaller answer but a loss: until the page is reloaded, the
	 * children of the node stop seeing its outputs in the value selector. The package is therefore taken from
	 * {@see ReturnPropertiesResolver} - the `RETURN` of the description plus the `ADDITIONAL_RESULT`
	 * properties of the instance - exactly as {@see \Bitrix\Bizproc\Workflow\Template\Converter\TemplateToNodes}
	 * and the ordinary activity save take it.
	 *
	 * The filter projections of this very conversion are merged over it by `Id` and never duplicate an entry:
	 * a node that names `FilterReturnPropertiesMap` in its `ADDITIONAL_RESULT` already got them from the
	 * resolver, in its normalized form, and keeps that one. They are still merged for the sake of a node that
	 * does not name the key: its filter results reached the client before this change and must keep reaching
	 * it.
	 */
	private function composeReturnProperties(array $activity): array
	{
		$properties = [];
		foreach (ReturnPropertiesResolver::resolve($activity) as $property)
		{
			$properties[(string)$property['Id']] = $property;
		}

		foreach ($this->filterReturnPropertyList as $property)
		{
			$properties[(string)$property['Id']] ??= $property;
		}

		return array_values($properties);
	}

	/**
	 * The child activity a construction becomes, for both constructions that become one: an action and a
	 * base-settings bound to a node-action. Both are edited by the same editor and carry the same document
	 * and auxiliary port, so both resolve the filter the document names and enter the port it was dropped on.
	 */
	private function prepareActionActivityData(
		array $activityData,
		?string $document,
		?string $auxPortId = null,
	): array
	{
		$properties = is_array($activityData['Properties'] ?? null) ? $activityData['Properties'] : [];

		$targetFilterId = $this->resolveTargetFilterId($document);
		if ($targetFilterId !== null)
		{
			$properties[self::TARGET_FILTER_ID_PROPERTY] = $targetFilterId;
		}
		else
		{
			unset($properties[self::TARGET_FILTER_ID_PROPERTY]);
		}

		if (!empty($auxPortId))
		{
			$properties['auxPort'] = $auxPortId;
		}

		$activityData['Properties'] = $properties;

		return $activityData;
	}

	private function resolveTargetFilterId(?string $document): ?string
	{
		if (!is_string($document) || $document === '')
		{
			return null;
		}

		$parsedExpression = \CBPActivity::parseExpression($document);
		if ($parsedExpression === null)
		{
			return null;
		}

		foreach ([$parsedExpression['object'] ?? null, $parsedExpression['field'] ?? null] as $candidateFilterId)
		{
			if (!is_string($candidateFilterId) || $candidateFilterId === '')
			{
				continue;
			}

			foreach ($this->filterSettings as $filter)
			{
				if (($filter['id'] ?? null) === $candidateFilterId)
				{
					return $candidateFilterId;
				}
			}
		}

		return null;
	}

	/**
	 * Condition entries in the shape properties of an activity carry them. Without a document type the
	 * entries are returned as they arrived: the helper resolves global variables through the document id
	 * and throws on an empty type.
	 */
	private function unConvertNodeCondition(): array
	{
		if ($this->documentType === [])
		{
			return $this->nodeConditionEntries;
		}

		return Helper::unConvertProperties($this->nodeConditionEntries, $this->documentType);
	}

	/** Whether the host node keeps its condition in a property of its own; the same for every container. */
	private function conditionBelongsToNodeProperty(): bool
	{
		return $this->conditionBelongsToNodeProperty ??= BizprocContainer::instance()
			->getUnifiedPanelDescriptorProvider()
			->storesConditionInNodeProperty($this->activity->type)
		;
	}

	/**
	 * Put the condition group that starts at $position into the condition of the host node. Such a node
	 * carries a single group - {@see self::validateSingleConditionGroup()} rejects a second one - so the
	 * entries of the group are the whole condition of the node.
	 *
	 * @param list<ConstructionDto> $constructionList
	 */
	private function collectNodeCondition(int $position, array $constructionList): void
	{
		$this->nodeConditionEntries = [
			...$this->nodeConditionEntries,
			...$this->conditionConverter->convertChain(
				$constructionList,
				$position,
				$this->documentType,
				$this->resolveNodeConditionDocumentType(),
			),
		];
	}

	/**
	 * Document type the `Document` object of the condition of the host node addresses, null while that is the
	 * document type of the template.
	 *
	 * A trigger resolves it from the properties it ends up with, so the base settings host-merged by this very
	 * conversion answer over the properties the node arrived with: they are the same source the merged-properties
	 * check of the controller reads the published type off.
	 */
	private function resolveNodeConditionDocumentType(): ?array
	{
		return $this->conditionConverter->resolveConditionDocumentType(
			$this->activity->type,
			[...$this->activity->properties, ...$this->baseSettingsProperties],
		);
	}

	/**
	 * Wrap the condition group that starts at $position into the child branching activity of a complex node.
	 *
	 * @param list<ConstructionDto> $constructionList
	 */
	private function processIfConditionExpression(
		int $position,
		array $constructionList,
	): ActivityData
	{
		$mixedConditions = $this->conditionConverter->convertChain(
			$constructionList,
			$position,
			$this->documentType,
		);

		$conditionProperties = [
			'Title' => 'ComplexActivityCondition',
			'Conditions' => [
				[
					'Title' => 'ComplexActivityConditionGroup_Positive',
					'mixedcondition' => $mixedConditions,
				],
				[
					'Title' => 'ComplexActivityConditionGroup_Negative',
				],
			],
		];
		$conditionProperties = Helper::unConvertProperties($conditionProperties, $this->documentType);

		return ActivityData::createFromArray([
			'Name' => $this->nameGeneratorService->generate(),
			'Type' => 'IfElseActivity',
			'Properties' => $conditionProperties,
			'Activated' => 'Y',
		]);
	}

	/**
	 * The loop child of a group, linked from the construction above it. Its exit condition is its first child,
	 * built exactly as a "Condition" block of the group; the body the constructions below the loop are
	 * collected into starts on the negative branch of that check.
	 *
	 * @return array{activity: ActivityData, index: int, check: ?ActivityData, body: RuleChildChain}
	 */
	private function startLoop(LoopExpressionDto $expression, RuleChildChain $hostChain): array
	{
		$activityData = $this->loopActivityData->normalize($expression);
		$interval = $expression->interval ?? [];

		$activity = ActivityData::createFromArray([
			'Name' => $activityData['Name'],
			'Type' => LoopActivityData::ACTIVITY_TYPE,
			'Activated' => 'Y',
			'Properties' => [
				'Title' => 'ComplexActivityLoop',
				'Limit' => $expression->limit === null || $expression->limit === '' ? '' : (int)$expression->limit,
				'IntervalValue' => (string)($interval['value'] ?? ''),
				'IntervalUnit' => (string)($interval['unit'] ?? ''),
				'EndAt' => LoopActivityData::resolveEndAtDate($expression->endAt)?->serialize()
					?? (string)($expression->endAt ?? ''),
			],
			'ReturnProperties' => $activityData['ReturnProperties'],
		]);

		$conditions = $expression->getConditionConstructions();

		return [
			'activity' => $activity,
			'index' => $hostChain->append($activity),
			'check' => $conditions === [] ? null : $this->processIfConditionExpression(0, $conditions),
			'body' => new RuleChildChain(),
		];
	}

	/**
	 * @param array{activity: ActivityData, index: int, check: ?ActivityData, body: RuleChildChain} $loop
	 */
	private function finishLoop(array $loop, RuleChildChain $hostChain): void
	{
		$body = $loop['body'];
		$bodyStart = $body->getFirst();
		$check = $loop['check'];

		$links = [];
		$children = [];
		if ($check !== null)
		{
			$children[] = $check->toArray();
			if ($bodyStart !== null)
			{
				$links[] = ["$check->name:o1", "$bodyStart->name:i0"];
			}
		}

		$loopActivity = $loop['activity']->toArray();
		$loopActivity['Children'] = [...$children, ...$body->getChildren()];
		$loopActivity['Properties'] = [
			...$loopActivity['Properties'],
			'CheckName' => $check?->name ?? '',
			'InputNames' => $bodyStart === null ? [] : ["$bodyStart->name:i0"],
			'Links' => [...$links, ...$body->getLinks()],
		];

		$hostChain->replaceChild($loop['index'], $loopActivity);
	}

	private function processOutputExpression(
		OutputExpressionDto $expression,
		ActivityData $outputActivity,
	): void
	{
		$portId = $expression->portId;
		$portNumber = (int)preg_replace('/\D+/', '', $portId);

		$this->outputNames["$outputActivity->name:o0"] = $portNumber;
	}

	/**
	 * C-OUTCOMES: the outcomes the output of the rule is taken on, when the node chooses its exit by them.
	 * Only the first output counts, the one the assembly of the rule stops at; a node of any other kind
	 * ignores the outcomes altogether.
	 *
	 * @param list<ConstructionDto> $constructions
	 * @return list<string>
	 */
	private function findRuleOutcomes(array $constructions): array
	{
		foreach ($constructions as $construction)
		{
			if ($construction->expression instanceof OutputExpressionDto)
			{
				return $this->isOutputByOutcome() ? $construction->expression->outcomes : [];
			}
		}

		return [];
	}

	/**
	 * The service check the rule starts with: its positive branch `o0` is taken when the node chose one of
	 * the outcomes, and the rest of the rule follows from it; the negative one leads nowhere, so a rule of
	 * another outcome ends its branch without choosing an exit.
	 *
	 * @param list<string> $outcomes
	 */
	private function makeOutcomeCheck(array $outcomes): ActivityData
	{
		$entries = [];
		foreach ($outcomes as $outcome)
		{
			$isNoExecutors = $outcome === self::OUTCOME_NO_EXECUTORS;
			$entries[] = [
				'object' => $this->activity->name,
				'field' => $isNoExecutors ? self::OUTCOME_NO_EXECUTORS_FIELD : self::OUTCOME_SELECTED_BUTTON_FIELD,
				'operator' => self::OPERATOR_EQUAL,
				'value' => $isNoExecutors ? 'Y' : $outcome,
				// the outcomes are alternatives: every entry after the first is joined by OR
				'joiner' => $entries === [] ? '0' : '1',
			];
		}

		return ActivityData::createFromArray([
			'Name' => $this->nameGeneratorService->generate(),
			'Type' => 'IfElseActivity',
			'Properties' => [
				'Title' => self::OUTCOME_CHECK_TITLE,
				'Conditions' => [
					[
						'Title' => 'ComplexActivityConditionGroup_Positive',
						'mixedcondition' => $entries,
					],
					[
						'Title' => 'ComplexActivityConditionGroup_Negative',
					],
				],
			],
			'Activated' => 'Y',
		]);
	}

	/** Whether the host node chooses its exit by the outcome of its own logic; the same for every container. */
	private function isOutputByOutcome(): bool
	{
		return $this->outputByOutcome ??= DI\ServiceLocator::getInstance()
			->get('bizproc.runtime.activitysearcher.searcher')
			->searchByCode($this->activity->type)
			?->getComplexActivitySettings()
			?->outputByOutcome === true
		;
	}

	private function makeStubOutputActivity(): ActivityData
	{
		return new ActivityData(
			name: $this->nameGeneratorService->generate(),
			type: 'EmptyBlockActivity',
			activated: true,
			properties: ['Title' => 'ComplexChildrenStubActivity'],
		);
	}
}
