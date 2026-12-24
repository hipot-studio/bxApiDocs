<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Repository\Mapper;

use Bitrix\Rest\EO_Event;
use Bitrix\Rest\Internal\Entity\Event;

class IntegrationEventMapper
{
	public function convertFromOrm(EO_Event $ormModel): Event
	{
		return new Event(
			id: (int)$ormModel->getId(),
			appId: $ormModel->getAppId() === null ? null : (int)$ormModel->getAppId(),
			name: (string)$ormModel->getEventName(),
			handler: (string)$ormModel->getEventHandler(),
			userId: $ormModel->getUserId() === null ? null : (int)$ormModel->getUserId(),
			title: $ormModel->getTitle(),
			comment: $ormModel->getComment(),
			applicationToken: $ormModel->getApplicationToken(),
			connectorId: $ormModel->getConnectorId(),
			integrationId: $ormModel->getIntegrationId() === null ? null : (int)$ormModel->getIntegrationId(),
			options: $ormModel->getOptions(),
			version: $ormModel->getVersion() === null ? null : (int)$ormModel->getVersion(),
			jsonOptions: $ormModel->getJsonOptions(),
		);
	}

	public function convertToFields(Event $event): array
	{
		$fields = [
			'APP_ID' => $event->getAppId(),
			'EVENT_NAME' => $event->getName(),
			'EVENT_HANDLER' => $event->getHandler(),
			'USER_ID' => $event->getUserId(),
			'TITLE' => $event->getTitle(),
			'COMMENT' => $event->getComment(),
			'APPLICATION_TOKEN' => $event->getApplicationToken(),
			'CONNECTOR_ID' => $event->getConnectorId(),
			'INTEGRATION_ID' => $event->getIntegrationId(),
			'OPTIONS' => $event->getOptions(),
			'VERSION' => $event->getVersion() ?? Event::VERSION_REST_V1,
			'JSON_OPTIONS' => $event->getJsonOptions(),
		];

		return array_filter($fields, static fn(mixed $value): bool => $value !== null);
	}
}
