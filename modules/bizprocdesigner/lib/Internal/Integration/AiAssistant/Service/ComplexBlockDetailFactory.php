<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Activity\Dto\Complex\BlockAvailability;
use Bitrix\Bizproc\Activity\Enum\ActivityNodeType;
use Bitrix\Bizproc\Activity\Enum\NodeBlockType;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingCollection;
use Bitrix\Bizproc\Internal\Service\Container as BizprocContainer;
use Bitrix\BizprocDesigner\Internal\Entity\ComplexBlockDetail;
use Bitrix\BizprocDesigner\Internal\Entity\ComplexNodeAction;
use Bitrix\BizprocDesigner\Internal\Service\Activity\NodeFilterAvailability;
use Bitrix\BizprocDesigner\Internal\Service\Container;

/**
 * Builds the complex-node detail (DTO-02) for a block: the dictionary of allowed sub-actions,
 * the fixed document type and the node-filter availability in the current environment.
 *
 * Shared by the REST catalog ({@see AgentBlockCatalogService}) and the Marta catalog
 * ({@see BlockDescriptionService}) so both derive the detail from the single source of truth used by
 * the manual editor ({@see \Bitrix\Bizproc\Internal\Service\Activity\ComplexActivityService}) -
 * never from a parallel AI-side description. Mirrors the logic of the manual editor's
 * {@see \Bitrix\BizprocDesigner\Infrastructure\Controller\Activity\Complex::loadSettingsAction()}
 * without copying it.
 *
 * Two modes, chosen by the assembly: the catalog mode (the constructor) describes the settings schema of every
 * sub-action of the list, the validation mode ({@see self::forValidation()}) builds the same full list and leaves the
 * schemas empty - the reverse path describes only the sub-actions its rules name
 * ({@see \Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\AgentComplexRulesValidator}).
 */
final class ComplexBlockDetailFactory
{
	/**
	 * `null` is the validation mode: the sub-actions of the list are not described.
	 */
	private ?SubActionDescriber $subActionDescriber;

	/**
	 * The catalog mode.
	 *
	 * @param SubActionDescriber|null $subActionDescriber taken as it is when given; otherwise a describer of its
	 *        own, living exactly as long as the factory.
	 */
	public function __construct(?SubActionDescriber $subActionDescriber = null)
	{
		$this->subActionDescriber = $subActionDescriber ?? new SubActionDescriber();
	}

	/**
	 * The validation mode: the full list of sub-actions with empty settings schemas.
	 */
	public static function forValidation(): self
	{
		$factory = new self();
		$factory->subActionDescriber = null;

		return $factory;
	}

	/**
	 * Returns the complex detail for the block, or `null` when the block is not a COMPLEX node
	 * (behaviour is unchanged for simple/trigger/operators blocks, which never carry a complex detail).
	 *
	 * @param string $blockType activity code of the block (any case; normalized internally)
	 * @param string|null $nodeType the block's NODE_TYPE (from the resolved description or the raw catalog array)
	 * @param array|null $documentType template document type context; gates context-locked (LOCKED) actions
	 */
	public function build(string $blockType, ?string $nodeType, ?array $documentType = null): ?ComplexBlockDetail
	{
		if ($nodeType !== ActivityNodeType::COMPLEX->value)
		{
			return null;
		}

		$complexActivityService = BizprocContainer::instance()->getComplexActivityService();
		$searcher = BizprocContainer::instance()->getActivitySearcherService();
		$actionCatalogMap = BizprocContainer::instance()->getActionCatalogMapService();

		$complexActivityCode = mb_strtolower($blockType);

		$description = $complexActivityService->getActivityDescriptionByCode($complexActivityCode);
		$actionDictionary = $description?->getComplexActivitySettings()?->actionDictionary;

		$fixedDocumentType = $complexActivityService->getFixedDocumentTypeForNodeAction($blockType);

		// Same context rule as the manual editor (Complex::loadSettingsAction): the fixed document
		// wins, otherwise the template's document type gates context-locked (LOCKED) actions.
		$filterAvailability = Container::getNodeFilterAvailability();
		$effectiveDocumentType = $filterAvailability->resolveEffectiveDocumentType($fixedDocumentType, $documentType ?? []);

		$nodeActions = [];
		foreach ($complexActivityService->getCorrespondingNodeActionActivityByName($complexActivityCode, $effectiveDocumentType) as $nodeActivity)
		{
			/** @var ActivityDescription $nodeActivity */
			$normalizedCode = $searcher->normalizeActivityCode((string)$nodeActivity->getClass());
			$nodeAction = $actionDictionary?->get($normalizedCode);
			$handlesDocument = $nodeActivity->getNodeActionSettingsDto()?->handlesDocument ?? false;
			$subActionDescription = $this->subActionDescriber?->describe($normalizedCode, $effectiveDocumentType);

			$nodeActions[] = new ComplexNodeAction(
				activityCode: $nodeAction?->activityCode ?? $normalizedCode,
				title: $nodeActivity->getName(),
				handlesDocument: $handlesDocument,
				sort: $nodeAction?->sort ?? ($nodeActivity->getSort() ?? 0),
				presetId: $nodeAction?->presetId,
				settingsSchema: $subActionDescription?->settingsSchema ?? new SettingCollection(),
				skippedSettings: $subActionDescription?->skippedSettings ?? [],
				documentSchema: $this->buildDocumentSchema($handlesDocument, $fixedDocumentType),
				classification: $actionCatalogMap->getAvailableClassification($normalizedCode),
			);
		}

		$runtimeFilterAvailable = $filterAvailability->isRuntimeAvailable($fixedDocumentType, $documentType ?? []);
		$availableBlocks = $this->resolveAvailableBlocks(
			$filterAvailability,
			$blockType,
			$fixedDocumentType,
			$documentType ?? [],
			$description,
			$runtimeFilterAvailable,
		);

		return new ComplexBlockDetail(
			nodeActions: $nodeActions,
			fixedDocumentType: $fixedDocumentType,
			filterSupported: $filterAvailability->isAvailableForNode($availableBlocks, $runtimeFilterAvailable),
			conditionSupported: $availableBlocks?->isAvailable(NodeBlockType::CONDITION) ?? true,
			loopSupported: $availableBlocks?->isAvailable(NodeBlockType::LOOP) ?? true,
			baseSettingsSupported: $availableBlocks?->isAvailable(NodeBlockType::BASE_SETTINGS) ?? false,
		);
	}

