<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable;
use Bitrix\AiAssistant\RemoteMcp\Service\McpServerFeatureFilter;

class McpServerPresetRepository
{
	private McpServerFeatureFilter $featureFilter;

	public function __construct(?McpServerFeatureFilter $featureFilter = null)
	{
		$this->featureFilter = $featureFilter ?? new McpServerFeatureFilter();
	}

	public function getActiveServersForPresets(int $limit): array
	{
		$query = McpServerTable::query()
			->setSelect([
				'ID',
				'NAME',
				'DESCRIPTION',
				'ICON_URL',
			])
			->where('IS_ACTIVE', true)
			->setLimit($limit)
			->setOrder([
				'ID' => 'DESC',
			])
		;

		$this->featureFilter->applyToQuery($query);

		$servers = [];
		foreach ($query->exec() as $server)
		{
			$servers[] = $server;
		}

		return $servers;
	}
}
