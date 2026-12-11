<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Activity;

use Bitrix\Rest\V3\Exception\LogicException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

/**
 * The binding to move the activity from is not among the bindings of the activity.
 *
 * A logic refusal rather than a denial of access: it is answered only once the right to change that parent is
 * granted, so it tells nothing the user may not see.
 */
final class ActivityBindingNotFoundException extends LogicException implements SkipWriteToLogException
{
	public const CODE = 'CRM_ACTIVITY_BINDING_NOT_FOUND';

	public function getRegistryCode(): string
	{
		return self::CODE;
	}

	protected function getMessagePhraseCode(): string
	{
		return 'CRM_V2_REST_ACTIVITY_BINDING_NOT_FOUND';
	}
}