	/**
	 * Machine-readable contract of the sub-action's `document` construction field - the bizproc expression
	 * `{=<sourceBlockId>:<propertyId>}` the manual editor stores for a document-handling sub-action. Only the
	 * FORMAT is described: the concrete value set is a function of the graph topology and thus uncomputable in
	 * the catalog, so the agent assembles the value from the ancestor block's DOCUMENT return property
	 * (`returnProperties`, P11). The `documentType` mirrors the complex node's fixed document (e.g.
	 * `['crm', 'CCrmDocumentDeal', 'DEAL']`); the source block must match by module ([0]).
	 *
	 * A sub-action that does not handle the document, or a complex node without a fixed document, carries no
	 * document contract (`null`) - the key is not emitted, which is not a regression.
	 *
	 * @return array{
	 *     required: bool,
	 *     type: string,
	 *     format: string,
	 *     valueSource: string,
	 *     documentType: array,
	 * }|null
	 */
	private function buildDocumentSchema(bool $handlesDocument, ?array $fixedDocumentType): ?array
	{
		if (!$handlesDocument || $fixedDocumentType === null)
		{
			return null;
		}

		return [
			'required' => true, // == handlesDocument
			'type' => 'document',
			'format' => 'bizprocExpression', // a string like {=<sourceBlockId>:<propertyId>}
			'valueSource' => 'ancestorReturnProperty', // DOCUMENT output of an ancestor block (from returnProperties, P11)
			'documentType' => $fixedDocumentType, // [module, class, type]; source block matches by module [0]
		];
	}

	/**
	 * The block composition the node offers, as
	 * {@see \Bitrix\BizprocDesigner\Infrastructure\Controller\Activity\Complex::loadSettingsAction()}
	 * publishes it: the node's block descriptor decides, and a node without one falls back to the legacy
	 * default. `null` when the activity is not found.
	 *
	 * The two flags of the detail are read off one answer, because the save path judges both by this same
	 * descriptor ({@see \Bitrix\BizprocDesigner\Internal\Command\Activity\Complex\ValidateSingleRuleCommand})
	 * - computing them apart would let the agent build a graph the save path refuses. The filter flag also
	 * carries the runtime gate of {@see NodeFilterAvailability}, which is the fallback for a node with no
	 * declaration; the condition block has no such gate.
	 */
	private function resolveAvailableBlocks(
		NodeFilterAvailability $filterAvailability,
		string $blockType,
		?array $fixedDocumentType,
		array $documentType,
		?ActivityDescription $description,
		bool $runtimeFilterAvailable,
	): ?BlockAvailability
	{
		// The relations verdict does not affect the filter block; it is passed as the other surfaces pass it
		// so the descriptor lookup hits the catalog cache instead of rebuilding it. The description
		// build() already resolved is reused instead of a second uncached searchByCode() lookup.
		return BizprocContainer::instance()->getCapabilityCatalogService()->getAvailableBlocksForNode(
			activityType: $blockType,
			filterAvailable: $runtimeFilterAvailable,
			relationsAvailable: true,
			documentType: $filterAvailability->resolveEffectiveDocumentType($fixedDocumentType, $documentType),
			filterModuleSupported: $filterAvailability->supportsModule($fixedDocumentType, $documentType),
			description: $description,
		);
	}
}
