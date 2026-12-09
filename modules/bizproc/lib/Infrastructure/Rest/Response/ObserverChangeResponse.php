<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Response;

use Bitrix\Rest\V3\Interaction\Response\Response;

/**
 * Response of bizproc.workflow.observer.add|delete|set: the users the call actually added and removed.
 */
final class ObserverChangeResponse extends Response
{
	/**
	 * @param list<int> $addedUserIds
	 * @param list<int> $removedUserIds
	 */
	public function __construct(public array $addedUserIds, public array $removedUserIds)
	{
	}
}
