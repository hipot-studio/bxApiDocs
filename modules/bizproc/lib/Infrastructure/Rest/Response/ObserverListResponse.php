<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Response;

use Bitrix\Rest\V3\Interaction\Response\Response;

/**
 * Response of bizproc.workflow.observer.list: the whole set of the observers, not a page.
 */
final class ObserverListResponse extends Response
{
	/**
	 * @param list<int> $userIds in the order of the provider
	 */
	public function __construct(public array $userIds)
	{
	}
}
