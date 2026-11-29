<?php

/**
 *
 * Класс-контейнер событий модуля <b>sale</b>.
 * D7-обработчик при обычной регистрации получает Bitrix\Main\Event.
 * Методы регистрации с суффиксом Compatible передают параметры отдельно.
 * Имена событий SetField и SetFields формируются из getEntityEventName()
 * в lib/internals/entity.php.
 *
 * @link https://dev.1c-bitrix.ru/api_help/sale/events/index.php
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/sale/events/index.php
 *
 */
class _CEventsSale
{
	/**
	 * Вызывается перед добавлением типа плательщика, может быть использовано для отмены или модификации данных. <br> <br>
	 * Параметры <br> <br>
	 * &arFields    Массив полей типа плательщика    Add    4.0.6 <br>
	 */
	public static function OnBeforePersonTypeAdd(&$arFields)
	{
	}

	/**
	 * Вызывается после добавления типа плательщика. <br> <br>
	 * Параметры <br> <br>
	 * ID    Идентификатор добавленного типа плательщика <br> <br>
	 * arFields    Массив полей типа плательщика    Add    4.0.6 <br>
	 */
	public static function OnPersonTypeAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед изменением типа плательщика, может быть использовано для отмены или модификации данных. <br> <br>
	 * Параметры <br> <br>
	 * ID    Идентификатор типа плательщика <br> <br>
	 * &arFields    Массив полей типа плательщика    Update    4.0.6 <br>
	 */
	public static function OnBeforePersonTypeUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после изменения типа плательщика. <br> <br>
	 * Параметры <br> <br>
	 * ID    Идентификатор типа плательщика <br> <br>
	 * arFields    Массив полей типа плательщика    Update    4.0.6 <br>
	 */
	public static function OnPersonTypeUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением типа плательщика, может быть использовано для отмены. <br> <br>
	 * Параметры <br> <br>
	 * ID    Идентификатор типа плательщика    Delete    4.0.6 <br>
	 */
	public static function OnBeforePersonTypeDelete($ID)
	{
	}

	/**
	 * Вызывается после удаления типа плательщика <br> <br>
	 * Параметры <br> <br>
	 * ID    Идентификатор типа плательщика    Delete    4.0.6 <br>
	 */
	public static function OnPersonTypeDelete($ID)
	{
	}


	/**    Вызывается после добавления города.
	 * Параметры <br>
	 * ID    Идентификатор города <br>
	 * arFields    Массив полей города    AddCity    4.0.6 <br>
	 */
	/**
	 * Вызывается после удаления города. <br>
	 * Параметры <br>
	 * ID    Идентификатор города    DeleteCity    4.0.6 <br>
	 */
	public static function OnCityAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается после изменения города. <br>
	 * Параметры <br>
	 * ID    Идентификатор города <br>
	 * arFields    Массив полей полей города    UpdateCity    4.0.6 <br>
	 */
	public static function OnCityDelete($ID)
	{
	}

	/**
	 * Вызывается перед добавлением города <br>
	 * Параметры <br>
	 * arFields    Массив новых параметров.    AddCity    4.0.6 <br>
	 */
	public static function OnCityUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением города. <br>
	 * Параметры <br>
	 * ID    Код записи города    DeleteCity    4.0.6 <br>
	 */
	public static function OnBeforeCityAdd($arFields)
	{
	}

	/**
	 * Вызывается перед обновлением города <br>
	 * Параметры <br>
	 * ID    Код записи города. <br>
	 * arFields    Массив новых параметров города.    UpdateCity    4.0.6 <br>
	 */
	public static function OnBeforeCityDelete($ID)
	{
	}

	/**
	 * Вызывается после удаления региона. <br>
	 * Параметры <br>
	 * ID    Идентификатор региона    CSaleLocation::DeleteRegion    12.0.0 <br>
	 */
	public static function OnBeforeCityUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается до удаления региона, может быть использовано для отмены удаления. <br>
	 * Параметры <br>
	 * ID    Идентификатор региона    CSaleLocation::DeleteRegion    12.0.0 <br>
	 */
	public static function OnRegionDelete($ID)
	{
	}

	/**
	 * Вызывается после обновления региона. <br>
	 * Параметры <br>
	 * ID    Идентификатор региона <br>
	 * arFields    Массив полей региона    CSaleLocation::UpdateRegion    12.0.0 <br>
	 */
	public static function OnBeforeRegionDelete($ID)
	{
	}

	/**
	 * Вызывается до обновления региона, может быть использовано для отмены или модификации данных <br>
	 * Параметры <br>
	 * ID    Идентификатор региона <br>
	 * arFields    Массив полей региона    CSaleLocation::UpdateRegion    12.0.0 <br>
	 */
	public static function OnRegionUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед добавлением региона. <br>
	 * Параметры <br>
	 * arFields    Массив полей региона.    CSaleLocation::AddRegion    12.0.0 <br>
	 */
	public static function OnBeforeRegionUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после добавлением региона <br>
	 * Параметры <br>
	 * ID    Идентификатор региона <br>
	 * arFields    Массив полей региона    CSaleLocation::AddRegion    12.0.0 <br>
	 */
	public static function OnBeforeRegionAdd($arFields)
	{
	}

	/**
	 * Вызывается после добавления страны <br>
	 * Параметры <br>
	 * ID    Идентификатор страны <br>
	 * arFields    Массив полей страны    AddCountry    4.0.6 <br>
	 */
	public static function OnRegionAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается после удаления страны. <br>
	 * Параметры <br>
	 * ID    Идентификатор страны    DeleteCountry    4.0.6 <br>
	 */
	public static function OnCountryAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается после изменения страны <br>
	 * Параметры <br>
	 * ID    Идентификатор страны <br>
	 * arFields    Массив полей страны    UpdateCountry    4.0.6 <br>
	 */
	public static function OnCountryDelete($ID)
	{
	}

	/**
	 * Вызывается перед добавлением страны. <br>
	 * Параметры <br>
	 * arFields    Массив новых параметров страны    AddCountry    4.0.6 <br>
	 */
	public static function OnCountryUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением страны. <br>
	 * Параметры <br>
	 * ID    Идентификатор страны    DeleteCountry    4.0.6 <br>
	 */
	public static function OnBeforeCountryAdd($arFields)
	{
	}

	/**
	 * Вызывается перед обновлением страны. <br>
	 * Параметры <br>
	 * ID    Идентификатор страны <br>
	 * arFields    Массив новых параметров страны    UpdateCountry    4.0.6 <br>
	 */
	public static function OnBeforeCountryDelete($ID)
	{
	}

	/**
	 * Вызывается после удаления местоположения <br>
	 * Параметры <br>
	 * ID    Идентификатор местоположения    Delete    4.0.6 <br>
	 */
	public static function OnBeforeCountryUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после удаления всех местоположений. <br>
	 * Параметров нет    DeleteAll    4.0.6 <br>
	 */
	public static function OnLocationDelete($ID)
	{
	}

	/**
	 * Вызывается после добавления местоположения <br>
	 * Параметры <br>
	 * ID    Идентификатор местоположения <br>
	 * arFields    Массив полей местоположения    AddLocation    4.0.6 <br>
	 */
	public static function OnLocationDeleteAll()
	{
	}

	/**
	 * Вызывается после обновления местоположения. <br>
	 * Параметры <br>
	 * ID    Идентификатор местоположения <br>
	 * arFields    Массив полей местоположения    UpdateLocation    4.0.6 <br>
	 */
	public static function OnLocationAdd($loc2Update, $fields)
	{
	}

	/**
	 * Вызывается перед добавлением местоположения <br>
	 * Параметры <br>
	 * arFields    Массив новых параметров местоположения    AddLocation    4.0.6 <br>
	 */
	public static function OnLocationUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением местоположения. <br>
	 * Параметры <br>
	 * ID    Код записи местоположения    Delete    4.0.6 <br>
	 */
	public static function OnBeforeLocationAdd($fields)
	{
	}

