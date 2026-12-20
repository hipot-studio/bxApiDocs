<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Emergency switch of video thumbnails: disabled, no video is queued or sent to the transformer.
 * Thumbnails built earlier are still shown.
 */
final class VideoThumbnailsFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
