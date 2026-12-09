<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Activity\Enum\ActivityNodeType;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Enum\RequestSource;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\PoolBlockMatcher;

/**
 * Shared visibility predicate for AI agent block catalogs. The REST catalog (AgentBlockCatalogService) and the
 * Marta catalog (BlockDescriptionService) must hide the same blocks, or an agent is offered a block it cannot build.
 *
 * Hidden from both: legacy composite containers (own children/branches, no NODE_TYPE - the draft converter would
 * silently lose their structure), converter-unbuildable topologies (SERVICE, TOOL) and the comment (COMMENT, a note
 * for people). COMPLEX and OPERATORS nodes are buildable and stay visible; the staged rollout of COMPLEX is handled
 * by environment guards (EXCLUDED, the node-readiness option, switchnode dev-ENV registration), never by re-adding
 * it here.
 *
 * Visible to REST only: FRAME and the pool of bizproc (presentational containers Marta stays isolated from), plus
 * the storage and reverse-visible CLASSes, which reverse validation must read back verbatim so a system AI agent's
 * own template.get output survives template.validate. Every other node type resolves identically on both
 * predicates.
 *
 * Offering a node in the catalog and letting it back in on the reverse path are two separate questions, and the
 * pool answers them by two separate rules: the typed predicate offers the pool by its class, while the raw one
 * reads it back on the REST path by the reverse whitelist, because a user may draw a pool into a template an agent
 * later reads. The rollout flag of the pool gates the catalog through EXCLUDED, never through these predicates.
 */
final class ActivityVisibilityFilter
{
	/**
	 * Legacy composite containers that the agent draft converter cannot build
	 * as simple i0/o0 nodes.
	 *
	 * @see isNodeCompatible(), isNodeCompatibleFromRaw()
	 */
	public const LEGACY_COMPOSITE_CLASS_BLACKLIST = [
		// Original 5 - root/branching containers
		'IfElseActivity',
		'ParallelActivity',
		'SequenceActivity',
		'StateMachineWorkflowActivity',
		'SequentialWorkflowActivity',
		// Multi-child event listeners (extends CBPCompositeActivity, NODE_TYPE=null,
		// TYPE=activity, no EXCLUDED)
		'RequestInformationActivity', // CBPRequestInformationActivity - collects $arActivities for approval branches
		'ListenActivity',             // CBPListenActivity - waits for one of N event branches
		'StateActivity',              // CBPStateActivity - sub-state container in StateMachineWorkflow
		// CBPSequenceActivity descendants with NODE_TYPE=null (no EXCLUDED)
		// EmptyBlockActivity is intentionally NOT here: it carries NODE_TYPE=FRAME and is gated by the
		// NODE_TYPE axis (visible to REST, hidden from Marta), not by this legacy-class blacklist.
		'StateInitializationActivity',   // CBPStateInitializationActivity - entry-point sequence for state
		'StateFinalizationActivity',     // CBPStateFinalizationActivity - exit-point sequence for state
		'EventDrivenActivity',           // CBPEventDrivenActivity - event-driven sequence with $arActivities presets
	];

	/**
	 * NODE_TYPE values no agent catalog offers. Rejected on both predicates (REST and Marta).
	 *
	 * SERVICE and TOOL map to topologies the agent draft converter cannot build. COMMENT is a note people leave
	 * on the diagram, never authored by an agent; it is read back by {@see self::REVERSE_VISIBLE_CLASS_WHITELIST}.
	 *
	 * COMPLEX is intentionally absent: the rule-engine ({@see \Bitrix\BizprocDesigner\Internal\Command\Activity\Complex\ConvertRuleCommand})
	 * now assembles the complex sub-graph, so complex nodes are buildable and visible. Their staged
	 * rollout is enforced by environment guards (EXCLUDED option, node-readiness option, switchnode
	 * dev-ENV registration), not by this list.
	 *
	 * FRAME and POOL are intentionally absent too: presentational containers, offered to REST and withheld
	 * from Marta alone - see {@see self::MARTA_HIDDEN_NODE_TYPES}.
	 */
	private const ALWAYS_HIDDEN_NODE_TYPES = [
		ActivityNodeType::SERVICE->value,
		ActivityNodeType::TOOL->value,
		ActivityNodeType::COMMENT->value,
	];

