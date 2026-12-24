<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

/**
 * Signals a refused callback: the handler answers 403 with an empty body and runs no branch.
 */
final class DeniedException extends \RuntimeException
{
}
