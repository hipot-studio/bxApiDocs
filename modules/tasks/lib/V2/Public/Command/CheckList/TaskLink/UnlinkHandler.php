<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\CheckList\TaskLink;

use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkService;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;

class UnlinkHandler
{
	public function __construct(
		private readonly TaskLinkService $taskLinkService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
	)
	{
	}

	public function __invoke(UnlinkCommand $command): Result
	{
		return $this->consistencyResolver->resolve('checklist.link.unlink')->wrap(
			fn (): Result => $this->taskLinkService->unlink($command->itemId, $command->userId),
		);
	}
}
