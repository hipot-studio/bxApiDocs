<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Sign\Item\Collection;

/**
 * @extends Collection<MemberSignatureInfo>
 */
final class MemberSignatureInfoCollection extends Collection
{
	private bool $sourceAvailable = true;

	protected function getItemClassName(): string
	{
		return MemberSignatureInfo::class;
	}

	public function getByMemberUid(string $memberUid): ?MemberSignatureInfo
	{
		return $this->findByRule(
			static fn(MemberSignatureInfo $item): bool => $item->memberUid === $memberUid,
		);
	}

	/**
	 * Keeps "the service is unavailable" apart from "there is no record": the first has to be shown
	 * as unavailable data, the second as a dash.
	 */
	public function markSourceUnavailable(): static
	{
		$this->sourceAvailable = false;

		return $this;
	}

	public function isSourceAvailable(): bool
	{
		return $this->sourceAvailable;
	}

	public function filter(callable $condition): static
	{
		return $this->keepSourceState(parent::filter($condition));
	}

	public function sortByRule(\Closure $rule): static
	{
		return $this->keepSourceState(parent::sortByRule($rule));
	}

	/**
	 * The base collection rebuilds itself on filtering and sorting; losing the mark here would turn
	 * "data unavailable" into a dash further down the line.
	 */
	private function keepSourceState(self $collection): static
	{
		return $this->sourceAvailable ? $collection : $collection->markSourceUnavailable();
	}
}
