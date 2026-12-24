<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthCollection;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingOptionType;
use Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable;
use Bitrix\AiAssistant\RemoteMcp\Model\McpUserAuthTable;
use Bitrix\AiAssistant\RemoteMcp\Repository\Mapper\McpUserGridRepositoryMapper;
use Bitrix\AiAssistant\RemoteMcp\Service\McpServerFeatureFilter;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

class McpAdminGridRepository
{
	private McpUserGridRepositoryMapper $mapper;
	private McpServerFeatureFilter $featureFilter;

	public function __construct(?McpServerFeatureFilter $featureFilter = null)
	{
		$this->mapper = new McpUserGridRepositoryMapper();
		$this->featureFilter = $featureFilter ?? new McpServerFeatureFilter();
	}

	public function search(
		array $criteria = [],
		int $limit = 50,
		int $offset = 0,
		array $order = [
			'USER_AUTH.CREATED_AT' => 'DESC',
			'CREATED_AT' => 'DESC',
		],
	): McpServerWithAuthCollection
	{
		if ($this->hasEmptyIdFilter($criteria))
		{
			return new McpServerWithAuthCollection();
		}

		$query = McpServerTable::query()
			->setSelect([
				'server_id' => 'ID',
				'server_name' => 'NAME',
				'server_description' => 'DESCRIPTION',
				'mcp_url' => 'SERVER_URL',
				'server_auth_type' => 'AUTH_TYPE',
				'server_transport_type' => 'TRANSPORT_TYPE',
				'server_capabilities' => 'CAPABILITIES',
				'server_icon_url' => 'ICON_URL',
				'server_source_type' => 'SOURCE_TYPE',
				'server_provider' => 'PROVIDER',
				'server_is_active' => 'IS_ACTIVE',
				'server_created_by' => 'CREATED_BY',
				'server_created_at' => 'CREATED_AT',
				'server_updated_at' => 'UPDATED_AT',
				// User Auth fields
				'user_auth_id' => 'USER_AUTH.ID',
				'user_auth_user_id' => 'USER_AUTH.USER_ID',
				'user_auth_server_id' => 'USER_AUTH.MCP_SERVER_ID',
				'user_auth_name' => 'USER_AUTH.NAME',
				'user_auth_type' => 'USER_AUTH.AUTH_TYPE',
				'user_auth_expires_at' => 'USER_AUTH.EXPIRES_AT',
				'user_auth_is_active' => 'USER_AUTH.IS_ACTIVE',
				'user_auth_created_at' => 'USER_AUTH.CREATED_AT',
				'user_auth_updated_at' => 'USER_AUTH.UPDATED_AT',
				'user_auth_sharing_option' => 'USER_AUTH.SHARING_OPTION',
			])
			->registerRuntimeField(
				'USER_AUTH',
				new Reference(
					'USER_AUTH',
					McpUserAuthTable::class,
					Join::on('this.ID', 'ref.MCP_SERVER_ID'),
					['join_type' => 'LEFT']
				)
			)
		;

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		if ($offset !== null)
		{
			$query->setOffset($offset);
		}

		if ($criteria !== null)
		{
			$this->applyFilterToQuery($query, $criteria);
		}

		if ($order !== null)
		{
			$query->setOrder($order);
		}

		$result = $query->exec();

		$items = [];
		while ($row = $result->fetch())
		{
			$items[] = $this->mapper->mapRowToDto($row);
		}

		return new McpServerWithAuthCollection($items);
	}

	/**
	 * Apply filter criteria to query
	 *
	 * @param Query $query
	 * @param array $filter
	 * @return void
	 */
	private function applyFilterToQuery(Query $query, array $filter): void
	{
		if (isset($filter['ids']) && is_array($filter['ids']))
		{
			$query->whereIn('ID', $filter['ids']);
		}

		if (isset($filter['authIds']) && is_array($filter['authIds']))
		{
			$query->whereIn('USER_AUTH.ID', $filter['authIds']);
		}

		if (isset($filter['agentMode']) && $filter['agentMode'] === true)
		{
			$query->where(
				Query::filter()
					->logic('or')
					->whereNull('USER_AUTH.ID')
					->where('USER_AUTH.SHARING_OPTION', SharingOptionType::Agent->value)
			);
		}

		if (isset($filter['agentMode']) && $filter['agentMode'] === false)
		{
			$query->whereNot('USER_AUTH.SHARING_OPTION', SharingOptionType::Agent->value);
		}

		// Filter by server name (partial match)
		if (isset($filter['name']) && $filter['name'] !== '')
		{
			$query->whereLike('USER_AUTH.NAME', '%' . $filter['name'] . '%');
		}

		// Filter by server provider
		if (isset($filter['provider']))
		{
			$query->where('PROVIDER', $filter['provider']);
		}

		// Filter by server created by
		if (isset($filter['createdBy']))
		{
			$query->where('CREATED_BY', (int)$filter['createdBy']);
		}

		// Filter by server authentication type
		if (isset($filter['authType']))
		{
			$query->where('AUTH_TYPE', $filter['authType']);
		}

		// Filter by server source type
		if (isset($filter['sourceType']))
		{
			$query->where('SOURCE_TYPE', $filter['sourceType']);
		}

		$this->featureFilter->applyToQuery($query);
	}

	public function getCount($criteria = []): int
	{
		if ($this->hasEmptyIdFilter($criteria))
		{
			return 0;
		}

		$query = McpServerTable::query()
			->setSelect(['ID'])
			->registerRuntimeField(
				'USER_AUTH',
				new Reference(
					'USER_AUTH',
					McpUserAuthTable::class,
					Join::on('this.ID', 'ref.MCP_SERVER_ID'),
					['join_type' => 'LEFT']
				)
			)
		;

		if (!empty($criteria))
		{
			$this->applyFilterToQuery($query, $criteria);
		}

		return $query->exec()->getSelectedRowsCount();
	}

	private function hasEmptyIdFilter(array $criteria): bool
	{
		foreach (['ids', 'authIds'] as $filterName)
		{
			if (array_key_exists($filterName, $criteria) && is_array($criteria[$filterName]) && $criteria[$filterName] === [])
			{
				return true;
			}
		}

		return false;
	}
}
