<?php
namespace Bitrix\Crm\Integration;

use Bitrix\Calendar\Core\Managers\Accessibility;
use Bitrix\Calendar\Internals\EventTable;
use Bitrix\Crm\Entity\EntityEditorConfig;
use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Extension;
use CCalendarSect;
use Bitrix\Main\Web\Uri;

class Calendar
{
    public const EVENT_FIELD_NAME = 'UF_CRM_CAL_EVENT';
    public const USER_FIELD_ENTITY_ID = 'CALENDAR_EVENT';

	private static ?bool $isResourceBookingEnabled = null;
	private static array $fieldsMap = [];
	private static array $calendarEvents = [];

	public static function isResourceBookingEnabled()
	{
		if (is_null(self::$isResourceBookingEnabled))
		{
			self::$isResourceBookingEnabled = \Bitrix\Crm\Settings\LayoutSettings::getCurrent()->isSliderEnabled()
				&& \Bitrix\Main\ModuleManager::isModuleInstalled('calendar')
				&& class_exists('\Bitrix\Calendar\UserField\ResourceBooking');
		}
		return self::$isResourceBookingEnabled;
	}

	public static function isResourceBookingAvailableForEntity($entity)
	{
		if (in_array($entity, array('CRM_LEAD', 'CRM_DEAL')))
		{
			return \Bitrix\Main\Loader::includeModule('calendar') && self::isResourceBookingEnabled();
		}
		return false;
	}

	public static function getCalendarViewFieldOption($type, $defaultValue = '')
	{
		$settingsFilterSelect = \CUserOptions::getOption("calendar", "resourceBooking");
		$filterSelect = $settingsFilterSelect[$type];
		if (empty($filterSelect))
		{
			$filterSelect = $defaultValue;
		}
		return $filterSelect;
	}

	/**
	 * Field the calendar view of the entity type is built by when the user has chosen none
	 * or the chosen one is not available in the current context.
	 *
	 * @param int $entityTypeId Entity type ID.
	 * @return string Empty string for an entity type without a calendar view.
	 */
	public static function getCalendarViewDefaultField(int $entityTypeId): string
	{
		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			return 'CLOSEDATE';
		}

		if ($entityTypeId === \CCrmOwnerType::Lead)
		{
			return 'DATE_CREATE';
		}

