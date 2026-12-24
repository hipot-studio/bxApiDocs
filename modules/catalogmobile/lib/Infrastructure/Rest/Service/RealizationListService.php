<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Crm\Binding\OrderContactCompanyTable;
use Bitrix\Crm\Order\Internals\ShipmentRealizationTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Sale\Internals\ShipmentTable;
use Bitrix\Sale\ShipmentItem;
use Bitrix\Sale\Tax\VatCalculator;

/**
 * Reads a page of the list of realizations.
 *
 * A realization is a shipment of an order marked as one, so the page is built out of three queries of its
 * own and no more: the shipments themselves, the items behind their sums, and the client bindings of their
 * orders. The rights of the CRM come on top of those and are counted separately - one query per kind of
 * client on the page, see {@see loadClients()} - and an administrator pays for none of them.
 * The old layer went row by row instead - an editor provider per row that loaded the shipment and the whole
 * order, a preview of the goods and a delivery calculation nothing ever read, plus a query for the sum -
 * and calling that assembly from here would have brought all of it along.
 */
final class RealizationListService
{
	/**
	 * Columns of the shipment query behind every field of the answer. A field left out of the request is
	 * not read. The type of the document is a constant of the list, so it costs no column at all; the sum
	 * and the client are gathered for the whole page separately, see {@see loadTotals()} and
	 * {@see loadClients()}.
	 */
	private const FIELD_COLUMNS = [
		'title' => ['ACCOUNT_NUMBER'],
		'accountNumber' => ['ACCOUNT_NUMBER'],
		'status' => ['DEDUCTED', 'EMP_DEDUCTED_ID'],
		'statusName' => ['DEDUCTED', 'EMP_DEDUCTED_ID'],
		'total' => ['CURRENCY'],
		'dateInsert' => ['DATE_INSERT'],
		'dateUpdate' => ['DATE_UPDATE'],
		'client' => ['ORDER_ID'],
	];

	private const RESPONSIBLE_FIELD = 'responsible';

	/** Fields of the employee behind the reference, aliased so that they arrive flat under a name of ours. */
	private const RESPONSIBLE_COLUMNS = [
		'name' => 'NAME',
		'lastName' => 'LAST_NAME',
		'secondName' => 'SECOND_NAME',
		'photoId' => 'PERSONAL_PHOTO',
	];

	private const ORDER = ['DATE_UPDATE' => 'DESC'];

	private const REALIZATION_REFERENCE = 'SHIPMENT_REALIZATION';

	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * @param string[] $documentTypes types the caller asks for; they decide admission alone - a shipment
	 *                                has no type of its own to narrow the query down by
	 * @param array $fields fields of the answer as the request asks for them; an empty list means every field
	 * @param int[] $ids ids to narrow the page down to, to refresh the rows the caller already holds
	 *
	 * @return array rows of the query, in the shape the mapper of the list expects
	 *
	 * @throws \Bitrix\Main\LoaderException when the portal has no catalog, no sales or no CRM
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 */
	public function list(
		array $documentTypes,
		array $fields,
		?string $search,
		array $ids,
		int $limit,
		int $offset,
	): array
	{
		// Sales and CRM are as required here as the catalog is: without them a realization has neither
		// a shipment to read nor a client to name.
		Loader::requireModule('catalog');
		Loader::requireModule('sale');
		Loader::requireModule('crm');

		$this->accessSupport->assertDocumentListAccess($documentTypes);

		$rows = ShipmentTable::getList([
			'select' => self::buildSelect($fields),
			'filter' => $this->buildFilter($search, $ids),
			'order' => self::ORDER,
			// Pagination belongs to the platform; the query only keeps it within what the database accepts.
			'limit' => max($limit, 1),
			'offset' => max($offset, 0),
			'runtime' => [
				new Reference(
					self::REALIZATION_REFERENCE,
					ShipmentRealizationTable::class,
					Join::on('this.ID', 'ref.SHIPMENT_ID'),
					['join_type' => 'LEFT'],
				),
			],
		])->fetchAll();

		return $this->enrichPage($rows, $fields);
	}

