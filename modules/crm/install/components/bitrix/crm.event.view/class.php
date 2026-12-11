<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\Format\TextHelper;
use Bitrix\Crm\Restriction\AvailabilityManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\EventHistory;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loader::requireModule('crm');

\Bitrix\Crm\Service\Container::getInstance()->getLocalization()->loadMessages();

final class CrmEventViewComponent extends \Bitrix\Crm\Component\Base
{
	protected const FILTER_VALUE_RELATIONS = 'relations';

	public function isCommonHistoryContext(): bool
	{
		return $this->isCommonHistoryParameters()
			&& $this->isCommonHistoryExecution(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32));
	}

	public function canBulkDelete(): bool
	{
		if (!$this->isCommonHistoryContext())
		{
			return false;
		}
		$container = Container::getInstance();
		$permissions = $container->getUserPermissions();

		return (int)($GLOBALS['USER'] ?? null)?->GetID() > 0
			&& $permissions->isAdmin()
			&& $permissions->event()->canRead()
			&& $container->getIntranetToolsManager()->checkCrmAvailability()
			&& \Bitrix\Crm\Restriction\RestrictionManager::isHistoryViewPermitted();
	}

	public function createBulkDeleteBootstrap(string $gridId, array $filter, array $visibleIds): array
	{
		if (!$this->canBulkDelete())
		{
			return ['enabled' => false];
		}
		try
		{
			$ref = $this->issueBulkDeleteRender(
				new EventHistory\BulkDelete\ContextStore(),
				(int)$GLOBALS['USER']->GetID(), $gridId, $filter, $visibleIds,
			);
		}
		catch (\Throwable)
		{
			return ['enabled' => false];
		}

		return [
			'enabled' => true,
			'renderRef' => $ref,
			'gridId' => $gridId,
			'serviceUrl' => '/bitrix/components/bitrix/crm.event.view/list.ajax.php',
			'version' => 1,
		];
	}

	private function issueBulkDeleteRender(
		EventHistory\BulkDelete\ContextStore $store,
		int $userId,
		string $gridId,
		array $filter,
		array $visibleIds,
	): string
	{
		if ($this->request->get('grid_action') !== 'more')
		{
			return $store->issueRender($userId, $gridId, $filter, $visibleIds);
		}

		$ref = $this->request->getPost('crm_history_bulk_delete_render_ref');
		if (!$this->request->isPost() || !check_bitrix_sessid() || !is_string($ref) || $ref === '')
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}

		return $store->continueRender($userId, $gridId, $filter, $visibleIds, $ref);
	}

	public function isLegacyBulkDeleteRequest(array $request): bool
	{
		if (!$this->isCommonHistoryParameters())
		{
			return false;
		}
		if (is_array($request['ID'] ?? null) || isset($request['rows']) || isset($request['controls']))
		{
			return true;
		}
		foreach ($request as $key => $value)
		{
			if (is_string($key) && str_starts_with($key, 'action_all_rows'))
			{
				return true;
			}
		}

		return false;
	}

	private function isCommonHistoryParameters(): bool
	{
		foreach (['ENTITY_TYPE', 'ENTITY_ID', 'OWNER_TYPE', 'OWNER_ID', 'CUSTOM_SECTION_CODE'] as $key)
		{
			if (!empty($this->arParams[$key]))
			{
				return false;
			}
		}

		return ($this->arParams['INTERNAL'] ?? 'N') !== 'Y' && ($this->arParams['GADGET'] ?? 'N') !== 'Y';
	}

	private function isCommonHistoryExecution(array $trace): bool
	{
		$page = realpath($_SERVER['DOCUMENT_ROOT'] . '/crm/events/index.php');
		if ($page === false)
		{
			return false;
		}
		foreach ($trace as $frame)
		{
			if (($frame['function'] ?? '') === 'IncludeComponent' && realpath($frame['file'] ?? '') === $page)
			{
				return true;
			}
		}

		return false;
	}

	protected function compileEventDesc(array $event, bool $useNl2br = true): string
	{
		if (
			$this->getEventTextVisibleLength($event['EVENT_TEXT_1']) > 255
			|| $this->getEventTextVisibleLength($event['EVENT_TEXT_2']) > 255
		)
		{
			$desc =
				'<div id="event_desc_short_'
				. (int)$event['ID']
				. '"><a href="#more" onclick="crm_event_desc('
				. (int)$event['ID']
				. '); return false;">'
				. GetMessage('CRM_EVENT_DESC_MORE').'</a></div>'
			;

			$desc .=
				'<div id="event_desc_full_'
				. (int)$event['ID']
				. '" style="display: none"><b>'
				. GetMessage('CRM_EVENT_DESC_BEFORE')
				. '</b>:<br>'
				. ($event['EVENT_TEXT_1'])
				. '<br><br><b>'
				. GetMessage('CRM_EVENT_DESC_AFTER')
				. '</b>:<br>'
				. ($event['EVENT_TEXT_2'])
				. '</div>'
			;
		}
		elseif ($event['EVENT_TEXT_1'] !== '' && $event['EVENT_TEXT_2'] !== '')
		{
			$desc = ($event['EVENT_TEXT_1']) . ' <span>&rarr;</span> ' . ($event['EVENT_TEXT_2']);
		}
		elseif(empty($event['EVENT_TEXT_1']) && !empty($event['EVENT_TEXT_2']))
		{
			$desc = $event['EVENT_TEXT_2'];
		}
		else
		{
			$desc = !empty($event['EVENT_TEXT_1']) ? ($event['EVENT_TEXT_1']) : '';
		}

		return $useNl2br ? nl2br($desc) : $desc;
	}

	private function getEventTextVisibleLength(string $html): int
	{
		return mb_strlen(
			html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')
		);
	}

	protected function prepareEventTextForDescription(string $text): string
	{
		$plainText = TextHelper::convertHtmlToText(
			TextHelper::encodeSingleUnsupportedAngleBracketTokens($text),
			true
		);
		$parts = preg_split(
			'/<br\b[^>]*>/isu',
			$plainText
		);
		if ($parts === false)
		{
			$parts = [$plainText];
		}

		$parts = array_map(
			static fn (string $part): string => htmlspecialcharsbx(
				html_entity_decode($part, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
				ENT_COMPAT | ENT_SUBSTITUTE
			),
			$parts
		);

		return implode('<br>', $parts);
	}

	protected function enrichRelationEvents(array $events): array
	{
		$eventRelationIdToBoundItemInfo = $this->prepareBoundItemsInfo($events);

		foreach ($events as &$singleEvent)
		{
			if ($this->isRelationEvent($singleEvent))
			{
				$singleEvent = $this->enrichSingleEvent(
					$singleEvent,
					$eventRelationIdToBoundItemInfo[$this->extractEventRelationId($singleEvent)] ?? null
				);
			}
		}

		return $events;
	}

	protected function isHideEventAddButton(): bool
	{
		$refererUri = new \Bitrix\Main\Web\Uri($this->request->getHeader('referer'));
		$query = $refererUri->getQuery();

		return str_contains($query, 'FORCE_READONLY=Y');
	}

	private function prepareBoundItemsInfo(array $events): array
	{
		$eventRelationIdToBoundItem = [];
		$allEventRelationIds = [];

		$eventIdsToFetch = [];
		foreach ($events as $singleEvent)
		{
			if ($this->isRelationEvent($singleEvent))
			{
				$eventRelationId = $this->extractEventRelationId($singleEvent);
				$allEventRelationIds[$eventRelationId] = $eventRelationId;

				$boundEntityTypeId = $this->extractBoundEntityTypeId($singleEvent);
				$boundEntityId = $this->extractBoundEntityId($singleEvent);

				if (\CCrmOwnerType::IsDefined($boundEntityTypeId) && $boundEntityId > 0)
				{
					$eventRelationIdToBoundItem[$eventRelationId] = [$boundEntityTypeId, $boundEntityId];
				}
				else
				{
					$eventId = $this->extractEventId($singleEvent);

					$eventIdsToFetch[$eventId] = $eventId;
				}
			}
		}

		if (!empty($eventIdsToFetch))
		{
			$eventsObjects = \Bitrix\Crm\EventTable::query()
				->setSelect(['ID', 'EVENT_RELATION.ID', 'EVENT_RELATION.ENTITY_TYPE', 'EVENT_RELATION.ENTITY_ID'])
				->whereIn('ID', $eventIdsToFetch)
				->fetchCollection()
			;

			foreach ($eventsObjects as $eventObject)
			{
				$relations = $eventObject->requireEventRelation()->getAll();
				if (count($relations) < 2)
				{
					continue;
				}

				[$leftRelation, $rightRelation] = array_values($relations);

				if (
					isset($allEventRelationIds[$leftRelation->getId()])
					&& !isset($eventRelationIdToBoundItem[$leftRelation->getId()])
				)
				{
					$eventRelationIdToBoundItem[$leftRelation->getId()] = [
						\CCrmOwnerType::ResolveID($rightRelation->requireEntityType()),
						$rightRelation->requireEntityId(),
					];
				}

				if (
					isset($allEventRelationIds[$rightRelation->getId()])
					&& !isset($eventRelationIdToBoundItem[$rightRelation->getId()])
				)
				{
					$eventRelationIdToBoundItem[$rightRelation->getId()] = [
						\CCrmOwnerType::ResolveID($leftRelation->requireEntityType()),
						$leftRelation->requireEntityId(),
					];
				}
			}
		}

		$infos = [];
		foreach ($eventRelationIdToBoundItem as [$boundEntityTypeId, $boundItemId])
		{
			$infos[$boundEntityTypeId][$boundItemId] = [];
		}

		foreach ($infos as $boundEntityTypeId => &$multipleEntitiesInfo)
		{
			\CCrmOwnerType::PrepareEntityInfoBatch(
				$boundEntityTypeId,
				$multipleEntitiesInfo,
			);
		}
		unset($multipleEntitiesInfo);

		$result = [];
		foreach ($eventRelationIdToBoundItem as $eventRelationId => [$boundEntityTypeId, $boundItemId])
		{
			$result[$eventRelationId] = $infos[$boundEntityTypeId][$boundItemId] ?? null;
			if ($result[$eventRelationId])
			{
				$result[$eventRelationId]['ENTITY_TYPE_ID'] = $boundEntityTypeId;
			}
		}

		return $result;
	}

	private function enrichSingleEvent(array $singleEvent, ?array $boundItemInfo): array
	{
		$singleEvent['EVENT_TEXT_1'] = '';
		$singleEvent['EVENT_TEXT_2'] = '';

		$onClick = null;

		if ($boundItemInfo)
		{
			$entityTypeId = (int)($boundItemInfo['ENTITY_TYPE_ID'] ?? 0);
			if (\CCrmOwnerType::isCorrectEntityTypeId($entityTypeId))
			{
				$toolsManager = Container::getInstance()->getIntranetToolsManager();
				$availabilityManager = AvailabilityManager::getInstance();
				if (!$toolsManager->checkEntityTypeAvailability($entityTypeId))
				{
					$onClick = $availabilityManager->getEntityTypeAvailabilityLock($entityTypeId);
				}
			}

			$singleEvent['EVENT_TEXT_1'] = htmlspecialcharsbx($boundItemInfo['ENTITY_TYPE_CAPTION'] ?? '');
			$isMyCompany = $boundItemInfo['IS_MY_COMPANY'] ?? false;
			if ($isMyCompany)
			{
				$singleEvent['EVENT_TEXT_1'] = Loc::getMessage('CRM_TYPE_ITEM_FIELD_MYCOMPANY_ID');
			}

			if ($onClick && !empty($boundItemInfo['TITLE']))
			{
				$singleEvent['EVENT_TEXT_1'] .=
					" <a href='#more' onclick='" . $onClick . "'>"
					. htmlspecialcharsbx($boundItemInfo['TITLE'])
					. "</a>"
				;
			}
			elseif (!empty($boundItemInfo['SHOW_URL']) && !empty($boundItemInfo['TITLE']))
			{
				$singleEvent['EVENT_TEXT_1'] .=
					' <a href="' . htmlspecialcharsbx($boundItemInfo['SHOW_URL']) . '">'
					. htmlspecialcharsbx($boundItemInfo['TITLE'])
					. '</a>'
				;
			}
		}

		$singleEvent['EVENT_DESC'] = $this->compileEventDesc($singleEvent, $onClick === null);

		return $singleEvent;
	}

	private function isRelationEvent(array $event): bool
	{
		return (
			isset($event['EVENT_TYPE'])
			&& (
				(int)$event['EVENT_TYPE'] === EventHistory::EVENT_TYPE_LINK
				|| (int)$event['EVENT_TYPE'] === EventHistory::EVENT_TYPE_UNLINK
			)
		);
	}

	private function extractBoundEntityTypeId(array $event): int
	{
		return \CCrmOwnerType::ResolveID($event['~EVENT_TEXT_1'] ?? '');
	}

	private function extractBoundEntityId(array $event): int
	{
		return (int)($event['~EVENT_TEXT_2'] ?? 0);
	}

	/**
	 * Returns ID of a row in b_crm_event table
	 *
	 * @param array $event
	 * @return int
	 */
	private function extractEventId(array $event): int
	{
		return (int)($event['EVENT_REL_ID'] ?? 0);
	}

	/**
	 * Returns ID of a row in b_crm_event_relation table
	 *
	 * @param array $event
	 * @return int
	 */
	private function extractEventRelationId(array $event): int
	{
		return (int)($event['ID'] ?? 0);
	}
}
