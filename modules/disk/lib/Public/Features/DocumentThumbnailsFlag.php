<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Emergency switch of document thumbnails: disabled, no document is queued or sent to the transformer.
 * Thumbnails built earlier are still shown.
 */
final class DocumentThumbnailsFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
