<?php

namespace Bitrix\Sign\Item\Integration\Im\HandOut;

/**
 * The illustration of a hand-out card, always with the size it is drawn in: a picture handed to the
 * messenger without one is stretched to the whole width of the attachment and takes over the card.
 */
final class CardIllustration
{
	public function __construct(
		public readonly string $url,
		public readonly int $width,
		public readonly int $height,
	)
	{
	}
}
