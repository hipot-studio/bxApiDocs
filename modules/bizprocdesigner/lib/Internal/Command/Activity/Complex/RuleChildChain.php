<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Command\Activity\Complex;

use Bitrix\BizprocDesigner\Internal\Entity\ActivityData;

/**
 * Children and links one chain of a rule group is assembled into: the host node for the constructions of the
 * group, a loop for the constructions below it ({@see ConvertRuleCommand}).
 *
 * @internal
 */
final class RuleChildChain
{
	/** @var list<array> */
	private array $children = [];
	/** @var list<array{string, string}> */
	private array $links = [];
	private ?ActivityData $first = null;
	private ?ActivityData $last = null;

	/** Adds the activity to the end of the chain, linked from the one appended before it. */
	public function append(ActivityData $activity): int
	{
		if ($this->last !== null)
		{
			$this->links[] = ["{$this->last->name}:o0", "{$activity->name}:i0"];
		}

		return $this->add($activity);
	}

	/** Adds the activity as a child of the chain without linking it to anything. */
	public function add(ActivityData $activity): int
	{
		$this->children[] = $activity->toArray();
		$this->first ??= $activity;
		$this->last = $activity;

		return array_key_last($this->children);
	}

	public function addLink(string $from, string $to): void
	{
		$this->links[] = [$from, $to];
	}

	public function replaceChild(int $index, array $child): void
	{
		$this->children[$index] = $child;
	}

	public function getFirst(): ?ActivityData
	{
		return $this->first;
	}

	public function getLast(): ?ActivityData
	{
		return $this->last;
	}

	/** @return list<array> */
	public function getChildren(): array
	{
		return $this->children;
	}

	/** @return list<array{string, string}> */
	public function getLinks(): array
	{
		return $this->links;
	}
}
