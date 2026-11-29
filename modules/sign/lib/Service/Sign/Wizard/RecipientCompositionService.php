<?php

namespace Bitrix\Sign\Service\Sign\Wizard;

use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Item\Document\WizardRecipientComposition;
use Bitrix\Sign\Item\Hr\EntitySelector\Entity;
use Bitrix\Sign\Item\Hr\EntitySelector\EntityCollection;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Service\SignersListService;
use Bitrix\Sign\Type\Hr\EntitySelector\EntityType;

final class RecipientCompositionService
{
	public const ERROR_SOURCE_LIMIT_EXCEEDED = 'SIGN_HAND_OUT_RECIPIENT_SOURCES_LIMIT_EXCEEDED';
	public const ERROR_RECIPIENT_LIMIT_EXCEEDED = 'SIGN_HAND_OUT_RECIPIENTS_LIMIT_EXCEEDED';

	private const MAX_SOURCE_COUNT = 100;
	private const MAX_RECIPIENT_COUNT = 1000;
	private const EMPTY_SELECTION_ERROR = 'SIGN_B2E_MEMBER_SELECTION_EMPTY';
	private const MEMBER_LIMIT_ERROR = 'SIGN_B2E_MEMBER_LIMIT_EXCEEDED';

	public function __construct(
		private readonly MemberService $memberService,
		private readonly SignersListService $signersListService,
	)
	{
	}

	/**
	 * Resolves independent signing and hand-out compositions from selector sources.
	 */
	public function resolve(
		EntityCollection $signers,
		EntityCollection $recipients,
		bool $excludeRejected,
		bool $includeExcluded,
		bool $enabled,
	): Main\Result
	{
		$signerSources = $this->indexSources($signers);
		$recipientSources = $enabled ? $this->indexSources($recipients) : [];
		$allSources = $signerSources + $recipientSources;
		if (count($allSources) > self::MAX_SOURCE_COUNT)
		{
			return $this->createLimitError(
				self::ERROR_SOURCE_LIMIT_EXCEEDED,
				self::MAX_SOURCE_COUNT,
			);
		}

		$resolvedBySource = [];
		$allResolvedIds = [];
		foreach ($allSources as $sourceKey => $entity)
		{
			$sourceResult = $this->memberService->resolveUniqueSignerIds(
				new EntityCollection($entity),
				false,
				self::MAX_RECIPIENT_COUNT,
			);
			if (!$sourceResult->isSuccess())
			{
				if ($this->isEmptySelectionResult($sourceResult))
				{
					$resolvedBySource[$sourceKey] = [];

					continue;
				}

				if ($sourceResult->getErrorCollection()->getErrorByCode(self::MEMBER_LIMIT_ERROR) !== null)
				{
					return $this->createLimitError(
						self::ERROR_RECIPIENT_LIMIT_EXCEEDED,
						self::MAX_RECIPIENT_COUNT,
					);
				}

				return (new Main\Result())->addErrors($sourceResult->getErrors());
			}

			$sourceIds = self::normalizeIds($sourceResult->getData()['userIds'] ?? []);
			$resolvedBySource[$sourceKey] = $sourceIds;
			foreach ($sourceIds as $userId)
			{
				$allResolvedIds[$userId] = true;
				if (count($allResolvedIds) > self::MAX_RECIPIENT_COUNT)
				{
					return $this->createLimitError(
						self::ERROR_RECIPIENT_LIMIT_EXCEEDED,
						self::MAX_RECIPIENT_COUNT,
					);
				}
			}
		}

		$initialSignerIds = $this->mergeSourceIds($signerSources, $resolvedBySource);
		$excludedIds = $excludeRejected
			? $this->resolveExcludedIds($initialSignerIds)
			: [];
		$signerIds = self::subtractIds($initialSignerIds, $excludedIds);
		$manualHandOutIds = $this->mergeSourceIds($recipientSources, $resolvedBySource);
		$handOutIds = $manualHandOutIds;
		$includeExcluded = $enabled && $excludeRejected && $includeExcluded;
		if ($includeExcluded)
		{
			$handOutIds = self::mergeIds($handOutIds, $excludedIds);
		}
		$handOutIds = self::subtractIds($handOutIds, $signerIds);

		$chips = [];
		foreach ($recipientSources as $sourceKey => $entity)
		{
			$sourceIds = $resolvedBySource[$sourceKey] ?? [];
			$overlapIds = self::intersectIds($sourceIds, $signerIds);
			$effectiveIds = self::subtractIds($sourceIds, $signerIds);
			$chips[] = [
				'entityType' => self::externalEntityType($entity),
				'entityId' => self::externalEntityId($entity),
				'total' => count($sourceIds),
				'effective' => count($effectiveIds),
				'overlap' => count($overlapIds),
			];
		}

		$overlapIds = self::intersectIds($manualHandOutIds, $signerIds);
		$overlapCount = count($overlapIds);
		$excludedChip = $includeExcluded && $excludedIds !== []
			? ['total' => count($excludedIds), 'effective' => count($excludedIds)]
			: null;
		$composition = new WizardRecipientComposition(
			signerIds: $signerIds,
			handOutIds: $handOutIds,
			excludedIds: $excludedIds,
			chips: $chips,
			excludedChip: $excludedChip,
			overlapCount: $overlapCount,
			overlapIds: $overlapIds,
		);

		return (new Main\Result())->setData(['composition' => $composition]);
	}

