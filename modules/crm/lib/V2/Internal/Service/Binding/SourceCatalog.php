<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Settings\InvoiceSettings;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Main\Application;

class SourceCatalog
{
	private const TYPES = [OwnerType::COMPANY, OwnerType::CONTACT, OwnerType::LEAD,
		OwnerType::DEAL, OwnerType::QUOTE];

	/** @return list<int> */
	public function getTypes(): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$types = self::TYPES;
			if (InvoiceSettings::getCurrent()->isSmartInvoiceEnabled())
			{
				$types[] = OwnerType::SMART_INVOICE;
			}
			$rows = TypeTable::query()
				->setSelect(['ENTITY_TYPE_ID'])
				->where('IS_INITIALIZED', true)
				->setOrder(['ENTITY_TYPE_ID' => 'ASC'])
				->setCacheTtl(0)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$type = (int)$row['ENTITY_TYPE_ID'];
				if (OwnerType::isPossibleSmartProcessTypeId($type))
				{
					$types[] = $type;
				}
			}
			sort($types, SORT_NUMERIC);

			return $types;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function contains(int $type): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if (in_array($type, self::TYPES, true))
			{
				return true;
			}
			if ($type === OwnerType::SMART_INVOICE)
			{
				return InvoiceSettings::getCurrent()->isSmartInvoiceEnabled();
			}
			if (!OwnerType::isPossibleSmartProcessTypeId($type))
			{
				return false;
			}

			return (bool)TypeTable::query()
				->setSelect(['ENTITY_TYPE_ID'])
				->where('ENTITY_TYPE_ID', $type)
				->where('IS_INITIALIZED', true)
				->setLimit(1)
				->setCacheTtl(0)
				->fetch()
			;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
