<?php

namespace Bitrix\Bizproc\Workflow\Template\Converter;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Activity\Dto\NodePorts;
use Bitrix\Bizproc\Activity\Enum\ActivityType;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Runtime\ActivitySearcher\Activities;
use Bitrix\Bizproc\Runtime\ActivitySearcher\Searcher;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Bizproc\Activity\ContentBlockResolver;
use Bitrix\Bizproc\Activity\Dto\ContentBlockContext;
use Bitrix\Bizproc\Activity\ReturnPropertiesResolver;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;

final class TemplateToNodes
{
	/**
	 * Every field of `Node.node` the converter writes on its own: they follow the catalog, the feature flags and
	 * the interface language, so a person saving the scheme never edits them.
	 */
	public const SERVER_NODE_FIELDS = [
		'type',
		'servedByUnifiedPanel',
		'colorIndex',
		'icon',
		'shouldShowAuxPorts',
		'relationsAvailable',
		'contentBlockColor',
		'defaultTitle',
	];

	/**
	 * @param bool $complexNodeConnectionsAvailable Verdict of the editor about the connections of complex
	 *     nodes; the current editor always passes true. It gates the relations block of a node and the surface
	 *     a translated node is served by
	 *     ({@see \Bitrix\Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider::isSurfaceAvailableForNode()}).
	 * @param Activities|null $catalog The catalog of the node and trigger activities, when the caller has
	 *     already walked it out for a judgement of its own on the same request: the walk reads five folders and
	 *     includes every `.description.php` in them, and nothing about it differs between the two callers. Left
	 *     out, the converter walks it itself, which is what every caller loading a scheme does.
	 * @param ?ContentBlockContext $baseContentBlockContext Context of the caller, passed in by the editor the
	 *     same way: the readable form of an expression needs the document type and the declarations of the
	 *     schema, and the converter is handed a tree of activities alone. No context means no readable form.
	 */
	public function __construct(
		private readonly array $template,
		private readonly bool $complexNodeConnectionsAvailable = false,
		private readonly ?Activities $catalog = null,
		private readonly ?ContentBlockContext $baseContentBlockContext = null,
		private readonly ?string $purpose = null,
	)
	{}

	/** @return array{0: array, 1: array, 2: array} Blocks, connections and editor definitions. */
	public function convert(): array
	{
		$template = $this->convertTemplate($this->template);
		if ($this->purpose === 'readonlyProjection')
		{
			$template = $this->projectDefinitionEndpoints($template);
		}
		$definitions = TemplateBlockDefinitionCollection::fromTemplate($template,
			$this->purpose === 'readonlyProjection' ? 'structuralDraft' : $this->purpose);
		$root = $template[0];
		$activities = $this->projectUsages($root[NodesToTemplate::ELEMENT_CHILDREN], $definitions);
		$preparedCatalog = $this->prepareCatalog($this->resolveCatalog());
		$blocks = $this->createBlocks($activities, $preparedCatalog);
		$connections = $this->createConnections(
			$root[NodesToTemplate::ELEMENT_PROPERTIES][NodesToTemplate::PROPERTY_LINKS]
		);

		$templateBlocks = [];
		foreach ($definitions as $id => $definition)
		{
			$templateBlocks[$id] = [
				'id' => $definition->getId(),
				'title' => $definition->getTitle(),
				'contract' => $definition->getContract(),
				'blocks' => $this->createBlocks($definition->getChildren(), $preparedCatalog),
				'connections' => $this->createConnections($definition->getLinks()),
			];
			if (array_key_exists('Description', $definition->toArray()))
			{
				$templateBlocks[$id]['description'] = $definition->getDescription();
			}
		}

		return [$blocks, $connections, $templateBlocks];
	}

