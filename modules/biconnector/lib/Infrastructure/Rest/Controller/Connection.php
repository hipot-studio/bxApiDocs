<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller;

use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\CapabilityCheckDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ConnectionDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\FieldManifestDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\FormatManifestDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\LimitationsDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ManifestDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\TableManifestDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\TableVerificationDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\VerificationCountDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\NextActionDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ResourceCapabilitiesDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ResourceSummaryDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\VisibilityDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\GetConnectionRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\ListConnectionsRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\PrepareConnectionRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\VerifyConnectionRequest;
use Bitrix\BIConnector\Internal\Operation\DataConnection\ResourceReference;
use Bitrix\BIConnector\Public\Command\DataConnection\PrepareConnectionCommand;
use Bitrix\BIConnector\Public\Command\DataConnection\VerifyConnectionCommand;
use Bitrix\BIConnector\Public\Provider\DataConnectionProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

#[DtoType(ConnectionDto::class)]
final class Connection extends AbstractDataConnectionController
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_LIST_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'list_connections',
		descriptionOverride: 'List native connections accessible to the current user; a CSV dataset also has its technical name.',
	)]
	public function listAction(ListConnectionsRequest $request): ArrayResponse
	{
		$result = (new DataConnectionProvider())->list($this->getCallerContext(), $request->cursor);
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new ConnectionDto();
		$dto->resources = new DtoCollection(ResourceSummaryDto::class);
		foreach ($data['resources'] as $item)
		{
			$summary = new ResourceSummaryDto();
			$summary->resourceRef = $this->resourceReferenceDto($item['resourceRef']);
			$summary->title = $item['title'];
			$summary->kind = $item['kind'];
			$summary->datasetIds = $item['datasetIds'];
			$summary->credentialsSaved = $item['credentialsSaved'];
			if (isset($item['name']))
			{
				$summary->name = $item['name'];
			}
			$summary->capabilities = $this->capabilitiesDto($item['capabilities']);
			$summary->visibility = $this->visibilityDto($item['visibility']);
			$dto->resources->add($summary);
		}
		if (isset($data['nextCursor']))
		{
			$dto->nextCursor = $data['nextCursor'];
		}

		return new ArrayResponse($dto->toArray());
	}

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_GET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'get_connection',
		descriptionOverride: 'Read an accessible native connection; a CSV dataset also has its technical name.',
	)]
	public function getAction(GetConnectionRequest $request): ArrayResponse
	{
		$result = (new DataConnectionProvider())->get(
			$this->getCallerContext(), ResourceReference::fromArray($request->resourceRef),
		);
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new ConnectionDto();
		$dto->resourceRef = $this->resourceReferenceDto($data['resourceRef']);
		$dto->title = $data['title'];
		$dto->kind = $data['kind'];
		$dto->datasetIds = $data['datasetIds'];
		$dto->credentialsSaved = $data['credentialsSaved'];
		if (isset($data['name']))
		{
			$dto->name = $data['name'];
		}
		$dto->capabilities = $this->capabilitiesDto($data['capabilities']);
		$dto->visibility = $this->visibilityDto($data['visibility']);

		return new ArrayResponse($dto->toArray());
	}

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_PREPARE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'prepare_connection',
		descriptionOverride: 'Prepare a table manifest of a source or a Disk CSV file.',
	)]
	public function prepareAction(PrepareConnectionRequest $request): ArrayResponse
	{
		$result = (new PrepareConnectionCommand($this->getCallerContext(), [
			'resourceRef' => $request->resourceRef, 'manifest' => $request->manifest,
			'tableGroupIds' => $request->tableGroupIds,
		]))->run();
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new ConnectionDto();
		$dto->resourceRef = $this->resourceReferenceDto($data['resourceRef']);
		$dto->manifestHash = $data['manifestHash'];
		$dto->tableGroupIds = $data['tableGroupIds'];
		$manifest = new ManifestDto();
		$manifest->acceptedTruncation = $data['manifest']['acceptedTruncation'];
		$manifest->tables = new DtoCollection(TableManifestDto::class);
		foreach ($data['manifest']['tables'] as $item)
		{
			$table = new TableManifestDto();
			$table->externalTableId = $item['externalTableId'];
			$table->name = $item['name'];
			$table->verboseName = $item['verboseName'];
			$table->description = $item['description'];
			$table->fields = new DtoCollection(FieldManifestDto::class);
			foreach ($item['fields'] as $value)
			{
				$field = new FieldManifestDto();
				$field->externalCode = $value['externalCode'];
				$field->name = $value['name'];
				$field->type = $value['type'];
				$field->visible = $value['visible'];
				if (array_key_exists('label', $value))
				{
					$field->label = $value['label'];
				}
				$table->fields->add($field);
			}
			$table->formats = new DtoCollection(FormatManifestDto::class);
			foreach ($item['formats'] as $value)
			{
				$format = new FormatManifestDto();
				$format->type = $value['type'];
				$format->format = $value['format'];
				$table->formats->add($format);
			}
			$manifest->tables->add($table);
		}
		$dto->manifest = $manifest;
		$limitations = new LimitationsDto();
		$limitations->completenessKnown = $data['limitations']['completenessKnown'];
		$limitations->acceptedTruncation = $data['limitations']['acceptedTruncation'];
		$limitations->messages = $data['limitations']['messages'];
		if (array_key_exists('rowLimit', $data['limitations']))
		{
			$limitations->rowLimit = $data['limitations']['rowLimit'];
		}
		$dto->limitations = $limitations;

		return new ArrayResponse($dto->toArray());
	}

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_VERIFY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'verify_connection',
		descriptionOverride: 'Read the safe verification result for an accessible connection.',
	)]
	public function verifyAction(VerifyConnectionRequest $request): ArrayResponse
	{
		$result = (new VerifyConnectionCommand(
			$this->getCallerContext(), ResourceReference::fromArray($request->resourceRef),
		))->run();
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new ConnectionDto();
		$dto->status = $data['status'];
		$dto->correlationId = $data['correlationId'];
		$dto->results = new DtoCollection(TableVerificationDto::class);
		foreach ($data['results'] as $item)
		{
			$table = new TableVerificationDto();
			$table->datasetId = $item['datasetId'];
			$visibility = new CapabilityCheckDto();
			$visibility->status = $item['visibility']['status'];
			if (isset($item['visibility']['message']))
			{
				$visibility->message = $item['visibility']['message'];
			}
			$table->visibility = $visibility;
			$types = new CapabilityCheckDto();
			$types->status = $item['types']['status'];
			if (isset($item['types']['message']))
			{
				$types->message = $item['types']['message'];
			}
			$table->types = $types;
			$count = new VerificationCountDto();
			$count->source = $item['count']['source'];
			$count->bi = $item['count']['bi'];
			$count->status = $item['count']['status'];
			$table->count = $count;
			$limitations = new LimitationsDto();
			$limitations->completenessKnown = $item['limitations']['completenessKnown'];
			$limitations->acceptedTruncation = $item['limitations']['acceptedTruncation'];
			$limitations->messages = $item['limitations']['messages'];
			if (isset($item['limitations']['rowLimit']))
			{
				$limitations->rowLimit = $item['limitations']['rowLimit'];
			}
			$table->limitations = $limitations;
			$dto->results->add($table);
		}
		if (isset($data['nextAction']))
		{
			$next = new NextActionDto();
			$next->state = $data['nextAction']['state'];
			if (isset($data['nextAction']['message']))
			{
				$next->message = $data['nextAction']['message'];
			}
			$dto->nextAction = $next;
		}

		return new ArrayResponse($dto->toArray());
	}

	private function capabilitiesDto(array $capabilities): ResourceCapabilitiesDto
	{
		$dto = new ResourceCapabilitiesDto();
		$dto->create = $capabilities['create'];
		$dto->schema = $capabilities['schema'];
		$dto->sample = $capabilities['sample'];
		$dto->verify = $capabilities['verify'];

		return $dto;
	}

	private function visibilityDto(array $visibility): VisibilityDto
	{
		$dto = new VisibilityDto();
		$dto->tableGroupIds = $visibility['tableGroupIds'];
		$dto->sourceAccessLevel = $visibility['sourceAccessLevel'];
		$dto->private = $visibility['private'];

		return $dto;
	}
}
