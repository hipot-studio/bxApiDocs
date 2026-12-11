<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Activity;

use Bitrix\Rest\V3\Exception\LogicException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

/**
 * The change would leave the activity without a single binding, and an activity always belongs to someone.
 *
 * The code is the one the pipeline of the activity refuses with, kept for REST as it is: REST would derive one from
 * the name of the class otherwise.
 */
final class ActivityWithoutBindingsException extends LogicException implements SkipWriteToLogException
{
	public const CODE = 'CRM_ACTIVITY_WITHOUT_BINDINGS';

	public function getRegistryCode(): string
	{
		return self::CODE;
	}

	protected function getMessagePhraseCode(): string
	{
		return 'CRM_V2_REST_ACTIVITY_WITHOUT_BINDINGS';
	}
}