	private function projectDefinitionEndpoints(array $template): array
	{
		foreach ($template[0]['Properties']['TemplateBlocks'] ?? [] as $id => $definition)
		{
			if (!is_array($definition) || !is_array($definition['Contract'] ?? null)
				|| !is_array($definition['Children'] ?? null))
			{
				continue;
			}
			foreach (['ControlInputs' => ['Targets', 'i'], 'ControlOutputs' => ['Sources', 'o']] as $kind => [$key, $prefix])
			{
				if (!is_array($definition['Contract'][$kind] ?? null))
				{
					continue;
				}
				foreach ($definition['Contract'][$kind] as $index => $port)
				{
					if (!is_array($port) || !is_array($port[$key] ?? null))
					{
						continue;
					}
					$template[0]['Properties']['TemplateBlocks'][$id]['Contract'][$kind][$index][$key] = array_values(
						array_filter($port[$key], static fn(mixed $endpoint): bool => is_string($endpoint)
							&& preg_match('/^[^:]+:' . $prefix . '[0-9]+$/D', $endpoint) === 1
							&& \Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition::endpointExists(
								$definition['Children'], $endpoint)),
					);
				}
			}
		}

		return $template;
	}

	private function projectUsages(array $activities, TemplateBlockDefinitionCollection $definitions): array
	{
		foreach ($activities as &$activity)
		{
			if ($activity['Type'] !== 'NodeSubWorkflowActivity')
			{
				continue;
			}
			unset($activity['Children']);
			foreach (['Links', 'InputNames', 'OutputNames', 'InputTypes', 'MaterializationError',
				'InputRules', 'ConnectedInputPorts', 'TemplateBlockInputPolicy',
				'OutputRules', 'TemplateBlockOutputPolicy'] as $key)
			{
				unset($activity['Properties'][$key]);
			}
			$id = (string)($activity['Properties']['DefinitionId'] ?? '');
			$outputs = $definitions->get($id)?->getContract()['Outputs'] ?? [];
			foreach ($outputs as &$output)
			{
				unset($output['Source']);
			}
			unset($output);
			$activity['Properties']['Outputs'] = $outputs;
		}
		unset($activity);

		return $activities;
	}

	private function convertTemplate(array $template): array
	{
		$type = $template[0]['Type'];

		if ($type === NodesToTemplate::ROOT_NODE_TYPE)
		{
			return $template;
		}

		if ($type === 'SequentialWorkflowActivity')
		{
			return (new SequentialToNodeWorkflow($template))
				->setStartTrigger('ManualStartTrigger')
				->convert()
			;
		}

		if ($type === 'StateMachineWorkflowActivity')
		{
			return (new StateMachineToNodeWorkflow($template))->convert();
		}

		return [];
	}


	private function resolveCatalog(): Activities
	{
		/** @var Searcher $searcher */
		$searcher = ServiceLocator::getInstance()->get('bizproc.runtime.activitysearcher.searcher');

		// No excluded filter here: these maps describe blocks already saved in the
		// template, not the palette catalog. Excluded (rolled-out) activities must
		// still resolve icon/color/ports for their existing blocks.
		return
			(
				$this->catalog
				?? $searcher->searchByType(
					[ActivityType::NODE->value, ActivityType::TRIGGER->value],
					null
				)
			)
				->sort()
		;
	}

