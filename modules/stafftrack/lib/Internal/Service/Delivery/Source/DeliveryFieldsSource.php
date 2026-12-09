<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Source;

/**
 * Where the delivery fields of CRM clients come from: the address, the days and the time window. CRM has no such
 * system fields yet, so the registry reads them through this interface; the stand reads a fixture.
 *
 * @phpstan-type DeliveryFields array{
 *     clientType: 'company'|'contact',
 *     clientId: int,
 *     address: string,
 *     latitude: ?float,
 *     longitude: ?float,
 *     days: list<int>,
 *     windowFrom: ?int,
 *     windowTo: ?int,
 * }
 */
interface DeliveryFieldsSource
{
	/**
	 * Returns the delivery fields of every client that has them. The days are ISO days of the week 1-7, a window
	 * bound is minutes from midnight; a client whose address was not found has no coordinates.
	 *
	 * @return list<DeliveryFields>
	 */
	public function getAll(): array;
}
