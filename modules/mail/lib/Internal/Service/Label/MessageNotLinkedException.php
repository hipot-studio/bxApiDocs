<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

/**
 * A message stored without a copy of it to be found in the mailbox. The sync tick writes MESSAGE_ID
 * into the copy only after the message itself is stored, so this is what a reader arriving between
 * those two writes sees - and what a message whose copies were deleted outright looks like as well.
 */
class MessageNotLinkedException extends \RuntimeException
{
}