	private function prepareCatalog(Activities $catalog): array
	{
		/** @var Searcher $searcher */
		$searcher = ServiceLocator::getInstance()->get('bizproc.runtime.activitysearcher.searcher');

		$nodeTypesMap = [];
		$servedByUnifiedPanelMap = [];
		$iconMap = [];
		$auxCapabilityMap = [];
		$relationsAvailableMap = [];
		/* @var ActivityDescription $activity*/
		foreach ($catalog as $activity)
		{
			$class = $activity->getClass();
			if (!$class)
			{
				continue;
			}

			if ($activity->getPresets())
			{
				foreach ($activity->getPresets() as $preset)
				{
					$presetActivity = $activity->applyPreset($preset);
					$id = $class . '_' .  $preset['ID'];
					$iconMap[$id] = [
						'CODE' => $presetActivity->getIcon(),
						'COLOR' => $presetActivity->getColorIndex(),
						'CONTENT_BLOCK_COLOR' => $presetActivity->getContentBlockColor(),
						'TITLE' => $presetActivity->getName(),
					];
					$auxCapabilityMap[$id] = $presetActivity->getNodeSettings()?->ports?->aux !== null;
					$relationsAvailableMap[$id] = $this->resolveRelationsAvailable($presetActivity);
				}
			}

			// Base entry for every activity, presets or not: a saved node whose PresetId the descriptor
			// no longer declares falls back to it instead of losing its icon, color and default title.
			$iconMap[$class] ??= [
				'CODE' => $activity->getIcon(),
				'COLOR' => $activity->getColorIndex(),
				'CONTENT_BLOCK_COLOR' => $activity->getContentBlockColor(),
				'TITLE' => $activity->getName(),
			];

			// The capabilities of a class are entered under the class as well, so a saved block carrying no
			// PresetId at all is answered by the base declaration of its activity instead of by a map miss.
			$auxCapabilityMap[$class] ??= $activity->getNodeSettings()?->ports?->aux !== null;
			$relationsAvailableMap[$class] ??= $this->resolveRelationsAvailable($activity);

			$nodeTypesMap[$class] = $activity->getNodeType();

			// Keyed by class alone, unlike the maps above: a preset never changes the panel serving a node.
			$servedByUnifiedPanelMap[$class] = $this->resolveServedByUnifiedPanel($class, $activity);
		}

		// An activity declaring no type at all (the manual start and create-document triggers) is out of the
		// type-based lookup above, yet searchByCode() completes it with the panel descriptor all the same.
		// Resolving per code keeps both lookup paths at one answer.
		$resolveServedByUnifiedPanel = function (?string $activityCode) use (
			$searcher,
			&$servedByUnifiedPanelMap,
		): bool {
			if ($activityCode === null || $activityCode === '')
			{
				return false;
			}

			if (!array_key_exists($activityCode, $servedByUnifiedPanelMap))
			{
				$description = $searcher->searchByCode($activityCode);
				$servedByUnifiedPanelMap[$activityCode] = $description === null
					? false
					: $this->resolveServedByUnifiedPanel($activityCode, $description)
				;
			}

			return $servedByUnifiedPanelMap[$activityCode];
		};

		return [
			'iconMap' => $iconMap,
			'auxCapabilityMap' => $auxCapabilityMap,
			'relationsAvailableMap' => $relationsAvailableMap,
			'nodeTypesMap' => $nodeTypesMap,
			'resolveServedByUnifiedPanel' => $resolveServedByUnifiedPanel,
		];
	}

	/**
	 * @param array $activities
	 * @return array|array[]
	 */
	private function createBlocks(array $activities, array $preparedCatalog): array
	{
		[
			'iconMap' => $iconMap,
			'auxCapabilityMap' => $auxCapabilityMap,
			'relationsAvailableMap' => $relationsAvailableMap,
			'nodeTypesMap' => $nodeTypesMap,
			'resolveServedByUnifiedPanel' => $resolveServedByUnifiedPanel,
		] = $preparedCatalog;

		return array_map(
			static function ($child) use (
				$iconMap,
				$auxCapabilityMap,
				$relationsAvailableMap,
				$nodeTypesMap,
				$resolveServedByUnifiedPanel,
			) {
				$node = $child['Node'];
				unset($child['Node']);

				$nodeType = $nodeTypesMap[$child['Type']] ?? $node['type'] ?? 'simple';
				if (\CBPRuntime::getRuntime()->isTriggerActivity((string)$child['Type']))
				{
					$nodeType = 'trigger';
				}

				$rawActivityType = $child['Type'] ?? null;
				$activityType = $rawActivityType;
				if (isset($child['PresetId']))
				{
					$activityType .= '_' . $child['PresetId'];
				}

				// Only the visuals fall back from a preset key to the base one: the capability maps below hold
				// an entry for the bare class too, but a node naming a preset the descriptor no longer
				// declares keeps resolving to their neutral default (no aux ports, no relations).
				$visuals = $iconMap[$activityType] ?? $iconMap[$rawActivityType] ?? [];
				$icon = $visuals['CODE'] ?? null;
				$color = $visuals['COLOR'] ?? null;

				$nodePorts = NodePorts::fromArray($node['ports'] ?? []);

				$shouldShowAuxPorts = $activityType !== null && ($auxCapabilityMap[$activityType] ?? false);

				// Per-node relations-block availability so the canvas gate matches the
				// node-settings store WITHOUT opening settings. True only for a node whose
				// declaration offers the relations block: an unknown type has none.
				$relationsAvailable = $activityType !== null && ($relationsAvailableMap[$activityType] ?? false);

				return [
					'id' => $node['id'],
					'type' => $nodeType,
					'position' => $node['position'],
					'dimensions' => $node['dimensions'],
					'ports' => $nodePorts->toArray(), // normalize ports structure
					'activity' => $child,
					'node' => [
						...($node['node'] ?? []),
						'type' => $nodeType,
						// The editor picks the settings surface before it loads anything from the server, so
						// the marker travels with the block; an activity absent from the portal keeps false.
						'servedByUnifiedPanel' => $resolveServedByUnifiedPanel($rawActivityType),
						'colorIndex' => $color,
						'icon' => $icon,
						'shouldShowAuxPorts' => $shouldShowAuxPorts,
						'relationsAvailable' => $relationsAvailable,
						'contentBlockColor' => $visuals['CONTENT_BLOCK_COLOR'] ?? null,
						// The editor resolves the default node title from the palette, where an activity
						// kept out of it has no card at all; this is the source for such nodes.
						'defaultTitle' => $visuals['TITLE'] ?? null,
					],
				];
			},
			$this->transformBlockActivities($activities)
		);
	}

