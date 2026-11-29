<?php

/**
 * Подсказки IDE по событиям модуля crm.
 * D7-обработчик при обычной регистрации получает объект события.
 * Через методы регистрации с суффиксом Compatible передаются значения его параметров.
 * События REST могут иметь отдельные имена и форматы. Здесь показаны серверные обработчики.
 *
 * @link https://dev.1c-bitrix.ru/api_help/crm/events/index.php
 */
class _CEventsCrm
{
	/**
	 * После регистрации адреса. Параметры fields.
	 * Источник: ../lib/entityaddress.php.
	 */
	public static function OnAfterAddressRegister(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * В процессе снятия адреса с регистрации. Параметры fields.
	 * Источник: ../lib/entityaddress.php.
	 */
	public static function OnAddressUnregister(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После снятия адреса с регистрации. Параметры fields.
	 * Источник: ../lib/entityaddress.php.
	 */
	public static function OnAfterAddressUnregister(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После выбора адреса по умолчанию. Параметры fields.
	 * Источник: ../lib/entityaddress.php.
	 */
	public static function OnAfterAddressSetDef(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления банковских реквизитов. Параметры id, fields.
	 * Источник: ../lib/entitybankdetail.php.
	 */
	public static function OnAfterBankDetailAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После обновления банковских реквизитов. Параметры id, fields.
	 * Источник: ../lib/entitybankdetail.php.
	 */
	public static function OnAfterBankDetailUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления банковских реквизитов. Параметры id.
	 * Источник: ../lib/entitybankdetail.php.
	 */
	public static function OnAfterBankDetailDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед добавлением дела.
	 * Источник: ../classes/general/crm_activity.php.
	 */
	public static function OnBeforeCrmActivityAdd(&$arFields)
	{
	}

	/**
	 * После добавления дела.
	 * Источник: ../classes/general/crm_activity.php.
	 */
	public static function OnActivityAdd($ID, &$arFields)
	{
	}

	/**
	 * Перед изменением дела.
	 * Источник: ../classes/general/crm_activity.php.
	 */
	public static function OnBeforeCrmActivityUpdate($ID, &$arFields)
	{
	}

	/**
	 * После изменения дела.
	 * Источник: ../classes/general/crm_activity.php.
	 */
	public static function OnActivityUpdate($ID, &$arFields)
	{
	}

	/**
	 * После изменения данных дела. Параметры before, current.
	 * Источник: ../classes/general/crm_activity.php.
	 */
	public static function OnActivityModified(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением дела.
	 * Источник: ../classes/general/crm_activity.php.
	 */
	public static function OnBeforeActivityDelete($ID)
	{
	}

	/**
	 * При удалении дела.
	 * Источник: ../classes/general/crm_activity.php.
	 */
	public static function OnActivityDelete($ID)
	{
	}

	/**
	 * Перед удалением каталога CRM.
	 * Источник: ../classes/general/crm_catalog.php.
	 */
	public static function OnBeforeCrmCatalogDelete($ID)
	{
	}

	/**
	 * При удалении каталога CRM.
	 * Источник: ../classes/general/crm_catalog.php.
	 */
	public static function OnCrmCatalogDelete($ID)
	{
	}

	/**
	 * Перед добавлением компании.
	 * Источник: ../classes/general/crm_company.php.
	 */
	public static function OnBeforeCrmCompanyAdd(&$arFields)
	{
	}

	/**
	 * После добавления компании.
	 * Источник: ../classes/general/crm_company.php.
	 */
	public static function OnAfterCrmCompanyAdd(&$arFields)
	{
	}

	/**
	 * После добавления внешней компании.
	 * Источник: ../classes/general/crm_company.php.
	 */
	public static function OnAfterExternalCrmCompanyAdd(&$arFields)
	{
	}

	/**
	 * Перед изменением компании.
	 * Источник: ../classes/general/crm_company.php.
	 */
	public static function OnBeforeCrmCompanyUpdate(&$arFields)
	{
	}

	/**
	 * После изменения компании.
	 * Источник: ../classes/general/crm_company.php.
	 */
	public static function OnAfterCrmCompanyUpdate(&$arFields)
	{
	}

	/**
	 * Перед удалением компании.
	 * Источник: ../classes/general/crm_company.php.
	 */
	public static function OnBeforeCrmCompanyDelete($ID)
	{
	}

	/**
	 * После удаления компании.
	 * Источник: ../classes/general/crm_company.php.
	 */
	public static function OnAfterCrmCompanyDelete($ID)
	{
	}

	/**
	 * Перед сохранением товарных строк сделки.
	 * Источник: ../classes/general/crm_deal.php.
	 */
	public static function OnBeforeCrmDealProductRowsSave($ID, $arRows)
	{
	}

	/**
	 * После сохранения товарных строк сделки.
	 * Источник: ../classes/general/crm_deal.php.
	 */
	public static function OnAfterCrmDealProductRowsSave($ID, $arRows)
	{
	}

	/**
	 * Перед переносом сделки в другую воронку. Параметры id, categoryId, stageId.
	 * Источник: ../classes/general/crm_deal.php.
	 */
	public static function OnBeforeDealMoveToCategory(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После переноса сделки в другую воронку. Параметры id, categoryId, stageId.
	 * Источник: ../classes/general/crm_deal.php.
	 */
	public static function OnAfterDealMoveToCategory(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед добавлением записи в историю CRM. Возвращённый массив полей передаётся следующему обработчику.
	 * Источник: ../classes/general/crm_event.php.
	 */
	public static function OnBeforeCrmAddEvent($arFields)
	{
	}

	/**
	 * После добавления записи в историю CRM.
	 * Источник: ../classes/general/crm_event.php.
	 */
	public static function OnAfterCrmAddEvent($EVENT_ID, $arFields)
	{
	}

	/**
	 * Перед удалением записей истории элемента.
	 * Источник: ../classes/general/crm_event.php.
	 */
	public static function OnBeforeCrmEventDeleteByElement($entityTypeName, $entityID)
	{
	}

	/**
	 * Перед удалением записи истории.
	 * Источник: ../classes/general/crm_event.php.
	 */
	public static function OnBeforeCrmEventDelete($ID)
	{
	}

	/**
	 * Перед изменением счёта.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnBeforeCrmInvoiceUpdate(&$arFields)
	{
	}

	/**
	 * Перед добавлением счёта.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnBeforeCrmInvoiceAdd(&$arFields)
	{
	}

	/**
	 * Перед удалением счёта.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnBeforeCrmInvoiceDelete($ID)
	{
	}

	/**
	 * После удаления счёта.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnAfterCrmInvoiceDelete($ID)
	{
	}

	/**
	 * Перед изменением статуса счёта.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnBeforeCrmInvoiceSetStatus($params)
	{
	}

	/**
	 * После попытки изменения статуса счёта.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnAfterCrmInvoiceSetStatus($params)
	{
	}

	/**
	 * После сохранения товарных строк лида.
	 * Источник: ../classes/general/crm_lead.php.
	 */
	public static function OnAfterCrmLeadProductRowsSave($ID, $arRows)
	{
	}

	/**
	 * После обновления товара.
	 * Источник: ../classes/general/crm_product.php.
	 */
	public static function OnAfterCrmProductUpdate($id, $fields)
	{
	}

	/**
	 * Перед удалением товара.
	 * Источник: ../classes/general/crm_product.php.
	 */
	public static function OnBeforeCrmProductDelete($ID)
	{
	}

	/**
	 * При удалении товара.
	 * Источник: ../classes/general/crm_product.php.
	 */
	public static function OnCrmProductDelete($ID)
	{
	}

	/**
	 * После сохранения товарных строк предложения.
	 * Источник: ../classes/general/crm_quote.php.
	 */
	public static function OnAfterCrmQuoteProductRowsSave($ID, $arRows)
	{
	}

	/**
	 * После добавления почтового шаблона CRM.
	 * Источник: ../classes/general/mail_template.php.
	 */
	public static function OnMailTemplateAdd($ID, &$arFields)
	{
	}

	/**
	 * После изменения почтового шаблона CRM.
	 * Источник: ../classes/general/mail_template.php.
	 */
	public static function OnMailTemplateUpdate($ID, &$arFields)
	{
	}

	/**
	 * Перед удалением почтового шаблона CRM.
	 * Источник: ../classes/general/mail_template.php.
	 */
	public static function OnBeforeMailTemplateDelete($ID)
	{
	}

	/**
	 * При удалении почтового шаблона CRM.
	 * Источник: ../classes/general/mail_template.php.
	 */
	public static function OnMailTemplateDelete($ID)
	{
	}

	/**
	 * После подготовки вкладок карточки CRM. Параметры entityID, entityTypeID, guid, tabs.
	 * Источник: ../install/components/bitrix/crm.entity.details/class.php.
	 */
	public static function onEntityDetailsTabsInitialized(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При инициализации редактора карточки CRM. Параметры TEMPLATE.
	 * Источник: ../install/components/bitrix/crm.entity.editor/class.php.
	 */
	public static function onCrmEntityEditorInitialize(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При подготовке кнопки добавления в списке элементов. Параметры btnParameters, entityTypeId.
	 * Источник: ../lib/component/itemlist.php.
	 */
	public static function onGetComponentItemListAddBtnParameters(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После объединения записей CRM. Параметры entityTypeID, entityTypeName, seedEntityID, targetEntityID, userID.
	 * Источник: ../lib/merger/entitymerger.php.
	 */
	public static function OnAfterEntityMerge(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При выборе обработчика конфликта полей при объединении. Параметры entityTypeId, fieldId, type.
	 * Источник: ../lib/merger/entitymerger.php.
	 */
	public static function onGetFieldConflictResolver(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После перемещения элемента в корзину.
	 * Источник: ../lib/recycling/basecontroller.php.
	 */
	public static function OnAfterMoveToRecycleBin($params)
	{
	}

	/**
	 * После восстановления элемента из корзины.
	 * Источник: ../lib/recycling/basecontroller.php.
	 */
	public static function OnAfterRecoverFromRecycleBin($params)
	{
	}

	/**
	 * После окончательного удаления элемента из корзины.
	 * Источник: ../lib/recycling/basecontroller.php.
	 */
	public static function OnAfterEraseFromRecycleBin($params)
	{
	}

	/**
	 * После восстановления сделки из корзины. Параметры entityId, newEntityId, recyclingEntityId.
	 * Источник: ../lib/recycling/dealcontroller.php.
	 */
	public static function OnCrmDealRecoverFromRecycleBin(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После окончательного удаления сделки из корзины. Параметры entityId, recyclingEntityId.
	 * Источник: ../lib/recycling/dealcontroller.php.
	 */
	public static function OnCrmDealEraseFromRecycleBin(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После переноса связанных реквизитов. Параметры targEntityTypeId, targEntityId, seedEntityTypeId, seedEntityId, targRequisiteId, targBankDetailId, seedRequisiteId, seedBankDetailId.
	 * Источник: ../lib/requisite/entitylink.php.
	 */
	public static function OnAfterRequisiteLinkMoveDependencies(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При определении URL маршрута по шаблону. Параметры componentName, parameters, getParameters, entityTypeId.
	 * Источник: ../lib/Service/Router.php.
	 */
	public static function onGetUrlForTemplateRouter(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления комментария в таймлайн. Параметры ID.
	 * Источник: ../lib/timeline/commententry.php.
	 */
	public static function OnAfterCrmTimelineCommentAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения комментария в таймлайн. Параметры ID.
	 * Источник: ../lib/timeline/commententry.php.
	 */
	public static function OnAfterCrmTimelineCommentUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления комментария из таймлайна. Параметры ID.
	 * Источник: ../lib/timeline/commententry.php.
	 */
	public static function OnAfterCrmTimelineCommentDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При отправке формы обратного звонка.
	 * Источник: ../lib/webform/callback.php.
	 */
	public static function OnCrmCallbackFormSubmitted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При отправке формы бронирования. Параметры FORM_ID, LANG_ID, CRM_ENTITY_TYPE, CRM_ENTITY_ID, PHONE_NUMBER, CRM_ENTITY_LIST, PRODUCTS, VALUE.
	 * Источник: ../lib/webform/form.php.
	 */
	public static function OnCrmBookingFormSubmitted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При обработке заполненной CRM-формы сайта.
	 * Источник: ../lib/webform/resultentity.php.
	 */
	public static function onSiteFormFilled(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При отправке формы WhatsApp.
	 * Источник: ../lib/webform/whatsapp.php.
	 */
	public static function OnCrmWhatsAppFormSubmitted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе дополнительных поставщиков дел.
	 * Источник: ../lib/activity/provider/providermanager.php.
	 */
	public static function OnGetActivityProviders()
	{
	}

	/**
	 * При выполнении действия над элементом таймлайна.
	 * Источник: ../lib/activity/entity/configurablerestapp/eventhandler.php.
	 */
	public static function onCrmTimelineItemAction($eventParams, $restOptions)
	{
	}

	/**
	 * После удаления цифрового рабочего места. Параметры automatedSolution, ID.
	 * Источник: ../lib/AutomatedSolution/Action/Delete.php.
	 */
	public static function onAfterAutomatedSolutionDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе настроек для предустановленных типов.
	 * Источник: ../lib/Service/Broker/TypePreset.php.
	 */
	public static function onCollectTypePresets(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед добавлением лида. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Lead.php.
	 */
	public static function OnBeforeCrmLeadAdd(&$fields)
	{
	}

	/**
	 * После добавления лида.
	 * Источник: ../lib/Service/Factory/Lead.php.
	 */
	public static function OnAfterCrmLeadAdd(&$fields)
	{
	}

	/**
	 * Перед изменением лида. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Lead.php.
	 */
	public static function OnBeforeCrmLeadUpdate(&$fields)
	{
	}

	/**
	 * После изменения лида.
	 * Источник: ../lib/Service/Factory/Lead.php.
	 */
	public static function OnAfterCrmLeadUpdate(&$fields)
	{
	}

	/**
	 * Перед удалением лида. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Lead.php.
	 */
	public static function OnBeforeCrmLeadDelete($id)
	{
	}

	/**
	 * После удаления лида.
	 * Источник: ../lib/Service/Factory/Lead.php.
	 */
	public static function OnAfterCrmLeadDelete($id)
	{
	}

	/**
	 * После добавления лида из внешнего источника.
	 * Источник: ../lib/Service/Factory/Lead.php.
	 */
	public static function OnAfterExternalCrmLeadAdd(&$fields)
	{
	}

	/**
	 * Перед добавлением сделки. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Deal.php.
	 */
	public static function OnBeforeCrmDealAdd(&$fields)
	{
	}

	/**
	 * После добавления сделки.
	 * Источник: ../lib/Service/Factory/Deal.php.
	 */
	public static function OnAfterCrmDealAdd(&$fields)
	{
	}

	/**
	 * Перед изменением сделки. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Deal.php.
	 */
	public static function OnBeforeCrmDealUpdate(&$fields)
	{
	}

	/**
	 * После изменения сделки.
	 * Источник: ../lib/Service/Factory/Deal.php.
	 */
	public static function OnAfterCrmDealUpdate(&$fields)
	{
	}

	/**
	 * Перед удалением сделки. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Deal.php.
	 */
	public static function OnBeforeCrmDealDelete($id)
	{
	}

	/**
	 * После удаления сделки.
	 * Источник: ../lib/Service/Factory/Deal.php.
	 */
	public static function OnAfterCrmDealDelete($id)
	{
	}

	/**
	 * После добавления сделки из внешнего источника.
	 * Источник: ../lib/Service/Factory/Deal.php.
	 */
	public static function OnAfterExternalCrmDealAdd(&$fields)
	{
	}

	/**
	 * Перед добавлением контакта. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Contact.php.
	 */
	public static function OnBeforeCrmContactAdd(&$fields)
	{
	}

	/**
	 * После добавления контакта.
	 * Источник: ../lib/Service/Factory/Contact.php.
	 */
	public static function OnAfterCrmContactAdd(&$fields)
	{
	}

	/**
	 * Перед изменением контакта. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Contact.php.
	 */
	public static function OnBeforeCrmContactUpdate(&$fields)
	{
	}

	/**
	 * После изменения контакта.
	 * Источник: ../lib/Service/Factory/Contact.php.
	 */
	public static function OnAfterCrmContactUpdate(&$fields)
	{
	}

	/**
	 * Перед удалением контакта. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Contact.php.
	 */
	public static function OnBeforeCrmContactDelete($id)
	{
	}

	/**
	 * После удаления контакта.
	 * Источник: ../lib/Service/Factory/Contact.php.
	 */
	public static function OnAfterCrmContactDelete($id)
	{
	}

	/**
	 * После добавления контакта из внешнего источника.
	 * Источник: ../lib/Service/Factory/Contact.php.
	 */
	public static function OnAfterExternalCrmContactAdd(&$fields)
	{
	}

	/**
	 * Перед добавлением предложения. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Quote.php.
	 */
	public static function OnBeforeCrmQuoteAdd(&$fields)
	{
	}

	/**
	 * После добавления предложения.
	 * Источник: ../lib/Service/Factory/Quote.php.
	 */
	public static function OnAfterCrmQuoteAdd(&$fields)
	{
	}

	/**
	 * Перед изменением предложения. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Quote.php.
	 */
	public static function OnBeforeCrmQuoteUpdate(&$fields)
	{
	}

	/**
	 * После изменения предложения.
	 * Источник: ../lib/Service/Factory/Quote.php.
	 */
	public static function OnAfterCrmQuoteUpdate(&$fields)
	{
	}

	/**
	 * Перед удалением предложения. Возврат false отменяет операцию в слое совместимости.
	 * Источник: ../lib/Service/Factory/Quote.php.
	 */
	public static function OnBeforeCrmQuoteDelete($id)
	{
	}

	/**
	 * После удаления предложения.
	 * Источник: ../lib/Service/Factory/Quote.php.
	 */
	public static function OnAfterCrmQuoteDelete($id)
	{
	}

	/**
	 * После добавления элемента смарт-процесса. Параметры item и id. Фабрика также отправляет вариант имени с ID типа сущности.
	 * Источник: ../lib/Service/Factory/Dynamic.php, ../lib/integration/rest/eventmanager.php, ../lib/Service/Operation/Action/SendEvent.php.
	 */
	public static function onCrmDynamicItemAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения элемента смарт-процесса. Параметры item и id. Фабрика также отправляет вариант имени с ID типа сущности.
	 * Источник: ../lib/Service/Factory/Dynamic.php, ../lib/integration/rest/eventmanager.php, ../lib/Service/Operation/Action/SendEvent.php.
	 */
	public static function onCrmDynamicItemUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления элемента смарт-процесса. Параметры item и id. Фабрика также отправляет вариант имени с ID типа сущности.
	 * Источник: ../lib/Service/Factory/Dynamic.php, ../lib/integration/rest/eventmanager.php, ../lib/Service/Operation/Action/SendEvent.php.
	 */
	public static function onCrmDynamicItemDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При определении номера предложения. Параметр fieldName равен NUMBER. Строковый результат используется как номер.
	 * Источник: ../lib/Service/Factory/Quote.php, ../lib/Field/Number.php.
	 */
	public static function OnBeforeCrmQuoteNumberSet($id, $fieldName)
	{
	}

	/**
	 * В справочнике указано при сборе типов сущностей. Точка отправки в локальном ядре не найдена.
	 */
	public static function OnGetEntityTypes()
	{
	}

	/**
	 * В справочнике указано при получении списка статусов. Точка отправки в локальном ядре не найдена.
	 */
	public static function OnCrmStatusGetList()
	{
	}

	/**
	 * После добавления счёта. Параметр содержит поля счёта с ID.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnAfterCrmInvoiceAdd(&$arFields)
	{
	}

	/**
	 * После сохранения существующего счёта. Параметр содержит поля счёта с ID.
	 * Источник: ../classes/general/crm_invoice.php.
	 */
	public static function OnAfterCrmInvoiceUpdate(&$arFields)
	{
	}
}