	/**
	 * Gathers what the shipment query alone does not hold, once for the whole page.
	 *
	 * A row that lost its id along the way is dropped rather than mapped: the old layer built an editor
	 * provider out of the id at this very point and let the whole page fall over an id that no longer
	 * pointed anywhere.
	 */
	private function enrichPage(array $rows, array $fields): array
	{
		$rows = array_values(array_filter($rows, static fn(array $row): bool => (int)($row['ID'] ?? 0) > 0));
		if ($rows === [])
		{
			return [];
		}

		$shipmentIds = array_map(static fn(array $row): int => (int)$row['ID'], $rows);

		$wantsTotal = self::isRequested('total', $fields);
		$totals = $wantsTotal ? self::loadTotals($shipmentIds) : [];
		$clients = self::isRequested('client', $fields) ? $this->loadClients($rows) : [];

		foreach ($rows as &$row)
		{
			$shipmentId = (int)$row['ID'];

			if ($wantsTotal)
			{
				// A shipment whose items are gone is worth zero; it does not take the page down with it.
				$row['TOTAL'] = $totals[$shipmentId] ?? 0.0;
			}

			if (isset($clients[$shipmentId]))
			{
				$row['CLIENT'] = $clients[$shipmentId];
			}
		}
		unset($row);

		return $rows;
	}

	/**
	 * Sums the items of every shipment of the page in one query.
	 *
	 * The tax is added to the price when it is not in it already - the sum of a realization has never been
	 * the total of its order, and reading that field instead would answer with another number.
	 *
	 * @param int[] $shipmentIds
	 *
	 * @return array<int, float> sum by shipment id
	 */
	private static function loadTotals(array $shipmentIds): array
	{
		$items = ShipmentItem::getList([
			'select' => [
				'ORDER_DELIVERY_ID',
				'QUANTITY',
				'PRICE' => 'BASKET.PRICE',
				'VAT_RATE' => 'BASKET.VAT_RATE',
				'VAT_INCLUDED' => 'BASKET.VAT_INCLUDED',
			],
			'filter' => ['@ORDER_DELIVERY_ID' => $shipmentIds],
		]);

		$totals = [];
		$calculators = [];
		while ($item = $items->fetch())
		{
			$price = (float)$item['PRICE'];
			$vatRate = $item['VAT_RATE'];
			if ($vatRate !== null && $item['VAT_INCLUDED'] !== 'Y')
			{
				$rate = (string)$vatRate;
				$calculators[$rate] ??= new VatCalculator((float)$vatRate);
				$price = $calculators[$rate]->accrue($price);
			}

			$shipmentId = (int)$item['ORDER_DELIVERY_ID'];
			$totals[$shipmentId] = ($totals[$shipmentId] ?? 0.0) + $price * (float)$item['QUANTITY'];
		}

		return $totals;
	}

	/**
	 * Reads the client bindings of the orders of the page in one query.
	 *
	 * The right to read is checked entity by entity, as it was, and an entity the caller may not read does
	 * not reach the answer. One check per entity serves every row it appears in, and the attributes every
	 * check reads are gathered for the whole page beforehand - one query per kind of client instead of
	 * three per entity, which on a full page of companies and contacts was the bulk of the work.
	 *
	 * @return array<int, array{COMPANY_ID: int|null, CONTACT_IDS: int[]}> client by shipment id
	 */
	private function loadClients(array $rows): array
	{
		$orderIdByShipment = [];
		foreach ($rows as $row)
		{
			$orderId = (int)($row['ORDER_ID'] ?? 0);
			if ($orderId > 0)
			{
				$orderIdByShipment[(int)$row['ID']] = $orderId;
			}
		}

		if ($orderIdByShipment === [])
		{
			return [];
		}

		$bindings = OrderContactCompanyTable::getList([
			'select' => ['ORDER_ID', 'ENTITY_ID', 'ENTITY_TYPE_ID', 'IS_PRIMARY'],
			'filter' => ['@ORDER_ID' => array_values(array_unique($orderIdByShipment))],
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
		])->fetchAll();

		self::warmUpCrmPermissions($bindings);

		$clientByOrder = [];
		$readable = [];
		foreach ($bindings as $binding)
		{
			$entityId = (int)$binding['ENTITY_ID'];
			$entityTypeId = (int)$binding['ENTITY_TYPE_ID'];
			if ($entityId <= 0)
			{
				continue;
			}

			$readable[$entityTypeId][$entityId] ??= $this->canReadCrmEntity($entityTypeId, $entityId);
			if (!$readable[$entityTypeId][$entityId])
			{
				continue;
			}

			$orderId = (int)$binding['ORDER_ID'];
			$clientByOrder[$orderId] ??= ['COMPANY_ID' => null, 'CONTACT_IDS' => []];

			if ($entityTypeId === \CCrmOwnerType::Company)
			{
				// Only the primary company counts as the client of the order, the way the old list read it.
				if ($binding['IS_PRIMARY'] === 'Y' && $clientByOrder[$orderId]['COMPANY_ID'] === null)
				{
					$clientByOrder[$orderId]['COMPANY_ID'] = $entityId;
				}
			}
			elseif ($entityTypeId === \CCrmOwnerType::Contact)
			{
				$clientByOrder[$orderId]['CONTACT_IDS'][] = $entityId;
			}
		}

		$clients = [];
		foreach ($orderIdByShipment as $shipmentId => $orderId)
		{
			if (isset($clientByOrder[$orderId]))
			{
				$clients[$shipmentId] = $clientByOrder[$orderId];
			}
		}

		return $clients;
	}