	/**
	 * NODE_TYPE values the raw predicate refuses: Marta never sees them, and the reverse REST path admits only
	 * the CLASSes of {@see self::REVERSE_VISIBLE_CLASS_WHITELIST}. The typed predicate of the REST catalog does
	 * not read this list.
	 *
	 * FRAME (EmptyBlockActivity, preset FRAME) is the frame overlay: REST agents set its logical membership and
	 * styling, while Marta stays isolated from it.
	 *
	 * POOL is the participant container a person or the external agent draws to group a diagram. The typed
	 * predicate offers it for the pool of bizproc alone ({@see PoolBlockMatcher::POOL_CLASS}), any other CLASS of
	 * this type stays out of the REST catalog. Its rollout flag is not asked here: while the flag is off the pool
	 * action is EXCLUDED, and the catalog withholds it before the predicate is reached.
	 */
	private const MARTA_HIDDEN_NODE_TYPES = [
		ActivityNodeType::FRAME->value,
		ActivityNodeType::POOL->value,
	];

	/**
	 * Storage-subsystem CLASSes the external REST agent must read back verbatim, so its own template.get output
	 * survives template.validate. They declare NODE_TYPE=SERVICE, so the whitelist inverts
	 * {@see self::ALWAYS_HIDDEN_NODE_TYPES} point-wise for them. Matched by CLASS: the lowercase catalog type-code
	 * is not available inside the predicates.
	 *
	 * EXCLUDED still wins (it is checked before the predicate), so setuptemplateactivity stays gated by
	 * setExcluded(AiAgentSectionFlag).
	 *
	 * @see isNodeCompatible(), isNodeCompatibleFromRaw()
	 */
	public const STORAGE_REST_VISIBLE_CLASS_WHITELIST = [
		'CreateStorageNode',
		'WriteDataStorageActivity',
		'ReadDataStorageActivity',
		'DeleteDataStorageActivity',
		'SetupTemplateActivity',
	];

	/**
	 * CLASSes a system AI agent's template.get emits and reverse validation must read back verbatim: the
	 * external-module nodes a system agent authors, plus the pool, which any user may draw into a template an
	 * agent then reads. An entry lifts the topology barriers of the raw predicate
	 * ({@see self::ALWAYS_HIDDEN_NODE_TYPES} and {@see self::MARTA_HIDDEN_NODE_TYPES}: SERVICE, TOOL and POOL alike)
	 * outright, and is a precondition - not a licence on its own - for lifting the EXCLUDED barrier
	 * checked before the predicate ({@see self::bypassesExcludedFromRaw()}): that one also demands the block type
	 * be present in the published baseline. Which of the two barriers a given CLASS actually hits is decided by
	 * its owner module and can change there, so entries are not grouped by barrier here.
	 *
	 * Unlike the storage whitelist this list is reverse-only - the typed catalog.list predicate ignores it, so
	 * these nodes stay out of the palette the agent is offered to author. The pool is the one entry the catalog
	 * offers all the same, by a rule of its own in {@see self::isNodeCompatible()}, not by this list.
	 *
	 * @see isNodeCompatibleFromRaw(), bypassesExcludedFromRaw()
	 */
	public const REVERSE_VISIBLE_CLASS_WHITELIST = [
		'RagKnowledgeBaseNode',
		'AiAssistantInternalMcpNode',
		'BIConnectorDashboardResultActivity',
		'CrmClientSummaryActivity',
		'AiProcessingActivity',
		// Read back so a template carrying a pool survives template.get -> template.validate, even while
		// the rollout flag is off and the catalog does not offer the pool.
		'PoolNode',
		// Left by the user as a note, never by an agent: read back so a template carrying a comment
		// survives template.get -> template.validate while the catalogs keep it out of the palette.
		'CommentNode',
	];

	/**
	 * Visibility predicate for the external REST agent, working on typed ActivityDescription objects
	 * (used by AgentBlockCatalogService which works with the new Activities API).
	 *
	 * Returns false for:
	 *   - legacy composite containers (CLASS blacklist)
	 *   - NODE_TYPE values no catalog offers (SERVICE/TOOL)
	 *   - a POOL node of any CLASS but {@see PoolBlockMatcher::POOL_CLASS}
	 *
	 * Storage CLASSes, FRAME and the pool of bizproc pass: this predicate always runs in the REST catalog context,
	 * so the storage whitelist is unconditional here. Marta withholds all three via
	 * {@see self::isNodeCompatibleFromRaw()}.
	 */
	public static function isNodeCompatible(ActivityDescription $d): bool
	{
		$class = $d->getClass();
		if (in_array($class, self::LEGACY_COMPOSITE_CLASS_BLACKLIST, true))
		{
			return false;
		}

		if (in_array($class, self::STORAGE_REST_VISIBLE_CLASS_WHITELIST, true))
		{
			return true;
		}

		$nodeType = $d->getNodeType();
		if ($nodeType === ActivityNodeType::POOL->value)
		{
			return $class === PoolBlockMatcher::POOL_CLASS;
		}

		return !in_array($nodeType, self::ALWAYS_HIDDEN_NODE_TYPES, true);
	}

