<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Activity;

use Bitrix\Rest\V3\Exception\LogicException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

/**
 * The activity is completed, and a completed to-do is not changed any more.
 *
 * The code is the one the command refuses with, kept for REST as it is: REST would derive one from the name of the
 * class otherwise.
 */
final class ActivityCompletedException extends LogicException implements SkipWriteToLogException
{
	public const CODE = 'CRM_ACTIVITY_COMPLETED';

	public function getRegistryCode(): string
	{
		return self::CODE;
	}

	protected function getMessagePhraseCode(): string
	{
		return 'CRM_V2_REST_ACTIVITY_COMPLETED';
	}
}
