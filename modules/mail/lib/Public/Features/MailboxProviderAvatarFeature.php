<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Import of the picture of the connected account into the avatar of a mailbox. The import writes into
 * the manual image, so it stays off until MailboxAvatarFeature is on as well.
 */
final class MailboxProviderAvatarFeature extends AbstractFlag
{
}
