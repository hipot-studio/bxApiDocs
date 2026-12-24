<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Pull\PushSender;
use Bitrix\StaffTrack\Internal\Integration\Pull\Tag;

class WatchRunChanges
{
	public function __construct(protected readonly int $userId)
	{
	}

	public function execute(): Result
	{
		$result = new Result();

		if (!$this->isPullAvailable())
		{
			return $result->setData(['pullTag' => '']);
		}

		$tag = Tag::getDeliveriesRunsTag();
		PushSender::subscribeToTag($tag);

		return $result->setData(['pullTag' => $tag]);
	}

	protected function isPullAvailable(): bool
	{
		return PushSender::isAvailable();
	}
}