	/**
	 * The panel a saved block is served by: the descriptor of its activity intersected with the rollout gate of
	 * the feature, so switching the flag off returns a translated node to its legacy settings form while a
	 * complex node - a node with a descriptor of its own - keeps the panel it always had.
	 */
	private function resolveServedByUnifiedPanel(string $activityCode, ActivityDescription $description): bool
	{
		return Container::instance()->getUnifiedPanelDescriptorProvider()->isSurfaceAvailableForNode(
			$activityCode,
			$description,
			$this->complexNodeConnectionsAvailable,
		);
	}

	/**
	 * Relations-block availability for a node: its explicit availableBlocks descriptor intersected
	 * with the same runtime gate CapabilityCatalogService applies for loadSettings, so the canvas
	 * and the settings panel always agree. A node without such a descriptor has no relations, so the
	 * resolver answers false and the frontend has nothing left to decide on its own.
	 */
	private function resolveRelationsAvailable(ActivityDescription $description): bool
	{
		return Container::instance()
			->getCapabilityCatalogService()
			->getRelationsAvailabilityForNode($description, $this->complexNodeConnectionsAvailable)
		;
	}

	/**
	 * @param mixed $links
	 * @return array|array[]
	 */
	private function createConnections(mixed $links): array
	{
		return array_map(
			static function (array $link) {
				[$sourceBlockId, $targetBlockId, $createdAt] = array_pad($link, 3, null);

				$sourcePortId = 'o0';
				$targetPortId = 'i0';

				if (str_contains($sourceBlockId, ':'))
				{
					[$sourceBlockId, $sourcePortId] = explode(':', $sourceBlockId);
				}

				if (str_contains($targetBlockId, ':'))
				{
					[$targetBlockId, $targetPortId] = explode(':', $targetBlockId);
				}

				$type = null;
				if (strtolower($sourcePortId[0]) === 'a' && strtolower($targetPortId[0]) === 't')
				{
					$type = 'aux';
				}

				return [
					'id' => "{$sourceBlockId}_{$targetBlockId}_{$sourcePortId}_{$targetPortId}",
					'sourceBlockId' => $sourceBlockId,
					'sourcePortId' => $sourcePortId,
					'targetBlockId' => $targetBlockId,
					'targetPortId' => $targetPortId,
					'type' => $type,
					'createdAt' => $createdAt,
				];
			},
			$links,
		);
	}

	private function transformBlockActivities(array $activities): array
	{
		$contentBlocks = ContentBlockResolver::resolveForTemplate($activities, $this->baseContentBlockContext);

		foreach ($activities as &$activity)
		{
			$activity['ReturnProperties'] = ReturnPropertiesResolver::resolve($activity);

			$contentBlock = $contentBlocks[(string)($activity['Name'] ?? '')] ?? null;
			if ($contentBlock !== null)
			{
				$activity['ContentBlock'] = $contentBlock->toArray();
			}
			else
			{
				unset($activity['ContentBlock']);
			}
		}

		return $activities;
	}
}