	private function canReadCrmEntity(int $entityTypeId, int $entityId): bool
	{
		return Container::getInstance()->getUserPermissions()->item()->canRead($entityTypeId, $entityId);
	}

	/**
	 * Reads the permission attributes of every client of the page at once, so that the checks that follow
	 * find them in place instead of asking for them one entity at a time.
	 *
	 * An administrator is answered before a single attribute is read, so warming them up for him would
	 * buy queries and nothing else.
	 *
	 * @param array $bindings rows of the client bindings, as the query gave them
	 */
	private static function warmUpCrmPermissions(array $bindings): void
	{
		$userPermissions = Container::getInstance()->getUserPermissions();
		if ($userPermissions->isAdmin())
		{
			return;
		}

		// Only the two kinds of client the loop below reads are warmed up: an unknown kind has no security
		// controller to warm, and the answer for it would be no different from the one it gets now.
		$idsByType = [];
		foreach ($bindings as $binding)
		{
			$entityId = (int)$binding['ENTITY_ID'];
			$entityTypeId = (int)$binding['ENTITY_TYPE_ID'];
			if ($entityId > 0 && in_array($entityTypeId, [\CCrmOwnerType::Company, \CCrmOwnerType::Contact], true))
			{
				$idsByType[$entityTypeId][$entityId] = $entityId;
			}
		}

		foreach ($idsByType as $entityTypeId => $entityIds)
		{
			$userPermissions->item()->preloadPermissionAttributes($entityTypeId, array_values($entityIds));
		}
	}

	/**
	 * The base filter is two conditions, not one: the mark of a realization tells a realization from an
	 * ordinary shipment, and the mark of a system shipment keeps the shipment every order carries for its
	 * own bookkeeping out of the list.
	 */
	private function buildFilter(?string $search, array $ids): array
	{
		$filter = [
			'=' . self::REALIZATION_REFERENCE . '.IS_REALIZATION' => 'Y',
			'=SYSTEM' => 'N',
		];

		if ($search !== null && $search !== '')
		{
			// The number of the shipment is the whole of the search: neither the title nor the client is looked through.
			$filter['=%ACCOUNT_NUMBER'] = '%' . $search . '%';
		}

		// Both access filters go in as one nested group, joined by "and" with everything above.
		$accessFilters = $this->accessSupport->getAccessFilters(ShipmentTable::class);
		if ($accessFilters !== [])
		{
			$filter[] = $accessFilters;
		}

		if ($ids !== [])
		{
			$filter['@ID'] = array_values(array_map(static fn($id): int => (int)$id, $ids));
		}

		return $filter;
	}

	private static function buildSelect(array $fields): array
	{
		// The id keys the sum and the client of every row, so it is read whether it was asked for or not.
		$columns = ['ID' => 'ID'];
		foreach (self::FIELD_COLUMNS as $field => $fieldColumns)
		{
			if (!self::isRequested($field, $fields))
			{
				continue;
			}

			foreach ($fieldColumns as $column)
			{
				$columns[$column] = $column;
			}
		}

		$select = array_values($columns);

		if (self::isRequested(self::RESPONSIBLE_FIELD, $fields))
		{
			// The id of the employee is what tells a shipment with no responsible from one with it,
			// so it comes along with any field of the employee that was asked for.
			$select[] = 'RESPONSIBLE_ID';

			$nested = $fields[self::RESPONSIBLE_FIELD] ?? null;
			$nested = is_array($nested) ? $nested : [];
			foreach (self::RESPONSIBLE_COLUMNS as $nestedField => $column)
			{
				if (self::isRequested($nestedField, $nested))
				{
					$select['RESPONSIBLE_' . $column] = 'RESPONSIBLE_BY.' . $column;
				}
			}
		}

		return $select;
	}

	/**
	 * A field asked for by value alone is named by value; a field asked for a level deeper is named by key.
	 * An empty list means every field of this level.
	 */
	private static function isRequested(string $field, array $fields): bool
	{
		return $fields === []
			|| in_array($field, $fields, true)
			|| array_key_exists($field, $fields)
		;
	}
}