	/**
	 * Вызывается перед удалением всех местоположений. <br>
	 * Параметров нет.    DeleteAll    4.0.6 <br>
	 */
	public static function OnBeforeLocationDelete($ID)
	{
	}

	/**
	 * Вызывается перед изменением местоположения. <br>
	 * Параметры <br>
	 * ID    Идентификатор местоположения <br>
	 * arFields    Массив полей местоположения    UpdateLocation    4.0.6 <br>
	 */
	public static function OnBeforeLocationDeleteAll()
	{
	}

	/**
	 * Вызывается после добавления группы местоположений <br>
	 * Параметры <br>
	 * ID    Идентификатор группы местоположений <br>
	 * arFields    Массив полей группы местоположений    Add    4.0.6 <br>
	 */
	public static function OnBeforeLocationUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после удаления группы местоположений. <br>
	 * Параметры <br>
	 * ID    Идентификатор группы местоположений    Delete    4.0.6 <br>
	 */
	public static function OnLocationGroupAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается после после группы местоположений <br>
	 * Параметры <br>
	 * ID    Идентификатор группы местоположений <br>
	 * arFields    Массив полей группы местоположений    Update    4.0.6 <br>
	 */
	public static function OnLocationGroupDelete($ID)
	{
	}

	/**
	 * Вызывается перед добавлением группы местоположений. <br>
	 * Параметры <br>
	 * arFields    Массив новых параметров группы местоположений    Add    4.0.6 <br>
	 */
	public static function OnLocationGroupUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением группы местоположений. <br>
	 * Параметры <br>
	 * ID    Код записи группы местоположений    Delete    4.0.6 <br>
	 */
	public static function OnBeforeLocationGroupAdd($arFields)
	{
	}

	/**
	 * Вызывается перед изменением группы местоположений <br>
	 * Параметры <br>
	 * ID    Идентификатор группы местоположений <br>
	 * arFields    Массив полей группы местоположений    Update    4.0.6 <br>
	 */
	public static function OnBeforeLocationGroupDelete($ID)
	{
	}

	/**
	 * Вызывается перед добавлением заказа, может быть использовано для отмены или модификации данных. <br>
	 * Параметры <br>
	 * &arFields    Массив полей заказа    Add    4.0.6 <br>
	 */
	public static function OnBeforeOrderAdd(&$arFields)
	{
	}

	/**
	 * Вызывается после добавления заказа. <br>
	 * Параметры <br>
	 * ID    Идентификатор добавленного заказа <br>
	 * arFields    Массив полей заказа    Add    4.0.6 <br>
	 */
	public static function OnOrderAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед изменением заказа, может быть использовано для отмены или модификации данных. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * arFields    Массив полей заказа    Update    4.0.6 <br>
	 */
	public static function OnBeforeOrderUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после изменения заказа. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * arFields    Массив полей заказа    Update    4.0.6 <br>
	 */
	public static function OnOrderUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением заказа, может быть использовано для отмены. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа    Delete    4.0.6 <br>
	 */
	public static function OnBeforeOrderDelete($ID)
	{
	}

	/**
	 * вызывается после удаления заказа <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * Success    Индикатор успешности. Выводит true, если удаление произошло успешно. И false, если удаление заказа не произошло (например, не удалось удалить
	 * корзину заказа, или подписку по заказу).    Delete    4.0.6 <br>
	 */
	public static function OnOrderDelete($ID, $bSuccess)
	{
	}

	/**
	 * Вызывается после калькуляции заказа. В событии передается &arOrder, те можно вносить правки в массив заказа в обработчике события. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrder(&$arOrder)
	{
	}

	/**
	 * Вызывается после расчёта скидки на заказ. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderDiscount(&$arOrder)
	{
	}

	/**
	 * Вызывается после расчёта доставки. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderDelivery(&$arOrder)
	{
	}

	/**
	 * Вызывается после расчёта налога на доставку. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderDeliveryTax(&$arOrder)
	{
	}

	/**
	 * Вызывается после определения платёжной системы. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderPaySystem(&$arOrder)
	{
	}

	/**
	 * Вызывается после определения типа плательщика. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderPersonType(&$arOrder)
	{
	}

	/**
	 * Вызывается после формирования свойств плательщика. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderProps(&$arOrder)
	{
	}

	/**
	 * Вызывается после формирования массива заказа из корзины. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderShoppingCart(&$arOrder)
	{
	}

	/**
	 * Вызывается после определения налогов. <br>
	 * Параметры <br>
	 * arOrder    Массив параметров заказа    CSaleOrder::DoCalculateOrder    11.5.0 <br>
	 */
	public static function OnSaleCalculateOrderShoppingCartTax(&$arOrder)
	{
	}

	/**
	 * Вызывается перед добавлением статуса заказа, может быть использовано для отмены или модификации данных. <br>
	 * Параметры <br>
	 * &arFields    Массив полей статуса заказа    Add    4.0.6 <br>
	 */
	public static function OnBeforeStatusAdd($statusId, &$arFields)
	{
	}

	/**
	 * Вызывается после добавления статуса заказа. <br>
	 * Параметры <br>
	 * ID    Идентификатор добавленного статуса заказа <br>
	 * arFields    Массив полей статуса заказа    Add    4.0.6 <br>
	 */
	public static function OnStatusAdd($statusId, $arFields)
	{
	}

	/**
	 * Вызывается перед изменением статуса заказа, может быть использовано для отмены или модификации данных. <br>
	 * Параметры <br>
	 * ID    Идентификатор статуса заказа <br>
	 * &arFields    Массив полей статуса заказа    Update    4.0.6 <br>
	 */
	public static function OnBeforeStatusUpdate($statusId, &$arFields)
	{
	}

