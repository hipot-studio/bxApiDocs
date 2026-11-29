<?php

namespace Bitrix\BIConnector\Superset\Grid;

use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceRestTable;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\BIConnector\ExternalSource\SourceManager;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Superset\ExternalSource\CrmTracking\SourceProvider;
use Bitrix\Crm\Tracking\Internals\SourceTable;
use Bitrix\Crm\Tracking\Provider;
use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;

class ExternalSourceRepository
{
	private ExternalSourceGrid $grid;

	public function __construct(ExternalSourceGrid $grid)
	{
		$this->grid = $grid;
	}

	public static function getStaticSourceList(): array
	{
		$rawDataSource = Provider::getStaticSources();
		$actualSourceList = [];
		$filter = self::getSourceFilter();
		foreach ($rawDataSource as $source)
		{
			if (in_array($source['CODE'], $filter, true))
			{
				$actualSourceList[] = [
					'CODE' => $source['CODE'],
					'ICON_CLASS' => $source['ICON_CLASS'],
					'NAME' => $source['NAME'],
				];
			}
		}

		if (SourceManager::is1cConnectionsAvailable())
		{
			$actualSourceList[] = [
				'CODE' => Type::Source1C->value,
				'ICON_CLASS' => 'ui-icon ui-icon-service-1c',
				'NAME' => '1C',
			];
		}

		if (SourceManager::isExternalSqlConnectionsAvailable())
		{
			$actualSourceList[] = [
				'CODE' => Type::Pgsql->value,
				'NAME' => 'PostgreSQL',
			];

			$actualSourceList[] = [
				'CODE' => Type::Mysql->value,
				'NAME' => 'MySQL',
			];

			if (SourceManager::isClickhouseConnectionsAvailable())
			{
				$actualSourceList[] = [
					'CODE' => Type::Clickhouse->value,
					'NAME' => 'ClickHouse',
				];
			}
		}

		if (Loader::includeModule('rest'))
		{
			$actualSourceList[] = [
				'CODE' => Type::Rest->value,
				'NAME' => 'REST',
			];
		}

		$actualSourceList[] = [
			'CODE' => Type::Csv->value,
			'NAME' => 'CSV',
		];

		return $actualSourceList;
	}

	public static function getSourceFilter(): array
	{
		$sourceList = SourceProvider::getSources();

		return array_keys($sourceList);
	}

	public function getTotalCountForPagination(): int
	{
		$queryForBiconnectorTable = ExternalSourceTable::query()
			->setSelect(['ID'])
			->setFilter($this->grid->getOrmFilter() ?? [])
			->setCacheTtl(3600)
		;
		$this->applyUsableSourceFilter($queryForBiconnectorTable);

		$queryForCrmTable = SourceTable::query()
			->setSelect(['TITLE' => 'NAME', 'TYPE' => 'CODE'])
			->setFilter($this->grid->getOrmFilter() ?? [])
			->addFilter('=TYPE', self::getSourceFilter())
			->setCacheTtl(3600)
		;

		return $queryForBiconnectorTable->queryCountTotal() + $queryForCrmTable->queryCountTotal();
	}

	public function getRawData(): array
	{
		$biconnectorQuery = ExternalSourceTable::query()
			->setSelect($this->getBiconnectorSourceSelect())
			->addSelect(new ExpressionField('MODULE', '\'BI\''))
			->setFilter($this->grid->getOrmFilter() ?? [])
			->addFilter('=TYPE', $this->getAvailableTypes())
		;
		$this->applyUsableSourceFilter($biconnectorQuery);

		$result = $biconnectorQuery
			->unionAll(SourceTable::query()
				->setSelect($this->getCrmSourceTableSelect())
				->addSelect(new ExpressionField('DESCRIPTION', 'NULL'))
				->addSelect(new ExpressionField('MODULE', '\'CRM\''))
				->setFilter($this->grid->getOrmFilter() ?? [])
				->addFilter('=TYPE', self::getSourceFilter())
			)
			->setUnionOrder($this->grid->getOrmOrder())
			->setUnionLimit($this->grid->getOrmParams()['limit'])
			->setUnionOffset($this->grid->getOrmParams()['offset'])
			->fetchAll();

		foreach ($result as &$row)
		{
			// the sources of the CRM module stay outside the permission axis and follow the right to add external data
			$row['CAN_MANAGE'] = $row['MODULE'] === 'BI'
				? SourceAccessGuard::checkManage((int)$row['ID']) === null
				: SourceAccessGuard::checkAdd() === null
			;
			$row['ID'] .= '.' . $row['MODULE'];
		}

		return $result;
	}

	private function applyUsableSourceFilter(Query $query): void
	{
		$usableFilter = SourceAccessGuard::getUsableSourceFilter();
		if ($usableFilter)
		{
			$query->addFilter(null, $usableFilter);
		}
	}

	private function getAvailableTypes(): array
	{
		return array_column(self::getStaticSourceList(), 'CODE');
	}

	private function getBiconnectorSourceSelect(): array
	{
		return ['ID', 'TITLE', 'TYPE', 'ACTIVE', 'DATE_CREATE', 'CREATED_BY_ID', 'DESCRIPTION'];
	}

	private function getCrmSourceTableSelect(): array
	{
		return ['ID', 'TITLE' => 'NAME', 'TYPE' => 'CODE', 'ACTIVE', 'DATE_CREATE', 'CREATED_BY_ID', 'DESCRIPTION'];
	}

	public static function getRestLogoBySourceId(int $sourceId): array
	{
		static $connectorsOfSourceList = null;

		if ($connectorsOfSourceList === null)
		{
			$connectorsOfSourceList = [];
			$rawData = ExternalSourceRestTable::getList([
				'select' => ['SOURCE_ID', 'CONNECTOR.TITLE', 'CONNECTOR.LOGO'],
			])->fetchCollection();

			foreach ($rawData as $item)
			{
				$connectorsOfSourceList[$item->getSourceId()] = [
					'TITLE' => $item->getConnector()->getTitle(),
					'LOGO' => $item->getConnector()->getLogo(),
				];
			}
		}

		return $connectorsOfSourceList[$sourceId] ?? [];
	}
}
