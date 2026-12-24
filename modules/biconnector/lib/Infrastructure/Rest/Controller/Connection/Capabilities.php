<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller\Connection;

use Bitrix\BIConnector\Infrastructure\Rest\Controller\AbstractDataConnectionController;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\CapabilitiesDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\CapabilityCheckDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\NextActionDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ReadinessDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ResourceCapabilitiesDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SourceKindCapabilityDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\GetCapabilitiesRequest;
use Bitrix\BIConnector\Public\Provider\DataConnectionProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

#[DtoType(CapabilitiesDto::class)]
final class Capabilities extends AbstractDataConnectionController
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CAPABILITIES_GET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'get_connection_capabilities',
		descriptionOverride: 'Read current BI data connection readiness and supported native capabilities.',
	)]
	public function getAction(GetCapabilitiesRequest $request): ArrayResponse
	{
		$result = (new DataConnectionProvider())->capabilities(
			$this->getCallerContext(), $request->kind, $request->language,
		);
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new CapabilitiesDto();
		$readiness = new ReadinessDto();
		foreach (['supportedPlacement', 'biAccess', 'externalDataAdd', 'tariff', 'region',
			'agentAvailability', 'appContext', 'sqlVerification'] as $name)
		{
			$check = new CapabilityCheckDto();
			$check->status = $data['readiness'][$name]['status'];
			if (array_key_exists('message', $data['readiness'][$name]))
			{
				$check->message = $data['readiness'][$name]['message'];
			}
			$readiness->$name = $check;
		}
		$readiness->sourceKinds = new DtoCollection(SourceKindCapabilityDto::class);
		foreach ($data['readiness']['sourceKinds'] as $item)
		{
			$kind = new SourceKindCapabilityDto();
			$kind->kind = $item['kind'];
			$availability = new CapabilityCheckDto();
			$availability->status = $item['availability']['status'];
			if (array_key_exists('message', $item['availability']))
			{
				$availability->message = $item['availability']['message'];
			}
			$kind->availability = $availability;
			$capabilities = new ResourceCapabilitiesDto();
			$capabilities->create = $item['capabilities']['create'];
			$capabilities->schema = $item['capabilities']['schema'];
			$capabilities->sample = $item['capabilities']['sample'];
			$capabilities->verify = $item['capabilities']['verify'];
			$kind->capabilities = $capabilities;
			$readiness->sourceKinds->add($kind);
		}
		$readiness->blockedBy = $data['readiness']['blockedBy'];
		$dto->readiness = $readiness;
		if (array_key_exists('nextAction', $data))
		{
			$next = new NextActionDto();
			$next->state = $data['nextAction']['state'];
			if (array_key_exists('message', $data['nextAction']))
			{
				$next->message = $data['nextAction']['message'];
			}
			$dto->nextAction = $next;
		}

		return new ArrayResponse($dto->toArray());
	}
}
