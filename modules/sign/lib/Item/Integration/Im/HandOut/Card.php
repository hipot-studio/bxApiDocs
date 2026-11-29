<?php

namespace Bitrix\Sign\Item\Integration\Im\HandOut;

/**
 * A chat card of a hand-out, written the way it is meant to be read and not the way the messenger
 * stores it: an illustration and the text of the message under it.
 *
 * The card of a hand-out is deliberately apart from `Item\Integration\Im\Message`. That family is
 * rendered by a component of the `im` module, which takes its texts from a map of its own kinds, so a
 * card whose whole text is written here cannot travel through it (SDD [P3.T3]).
 *
 * The whole of what the card says lives in the text of the message: the attachment carries the picture
 * alone, and a body repeated inside it would be read twice. The heading stays apart from the text for
 * the places where only one line of the card is shown - a push, a preview of the chat list.
 */
final class Card
{
	public function __construct(
		public readonly CardKind $kind,
		public readonly int $fromUserId,
		public readonly int $toUserId,
		public readonly string $title,
		public readonly string $text,
		public readonly ?CardIllustration $illustration = null,
	)
	{
	}
}