	/**
	 * @return array<string, Entity>
	 */
	private function indexSources(EntityCollection $entities): array
	{
		$indexed = [];
		foreach ($entities as $entity)
		{
			$indexed[self::sourceKey($entity)] ??= $entity;
		}

		return $indexed;
	}

	/**
	 * @param array<string, Entity> $sources
	 * @param array<string, list<int>> $resolvedBySource
	 *
	 * @return list<int>
	 */
	private function mergeSourceIds(array $sources, array $resolvedBySource): array
	{
		$ids = [];
		foreach (array_keys($sources) as $sourceKey)
		{
			$ids = self::mergeIds($ids, $resolvedBySource[$sourceKey] ?? []);
		}

		return $ids;
	}

	/**
	 * @param list<int> $initialSignerIds
	 *
	 * @return list<int>
	 */
	private function resolveExcludedIds(array $initialSignerIds): array
	{
		if ($initialSignerIds === [])
		{
			return [];
		}

		$rejectedIds = $this->signersListService->listRejectedSignerIdsByUserIds($initialSignerIds);

		return self::intersectIds(self::normalizeIds($rejectedIds), $initialSignerIds);
	}

	private function isEmptySelectionResult(Main\Result $result): bool
	{
		$errors = $result->getErrors();
		if ($errors === [])
		{
			return false;
		}

		foreach ($errors as $error)
		{
			if ($error->getCode() !== self::EMPTY_SELECTION_ERROR)
			{
				return false;
			}
		}

		return true;
	}

	private function createLimitError(string $code, int $limit): Main\Result
	{
		return (new Main\Result())->addError(
			new Main\Error(
				(string)Loc::getMessage(
					'SIGN_SERVICE_SIGN_WIZARD_RECIPIENT_COMPOSITION_ERROR_LIMIT_EXCEEDED',
					['#LIMIT#' => $limit],
				),
				$code,
				['limit' => $limit],
			),
		);
	}

	private static function sourceKey(Entity $entity): string
	{
		return $entity->entityType->value . ':' . self::externalEntityId($entity);
	}

	private static function externalEntityType(Entity $entity): string
	{
		return EntityType::getAll()[$entity->entityType->value] ?? '';
	}

	private static function externalEntityId(Entity $entity): int|string
	{
		return $entity->entityType === EntityType::FlatDepartment
			? $entity->entityId . ':F'
			: $entity->entityId;
	}

	/**
	 * @param array<int|string> $ids
	 *
	 * @return list<int>
	 */
	private static function normalizeIds(array $ids): array
	{
		$normalized = [];
		foreach ($ids as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$normalized[$id] = true;
			}
		}

		$ids = array_keys($normalized);
		sort($ids, SORT_NUMERIC);

		return $ids;
	}

	/**
	 * @param list<int> $left
	 * @param list<int> $right
	 *
	 * @return list<int>
	 */
	private static function mergeIds(array $left, array $right): array
	{
		return self::normalizeIds([...$left, ...$right]);
	}

	/**
	 * @param list<int> $left
	 * @param list<int> $right
	 *
	 * @return list<int>
	 */
	private static function subtractIds(array $left, array $right): array
	{
		$rightMap = array_fill_keys($right, true);

		return array_values(array_filter(
			$left,
			static fn(int $id): bool => !isset($rightMap[$id]),
		));
	}

	/**
	 * @param list<int> $left
	 * @param list<int> $right
	 *
	 * @return list<int>
	 */
	private static function intersectIds(array $left, array $right): array
	{
		$rightMap = array_fill_keys($right, true);

		return array_values(array_filter(
			$left,
			static fn(int $id): bool => isset($rightMap[$id]),
		));
	}
}
