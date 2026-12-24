<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller\Connection;

use Bitrix\BIConnector\Infrastructure\Rest\Controller\AbstractDataConnectionController;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\LimitationsDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SampleDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SampleFieldDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\GetConnectionSampleRequest;
use Bitrix\BIConnector\Internal\Operation\DataConnection\ResourceReference;
use Bitrix\BIConnector\Public\Provider\DataConnectionProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

#[DtoType(SampleDto::class)]
final class Sample extends AbstractDataConnectionController
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SAMPLE_GET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'get_connection_sample',
		descriptionOverride: 'Read a limited sample from an accessible selected table.',
	)]
	public function getAction(GetConnectionSampleRequest $request): ArrayResponse
	{
		$target = ResourceReference::fromArray($request->resourceRef);
		$result = (new DataConnectionProvider())->sample(
			$this->getCallerContext(), $target, $request->tableId, $request->limit,
		);
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new SampleDto();
		$dto->tableId = $data['tableId'];
		$fields = new DtoCollection(SampleFieldDto::class);
		foreach ($data['fields'] as $item)
		{
			$field = new SampleFieldDto();
			$field->name = $item['name'];
			$field->type = $item['type'];
			if (($item['description'] ?? '') !== '')
			{
				$field->description = $item['description'];
			}
			$fields->add($field);
		}
		$dto->fields = $fields;
		$dto->rows = $data['rows'];
		$limitations = new LimitationsDto();
		$limitations->completenessKnown = $data['limitations']['completenessKnown'];
		$limitations->acceptedTruncation = $data['limitations']['acceptedTruncation'];
		$limitations->messages = $data['limitations']['messages'];
		if (isset($data['limitations']['rowLimit']))
		{
			$limitations->rowLimit = $data['limitations']['rowLimit'];
		}
		$dto->limitations = $limitations;

		return new ArrayResponse($dto->toArray());
	}
}
