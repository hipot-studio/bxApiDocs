<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker;

use Bitrix\Main\Web\Http;

/**
 * Body of a reading that ends when the budget of the request does. The transports of the core know two
 * waits - one for the connection and one for the pause between portions - and neither is a limit on the
 * reading as a whole, so a storage handing the body over drop by drop holds the worker for as long as it
 * likes. Every portion of a body passes through here, so this is where the deadline is held: a portion
 * arriving past it breaks the reading the way a network error does, and the transports of the core answer
 * a body that refuses to be written the same way either of them answers a broken connection.
 */
final class StorageReadStream extends Http\Stream
{
	/** @var callable|null tells whether the budget of the request is already spent */
	private $isOverDeadline = null;

	public function setDeadline(callable $isOverDeadline): void
	{
		$this->isOverDeadline = $isOverDeadline;
	}

	public function write(string $string): int
	{
		if ($this->isOverDeadline !== null && ($this->isOverDeadline)())
		{
			throw new \RuntimeException('The budget of the reading is spent');
		}

		return parent::write($string);
	}
}
