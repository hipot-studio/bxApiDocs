<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\AnnualSummary;

use Bitrix\Main\Entity\EntityCollection;

/**
 * @method \ArrayIterator<int, Card> getIterator()
 */
final class CardCollection extends EntityCollection
{
	public function toArray(): array
	{
		return $this->map(static fn(Card $card): array => $card->toArray());
	}

	protected static function getEntityClass(): string
	{
		return Card::class;
	}
}