	/**
	 * Visibility predicate for the raw activity arrays produced by CBPRuntime::searchActivitiesByType, used by
	 * BlockDescriptionService both for the Marta catalog and for reverse REST validation. The role cannot be
	 * inferred from the call site (getBlockSettings serves both), so source is passed in; it defaults to Marta
	 * (fail-closed), so a caller that forgets it keeps storage hidden rather than leaking it into the Marta
	 * catalog.
	 *
	 * Returns false for:
	 *   - legacy composite containers (CLASS blacklist)
	 *   - NODE_TYPE values no catalog offers (SERVICE/TOOL)
	 *   - Marta-hidden NODE_TYPE topologies (FRAME, POOL) - offered by the typed REST predicate, withheld here
	 * Both whitelists apply only for source=Rest.
	 */
	public static function isNodeCompatibleFromRaw(array $activity, RequestSource $source = RequestSource::Marta): bool
	{
		$class = (string)($activity['CLASS'] ?? '');
		if (in_array($class, self::LEGACY_COMPOSITE_CLASS_BLACKLIST, true))
		{
			return false;
		}

		if (
			$source === RequestSource::Rest
			&& (
				in_array($class, self::STORAGE_REST_VISIBLE_CLASS_WHITELIST, true)
				|| in_array($class, self::REVERSE_VISIBLE_CLASS_WHITELIST, true)
			)
		)
		{
			return true;
		}

		$nodeType = (string)($activity['NODE_TYPE'] ?? '');
		if (in_array($nodeType, self::ALWAYS_HIDDEN_NODE_TYPES, true))
		{
			return false;
		}

		return !in_array($nodeType, self::MARTA_HIDDEN_NODE_TYPES, true);
	}

	/**
	 * Whether an EXCLUDED raw activity should still be admitted on the reverse path. EXCLUDED is checked before
	 * the visibility predicate, so a system AI agent's own EXCLUDED nodes would be cut before they reach it. The
	 * barrier is lifted only where all three hold: the CLASS is reverse-visible, the source is Rest, and the
	 * published baseline of the bound template already carries the block type. The last one is what keeps the
	 * bypass a read-back of what the template published rather than a licence to author a disabled block: an
	 * agent that invents a node of a switched-off CLASS finds no baseline entry for its type and stays refused.
	 *
	 * The storage whitelist is deliberately absent here - storage keeps its own EXCLUDED gate (setuptemplate /
	 * AiAgentSectionFlag). The caller still runs {@see self::isNodeCompatibleFromRaw()} afterwards: the bypass
	 * lifts EXCLUDED only, never the topology check.
	 *
	 * @param string $blockType lowercase catalog type-code of the activity, as the baseline indexes it
	 * @param array<string, true> $baselineBlockTypes block types of the published bound template, keyed lowercase.
	 *        Empty (the default) is fail-closed: a caller that cannot name a baseline lifts nothing
	 */
	public static function bypassesExcludedFromRaw(
		array $activity,
		RequestSource $source = RequestSource::Marta,
		string $blockType = '',
		array $baselineBlockTypes = [],
	): bool
	{
		return $source === RequestSource::Rest
			&& in_array((string)($activity['CLASS'] ?? ''), self::REVERSE_VISIBLE_CLASS_WHITELIST, true)
			&& isset($baselineBlockTypes[mb_strtolower($blockType)]);
	}

	/**
	 * Typed counterpart of {@see self::bypassesExcludedFromRaw()} for callers that hold ActivityDescription objects
	 * (the catalog-backed metadata resolver). Same whitelist, same source gate, same baseline demand - the rule
	 * lives in one place only.
	 *
	 * @param array<string, true> $baselineBlockTypes
	 */
	public static function bypassesExcluded(
		ActivityDescription $d,
		RequestSource $source = RequestSource::Marta,
		string $blockType = '',
		array $baselineBlockTypes = [],
	): bool
	{
		return self::bypassesExcludedFromRaw(
			['CLASS' => (string)$d->getClass()],
			$source,
			$blockType,
			$baselineBlockTypes,
		);
	}

	/**
	 * Returns true if the raw activity array carries a DEPRECATED=true flag.
	 */
	public static function isDeprecatedFromRaw(array $activity): bool
	{
		return ($activity['DEPRECATED'] ?? false) === true;
	}
}
