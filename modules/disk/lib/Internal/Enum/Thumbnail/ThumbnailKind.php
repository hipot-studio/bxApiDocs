<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Enum\Thumbnail;

/**
 * Source a thumbnail of a Disk file is built from.
 */
enum ThumbnailKind: string
{
	case Video = 'video';
	case Document = 'document';
	case Svg = 'svg';
}
