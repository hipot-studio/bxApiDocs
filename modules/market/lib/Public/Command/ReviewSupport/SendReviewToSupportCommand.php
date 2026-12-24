<?php

namespace Bitrix\Market\Public\Command\ReviewSupport;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class SendReviewToSupportCommand extends AbstractCommand
{
	public function __construct(
		public readonly int $userId,
		public readonly string $appCode,
		public readonly mixed $rating,
		public readonly string $text,
		private readonly SendReviewToSupportCommandHandler $handler = new SendReviewToSupportCommandHandler(),
	)
	{
	}

	protected function execute(): Result
	{
		$result = new Result();
		try
		{
			$data = ($this->handler)($this);
		}
		catch (\Throwable)
		{
			$data = ['status' => 'unknown', 'target' => null];
		}
		$result->setData($data);
		if ($data['status'] !== 'completed')
		{
			$result->addError(new Error(
				'Review support request was not completed.',
				'REVIEW_SUPPORT_' . strtoupper($data['status']),
			));
		}

		return $result;
	}
}
