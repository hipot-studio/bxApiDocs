<?php

namespace Bitrix\Sign\Item\Document\Template;

use Bitrix\Sign\Item\Collection;

/**
 * @extends Collection<UsagePlace>
 */
class UsagePlaceCollection extends Collection
{
	/**
	 * @return list<array{processTitle: string, stageTitle: string, url: ?string}>
	 */
	public function toArrayList(): array
	{
		return array_map(
			static fn(UsagePlace $place): array => $place->toArray(),
			$this->toArray(),
		);
	}

	protected function getItemClassName(): string
	{
		return UsagePlace::class;
	}
}
