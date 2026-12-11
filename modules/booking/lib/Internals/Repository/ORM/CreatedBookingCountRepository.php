<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository\ORM;

use Bitrix\Booking\Internals\Model\BookingTable;
use Bitrix\Booking\Internals\Repository\CreatedBookingCountRepositoryInterface;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

class CreatedBookingCountRepository implements CreatedBookingCountRepositoryInterface
{
	public function getCountOfNotDeletedCreatedInPeriod(Date $from, Date $to): int
	{
		$fromMidnight = $this->getServerMidnight($from);
		$toMidnight = $this->getServerMidnight($to);
		if ($fromMidnight->getTimestamp() >= $toMidnight->getTimestamp())
		{
			return 0;
		}

		$row = BookingTable::query()
			->setSelect(['COUNT'])
			->registerRuntimeField('COUNT', new ExpressionField('COUNT', 'COUNT(*)'))
			->where('CREATED_AT', '>=', $fromMidnight)
			->where('CREATED_AT', '<', $toMidnight)
			->where('IS_DELETED', '=', 'N')
			->fetch()
		;

		return (int)$row['COUNT'];
	}

	private function getServerMidnight(Date $date): DateTime
	{
		return new DateTime($date->format('Y-m-d') . ' 00:00:00', 'Y-m-d H:i:s');
	}
}
