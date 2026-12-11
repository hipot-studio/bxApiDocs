<?php

namespace Bitrix\Crm\Service\Timeline\AiReportDrawer\Support;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;

final class ClientDataProvider
{
	/**
	 * The communication a panel tells the client of an activity by, the way its reader may see it: a client
	 * closed to him in a record the activity is bound to is a hidden one, without the identifier and the value.
	 *
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<string, mixed>|null
	 */
	public static function communicationOf(int $activityId, int $readerId, array $namedRecords = []): ?array
	{
		$communication = \CCrmActivity::PrepareCommunicationInfos([$activityId])[$activityId] ?? null;
		if (!is_array($communication))
		{
			return null;
		}

		if ($readerId <= 0)
		{
			$readerId = (int)Container::getInstance()->getContext()->getUserId();
		}

		return FormActivityConcealment::forHitReader($readerId)
			->communicationsOfActivity($activityId, [$communication], $namedRecords)[0]
		;
	}

	/**
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 */
	public function getByActivityId(int $activityId, int $readerId = 0, array $namedRecords = []): ?array
	{
		$communication = self::communicationOf($activityId, $readerId, $namedRecords);
		if ($communication === null)
		{
			return null;
		}

		if (($communication['IS_HIDDEN'] ?? false) === true)
		{
			// Not the rights but the settings of the client field hide him: his number and his chat go as well.
			return [
				'isHidden' => true,
				'isValueHidden' => true,
			];
		}

		$entityTypeId = $communication['ENTITY_TYPE_ID'] ?? null;
		$entityId = $communication['ENTITY_ID'] ?? null;
		if (!$entityTypeId || !$entityId)
		{
			return null;
		}

		$canRead = Container::getInstance()
			->getUserPermissions()
			->item()
			->canRead($entityTypeId, $entityId)
		;

		if (!$canRead)
		{
			return [
				'isHidden' => true,
			];
		}

		return [
			'clientEntityTypeId' => $entityTypeId,
			'clientId' => $entityId,
			'clientDetailsUrl' => $communication['SHOW_URL'] ?? null,
		];
	}
}
