<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Repository\Mapper;

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Preset\EO_Integration;
use Bitrix\Rest\Preset\IntegrationTable;

class IntegrationMapper
{
	public function convertFromOrm(EO_Integration $ormModel): Integration
	{
		$integration = new Integration(
			userId: $ormModel->getUserId() ? (int)$ormModel->getUserId() : null,
			elementCode: $ormModel->getElementCode(),
			title: $ormModel->getTitle(),
			passwordId: $ormModel->getPasswordId() ? (int)$ormModel->getPasswordId() : null,
			appId: $ormModel->getAppId() ? (int)$ormModel->getAppId() : null,
			scope: $ormModel->getScope(),
			query: $ormModel->getQuery() ?: null,
			outgoingEvents: $ormModel->getOutgoingEvents(),
			outgoingNeeded: $this->convertFlagFromOrm($ormModel->getOutgoingNeeded()),
			outgoingHandlerUrl: $this->convertStringFromOrm($ormModel->getOutgoingHandlerUrl()),
			widgetNeeded: $this->convertFlagFromOrm($ormModel->getWidgetNeeded()),
			widgetHandlerUrl: $this->convertStringFromOrm($ormModel->getWidgetHandlerUrl()),
			widgetList: $ormModel->getWidgetList(),
			applicationToken: $this->convertStringFromOrm($ormModel->getApplicationToken()),
			applicationNeeded: $this->convertFlagFromOrm($ormModel->getApplicationNeeded()),
			applicationOnlyApi: $this->convertFlagFromOrm($ormModel->getApplicationOnlyApi()),
			botId: $ormModel->getBotId() ? (int)$ormModel->getBotId() : null,
			botHandlerUrl: $this->convertStringFromOrm($ormModel->getBotHandlerUrl()),
		);

		$integration->setId($ormModel->getId());

		return $integration;
	}

	public function convertToOrm(Integration $entity): EO_Integration
	{
		$ormModel = $entity->getId()
			? EO_Integration::wakeUp($entity->getId())
			: IntegrationTable::createObject()
		;

		$ormModel
			->setUserId($this->convertNullableToOrm($entity->getUserId()))
			->setElementCode($entity->getElementCode())
			->setTitle($entity->getTitle())
			->setPasswordId($this->convertNullableToOrm($entity->getPasswordId()))
			->setAppId($this->convertNullableToOrm($entity->getAppId()))
			->setScope($entity->getScope())
			->setQuery($entity->getQuery() ?? [])
			->setOutgoingEvents($entity->getOutgoingEvents())
			->setOutgoingNeeded($this->convertFlagToOrm($entity->isOutgoingNeeded()))
			->setOutgoingHandlerUrl($this->convertNullableToOrm($entity->getOutgoingHandlerUrl()))
			->setWidgetNeeded($this->convertFlagToOrm($entity->isWidgetNeeded()))
			->setWidgetHandlerUrl($this->convertNullableToOrm($entity->getWidgetHandlerUrl()))
			->setWidgetList($entity->getWidgetList())
			->setApplicationToken($this->convertNullableToOrm($entity->getApplicationToken()))
			->setApplicationNeeded($this->convertFlagToOrm($entity->isApplicationNeeded()))
			->setApplicationOnlyApi($this->convertFlagToOrm($entity->isApplicationOnlyApi()))
			->setBotId($this->convertNullableToOrm($entity->getBotId()))
			->setBotHandlerUrl($this->convertNullableToOrm($entity->getBotHandlerUrl()))
		;

		return $ormModel;
	}

	private function convertStringFromOrm(?string $value): ?string
	{
		return $value === '' ? null : $value;
	}

	private function convertNullableToOrm(int|string|null $value): int|string|SqlExpression
	{
		return $value ?? new SqlExpression('NULL');
	}

	private function convertFlagFromOrm(?string $value): ?bool
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		return $value === 'Y';
	}

	private function convertFlagToOrm(?bool $value): string|SqlExpression
	{
		if ($value === null)
		{
			return new SqlExpression('NULL');
		}

		return $value ? 'Y' : 'N';
	}
}
