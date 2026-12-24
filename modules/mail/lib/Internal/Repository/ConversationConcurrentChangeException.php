<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Repository;

/**
 * A conversation changed under a write of the projection that computed its activity before: the write is rolled
 * back and computed again rather than replacing what the other writer has just stored.
 */
class ConversationConcurrentChangeException extends ConversationProjectionException
{
}
