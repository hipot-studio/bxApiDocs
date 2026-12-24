<?php

namespace Bitrix\Market\Public\Provider;

use Bitrix\Main\Result;
use Bitrix\Market\Internal\Integration\ImBot\Support24Adapter;
use Bitrix\Market\Internal\Service\ReviewSupport\ReviewSupportContext;

class ReviewSupportProvider
{
	public function __construct(
		private ?Support24Adapter $adapter = null,
		private ?ReviewSupportContext $reviewContext = null,
	)
	{
		$this->adapter ??= new Support24Adapter();
		$this->reviewContext ??= new ReviewSupportContext();
	}

	/**
	 * Checks whether support can be offered without creating a chat or sending a message.
	 *
	 * @param int $userId
	 * @param string $appCode
	 * @param mixed $rating
	 * @return Result
	 */
	public function getAvailabilityForReview(int $userId, string $appCode, mixed $rating): Result
	{
		$data = ['available' => false];
		try
		{
			if ($this->reviewContext->normalizeReviewRating($rating) !== null && $appCode !== '')
			{
				$resolved = $this->reviewContext->resolveReviewContext($appCode);
				if ($resolved['status'] === 'ready'
					&& $this->adapter->isCurrentUser($userId)
					&& $this->adapter->selectSupportTarget($userId) !== null)
				{
					$data = ['available' => true, 'channel' => 'support24'];
				}
			}
		}
		catch (\Throwable)
		{
		}

		return (new Result())->setData($data);
	}
}
