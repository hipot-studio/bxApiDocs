<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller\Connection;

use Bitrix\BIConnector\Infrastructure\Rest\Controller\AbstractDataConnectionController;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SchemaDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SchemaFieldDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SchemaTableDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\GetConnectionSchemaRequest;
use Bitrix\BIConnector\Internal\Operation\DataConnection\ResourceReference;
use Bitrix\BIConnector\Public\Provider\DataConnectionProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

#[DtoType(SchemaDto::class)]
final class Schema extends AbstractDataConnectionController
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SCHEMA_GET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'get_connection_schema',
		descriptionOverride: 'Read accessible table metadata for a native connection or a Disk CSV file.',
	)]
	public function getAction(GetConnectionSchemaRequest $request): ArrayResponse
	{
		$target = ResourceReference::fromArray($request->resourceRef);
		$result = (new DataConnectionProvider())->schema(
			$this->getCallerContext(), $target, $request->cursor, $request->tableId,
		);
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new SchemaDto();
		$dto->tables = new DtoCollection(SchemaTableDto::class);
		foreach ($data['tables'] as $item)
		{
			$table = new SchemaTableDto();
			$table->externalTableId = $item['externalTableId'];
			$table->title = $item['title'];
			$fields = new DtoCollection(SchemaFieldDto::class);
			foreach ($item['fields'] as $value)
			{
				$field = new SchemaFieldDto();
				$field->externalCode = $value['externalCode'];
				$field->type = $value['type'];
				if (($value['label'] ?? '') !== '')
				{
					$field->label = $value['label'];
				}
				if (($value['description'] ?? '') !== '')
				{
					$field->description = $value['description'];
				}
				$fields->add($field);
			}
			$table->fields = $fields;
			$dto->tables->add($table);
		}
		if (isset($data['nextCursor']))
		{
			$dto->nextCursor = $data['nextCursor'];
		}

		return new ArrayResponse($dto->toArray());
	}
}