	/**
	 * Вызывается после изменения статуса заказа. <br>
	 * Параметры <br>
	 * ID    Идентификатор статуса заказа <br>
	 * arFields    Массив полей статуса заказа <br>
	 * Событие не срабатывает при изменении статуса заказа. Для этого используйте событие OnSaleStatusOrder.    Update    4.0.6 <br>
	 */
	public static function OnStatusUpdate($statusId, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением статуса заказа, может быть использовано для отмены. <br>
	 * Параметры <br>
	 * ID    Идентификатор статуса заказа    Delete    4.0.6 <br>
	 */
	public static function OnBeforeStatusDelete($statusId)
	{
	}

	/**
	 * Вызывается после удаления статуса заказа <br>
	 * Параметры <br>
	 * ID    Идентификатор статуса заказа    Delete    4.0.6 <br>
	 */
	public static function OnStatusDelete($statusId)
	{
	}

	/**
	 * Вызывается до добавления аффилиата. <br>
	 * Параметры <br>
	 * $arFields    Массив изменяемых параметров    CSaleAffiliate::Add    12.0.4 <br>
	 */
	public static function OnBeforeBAffiliateAdd(&$arFields)
	{
	}

	/**
	 * Вызывается после добавления аффилиата. <br>
	 * Параметры <br>
	 * $ID    Код добавленного аффилиата. <br>
	 * arFields    Массив параметров    CSaleAffiliate::Add    12.0.4 <br>
	 */
	public static function OnAfterBAffiliateAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается до обновления <br>
	 * Параметры <br>
	 * ID    Код аффилиата <br>
	 * $arFields    Массив изменяемых параметров    CSaleAffiliate::Update    12.0.4 <br>
	 */
	public static function OnBeforeAffiliateUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после обновления <br>
	 * Параметры <br>
	 * ID    Код аффилиата <br>
	 * $arFields    Массив параметров    CSaleAffiliate::Update    12.0.4 <br>
	 */
	public static function OnAfterAffiliateUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед удалением <br>
	 * Параметры <br>
	 * ID    Код аффилиата    CSaleAffiliate::Delete    12.0.4 <br>
	 */
	public static function OnBeforeAffiliateDelete($ID)
	{
	}

	/**
	 * Вызывается после удаления <br>
	 * Параметры <br>
	 * ID    Код аффилиата <br>
	 * $bResult    Результат удаления (true/false)Массив параметров    CSaleAffiliate::Delete    12.0.4 <br>
	 */
	public static function OnAfterAffiliateDelete($ID, $bResult)
	{
	}

	/**
	 * Вызывается перед калькуляцией <br>
	 * Параметры <br>
	 * $arAffiliate    Массив параметров аффилиата <br>
	 * $dateFrom, $dateTo    Период калькуляции <br>
	 * $datePlanFrom, $datePlanTo    Период определения плана    CSaleAffiliate::CalculateAffiliate    12.0.4 <br>
	 */
	public static function OnBeforeAffiliateCalculate(&$arAffiliate, &$dateFrom, &$dateTo, &$datePlanFrom, &$datePlanTo, &$disableCalculate)
	{
	}

	/**
	 * Вызывается после калькуляции <br>
	 * Параметры <br>
	 * affiliateID    Код аффилиата    CSaleAffiliate::CalculateAffiliate    12.0.4 <br>
	 */
	public static function OnAfterAffiliateCalculate($affiliateID)
	{
	}

	/**
	 * Вызывается перед выплатой суммы на счёт <br>
	 * Параметры <br>
	 * $arAffiliate    Массив данных аффилиата. <br>
	 * $payType    Статус что делать с суммой.    CSaleAffiliate::PayAffiliate    12.0.4 <br>
	 */
	public static function OnBeforePayAffiliate(&$arAffiliate, &$payType)
	{
	}

	/**
	 * Вызывается после выплат <br>
	 * Параметры <br>
	 * affiliateID    Код аффилиата    CSaleAffiliate::PayAffiliate    12.0.4 <br>
	 */
	public static function OnAfterPayAffiliate($ID)
	{
	}

	/**
	 * Вызывается до сохранения плана <br>
	 * Параметры <br>
	 * $arFields    Массив параметров плана    CSaleAffiliatePlan::Add    12.0.4 <br>
	 */
	public static function OnBeforeAffiliatePlanAdd(&$arFields)
	{
	}

	/**
	 * Вызывается после сохранения плана <br>
	 * Параметры <br>
	 * $ID    Код плана <br>
	 * $arFields    Массив параметров плана    CSaleAffiliatePlan::Add    12.0.4 <br>
	 */
	public static function OnAfterAffiliatePlanAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается до обновления плана. <br>
	 * Параметры <br>
	 * $ID    Код плана. <br>
	 * $arFields    Массив параметров плана    CSaleAffiliatePlan::Update    12.0.4 <br>
	 */
	public static function OnBeforeAffiliatePlanUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после обновления плана. <br>
	 * Параметры <br>
	 * $ID    Код плана. <br>
	 * $arFields    Массив параметров плана    CSaleAffiliatePlan::Update    12.0.4 <br>
	 */
	public static function OnAfterAffiliatePlanUpdate($ID, $arFields)
	{
	}

	/**
	 * Вызывается до удаления плана <br>
	 * Параметры <br>
	 * $ID    Код плана    CSaleAffiliatePlan::Delete    12.0.4 <br>
	 */
	public static function OnBeforeAffiliatePlanDelete($ID)
	{
	}

	/**
	 * Вызывается после удаления плана <br>
	 * Параметры <br>
	 * $ID    Код плана <br>
	 * $bResult    Результат удаления (true/false)    CSaleAffiliatePlan::Delete    12.0.4 <br>
	 */
	public static function OnAfterAffiliatePlanDelete($ID, $bResult)
	{
	}

	/**
	 * Вызывается перед изменением флага оплаты заказа, может быть использовано для отмены. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * val    Флаг оплаты (Y - оплатить заказ, N - снять оплату заказа) <br>
	 * bWithdraw    Значение true отражает изменение флага на внутреннем счете пользователя; значение false изменяет только флаг, не затрагивая счет <br>
	 * bPay    Если параметр bWithdraw установлен в true, то установка параметра bPay в true приведет к тому, что необходимая сумма денег будет внесена на счет
	 * покупателя перед оплатой, а установка в false приведет к тому, что оплата будет происходить целиком с внутреннего счета; если параметр bWithdraw
	 * установлен в false, то операции со счетом не производятся и значение параметра bPay не играет роли. <br> recurringID    Должен быть равен 0 <br>
	 * arAdditionalFields    Массив дополнительно обновляемых параметров (обычно это номер и дата платежного поручения)    PayOrder    4.0.6 <br>
	 */
	public static function OnSaleBeforePayOrder($ID, $val, $bWithdraw, $bPay, $recurringID, $arAdditionalFields)
	{
	}

	/**
	 * Вызывается после изменения флага оплаты заказа. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * val    Флаг оплаты (Y - выставление оплаты, N - снятие оплаты)    PayOrder    4.0.6 <br>
	 */
	public static function OnSalePayOrder($id, $value)
	{
	}

	/**
	 * Вызывается перед изменением флага разрешения доставки заказа, может быть использовано для отмены. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * val    Флаг разрешения доставки (Y - разрешено, N - запрещено) <br>
	 * recurringID    Должен быть равен 0 <br>
	 * arAdditionalFields    Массив дополнительно обновляемых параметров (обычно это номер и дата документа отгрузки)    DeliverOrder    4.0.6 <br>
	 */
	public static function OnSaleBeforeDeliveryOrder($ID, $val, $recurringID, $arAdditionalFields)
	{
	}

	/**
	 * Вызывается после изменения флага разрешения доставки заказа. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * val    Флаг разрешения доставки (Y - разрешено, N - запрещено)    DeliverOrder    4.0.6 <br>
	 */
	public static function OnSaleDeliveryOrder($ID, $val)
	{
	}

	/**
	 * Вызывается перед изменением флага отмены заказа, может быть использовано для отмены. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * val    Флаг отмены заказа (Y - отменено, N - не отменено)    CancelOrder    4.0.6 <br>
	 */
	public static function OnSaleBeforeCancelOrder($ID, $val)
	{
	}

	/**
	 * Вызывается после изменения флага отмены заказа. <br>
	 * Параметры <br>
	 * orderId    Идентификатор заказа <br>
	 * value    Флаг отмены заказа (Y - отменено, N - не отменено) <br>
	 * description    Причина отмены. Изменить это поле нельзя, только чтение.    CancelOrder    4.0.6 <br>
	 */
	public static function OnSaleCancelOrder($ID, $val, $description)
	{
	}

	/**
	 * Вызывается перед изменением статуса заказа, может быть использовано для отмены. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * val    Идентификатор статуса    StatusOrder    4.0.6 <br>
	 */
	public static function OnSaleBeforeStatusOrder($orderId, $statusId)
	{
	}

	/**
	 * Вызывается после изменения статуса заказа. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * val    Идентификатор статуса    StatusOrder    4.0.6 <br>
	 */
	public static function OnSaleStatusOrder($orderId, $statusId)
	{
	}

	/**
	 * Вызывается перед добавлением записи в корзину, может быть использовано для отмены или модификации данных. <br>
	 * Параметры <br>
	 * &arFields    Массив полей записи корзины    Add    8.0.3 <br>
	 */
	public static function OnBeforeBasketAdd(&$arFields)
	{
	}

	/**
	 * Вызывается после добавления записи в корзину. <br>
	 * Параметры <br>
	 * ID    Идентификатор добавленной записи <br>
	 * arFields    Массив полей записи корзины    Add    8.0.3 <br>
	 */
	public static function OnBasketAdd($ID, $arFields)
	{
	}

	/**
	 * Вызывается перед изменением записи в корзине, может быть использовано для отмены или модификации данных. <br>
	 * Параметры <br>
	 * ID    Идентификатор записи в корзине <br>
	 * &arFields    Массив полей записи корзины    Update    8.0.3 <br>
	 */
	public static function OnBeforeBasketUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается после изменения записи в корзине. <br>
	 * Параметры <br>
	 * ID    Идентификатор записи в корзине <br>
	 * arFields    Массив полей записи корзины    CSaleBasket::_Update    8.0.3 <br>
	 */
	public static function OnBasketUpdate($ID, &$arFields)
	{
	}

	/**
	 * Вызывается перед изменением корзины после проверки массива $arFields. <br>
	 * Параметры <br>
	 * ID    Код записи товара в корзине <br>
	 * arFields    Массив новых параметров элемента корзины    CSaleBasket::_Update    11.5.0 <br>
	 */
	public static function OnBeforeBasketUpdateAfterCheck($ID, &$arFields)
	{
	}

	/**
	 * Вызывается перед удалением записи из корзины, может быть использовано для отмены. <br>
	 * Параметры <br>
	 * ID    Идентификатор записи в корзине    Delete    8.0.3 <br>
	 */
	public static function OnBeforeBasketDelete($ID)
	{
	}

	/**
	 * Вызывается после удаления записи из корзины <br>
	 * Параметры <br>
	 * ID    Идентификатор записи в корзине    Delete    8.0.3 <br>
	 */
	public static function OnBasketDelete($ID)
	{
	}

	/**
	 * Добавляет переданные купоны. Событие является системным. <br>
	 * Параметры <br>
	 * intUserID    Идентификатор пользователя, для которого передаются купоны. <br>
	 * arCoupons    Один купон или массив передаваемых купонов. <br>
	 * arModules    Массив идентификаторов модулей, которые должны принять список купонов. Если массив пустой, то обработчик события должен обработать все
	 * модули, которые имеют обработчик этого события.    CSaleBasket::DoSaveOrderBasket    11.5.0 <br>
	 */
	public static function OnSetCouponList($userId, $arCoupons, $additional)
	{
	}

	/**
	 * Удаляет из списка переданные купоны. Событие является системным. <br>
	 * Параметры <br>
	 * intUserID    Идентификатор пользователя, для которого передаются купоны. <br>
	 * arCoupons    Один купон или массив передаваемых купонов. <br>
	 * arModules    Массив идентификаторов модулей, которые должны удалить из списка переданные купоны. Если массив пустой, то обработчик события должен
	 * обработать все модули, которые имеют обработчик этого события.    CSaleBasket::DoSaveOrderBasket    11.5.0 <br>
	 */
	public static function OnClearCouponList($userId, $arCoupons, $additional)
	{
	}

	/**
	 * Полностью удаляет список купонов. Событие является системным. <br>
	 * Параметры <br>
	 * intUserID    Идентификатор пользователя, для которого удаляются купоны. <br>
	 * arModules    Массив идентификаторов модулей, из которых удаляется список купонов. Если массив пустой, то обработчик события должен обработать все
	 * модули, которые имеют обработчик этого события.    CSaleBasket::DoSaveOrderBasket    11.5.0 <br>
	 * Точка отправки в локальном модуле не найдена.
	 */
	public static function OnDeleteCouponList()
	{
	}

	/**
	 * Вызывается перед отправкой письма о новом заказе, может быть использовано для модификации данных, изменения идентификатора типа почтового события, по
	 * которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон    CSaleOrder::DoSaveOrder    11.5.0 <br>
	 */
	public static function OnOrderNewSendEmail($orderId, &$eventName, &$arFields)
	{
	}

	/**
	 * Вызывается перед отправкой письма о разрешении доставки заказа, может быть использовано для модификации данных, изменения идентификатора типа почтового
	 * события, по которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон    DeliverOrder    11.0.0 <br>
	 */
	public static function OnOrderDeliverSendEmail($orderId, &$eventName, &$arFields)
	{
	}

	/**
	 * Вызывается перед отправкой письма об оплате заказа, может быть использовано для модификации данных, изменения идентификатора типа почтового события, по
	 * которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон    PayOrder    11.0.0 <br>
	 */
	public static function OnOrderPaySendEmail($orderId, &$eventName, &$arFields)
	{
	}

	/**
	 * Вызывается перед отправкой письма об отмене заказа, может быть использовано для модификации данных, изменения идентификатора типа почтового события, по
	 * которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон <br>
	 * CancelOrder    11.0.0 <br>
	 */
	public static function OnOrderCancelSendEmail($orderId, &$eventName, &$fields)
	{
	}

	/**
	 * Вызывается в момент формирования письма клиенту о смене статуса заказа. Может быть использовано для переопределения текста письма или его дополнения
	 * (для этого обработчик события должен возвращать необходимый текст). <br> Параметры <br> ID    Идентификатор заказа <br> val    Идентификатор статуса
	 * заказа    StatusOrder    4.0.6 <br>
	 */
	public static function OnSaleStatusEMail($orderId, $statusId)
	{
	}

	/**
	 * Вызывается перед отправкой письма о cмене статуса заказа, может быть использовано для модификации данных, изменения идентификатора типа почтового
	 * события, по которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон <br>
	 * val    Идентификатор статуса заказа    StatusOrder    11.0.0 <br>
	 */
	public static function OnOrderStatusSendEmail($orderId, &$eventName, &$fields, $statusId)
	{
	}

	/**
	 * Вызывается перед отправкой письма о напоминании оплаты заказа, может быть использовано для модификации данных, изменения идентификатора типа почтового
	 * события, по которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон <br>
	 * CSaleOrder::RemindPayment    11.0.0 <br>
	 */
	public static function OnOrderRemindSendEmail($orderId, &$eventName, &$arFields)
	{
	}

	/**
	 * Вызывается перед отправкой письма о добавлении заказа на продление подписки, может быть использовано для модификации данных, изменения идентификатора
	 * типа почтового события, по которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон <br>
	 * CSaleOrder::RemindPayment    11.0.0 <br>
	 */
	public static function OnOrderRecurringSendEmail($orderId, &$eventName, &$arFields)
	{
	}

	/**
	 * Вызывается перед отправкой письма об отмене заказа на продление подписки, может быть использовано для модификации данных, изменения идентификатора типа
	 * почтового события, по которому будет осуществлена отправка, и отмены отправки письма. <br> Параметры <br> ID    Идентификатор заказа <br>
	 * &eventName    Тип почтового события по которому будет осуществлена отправка <br>
	 * &arFields    Массив данных о заказе, которые будут подставлены в почтовый шаблон <br>
	 * CSaleRecurring::CancelRecurring    11.0.0 <br>
	 */
	public static function OnOrderRecurringCancelSendEmail($orderId, &$eventName, &$arFields)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax после формирования списка доступных типов плательщика, может быть использовано для модификации данных.
	 * <br> Параметры <br>
	 * &arResult    Массив arResult компонента <br>
	 * &arUserResult    Массив arUserResult компонента, содержащий текущие выбранные пользовательские данные. <br>
	 * arParams    Массив параметров компонента        11.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepPersonType(&$arResult, &$arUserResult, &$arParams, $isD7)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax после формирования списка доступных свойств заказа, может быть использовано для модификации данных. <br>
	 * Параметры <br>
	 * &arResult    Массив arResult компонента <br>
	 * &arUserResult    Массив arUserResult компонента, содержащий текущие выбранные пользовательские данные <br>
	 * arParams    Массив параметров компонента        11.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepOrderProps(&$arResult, &$arUserResult, &$arParams, $isD7)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax после формирования списка доступных служб доставки, может быть использовано для модификации данных. <br>
	 * Параметры <br>
	 * &arResult    Массив arResult компонента <br>
	 * &arUserResult    Массив arUserResult компонента, содержащий текущие выбранные пользовательские данные <br>
	 * arParams    Массив параметров компонента        11.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepDelivery(&$arResult, &$arUserResult, &$arParams, $isD7)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax после формирования списка доступных платежных систем, может быть использовано для модификации данных. <br>
	 * Параметры <br>
	 * &arResult    Массив arResult компонента <br>
	 * &arUserResult    Массив arUserResult компонента, содержащий текущие выбранные пользовательские данные. <br>
	 * arParams    Массив параметров компонента        11.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepPaySystem(&$arResult, &$arUserResult, &$arParams, $isD7)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax после формирования всех данных компонента на этапе заполнения формы заказа, может быть использовано для
	 * модификации данных. <br> Параметры <br>
	 * &arResult    Массив arResult компонента <br>
	 * &arUserResult    Массив arUserResult компонента, содержащий текущие выбранные пользовательские данные <br>
	 * arParams    Массив параметров компонента        11.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepProcess(&$arResult, &$arUserResult, &$arParams, $isD7)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax после создания заказа и всех его параметров, после отправки письма, но до редиректа на страницу с
	 * информацией о созданном заказе и оплате заказа. <br> Параметры <br> ID    Идентификатор заказа <br> arOrder    Массив полей заказа
	 * CSaleOrder::DoSaveOrder    11.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepComplete($orderId, $orderFields, $arParams)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax после создания заказа и всех его параметров, после отправки письма, перед выводом страницы об успешно
	 * созданном заказе и оплате заказа. <br> Параметры <br> ID    Идентификатор заказа <br> arOrder    Массив полей заказа <br> arParams    Массив параметров
	 * компонента        11.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepFinal($orderId, &$arOrder, &$arParams)
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.full после создания заказа и всех его параметров. <br>
	 * Параметры <br>
	 * ID    Идентификатор заказа <br>
	 * arOrder    Массив полей заказа <br>
	 * arParams    Массив параметров компонента        8.0.0 <br>
	 * Точка отправки в локальном модуле не найдена.
	 */
	public static function OnSaleComponentOrderComplete()
	{
	}

	/**
	 * Вызывается в компоненте bitrix:sale.order.ajax перед подсчётом скидки при оформлении заказа. Можно использовать в том числе для присвоения/отъёма у
	 * пользователя купонов соответствующих скидок для расчёта индивидуальной скидки. <br> Параметры <br> arResult    Массив параметров заказа <br>
	 * arUserResult    Массив параметров пользователя <br> arParams    Массив параметров компонента        12.0.0 <br>
	 */
	public static function OnSaleComponentOrderOneStepDiscountBefore(&$arResult, &$arUserResult, &$arParams, $isD7)
	{
	}

	/**
	 * Вызывается при формировании фильтра для списка заказов в административной части. Позволяет модифицировать значения фильтра. Для этого обработчик события
	 * должен вернуть модифицированный массив фильтра. <br> Параметры <br> arFilter    Сформированный фильтр        5.1.0 <br>
	 * Точка отправки в локальном модуле не найдена.
	 */
	public static function OnOrderListFilter()
	{
	}

	/**
	 * Вызывается при формировании фильтра для выбора товаров для заказа. Позволяет модифицировать значения фильтра. Для этого обработчик события должен
	 * вернуть модифицированный массив фильтра. <br> Параметры <br> arFilter    Сформированный фильтр        5.1.0 <br>
	 * Точка отправки в локальном модуле не найдена.
	 */
	public static function OnProductSearchFormIBlock()
	{
	}

	/**
	 * Вызывается для каждого товара в форме поиска товара. Возвращаемое значение - массив (в формате JScript) новых параметров товара. Может использоваться,
	 * если товары в заказе должны иметь не те параметры, которые они имеют в каталоге. <br> Параметры <br> ID    Код товара <br> arParams    Текущее значение,
	 * передающееся в качестве параметров товара (массив в формате JScript)        5.1.0 <br>
	 * Точка отправки в локальном модуле не найдена.
	 */
	public static function OnProductSearchForm()
	{
	}

	/**
	 * Вызывается в методе CSaleAffiliate::CalculateAffiliate, если модуль товара не catalog. Позволяет задать секции для товара, расположенного не в модуле
	 * каталог, используемые для планов аффилиатов. <br> Параметры <br> MODULE    Идентификатор модуля товара корзины <br> PRODUCT_ID    Идентификатор товара
	 *  CSaleAffiliate::CalculateAffiliate    5.1.0
	 */
	public static function OnAffiliateGetSections($module, $productId)
	{
	}

	/**
	 * Вызывается при удалении пользователя Интернет-магазина. <br>
	 * Параметры <br>
	 * ID    Идентификатор пользователя Интернет-магазина    CSaleUser::Delete    3.2.3 <br>
	 * onSaleDeliveryHandlersBuildList    Системное, не описывается.    CSaleDeliveryHandler::__getRegisteredHandlers    6.5.0 <br>
	 */
	public static function OnSaleUserDelete($ID)
	{
	}

	/**
	 * Перед обновлением группы местоположений. Возврат false отменяет запись.
	 *
	 * Источник: general/location_group.php.
	 */
	public static function OnBeforeLocationGroupUpdate($ID, &$arFields)
	{
	}

	/**
	 * После сохранения заказа через слой совместимости. Передаются ID, поля заказа, дополнительные поля и признак создания.
	 *
	 * Источник: general/order.php.
	 */
	public static function OnOrderSave($orderId, $arFields, $arOrder, $isNew)
	{
	}

	/**
	 * После обновления строк корзины при привязке к заказу.
	 *
	 * Источник: general/basket.php.
	 */
	public static function OnDoBasketOrder($orderId)
	{
	}

	/**
	 * При привязке корзины к заказу.
	 *
	 * Источник: general/basket.php.
	 */
	public static function OnBasketOrder($orderID, $fuserID, $strLang, $arDiscounts)
	{
	}

	/**
	 * Перед списанием товара из корзины. Поля операции передаются по ссылке.
	 *
	 * Источник: general/basket.php.
	 */
	public static function OnBeforeBasketDeductProduct($eventParams, $arBasket, &$arFields)
	{
	}

	/**
	 * Перед добавлением свойства заказа.
	 *
	 * Источник: general/order_props.php.
	 */
	public static function OnBeforeOrderPropsAdd(&$arFields)
	{
	}

	/**
	 * После добавления свойства заказа.
	 *
	 * Источник: general/order_props.php.
	 */
	public static function OnOrderPropsAdd($ID, $arFields)
	{
	}

	/**
	 * Перед изменением свойства заказа.
	 *
	 * Источник: general/order_props.php.
	 */
	public static function OnBeforeOrderPropsUpdate($ID, &$arFields)
	{
	}

	/**
	 * После изменения свойства заказа.
	 *
	 * Источник: general/order_props.php.
	 */
	public static function OnOrderPropsUpdate($ID, $arFields)
	{
	}

	/**
	 * Перед удалением свойства заказа.
	 *
	 * Источник: general/order_props.php.
	 */
	public static function OnBeforeOrderPropsDelete($ID)
	{
	}

	/**
	 * При удалении свойства заказа.
	 *
	 * Источник: general/order_props.php.
	 */
	public static function OnOrderPropsDelete($ID)
	{
	}

	/**
	 * Перед добавлением просмотренного товара.
	 *
	 * Источник: mysql/product.php.
	 */
	public static function OnBeforeViewedAdd(&$arFields)
	{
	}

	/**
	 * После добавления просмотренного товара.
	 *
	 * Источник: mysql/product.php.
	 */
	public static function OnViewedAdd($arFields)
	{
	}

	/**
	 * Перед обновлением просмотренного товара.
	 *
	 * Источник: general/product.php.
	 */
	public static function OnBeforeViewedUpdate($ID, &$arFields)
	{
	}

	/**
	 * После обновления просмотренного товара.
	 *
	 * Источник: general/product.php.
	 */
	public static function OnViewedUpdate($ID, $arFields)
	{
	}

	/**
	 * Перед удалением записей о просмотренных товарах.
	 *
	 * Источник: mysql/product.php.
	 */
	public static function OnBeforeViewedDelete($FUSER_ID)
	{
	}

	/**
	 * После удаления записей о просмотренных товарах.
	 *
	 * Источник: mysql/product.php.
	 */
	public static function OnViewedDelete($FUSER_ID)
	{
	}

	/**
	 * Перед созданием внутреннего счёта пользователя.
	 *
	 * Источник: mysql/user.php.
	 */
	public static function OnBeforeUserAccountAdd(&$arFields)
	{
	}

	/**
	 * После создания внутреннего счёта пользователя.
	 *
	 * Источник: mysql/user.php.
	 */
	public static function OnAfterUserAccountAdd($ID, $arFields)
	{
	}

	/**
	 * Перед изменением внутреннего счёта пользователя.
	 *
	 * Источник: mysql/user.php.
	 */
	public static function OnBeforeUserAccountUpdate($ID, &$arFields)
	{
	}

	/**
	 * После изменения внутреннего счёта пользователя.
	 *
	 * Источник: mysql/user.php.
	 */
	public static function OnAfterUserAccountUpdate($ID, $arFields)
	{
	}

	/**
	 * Перед удалением внутреннего счёта пользователя.
	 *
	 * Источник: general/user.php.
	 */
	public static function OnBeforeUserAccountDelete($ID)
	{
	}

	/**
	 * После удаления внутреннего счёта пользователя.
	 *
	 * Источник: general/user.php.
	 */
	public static function OnAfterUserAccountDelete($ID)
	{
	}

	/**
	 * Перед записью заказа в историю.
	 *
	 * Источник: mysql/order.php.
	 */
	public static function OnBeforeOrderAddHistory(&$newFields)
	{
	}

	/**
	 * После записи заказа в историю.
	 *
	 * Источник: mysql/order.php.
	 */
	public static function OnAfterOrderAddHistory($newFields)
	{
	}

	/**
	 * При определении номера заказа. Передаются ID заказа и тип нумерации.
	 *
	 * Источник: lib/internals/accountnumber.php.
	 */
	public static function OnBeforeOrderAccountNumberSet($orderId, $type)
	{
	}

	/**
	 * При сборе описаний обработчиков доставки классического API.
	 *
	 * Источник: lib/delivery/services/automatic.php.
	 */
	public static function onSaleDeliveryHandlersBuildList()
	{
	}

	/**
	 * После создания и подготовки объекта заказа компонентом оформления.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentOrderCreated($order, &$arUserResult, $request, &$arParams, &$arResult, &$deliveryServices, &$paySystemServices)
	{
	}

	/**
	 * После расчёта доступных доставок компонентом оформления.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentOrderDeliveriesCalculated($order, &$arUserResult, $request, &$arParams, &$arResult, &$deliveryServices, &$paySystemServices)
	{
	}

	/**
	 * При подготовке свойств заказа компонентом оформления.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentOrderProperties(&$arUserResult, $request, &$arParams, &$arResult)
	{
	}

	/**
	 * Перед выводом AJAX-ответа компонента оформления.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentOrderShowAjaxAnswer(&$result)
	{
	}

	/**
	 * При формировании данных компонента оформления для JavaScript.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentOrderJsData(&$arResult, &$arParams)
	{
	}

	/**
	 * После подготовки результата компонента оформления.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentOrderResultPrepared($order, &$arUserResult, $request, &$arParams, &$arResult)
	{
	}

	/**
	 * После подготовки пользовательских данных компонента оформления.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentOrderUserResult(&$arUserResult, $request, &$arParams)
	{
	}

	/**
	 * При подготовке JSON-данных компонента sale.order.checkout.
	 *
	 * Источник: install/components/bitrix/sale.order.checkout/class.php.
	 */
	public static function onComponentSaleOrderCheckoutPrepareJsonData(&$jsonData)
	{
	}

	/**
	 * Перед сохранением заказа. EventResult::ERROR прерывает сохранение. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleOrderBeforeSaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения заказа. IS_NEW и IS_CHANGED описывают состояние, VALUES содержит исходные поля. Параметры ENTITY, IS_NEW, IS_CHANGED, VALUES.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleOrderSaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После записи полей заказа в базу. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleOrderEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением флага отмены заказа. Параметры ENTITY.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleBeforeOrderCanceled(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед сменой статуса заказа. Параметры ENTITY, VALUE, OLD_VALUE.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleBeforeStatusOrderChange(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением заказа. Параметры ENTITY.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleBeforeOrderDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления заказа. Параметры ENTITY, VALUE.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleOrderDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед итоговым расчётом заказа. Параметры ENTITY, HAS_MEANINGFUL_FIELD, BASKET.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnBeforeSaleOrderFinalAction(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После итогового расчёта заказа. Параметры ENTITY.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnAfterSaleOrderFinalAction(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед сохранением корзины. Параметры ENTITY.
	 *
	 * Источник: lib/basketbase.php.
	 */
	public static function OnSaleBasketBeforeSaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения корзины. Параметры ENTITY.
	 *
	 * Источник: lib/basketbase.php.
	 */
	public static function OnSaleBasketSaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед сохранением позиции корзины. Параметры ENTITY, IS_NEW, VALUES.
	 *
	 * Источник: lib/basketitembase.php.
	 */
	public static function OnSaleBasketItemBeforeSaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения позиции корзины. Параметры ENTITY, IS_NEW, VALUES.
	 *
	 * Источник: lib/basketitembase.php.
	 */
	public static function OnSaleBasketItemSaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При обновлении данных позиции корзины от поставщика. Параметры ENTITY, VALUES, PREPARED_VALUES.
	 *
	 * Источник: lib/basket/baserefreshstrategy.php.
	 */
	public static function OnSaleBasketItemRefreshData(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При обработке разрешения доставки в ходе сохранения заказа. Параметры ENTITY.
	 *
	 * Источник: lib/order.php.
	 */
	public static function OnSaleShipmentDelivery(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением резерва отгрузки. Параметры ENTITY, VALUE.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnSaleBeforeShipmentReserve(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением статуса отгрузки. Параметры ENTITY, VALUE, OLD_VALUE.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnSaleBeforeStatusShipmentChange(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед назначением ответственного за заказ компонентом оформления. Параметры ENTITY, VALUE.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentBeforeOrderSetResponsibleUserId(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед назначением ответственного за оплату компонентом оформления. Параметры ENTITY, VALUE.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentBeforePaymentSetResponsibleUserId(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед назначением ответственного за отгрузку компонентом оформления. Параметры ENTITY, VALUE.
	 *
	 * Источник: install/components/bitrix/sale.order.ajax/class.php.
	 */
	public static function OnSaleComponentBeforeShipmentSetResponsibleUserId(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед отметкой об оплате при обработке ответа платёжной системы. Параметры payment, status, pay_system_id.
	 *
	 * Источник: lib/paysystem/service.php.
	 */
	public static function OnSalePsServiceProcessRequestBeforePaid(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При получении описания обработчика платёжной системы.
	 *
	 * Источник: lib/paysystem/manager.php.
	 */
	public static function OnSaleGetHandlerDescription(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При обновлении платёжной системы.
	 *
	 * Источник: lib/paysystem/manager.php.
	 */
	public static function OnSalePaySystemUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед инициализацией оплаты. Параметры payment, service.
	 *
	 * Источник: lib/paysystem/service.php.
	 */
	public static function onSalePsBeforeInitiatePay(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После успешной инициализации оплаты. Параметры payment.
	 *
	 * Источник: lib/paysystem/service.php.
	 */
	public static function onSalePsInitiatePaySuccess(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При ошибке инициализации оплаты. Параметры payment, errors.
	 *
	 * Источник: lib/paysystem/service.php.
	 */
	public static function onSalePsInitiatePayError(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После обработки запроса платёжной системы. Параметры payment, serviceResult, request.
	 *
	 * Источник: lib/paysystem/service.php.
	 */
	public static function OnSaleAfterPsServiceProcessRequest(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе пользовательских обработчиков касс.
	 *
	 * Источник: lib/cashbox/cashbox.php.
	 */
	public static function OnGetCustomCashboxHandlers(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе пользовательских обработчиков ОФД.
	 *
	 * Источник: lib/cashbox/ofd.php.
	 */
	public static function OnGetCustomOfdHandlers(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе классов пользовательских чеков.
	 *
	 * Источник: lib/cashbox/checkmanager.php.
	 */
	public static function OnGetCustomCheckList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При передаче чека для печати. Параметры PAYMENT, SHIPMENT, CHECK.
	 *
	 * Источник: lib/cashbox/checkmanager.php.
	 */
	public static function OnPrintableCheckSend(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сопоставлении документов для формирования чека. Параметры ENTITIES.
	 *
	 * Источник: lib/cashbox/checkmanager.php.
	 */
	public static function OnCheckCollateDocuments(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При ошибке проверки данных чека.
	 *
	 * Источник: lib/cashbox/checkmanager.php.
	 */
	public static function OnCheckValidationError(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При ошибке печати чека.
	 *
	 * Источник: lib/cashbox/checkmanager.php.
	 */
	public static function OnCheckPrintError(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При проверке перед добавлением чека.
	 *
	 * Источник: lib/cashbox/checkmanager.php.
	 */
	public static function OnBeforeCheckAddVerify(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед добавлением кассы.
	 *
	 * Источник: lib/cashbox/manager.php.
	 */
	public static function onBeforeCashboxAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе поставщиков данных для скидок.
	 *
	 * Источник: lib/orderdiscountbase.php.
	 */
	public static function onBuildDiscountProviders(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе поставщиков купонов.
	 *
	 * Источник: lib/discountcouponsmanagerbase.php.
	 */
	public static function onBuildCouponProviders(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При расширении данных заказа для расчёта скидок. Параметры ORDER, ENTITY.
	 *
	 * Источник: lib/discountbase.php.
	 */
	public static function onExtendOrderData(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления купона в менеджер.
	 *
	 * Источник: lib/discountcouponsmanagerbase.php.
	 */
	public static function onManagerCouponAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При удалении купона из менеджера.
	 *
	 * Источник: lib/discountcouponsmanagerbase.php.
	 */
	public static function onManagerCouponDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При применении купонов к товару. Параметры PRODUCT, COUPONS.
	 *
	 * Источник: lib/discountcouponsmanagerbase.php.
	 */
	public static function onManagerCouponApplyByProduct(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При применении купонов.
	 *
	 * Источник: lib/discountcouponsmanagerbase.php.
	 */
	public static function onManagerCouponApply(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сохранении применённых купонов.
	 *
	 * Источник: lib/discountcouponsmanagerbase.php.
	 */
	public static function onManagerSaveApplied(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления купонов скидки.
	 *
	 * Источник: lib/internals/discountcoupon.php.
	 */
	public static function onAfterDeleteDiscountCoupons(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При генерации купона. CHECK управляет проверкой сгенерированного кода. Параметры CHECK.
	 *
	 * Источник: lib/internals/discountcoupon.php.
	 */
	public static function onGenerateCoupon(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе предустановок скидок.
	 *
	 * Источник: lib/discount/preset/manager.php.
	 */
	public static function OnSaleDiscountPresetBuildList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе классов обработчиков служб доставки.
	 *
	 * Источник: lib/delivery/services/manager.php.
	 */
	public static function onSaleDeliveryHandlersClassNamesBuildList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе классов дополнительных услуг доставки.
	 *
	 * Источник: lib/delivery/extra_services/manager.php.
	 */
	public static function onSaleDeliveryExtraServicesClassNamesBuildList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе классов обработчиков отслеживания доставки.
	 *
	 * Источник: lib/delivery/tracking/manager.php.
	 */
	public static function onSaleDeliveryTrackingClassNamesBuildList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При обновлении статусов отслеживания отгрузок.
	 *
	 * Источник: lib/delivery/tracking/manager.php.
	 */
	public static function onSaleShipmentsTrackingStatusesChanged(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При обработке результата расчёта службы доставки. Параметры RESULT, SHIPMENT и DELIVERY_ID.
	 *
	 * Источник: lib/delivery/services/base.php.
	 */
	public static function onSaleDeliveryServiceCalculate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При запросе контактных данных получателя отгрузки. Параметры SHIPMENT.
	 *
	 * Источник: lib/delivery/services/recipientdataprovider.php.
	 */
	public static function OnNeedDeliveryRecipientContact(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После создания заявки на доставку. Параметры DELIVERY_ID, SHIPMENT_IDS, ADDITIONAL, RESULT.
	 *
	 * Источник: lib/delivery/requests/manager.php.
	 */
	public static function OnDeliveryRequestCreated(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления заявки на доставку. Параметры REQUEST_ID, SHIPMENT_IDS, RESULT.
	 *
	 * Источник: lib/delivery/requests/manager.php.
	 */
	public static function OnDeliveryRequestDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После обновления заявки на доставку. Параметры REQUEST_ID, FIELDS, RESULT.
	 *
	 * Источник: lib/delivery/requests/manager.php.
	 */
	public static function OnDeliveryRequestUpdated(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После выполнения действия над заявкой на доставку. Параметры REQUEST_ID, ACTION_TYPE, ADDITIONAL, RESULT, DELIVERY_REQUEST_HANDLER.
	 *
	 * Источник: lib/delivery/requests/manager.php.
	 */
	public static function OnDeliveryRequestActionExecuted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При получении сообщения по заявке на доставку. Параметры ADDRESSEE, REQUEST_ID, SHIPMENT_ID, MESSAGE.
	 *
	 * Источник: lib/delivery/requests/manager.php.
	 */
	public static function OnDeliveryRequestMessageReceived(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При формировании реестра классов сущностей магазина.
	 *
	 * Источник: lib/registry.php.
	 */
	public static function OnInitRegistryList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При формировании списка шаблонов нумерации заказов.
	 *
	 * Источник: options.php.
	 */
	public static function OnBuildAccountNumberTemplateList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При настройке импортера обмена с 1С.
	 *
	 * Источник: lib/exchange/importonecbase.php.
	 */
	public static function OnExchangeConfigureImporter(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед восстановлением заказа из архива. Параметры ENTITY.
	 *
	 * Источник: lib/archive/recovery/restorer.php.
	 */
	public static function OnSaleArchiveOrderBeforeRestored(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При получении списка налогов заказа. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/tax.php.
	 */
	public static function OnSaleTaxGetList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением элемента коллекции. Параметры COLLECTION, ENTITY.
	 *
	 * Источник: lib/internals/entitycollection.php.
	 */
	public static function OnBeforeCollectionDeleteItem(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При добавлении элемента в коллекцию. Параметры COLLECTION, ENTITY.
	 *
	 * Источник: lib/internals/entitycollection.php.
	 */
	public static function OnCollectionAddItem(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед очисткой коллекции. Параметры COLLECTION.
	 *
	 * Источник: lib/internals/entitycollection.php.
	 */
	public static function OnBeforeCollectionClear(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При регистрации типов полей.
	 *
	 * Источник: lib/internals/input.php.
	 */
	public static function registerInputTypes(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При выводе блока информации о заказе в административной части. Параметры ORDER, ORDER_BASKET.
	 *
	 * Источник: lib/helpers/admin/blocks/orderinfo.php.
	 */
	public static function onSaleAdminOrderInfoBlockShow(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением позиции корзины из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/basketbase.php.
	 */
	public static function OnBeforeSaleBasketItemDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления позиции корзины из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/basketbase.php.
	 */
	public static function OnSaleBasketItemDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением позиции корзины из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/basketitembase.php.
	 */
	public static function OnBeforeSaleBasketItemEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления позиции корзины из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/basketitembase.php.
	 */
	public static function OnSaleBasketItemEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения позиции корзины. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/basketitembase.php.
	 */
	public static function OnSaleBasketItemEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением оплаты из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/payment.php.
	 */
	public static function OnBeforeSalePaymentEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления оплаты из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/payment.php.
	 */
	public static function OnSalePaymentEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед сохранением оплаты. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/payment.php.
	 */
	public static function OnBeforeSalePaymentEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения оплаты. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/payment.php.
	 */
	public static function OnSalePaymentEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением оплаты из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/paymentcollection.php.
	 */
	public static function OnBeforeSalePaymentDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления оплаты из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/paymentcollection.php.
	 */
	public static function OnSalePaymentDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед сохранением отгрузки. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnBeforeSaleShipmentEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения отгрузки. Параметры ENTITY, VALUES, IS_NEW.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnSaleShipmentEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением отгрузки из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/shipmentcollection.php.
	 */
	public static function OnBeforeSaleShipmentDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления отгрузки из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/shipmentcollection.php.
	 */
	public static function OnSaleShipmentDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением позиции отгрузки из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitem.php.
	 */
	public static function OnBeforeSaleShipmentItemEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления позиции отгрузки из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitem.php.
	 */
	public static function OnSaleShipmentItemEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед сохранением позиции отгрузки. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitem.php.
	 */
	public static function OnBeforeSaleShipmentItemEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения позиции отгрузки. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitem.php.
	 */
	public static function OnSaleShipmentItemEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением позиции отгрузки из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/shipmentitemcollection.php.
	 */
	public static function OnBeforeSaleShipmentItemDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления позиции отгрузки из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/shipmentitemcollection.php.
	 */
	public static function OnSaleShipmentItemDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением складской позиции отгрузки из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitemstore.php.
	 */
	public static function OnBeforeSaleShipmentItemStoreEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления складской позиции отгрузки из базы. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitemstore.php.
	 */
	public static function OnSaleShipmentItemStoreEntityDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед сохранением складской позиции отгрузки. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitemstore.php.
	 */
	public static function OnBeforeSaleShipmentItemStoreEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения складской позиции отгрузки. Параметры ENTITY, VALUES.
	 *
	 * Источник: lib/shipmentitemstore.php.
	 */
	public static function OnSaleShipmentItemStoreEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением складской позиции отгрузки из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/shipmentitemstorecollection.php.
	 */
	public static function OnBeforeSaleShipmentItemStoreDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления складской позиции отгрузки из коллекции. Параметры VALUES.
	 *
	 * Источник: lib/shipmentitemstorecollection.php.
	 */
	public static function OnSaleShipmentItemStoreDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения изменения признака оплаты заказа. Параметр ENTITY.
	 *
	 * Источник: lib/order.php.
	 */
	public static function OnSaleOrderPaid(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения изменения признака отмены заказа. Параметр ENTITY.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleOrderCanceled(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения нового статуса заказа. Параметры ENTITY, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/orderbase.php.
	 */
	public static function OnSaleStatusOrderChange(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения нового трек-номера отгрузки. Параметры ENTITY и VALUES.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnShipmentTrackingNumberChange(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения изменения разрешения доставки. Параметры ENTITY и VALUES.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnShipmentAllowDelivery(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения изменения признака списания отгрузки. Параметры ENTITY и VALUES.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnShipmentDeducted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сохранения изменения резерва отгрузки. Параметры ENTITY, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/shipment.php.
	 */
	public static function OnSaleShipmentReserved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После записи значения свойства заказа. Параметры ENTITY и VALUES.
	 *
	 * Источник: lib/entitypropertyvalue.php, lib/propertyvaluebase.php.
	 */
	public static function OnSalePropertyValueEntitySaved(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При удалении значения свойства. Параметр VALUES включает ENTITY_REGISTRY_TYPE.
	 *
	 * Источник: lib/entitypropertyvaluecollection.php, lib/propertyvaluecollectionbase.php.
	 */
	public static function OnSalePropertyValueDeleted(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед архивацией заказа. Параметр ENTITY.
	 *
	 * Источник: lib/archive/process/orderarchiveitem.php, lib/eventactions.php.
	 */
	public static function OnSaleOrderBeforeArchived(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При подготовке данных чека. Позиционные параметры содержат данные чека и его тип.
	 *
	 * Источник: lib/cashbox/check.php, lib/cashbox/abstractcheck.php.
	 */
	public static function OnSaleCheckPrepareData(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе классов ограничений касс.
	 *
	 * Источник: lib/services/base/restrictionmanager.php, lib/cashbox/restrictions/manager.php.
	 */
	public static function onSaleCashboxRestrictionsClassNamesBuildList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением поля заказа. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleOrderSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении поля заказа. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnSaleOrderSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения поля заказа. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnAfterSaleOrderSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед групповым изменением полей заказа. Параметры ENTITY, VALUES и OLD_VALUES.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleOrderSetFields(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением поля позиции корзины. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleBasketItemSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении поля позиции корзины. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnSaleBasketItemSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения поля позиции корзины. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnAfterSaleBasketItemSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед групповым изменением полей позиции корзины. Параметры ENTITY, VALUES и OLD_VALUES.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleBasketItemSetFields(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением поля отгрузки. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleShipmentSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении поля отгрузки. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnSaleShipmentSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения поля отгрузки. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnAfterSaleShipmentSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед групповым изменением полей отгрузки. Параметры ENTITY, VALUES и OLD_VALUES.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleShipmentSetFields(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением поля позиции отгрузки. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleShipmentItemSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении поля позиции отгрузки. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnSaleShipmentItemSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения поля позиции отгрузки. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnAfterSaleShipmentItemSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед групповым изменением полей позиции отгрузки. Параметры ENTITY, VALUES и OLD_VALUES.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSaleShipmentItemSetFields(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением поля оплаты. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSalePaymentSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении поля оплаты. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnSalePaymentSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения поля оплаты. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnAfterSalePaymentSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед групповым изменением полей оплаты. Параметры ENTITY, VALUES и OLD_VALUES.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSalePaymentSetFields(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением поля значения свойства. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSalePropertyValueSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении поля значения свойства. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnSalePropertyValueSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения поля значения свойства. Параметры ENTITY, NAME, VALUE и OLD_VALUE.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnAfterSalePropertyValueSetField(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед групповым изменением полей значения свойства. Параметры ENTITY, VALUES и OLD_VALUES.
	 *
	 * Источник: lib/internals/entity.php.
	 */
	public static function OnBeforeSalePropertyValueSetFields(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед списанием по заказу классическим API. Возврат false отменяет операцию.
	 *
	 * Источник: general/order.php.
	 */
	public static function OnSaleBeforeDeductOrder($ID, $val, $description, $bAutoDeduction, $arStoreBarcodeOrderFormData, $recurringID)
	{
	}

	/**
	 * После изменения признака списания в классическом API.
	 *
	 * Источник: general/order.php.
	 */
	public static function OnSaleDeductOrder($ID, $val)
	{
	}

	/**
	 * Перед изменением резерва заказа в классическом API. Возврат false отменяет операцию.
	 *
	 * Источник: general/order.php.
	 */
	public static function OnSaleBeforeReserveOrder($ID, $val)
	{
	}

	/**
	 * После изменения резерва заказа в классическом API.
	 *
	 * Источник: general/order.php.
	 */
	public static function OnSaleReserveOrder($ID, $val)
	{
	}
}
