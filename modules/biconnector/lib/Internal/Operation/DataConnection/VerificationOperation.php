<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\Public\Provider\DataConnectionProvider;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class VerificationOperation
{
	public function __construct(
		private readonly DataConnectionAccess $access = new DataConnectionAccess(),
		private readonly DataConnectionProvider $provider = new DataConnectionProvider(),
	)
	{
	}

	public function execute(CallerContext $caller, ResourceReference $target): Result
	{
		$allowed = $this->access->checkReadiness($caller);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		$summary = $this->provider->get($caller, $target);
		if (!$summary->isSuccess())
		{
			return $summary;
		}
		$context = $summary->getData();
		$ids = [];
		if ($context['datasetIds'] !== [])
		{
			$rows = ExternalDatasetTable::query()->setSelect(['ID'])->whereIn('ID', $context['datasetIds'])
				->where('TYPE', $context['kind'] === 'source1c' ? '1c' : $context['kind'])
				->setOrder(['ID' => 'ASC'])->fetchCollection()
			;
			foreach ($rows as $row)
			{
				$ids[] = $row->getId();
			}
		}
		$data = ['status' => 'incomplete', 'correlationId' => $caller->correlationId, 'results' => []];
		$limitations = ['completenessKnown' => false, 'acceptedTruncation' => false,
			'messages' => [Loc::getMessage('BICONNECTOR_DATA_CONNECTION_VERIFY_EXISTING')]];
		foreach ($ids as $id)
		{
			$data['results'][] = ['datasetId' => $id, 'visibility' => ['status' => 'unknown'],
				'types' => ['status' => 'unknown'], 'count' => ['source' => null, 'bi' => null, 'status' => 'incomplete'],
				'limitations' => $limitations];
		}
		if ($data['results'] === [])
		{
			$data['nextAction'] = ['state' => 'ready_for_selection',
				'message' => Loc::getMessage('BICONNECTOR_DATA_CONNECTION_VERIFY_EMPTY')];
		}

		return (new Result())->setData($data);
	}
}
