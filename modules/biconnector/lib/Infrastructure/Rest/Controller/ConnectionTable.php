<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller;

use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ApplyDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\LimitationsDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\ApplyConnectionTablesRequest;
use Bitrix\BIConnector\Public\Command\DataConnection\ApplyConnectionTablesCommand;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

#[DtoType(ApplyDto::class)]
final class ConnectionTable extends AbstractDataConnectionController
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLE_ADD_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'create_external_table',
		descriptionOverride: 'Create datasets of a source or a Disk CSV file from the confirmed manifest and signed manifestHash.',
	)]
	public function addAction(ApplyConnectionTablesRequest $request): ArrayResponse
	{
		$result = (new ApplyConnectionTablesCommand($this->getCallerContext(), [
			'resourceRef' => $request->resourceRef, 'manifest' => $request->manifest,
			'manifestHash' => $request->manifestHash, 'tableGroupIds' => $request->tableGroupIds,
		]))->run();
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new ApplyDto();
		$dto->correlationId = $data['correlationId'];
		$dto->datasetIds = $data['datasetIds'];
		$limitations = new LimitationsDto();
		$limitations->completenessKnown = $data['limitations']['completenessKnown'];
		$limitations->acceptedTruncation = $data['limitations']['acceptedTruncation'];
		$limitations->messages = $data['limitations']['messages'];
		if (array_key_exists('rowLimit', $data['limitations']))
		{
			$limitations->rowLimit = $data['limitations']['rowLimit'];
		}
		$dto->limitations = $limitations;
		$dto->resourceRef = $this->resourceReferenceDto($data['resourceRef']);

		return new ArrayResponse($dto->toArray());
	}
}
