<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\RuleMemoryRepository;
use Bitrix\Main\ArgumentException;

/**
 * Restores the last submitted rule, keeping unavailable fields for explicit repair in the editor.
 * Missing or unparseable memory and strictness-only drift fall back to the type's starter rule.
 */
final class RuleMemory
{
	public function __construct(
		private readonly RuleMemoryRepository $repository = new RuleMemoryRepository(),
		private readonly FieldCatalog $fields = new FieldCatalog(),
	)
	{
	}

	/**
	 * Called once a rule has already passed startRun's own field and strictness checks — an
	 * unusable rule is never worth remembering over whatever usable one was there before.
	 */
	public function remember(int $userId, int $entityTypeId, SearchRule $rule): void
	{
		if ($userId <= 0)
		{
			return;
		}

		$this->repository->save($userId, $entityTypeId, $rule->toArray());
	}

	/** @return array<int, array{fieldId: string, strictness: string, isOrJoined: bool}> */
	public function resolve(int $userId, int $entityTypeId): array
	{
		if ($userId > 0)
		{
			$stored = $this->repository->get($userId, $entityTypeId);
			if ($stored !== null)
			{
				$usable = $this->usableFormOf($stored, $entityTypeId, $userId);
				if ($usable !== null)
				{
					return $usable;
				}
			}
		}

		return $this->fields->getDefaultRule($entityTypeId, $userId);
	}

	/**
	 * @param array $stored a DTO-01 array as it was saved, possibly stale by now
	 * @return array<int, array{fieldId: string, strictness: string, isOrJoined: bool}>|null null
	 *     when the stored rule cannot be restored for editing
	 */
	private function usableFormOf(array $stored, int $entityTypeId, int $userId): ?array
	{
		try
		{
			$rule = SearchRule::fromArray($stored);
		}
		catch (ArgumentException)
		{
			return null;
		}

		$applicability = $this->fields->checkRule($entityTypeId, $rule, $userId);
		if ($applicability->missingFieldIds === [] && !$applicability->isApplicable())
		{
			return null;
		}

		return $rule->toArray();
	}
}
