<?php

declare(strict_types=1);

namespace Bitrix\Booking\Controller\V1\Response;

class MainPageGetCountersResponse implements \JsonSerializable
{
	public function __construct(
		public readonly int $totalClientsToday,
		public readonly int|null $totalClients = null,
		public readonly array $counters = [],
		public readonly array $moneyStatistics = [],
	)
	{
	}

	public function jsonSerialize(): array
	{
		$clientStatistics = [
			'totalToday' => $this->totalClientsToday,
		];

		// the total is optional: the client tells the states apart by the presence of the key
		if ($this->totalClients !== null)
		{
			$clientStatistics['total'] = $this->totalClients;
		}

		return [
			'clientStatistics' => $clientStatistics,
			'moneyStatistics' => $this->moneyStatistics,
			'counters' => $this->counters,
		];
	}
}
