<?php

namespace Bitrix\Market\Public\Command\ReviewSupport;

use Bitrix\Market\Internal\Service\ReviewSupport\ReviewSupport;

class SendReviewToSupportCommandHandler
{
	public function __construct(private readonly ReviewSupport $service = new ReviewSupport())
	{
	}

	/**
	 * Sends the review through the internal support service.
	 *
	 * @param SendReviewToSupportCommand $command
	 * @return array{status:string,target:?array{type:string,dialogId:string}}
	 */
	public function __invoke(SendReviewToSupportCommand $command): array
	{
		return $this->service->sendReviewToSupport(
			$command->userId,
			$command->appCode,
			$command->rating,
			$command->text,
		);
	}
}
