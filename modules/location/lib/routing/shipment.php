<?php

namespace Bitrix\Location\Routing;

/**
 * A pickup that must be visited before its delivery by the same vehicle.
 */
final class Shipment
{
	public function __construct(
		private readonly int $id,
		private readonly ShipmentStep $pickup,
		private readonly ShipmentStep $delivery,
	)
	{
	}

	public function getId(): int
	{
		return $this->id;
	}

	public function getPickup(): ShipmentStep
	{
		return $this->pickup;
	}

	public function getDelivery(): ShipmentStep
	{
		return $this->delivery;
	}
}
