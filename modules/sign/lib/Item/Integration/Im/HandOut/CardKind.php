<?php

namespace Bitrix\Sign\Item\Integration\Im\HandOut;

/**
 * Which of the two cards of a hand-out is being sent: the one the recipient gets and the one the person
 * who started the operation gets. The value tells the two apart inside `sign` alone - nothing of it
 * reaches the chat, where the messenger names an attachment itself.
 */
enum CardKind: string
{
	case Recipient = 'signHandOutRecipient';
	case Initiator = 'signHandOutInitiator';
}
