<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im\Param;

/**
 * Names of the request template triple in the message `PARAMS`.
 *
 * They live apart from ImBot because the type declaration of the module is read from
 * Params::initTypes(), which im resolves lazily out of Params::getType() - that is, in almost any
 * request of im that touches message params, chats of other modules included. Naming them here
 * keeps ImBot and its parent \Bitrix\ImBot\Bot\Base out of that path, the way the repeat pair
 * already does through RepeatUsageContextParam.
 *
 * Stored rows in b_im_message_param are keyed by these literals, so a rename orphans every triple
 * written before it.
 */
final class RequestTemplateParam
{
	public const ID_PARAM_NAME = 'AI_REQUEST_TEMPLATE_ID';
	public const TYPE_PARAM_NAME = 'AI_REQUEST_TEMPLATE_TYPE';
	public const VERSION_PARAM_NAME = 'AI_REQUEST_TEMPLATE_VERSION';
}
