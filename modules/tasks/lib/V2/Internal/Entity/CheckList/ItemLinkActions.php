<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\CheckList;

use Bitrix\Tasks\V2\Internal\Entity\Trait\MapTypeTrait;
use Bitrix\Tasks\V2\Internal\Entity\ValueObjectInterface;

/**
 * What the asking user may do with the link of an item right now.
 *
 * Taking an item is a right and nothing more, so it stands whether the item is free or already taken; the other
 * two work on a link and need a live one besides the right. They travel together with the link itself so that a
 * client which learned of a changed link never has to keep the flags of the state the link has left.
 */
class ItemLinkActions implements ValueObjectInterface
{
	use MapTypeTrait;

	public function __construct(
		public readonly bool $createTask = false,
		public readonly bool $unlink = false,
		public readonly bool $deleteTask = false,
	)
	{
	}

	public static function mapFromArray(array $props): static
	{
		return new static(
			createTask: static::mapBool($props, 'createTask') ?? false,
			unlink: static::mapBool($props, 'unlink') ?? false,
			deleteTask: static::mapBool($props, 'deleteTask') ?? false,
		);
	}

	public function toArray(): array
	{
		return [
			'createTask' => $this->createTask,
			'unlink' => $this->unlink,
			'deleteTask' => $this->deleteTask,
		];
	}
}
