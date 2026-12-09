<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator;

use Bitrix\Bizproc\Runtime\ActivitySearcher\Searcher;

/**
 * Whether two blocks are the same node: the pair of an activity and a preset, compared the one way.
 *
 * The pair is what the identity of a node rests on. An activity serving several entities is a different node
 * under each preset - its settings surface, its ports and its catalog geometry all differ - so an answer
 * looking at the type alone would call two unrelated nodes one.
 *
 * One account of it, because both sides of the contour put the same question about one incoming block: the
 * check, judging it against the graph the agent was handed ({@see AgentBlockValidator::validateId()}), and the
 * forward converter, keeping the saved geometry of a block that is provably the one already standing there
 * (AGT-ALG-01,
 * {@see \Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\AiAssistantDraftConverterService::resolveBlockDimensions()}).
 * A copy of the rule in either of them would leave the two free to disagree about what one node is, and a
 * disagreement here is a node replaced under an address the rest of the graph goes on using.
 *
 * The type is canonicalised by the catalog's own rule rather than by a spelling of this contour's
 * ({@see Searcher::normalizeActivityCode()}): the template stores the activity class, while the agent echoes
 * the lowercased code the catalog advertises, and both name one activity. The searcher arrives as a dependency
 * and is held for the life of the comparison: a caller already holding one hands it over (the converter named
 * above), and a caller holding none takes {@see self::overCatalogSearcher()}. Either way the rule names nothing
 * from the private side of the module owning the catalog, and a test needs no live module to put the rule
 * itself in front of a double.
 *
 * The preset is compared verbatim, because an empty one is already null by the time a block reaches either
 * side: the incoming one is normalised while the check assembles an
 * {@see \Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentBlock}, and the saved one while
 * the bound graph is read
 * ({@see \Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\AgentWorkflowResolverService::getBoundBlocks()}).
 */
final class BlockIdentity
{
	public function __construct(private readonly Searcher $activitySearcher)
	{
	}

	/**
	 * The rule over a searcher of its own, for a caller holding none: the canonicalisation it asks for is the
	 * searcher's own and answers the same from whichever instance, so the searcher is built here - a class of the
	 * public `Runtime` zone of the module owning the catalog - rather than taken from the service container of that
	 * module, which is its private side.
	 *
	 * One account of that assembly, shared by the entry
	 * ({@see \Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\ValidationContextFactory}) and by the
	 * fallback a context assembled by hand relies on ({@see ValidationContext}), so the two cannot come to
	 * canonicalise a type apart.
	 */
	public static function overCatalogSearcher(): self
	{
		return new self(new Searcher());
	}

	public function same(string $type, ?string $presetId, string $otherType, ?string $otherPresetId): bool
	{
		if ($presetId !== $otherPresetId)
		{
			return false;
		}

		return $this->activitySearcher->normalizeActivityCode($type)
			=== $this->activitySearcher->normalizeActivityCode($otherType)
		;
	}
}
