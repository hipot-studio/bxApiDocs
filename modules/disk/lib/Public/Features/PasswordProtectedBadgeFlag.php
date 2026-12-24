<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The interface of a document locked with a password: the badge in the lists, the card and the header of
 * the document, the warnings of the sharing windows and the stub of the viewer.
 * The detection of the protection itself (ENCRYPTION_STATE) does not depend on it.
 */
final class PasswordProtectedBadgeFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
