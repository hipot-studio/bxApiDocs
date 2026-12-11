<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * The shape the text of a description reaches a surface in ({@see
 * \Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard::hints()}).
 *
 * The header of a field on a card draws the hint as html, so the text is encoded beforehand; the header
 * of a column of a list encodes it itself, so the text goes raw. Bringing the two to one shape is either
 * a path for markup onto the card or visible entities in the header of a column.
 *
 * @internal
 */
enum HintValueForm: string
{
	case Encoded = 'encoded';

	case Raw = 'raw';
}