		return '';
	}

	/**
	 * Selects the user fields the calendar view can be built by: multiple resource bookings and single
	 * date and datetime fields that the user may access and that are shown in the entity card.
	 * A resource booking shown in the filter is not checked against the card.
	 *
	 * @param array $userFields User fields of the entity.
	 * @param string[] $notAccessibleFieldNames Names of the fields the user may not access.
	 * @param callable(string): bool $isFormFieldVisible Whether the field is shown in the entity card.
	 * @return array Kept user fields in the original order.
	 */
	public static function filterCalendarViewUserFields(
		array $userFields,
		array $notAccessibleFieldNames,
		callable $isFormFieldVisible
	): array
	{
		$result = [];
		foreach ($userFields as $userField)
		{
			if (
				!(
					$userField['USER_TYPE_ID'] === 'resourcebooking' && $userField['MULTIPLE'] === 'Y'
					|| $userField['USER_TYPE_ID'] === 'date' && $userField['MULTIPLE'] === 'N'
					|| $userField['USER_TYPE_ID'] === 'datetime' && $userField['MULTIPLE'] === 'N'
				)
			)
			{
				continue;
			}

			$isResourceBookingShownInFilter =
				$userField['USER_TYPE_ID'] === 'resourcebooking'
				&& $userField['SHOW_FILTER'] !== 'N'
			;

			if (
				in_array($userField['FIELD_NAME'], $notAccessibleFieldNames, true)
				|| (
					!$isResourceBookingShownInFilter
					&& !$isFormFieldVisible($userField['FIELD_NAME'])
				)
			)
			{
				continue;
			}

			$result[] = $userField;
		}

		return $result;
	}

	/**
	 * User fields the calendar view of the entity type can be built by in the current context.
	 *
	 * @param int $entityTypeId Entity type ID (deal or lead).
	 * @param int $categoryId Deal category ID; ignored for a lead.
	 * @return array User fields, see filterCalendarViewUserFields().
	 */
	public static function getCalendarViewUserFields(int $entityTypeId, int $categoryId = -1): array
	{
		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			$userFieldEntityId = 'CRM_DEAL';
			$editorConfigExtras = ['DEAL_CATEGORY_ID' => $categoryId];
		}
		elseif ($entityTypeId === \CCrmOwnerType::Lead)
		{
			$userFieldEntityId = 'CRM_LEAD';
			$editorConfigExtras = [];
		}
		else
		{
			return [];
		}

		$userFields = $GLOBALS['USER_FIELD_MANAGER']->GetUserFields($userFieldEntityId, 0, LANGUAGE_ID);
		$notAccessibleFieldNames = VisibilityManager::getNotAccessibleFields($entityTypeId);
		$editorConfig = EntityEditorConfig::createWithCurrentScope($entityTypeId, $editorConfigExtras);

		return self::filterCalendarViewUserFields(
			is_array($userFields) ? $userFields : [],
			$notAccessibleFieldNames,
			[$editorConfig, 'isFormFieldVisible']
		);
	}

	/**
	 * Field the calendar view of the entity type is actually built by: the field chosen by the user
	 * if it is available in the context, otherwise the default one. The choice of the user is not changed.
	 *
	 * @param int $entityTypeId Entity type ID (deal or lead).
	 * @param int $categoryId Deal category ID; ignored for a lead.
	 * @param array|null $contextUserFields User fields of the context; null - see getCalendarViewUserFields().
	 * @return string Standard field name or user field key, see getUserfieldKey().
	 */
	public static function resolveCalendarViewField(
		int $entityTypeId,
		int $categoryId = -1,
		?array $contextUserFields = null
	): string
	{
		$contextUserFields ??= self::getCalendarViewUserFields($entityTypeId, $categoryId);

		$savedField = '';
		$option = \CUserOptions::GetOption('calendar', 'resourceBooking');
		$entityTypeName = \CCrmOwnerType::ResolveName($entityTypeId);
		if (is_array($option) && isset($option[$entityTypeName]) && is_string($option[$entityTypeName]))
		{
			$savedField = $option[$entityTypeName];
		}

		if ($savedField !== '')
		{
			if (in_array($savedField, self::getCalendarViewStandardFields($entityTypeId), true))
			{
				return $savedField;
			}

			foreach ($contextUserFields as $userField)
			{
				if (is_array($userField) && $savedField === self::getUserfieldKey($userField))
				{
					return $savedField;
				}
			}
		}

		return self::getCalendarViewDefaultField($entityTypeId);
	}

	/**
	 * @param int $entityTypeId Entity type ID.
	 * @return string[] Standard fields the calendar view of the entity type can be built by.
	 */
	private static function getCalendarViewStandardFields(int $entityTypeId): array
	{
		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			return ['DATE_CREATE', 'CLOSEDATE'];
		}

		if ($entityTypeId === \CCrmOwnerType::Lead)
		{
			return ['DATE_CREATE'];
		}

		return [];
	}

	public static function showCalendarSpotlight()
	{
		global $USER;
		$userId = false;
		if (is_object($USER) && ((get_class($USER) === 'CUser') || ($USER instanceof CUser)))
		{
			$userId = intval($USER->GetID());
		}

		if (!self::isResourceBookingEnabled() || !$userId)
		{
			return;
		}

		$spotlight = new \Bitrix\Main\UI\Spotlight("CRM_CALENDAR_VIEW");
		if(!$spotlight->isViewed($userId))
		{
			\CJSCore::init("spotlight");

			$message = \CUtil::JSEscape(Loc::getMessage('CRM_CALENDAR_VIEW_SPOTLIGHT'));
			$message .= ' <a href="javascript:void(0);" onclick="BX.Helper.show(\\\'redirect=detail&code=7481073\\\')">'.Loc::getMessage('CRM_CALENDAR_HELP_LINK').'</a>';
			?>
			<script>
				BX.ready(function()
				{
					var i, viewSwitcherListItems = document.querySelectorAll(".crm-view-switcher-list-item");

					if (viewSwitcherListItems && viewSwitcherListItems.length > 0)
					{
						for (i = 0; i < viewSwitcherListItems.length; i++)
						{
							if (viewSwitcherListItems[i].id.indexOf('_calendar') !== -1)
							{
								setTimeout(function(){
									new BX.SpotLight({
										targetElement: viewSwitcherListItems[i],
										targetVertex: "middle-center",
										content: '<?= $message?>',
										id: "CRM_CALENDAR_VIEW",
										autoSave: true
									}).show();
								}, 2000);
								break;
							}
						}
					}
				});
			</script>
			<?
		}
	}

	public static function showViewModeCalendarSpotlight($entityName)
	{
		global $USER;
		$userId = false;
		if (is_object($USER) && ((get_class($USER) === 'CUser') || ($USER instanceof CUser)))
		{
			$userId = intval($USER->GetID());
		}

		if (!self::isResourceBookingEnabled() || !$userId)
		{
			return;
		}

		$spotlight = new \Bitrix\Main\UI\Spotlight("CRM_CALENDAR_VIEW_MODE_SELECTOR_".$entityName);
		if(!$spotlight->isViewed($userId))
		{
			\CJSCore::init("spotlight");
			$message = $entityName == 'LEAD'
				? \CUtil::JSEscape(Loc::getMessage('CRM_CALENDAR_VIEW_MODE_SPOTLIGHT_LEAD'))
				: \CUtil::JSEscape(Loc::getMessage('CRM_CALENDAR_VIEW_MODE_SPOTLIGHT_DEAL'));

			$message .= ' <a href="javascript:void(0);" onclick="BX.Helper.show(\\\'redirect=detail&code=18797220\\\')">'.Loc::getMessage('CRM_CALENDAR_HELP_LINK').'</a>';
			?>
			<script>
				BX.ready(function()
				{
					var viewMode = document.querySelector(".calendar-view-switcher-text-mode-inner");
					if (viewMode && viewMode.innerHTML)
					{
						setTimeout(function(){
							new BX.SpotLight({
								targetElement: viewMode,
								targetVertex: "middle-center",
								content: '<?= $message?>',
								id: "CRM_CALENDAR_VIEW_MODE_SELECTOR_<?= $entityName?>",
								autoSave: true
							}).show();
						}, 2000);
					}
				});
			</script>
			<?
		}
	}

	/**
	 * @deprecated
	 * @use \Bitrix\Crm\Entity\EntityEditorConfig::isFormFieldVisible
	 */
	public static function isUserfieldShownInForm($userfield, $entityType, $categoryId = 0)
	{
		$map = [];
		$categoryId = intval($categoryId);
		if ($entityType == 'CRM_DEAL')
		{
			$configId = \Bitrix\Crm\Category\DealCategory::prepareFormID(
				$categoryId,
				'deal_details',
				false
			);

			self::fillCrmFormFieldMap($configId);

			if (is_array(self::$fieldsMap[$configId]))
			{
				$map = self::$fieldsMap[$configId];
			}
		}
		elseif($entityType == 'CRM_LEAD')
		{
			$configId = "lead_details";
			self::fillCrmFormFieldMap($configId);
			if (is_array(self::$fieldsMap[$configId]))
			{
				$map = self::$fieldsMap[$configId];
			}

			if (!empty($map))
			{
				$configId = "returning_lead_details";
				self::fillCrmFormFieldMap($configId);
				if (is_array(self::$fieldsMap[$configId]))
				{
					$map = array_merge($map, self::$fieldsMap[$configId]);
				}
			}
		}
		else
		{
			return false;
		}

		if (empty($map))
		{
			return true;
		}

		return $map[$userfield['FIELD_NAME']];
	}

	private static function fillCrmFormFieldMap($configId)
	{
		if (!isset(self::$fieldsMap[$configId]))
		{
			self::$fieldsMap[$configId] = [];
			$formSettings = self::getFormFieldsMap($configId);

			if (is_array($formSettings))
			{
				foreach($formSettings as $section)
				{
					if(is_array($section['elements']))
					{
						foreach($section['elements'] as $field)
						{
							if (is_array($field))
							{
								if (is_array($field['elements']))
								{
									foreach ($field['elements'] as $item)
									{
										self::$fieldsMap[$configId][$item['name']] = true;
									}
								}
							}
						}
					}
				}
			}
		}
	}

	private static function getFormFieldsMap($configId)
	{
		$scope = new \Bitrix\Crm\Component\EntityDetails\Config\Scope();
		$configScope = $scope->getByConfigId($configId, 'crm.entity.editor');

		if($configScope === EntityEditorConfigScope::UNDEFINED)
		{
			$formSettings = \CUserOptions::GetOption(
				'crm.entity.editor',
				$configId,
				null
			);

			if(!is_array($formSettings) || empty($formSettings))
			{
				$formSettings = \CUserOptions::GetOption(
					'crm.entity.editor',
					"{$configId}_common",
					null,
					0
				);
			}
		}
		elseif($configScope === EntityEditorConfigScope::COMMON)
		{
			$formSettings = \CUserOptions::GetOption(
				'crm.entity.editor',
				"{$configId}_common",
				null,
				0
			);
		}
		else
		{
			$formSettings = \CUserOptions::GetOption(
				'crm.entity.editor',
				$configId,
				null
			);
		}

		if ($formSettings === null)
		{
			$formSettings = \CUserOptions::GetOption('crm.entity.editor', $configId, null);
		}

		return $formSettings;
	}

	public static function getUserfieldKey($userfield)
	{
		return $userfield['ID'].'|'.$userfield['USER_TYPE_ID'].'|'.$userfield['FIELD_NAME'];
	}

	public static function parseUserfieldKey($key)
	{
		return explode('|', $key);
	}

	public static function prepareNewEntityUrlFromCalendar($url = '', $filterSelect = '')
	{
		$filterSelectId = null;
		$filterSelectType = null;
		$filterSelectName = null;

		$parsedKeys = self::parseUserfieldKey($filterSelect);
		if (count($parsedKeys) > 1)
		{
			[$filterSelectId, $filterSelectType, $filterSelectName] = self::parseUserfieldKey($filterSelect);
		}

		if ((int)$filterSelectId > 0 && ($filterSelectType === 'resourcebooking' || is_null($filterSelectType)))
		{
			$url .= '#calendar:'.urlencode($filterSelectId).'|#DATE_FROM#|#DATE_TO#';
		}
		elseif ((int)$filterSelectId > 0 && ($filterSelectType === 'date' || $filterSelectType === 'datetime'))
		{
			$url = str_replace('__DATE_FROM__', '#DATE_FROM#', (string)(new Uri($url))->addParams(array($filterSelectName => '__DATE_FROM__')));
		}
		elseif($filterSelectId == 'CLOSEDATE' || $filterSelectId === 'BEGINDATE')
		{
			$url = str_replace('__DATE_FROM__', '#DATE_FROM#', (string)(new Uri($url))->addParams(array($filterSelectId => '__DATE_FROM__')));
		}

		return $url;
	}

	public static function handleCrmEntityBookingEntry($data, $result = array())
	{
		$result['SKIP_TIME'] = $data['RES_BOOKING_SKIP_TIME'];
		$currentUserID = \CCalendar::GetCurUserId();

		if ($result['SKIP_TIME'])
		{
			$fromTs = \CCalendar::Timestamp($data['RES_BOOKING_FROM']) - \CCalendar::GetOffset($currentUserID);
			$toTs = \CCalendar::Timestamp($data['RES_BOOKING_TO']) - \CCalendar::GetOffset($currentUserID);
			$result['DATE_FROM'] = \CCalendar::Date($fromTs);
			$result['DATE_TO'] = \CCalendar::Date($toTs);

			$result['DURATION'] = \CCalendar::Timestamp($result['DATE_TO']) - \CCalendar::Timestamp($result['DATE_FROM']) + \CCalendar::DAY_LENGTH;

			if ($result['DURATION'] <= 0)
			{
				$result['DURATION'] = \CCalendar::DAY_LENGTH;
			}
		}
		else
		{
			$fromTs = \CCalendar::Timestamp($data['RES_BOOKING_FROM']) - \CCalendar::GetOffset($currentUserID);
			$toTs = \CCalendar::Timestamp($data['RES_BOOKING_TO']) - \CCalendar::GetOffset($currentUserID);

			$userOffsetFrom = \CCalendar::GetTimezoneOffset($data['RES_BOOKING_TZ_FROM'], $fromTs) - \CCalendar::GetCurrentOffsetUTC($currentUserID);
			$userOffsetTo = \CCalendar::GetTimezoneOffset($data['RES_BOOKING_TZ_TO'], $toTs) - \CCalendar::GetCurrentOffsetUTC($currentUserID);

			$result['DATE_FROM'] = \CCalendar::Date($fromTs - $userOffsetFrom);
			$result['DATE_TO'] = \CCalendar::Date($toTs - $userOffsetTo);

			$result['DURATION'] = $toTs - $fromTs - 1;

			if ($result['DURATION'] <= 0)
			{
				$result['DURATION'] = 3600;
			}
		}

		return $result;
	}

	public static function loadResourcebookingUserfieldExtention()
	{
		if (Extension::getConfig('calendar.resourcebookinguserfield') !== null)
		{
			Extension::load(['calendar.resourcebookinguserfield']);
		}
		else
		{
			Extension::load(['userfield_resourcebooking']);
		}
	}

	public static function loadResourcebookingExtention()
	{
		if (Extension::getConfig('calendar.resourcebooking') !== null
			&&
			Extension::getConfig('ui.vue.components.datepick') !== null)
		{
			Extension::load(['calendar.resourcebooking', 'ui.vue.components.datepick']);
		}
		else
		{
			Extension::load(['userfield_resourcebooking']);
		}
	}

	public static function getCalendarSettingsOpenJs($settingsParams = [])
	{
		if (Extension::getConfig('calendar.resourcebookinguserfield') !== null)
		{
			$js = 'BX.Calendar.ResourcebookingUserfield.openExternalSettingsSlider('.\Bitrix\Main\Web\Json::encode($settingsParams).')';
		}
		else
		{
			$js = 'BX.Calendar.UserField.ResourceBooking.openExternalSettingsSlider('.\Bitrix\Main\Web\Json::encode($settingsParams).')';
		}
		return $js;
	}

	public static function getEvent(int $id, bool $checkPermissions = false): ?array
	{
		if (
			empty(self::$calendarEvents[$id])
			&& $id > 0
			&& Loader::includeModule('calendar')
		)
		{
			$calendarEvent = \CCalendarEvent::GetById($id, $checkPermissions);
			if (is_array($calendarEvent))
			{
				self::$calendarEvents[$id] = $calendarEvent;
			}
		}

		return self::$calendarEvents[$id] ?? null;
	}

	public static function getUserIdsByAttendeesEntityList(array $entityList): array
	{
		if (empty($entityList) || !Loader::includeModule('calendar'))
		{
			return [];
		}

		$calendarEntityList = [];
		$seenEntityKeys = [];
		$userIds = [];
		foreach ($entityList as $entity)
		{
			if (
				!is_array($entity)
				|| !isset($entity['entityId'], $entity['id'])
				|| !is_string($entity['entityId'])
				|| $entity['entityId'] === ''
				|| !is_scalar($entity['id'])
			)
			{
				continue;
			}

			if ($entity['entityId'] === 'meta-user' && (string)$entity['id'] === 'all-users')
			{
				continue;
			}

			$entityKey = $entity['entityId'] . "\0" . (string)$entity['id'];
			if (isset($seenEntityKeys[$entityKey]))
			{
				continue;
			}
			$seenEntityKeys[$entityKey] = true;

			if ($entity['entityId'] === 'user')
			{
				$userId = is_int($entity['id'])
					|| (is_string($entity['id']) && preg_match('/^[0-9]+$/D', $entity['id']) === 1)
					? (int)$entity['id']
					: 0;
				if ($userId > 0)
				{
					$userIds[$userId] = $userId;
				}

				continue;
			}

			$calendarEntityList[] = [
				'entityId' => $entity['entityId'],
				'id' => $entity['id'],
			];
		}

		if (empty($calendarEntityList))
		{
			return array_values($userIds);
		}

		foreach (\Bitrix\Calendar\Util::getUsersByEntityList($calendarEntityList) as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$userIds[$userId] = $userId;
			}
		}

		return array_values($userIds);
	}

	public static function getUserTimeZone(int $userId, bool $getDefault = true): ?string
	{
		if (Loader::includeModule('calendar'))
		{
			$userTimeZone = \CCalendar::GetUserTimezoneName($userId, $getDefault);

			return is_string($userTimeZone) ? $userTimeZone : null;
		}

		return null;
	}

	public static function getSectionListAvailableForUser(int $userId): array
	{
		if (!Loader::includeModule('calendar'))
		{
			return [];
		}

		$sectionList = \CCalendar::getSectionListAvailableForUser($userId);

		return array_filter($sectionList, static function(array $section) {
			return ($section['PERM']['edit'] ?? null) === true;
		});
	}

	public static function getCrmSectionId(int $userId, bool $autoCreate = false): ?int
	{
		if (!Loader::includeModule('calendar'))
		{
			return null;
		}

		$crmSection = \CCalendar::GetCrmSection($userId, $autoCreate);

		return is_numeric($crmSection) ? (int)$crmSection : null;
	}

	public static function createDefault(array $params = []): ?array
	{
		if (!Loader::includeModule('calendar'))
		{
			return null;
		}

		$result = CCalendarSect::CreateDefault([
			'type' => $params['type'] ?? null,
			'ownerId' => $params['ownerId'] ?? null,
		]);

		return is_array($result) ? $result : null;
	}

	public static function getBusyUsersIds(array $userIds, int $fromTs, int $toTs, ?int $curEventId = null): array
	{
		if (!\Bitrix\Main\Loader::includeModule('calendar'))
		{
			return [];
		}

		$accessibility = (new Accessibility());
		if ($curEventId !== null)
		{
			$accessibility->setSkipEventId($curEventId);
		}

		return array_unique($accessibility->getBusyUsersIds($userIds, $fromTs, $toTs));
	}

	public static function getChildMeetingEvents(
		int $parentEventId,
		int $userId,
		array $selectFields,
		int $limit = 1,
	): array
	{
		return EventTable::query()
			->setSelect($selectFields)
			->setFilter([
				'PARENT_ID' => $parentEventId,
				'CREATED_BY' => $userId,
				'IS_MEETING' => 1,
				'DELETED' => 'N',
			])
			->setLimit($limit)
			->fetchAll()
		;
	}
}
