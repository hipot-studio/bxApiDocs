<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\RuleSet;

/**
 * Whether the chain of an employee has a rule for a type of document at all - the question of the mark
 * of automatic approval in the list of processes, which promises only what the run of a task can deliver.
 *
 * The answer takes the same two filters the run takes {@see RuleEngine}: a set handed by a head covers
 * only a type that head may operate ({@see HandedSetAccess}), and a rule covers its own type or, without
 * one, every type. The conditions of the rules are not asked: they need the document, and the mark is
 * shown without reading it.
 *
 * The answer is kept per type, so a page of the list pays for each type it shows once.
 */
class RuleChainCoverage
{
	/** @var array<string, bool> by the key of the document type */
	private array $covers = [];

	/**
	 * @param RuleSet[] $chain
	 */
	public function __construct(
		private readonly array $chain,
		private readonly HandedSetAccess $handedSets = new HandedSetAccess(),
	)
	{
	}

	public function covers(DocumentComplexType $documentType): bool
	{
		return $this->covers[$documentType->getKey()] ??= $this->hasRuleFor($documentType);
	}

	private function hasRuleFor(DocumentComplexType $documentType): bool
	{
		$key = $documentType->getKey();

		foreach ($this->chain as $set)
		{
			// the rules go first: they are in memory, while the right of a head is a query
			if ($this->hasRuleOfType($set, $key) && $this->handedSets->allowsDocumentType($set, $documentType))
			{
				return true;
			}
		}

		return false;
	}

	private function hasRuleOfType(RuleSet $set, string $key): bool
	{
		foreach ($set->rules as $rule)
		{
			if ($rule->documentType === null || $rule->documentType === $key)
			{
				return true;
			}
		}

		return false;
	}
}
