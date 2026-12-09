<?php

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Cache;

use Bitrix\BizprocDesigner\Internal\Entity\BlockTypeDetail;
use Bitrix\BizprocDesigner\Internal\Entity\DocumentDescription;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Enum\RequestSource;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Result\BlockSettingsResult;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\BlockDescriptionService;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\ComplexBlockDetailFactory;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\SubActionDescriber;

class BlockDescriptionCache
{
	/**
	 * @var array<string, BlockTypeDetail|null> keyed by
	 *      "blockType:source:presetId:module|entityType|documentType:context", so a Rest and a Marta lookup of
	 *      the same block type never collide within one request, and neither do the lookups of two document
	 *      types or of two description contexts.
	 */
	private array $blockDetailsByType = [];
	private readonly BlockDescriptionService $blockDescriptionService;
	private readonly RequestSource $source;

	/**
	 * @var array<string, true>
	 */
	private readonly array $baselineBlockTypes;

	/**
	 * The describer of complex-node sub-actions of the run this cache serves: the settings schema of a sub-action
	 * is described for the codes the rules name, each pair of a code and a document type once while the cache
	 * lives. Held here rather than by a validator because the cache is what the probe pass and the main pass of
	 * one run share.
	 */
	private readonly SubActionDescriber $subActionDescriber;

	/**
	 * @param BlockDescriptionService|null $blockDescriptionService taken as it is when given, its mode of the
	 *        complex-node detail is the caller's; otherwise a service in the validation mode: the readers of this
	 *        cache never read the schemas of sub-actions, which are described by {@see self::$subActionDescriber}.
	 * @param array<string, true> $baselineBlockTypes block types of the published bound template, keyed lowercase -
	 *        what the EXCLUDED bypass of the reverse path is judged against. One cache instance serves one
	 *        validation run, so the set is fixed for its whole lifetime and needs no place in the cache key.
	 * @param SubActionDescriber|null $subActionDescriber taken as it is when given; otherwise a describer of its
	 *        own, living exactly as long as the cache.
	 */
	public function __construct(
		?BlockDescriptionService $blockDescriptionService = null,
		// Fail-closed default, matching the raw predicate / getBlockSettings: a caller that omits the source gets
		// the Marta catalog, where storage stays hidden.
		RequestSource $source = RequestSource::Marta,
		array $baselineBlockTypes = [],
		?SubActionDescriber $subActionDescriber = null,
	)
	{
		$this->blockDescriptionService = $blockDescriptionService ?? new BlockDescriptionService(
			complexDetailFactory: ComplexBlockDetailFactory::forValidation(),
		);
		$this->source = $source;
		$this->baselineBlockTypes = $baselineBlockTypes;
		$this->subActionDescriber = $subActionDescriber ?? new SubActionDescriber();
	}

	public function getSubActionDescriber(): SubActionDescriber
	{
		return $this->subActionDescriber;
	}

	/**
	 * The preset belongs in the key as much as the type does: one type answers with a different schema per preset
	 * (a CRM trigger lists the fields of the entity its preset pins), so a key blind to it would hand the first
	 * block's answer to every other block of the same type in the graph. The document type is in the key for the
	 * same reason and answers for the parameter it comes in as: the catalog is computed for a document type, so
	 * a key blind to it would answer a lead template with the schema described for a deal as soon as one instance
	 * served two of them. The description context is the third such parameter and the sharpest of them: a block
	 * describes the keys of its map from the storage its own values name, so a key blind to it would hand the
	 * columns of one storage to a block that addresses another.
	 *
	 * @param array<string, mixed> $contextProperties plain data, keyed the same way the description keys it
	 *        ({@see \Bitrix\Bizproc\Service\AiDescription::getActivityDescription()}); empty is the plain read
	 *        the validation run makes, which has no context of its own.
	 */
	public function get(
		string $blockType,
		DocumentDescription $documentType,
		?string $presetId = null,
		array $contextProperties = [],
	): ?BlockTypeDetail
	{
		$cacheKey = implode(':', [
			$blockType,
			$this->source->value,
			$presetId ?? '',
			implode('|', $documentType->toBizprocComplexType()),
			$contextProperties === [] ? '' : md5(serialize($contextProperties)),
		]);
		if (!array_key_exists($cacheKey, $this->blockDetailsByType))
		{
			$result = $this->blockDescriptionService->getBlockSettings(
				$documentType,
				$blockType,
				$this->source,
				$this->baselineBlockTypes,
				$presetId,
				$contextProperties,
			);
			$this->blockDetailsByType[$cacheKey] = $result instanceof BlockSettingsResult ? $result->blockDetail : null;
		}

		return $this->blockDetailsByType[$cacheKey];
	}

	public function clean(): static
	{
		$this->blockDetailsByType = [];

		return $this;
	}
}