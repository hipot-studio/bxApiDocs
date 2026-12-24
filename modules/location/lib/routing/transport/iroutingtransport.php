<?php

namespace Bitrix\Location\Routing\Transport;

use Bitrix\Location\Routing\TravelProfile;

interface IRoutingTransport
{
	/**
	 * @param list<array{float, float}> $points Points as [lat, lon].
	 * @param list<int> $sources Indexes in $points.
	 * @param list<int> $destinations Indexes in $points.
	 */
	public function table(
		array $points,
		array $sources,
		array $destinations,
		int $deadlineSeconds,
		TravelProfile $profile = TravelProfile::Car,
	): TransportResponse;

	/**
	 * @param list<array{float, float}> $points Points as [lat, lon].
	 */
	public function route(
		array $points,
		bool $geometry,
		int $deadlineSeconds,
		TravelProfile $profile = TravelProfile::Car,
	): TransportResponse;

	public function optimize(array $vroomInput, int $deadlineSeconds): TransportResponse;

	public function canOptimize(): bool;
}
