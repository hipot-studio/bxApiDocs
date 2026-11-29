<?php

/**
 * Класс-контейнер событий модуля <b>catalog</b>.
 * События цены и товара классического API передаются через слой совместимости
 * lib/compatible/eventcompatibility.php при включённой поддержке устаревших событий.
 * Для D7 показана сигнатура обработчика EventManager::addEventHandler().
 * Методы регистрации с суффиксом Compatible передают значения параметров отдельно.
 * События моделей используют полное имя, например Bitrix\Catalog\Model\Product::OnBeforeUpdate.
 * События карточки складского документа регистрируются под именами
 * DocumentCard:onCollectRightColumnContent и DocumentCard:onConductFailureAfterSave.
 * Источник: install/components/bitrix/catalog.store.document.detail/class.php.
 *
 * @link https://dev.1c-bitrix.ru/api_help/catalog/events/index.php
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/catalog/events/index.php
 */
class _CEventsCatalog
{
    /**
     * <p>OnBeforeDiscountAdd - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount_add.php">CCatalogDiscount::Add</a> перед добавлением новой скидки. Позволяет изменить данные до вызова <b>CCatalogDiscount::CheckFields</b> или вообще отменить запись.</p>.
     *
     * @param array &$arFields Ассоциативный массив параметров. Перечень допустимых ключей
     *                         массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount_add.php">CCatalogDiscount::Add</a>.
     *
     * @return bool <p>Возвращает <i>false</i> при отказе, возвращает <i>true</i> при успешном
     *              разрешении на добавление.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li> <a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount_add.php">CCatalogDiscount::Add</a>
     * </li>  </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforediscountadd.php
     *
     * @author Bitrix
     */
    public static function OnBeforeDiscountAdd(&$arFields) {}

    /**
     * <p>OnBeforeDiscountUpdate - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.update.php">CCatalogDiscount::Update</a> перед обновлением существующей скидки. Позволяет изменить данные до вызова <b>CCatalogDiscount::CheckFields</b> или отменить обновление.</p>.
     *
     * @param mixed $intID     код скидки
     * @param array &$arFields Ассоциативный массив параметров. Перечень допустимых ключей
     *                         массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.update.php">CCatalogDiscount::Update</a>.
     *
     * @return bool <p>Может вернуть <i>false</i>, если нужно воспрепятствовать обновлению.
     *              В противном случае нужно вернуть значение <i>true</i>.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li> <a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.update.php">CCatalogDiscount::Update</a>
     * </li>  </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforediscountupdate.php
     *
     * @author Bitrix
     */
    public static function OnBeforeDiscountUpdate($intID, &$arFields) {}

    /**
     * <p>OnBeforeCouponAdd - событие, вызываемое перед добавлением нового купона в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/add.php">CCatalogDiscountCoupon::Add</a>. Позволяет изменить данные до вызова <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/checkfields.php">CCatalogDiscountCoupon::CheckFields</a> или отменить запись.</p>.
     *
     * @param array &$arFields        Ассоциативный массив параметров купона. Перечень допустимых
     *                                ключей массива смотрите в <a
     *                                href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/add.php">CCatalogDiscountCoupon::Add</a>.
     * @param bool  &$bAffectDataFile Параметр метода <a
     *                                href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/add.php">CCatalogDiscountCoupon::Add</a>,
     *                                указывающий на необходимость перегенерировать файл скидок и
     *                                купонов (эти действия осуществляет метод <b>CCatalogDiscount::GenerateDataFile</b>).
     *                                Параметр может принимать значения true/false. 	<br><br> 	Параметр является
     *                                устаревшим с версии 12.0 и передается только для совместимости.
     *
     * @return bool <p>Возвращает <i>false</i> при отказе, возвращает <i>true</i> при успешном
     *              разрешении на добавление.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/add.php">CCatalogDiscountCoupon::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecouponadd.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCouponAdd(&$arFields, &$bAffectDataFile) {}

    /**
     * <p>OnBeforeCouponDelete - событие, вызываемое перед удалением купона в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/delete.php">CCatalogDiscountCoupon::Delete</a>.</p>.
     *
     * @param mixed $intID            идентификатор удаляемого купона
     * @param bool  &$bAffectDataFile Параметр метода <a
     *                                href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/add.php">CCatalogDiscountCoupon::Add</a>,
     *                                указывающий на необходимость перегенерировать файл скидок и
     *                                купонов (эти действия осуществляет метод <b>CCatalogDiscount::GenerateDataFile</b>).
     *                                Параметр может принимать значения true/false. 	<br><br> 	Параметр является
     *                                устаревшим с версии 12.0 и передается только для совместимости.
     *
     * @return bool <ul> <li> <i>true</i> - удаление разрешено;</li> <li> <i>false</i> - удаление
     *                   отменено.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/delete.php">CCatalogDiscountCoupon::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecoupondelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCouponDelete($intID, &$bAffectDataFile) {}

    /**
     * <p>OnBeforeCouponUpdate - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/update.php">CCatalogStore::Update</a> перед обновлением параметров купона. Позволяет изменить данные до вызова <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/checkfields.php">CCatalogDiscountCoupon::CheckFields</a> или отменить обновление.</p>.
     *
     * @param mixed $intID     идентификатор изменяемого купона
     * @param array &$arFields Ассоциативный массив параметров купона. Перечень допустимых
     *                         ключей массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/update.php">CCatalogDiscountCoupon::Update</a>.
     *
     * @return bool <p>Может вернуть <i>false</i>, если нужно воспрепятствовать обновлению.
     *              В противном случае нужно вернуть значение <i>true</i>.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/update.php">CCatalogDiscountCoupon::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecouponupdate.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCouponUpdate($intID, &$arFields) {}

    /**
     * <p>OnBeforeDiscountDelete - событие, вызываемое перед удалением скидки в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.delete.php">CCatalogDiscount::Delete</a>.</p>.
     *
     * @param mixed $intID идентификатор удаляемой скидки
     *
     * @return bool <ul> <li> <i>true</i> - удаление разрешено;</li> <li> <i>false</i> - удаление
     *                   отменено.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.delete.php">CCatalogDiscount::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforediscountdelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforeDiscountDelete($intID) {}

    /**
     * перед удалением документа.
     * <i>Вызывается в методе:</i><br>
     * CCatalogDocs::delete<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/index.php
     *
     * @author Bitrix
     */
    public static function OnBeforeDocumentDelete($id) {}

    /**
     * Перед удалением элемента передаётся его ID. Событие регистрируется
     * для модуля iblock. CCatalog::OnBeforeIBlockElementDelete обрабатывает
     * это событие и вызывает его для связанных предложений.
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/index.php
     *
     * @author Bitrix
     */
    public static function OnBeforeIBlockElementDelete($id) {}

    /**
     * <p>OnCouponAdd - событие, вызываемое в случае успешного добавления купона.</p>.
     *
     * @param mixed $intID    идентификатор добавленного купона
     * @param array $arFields Ассоциативный массив параметров купона. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/add.php">CCatalogDiscountCoupon::Add</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/add.php">CCatalogDiscountCoupon::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncouponadd.php
     *
     * @author Bitrix
     */
    public static function OnCouponAdd($intID, $arFields) {}

    /**
     * <p>OnCouponDelete - событие, вызываемое при удалении существующего купона в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/delete.php">CCatalogDiscountCoupon::Delete</a>. Может быть использовано для выполнения каких-либо действий при удалении купона.</p>.
     *
     * @param mixed $intID идентификатор купона
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/delete.php">CCatalogDiscountCoupon::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncoupondelete.php
     *
     * @author Bitrix
     */
    public static function OnCouponDelete($intID) {}

    /**
     * <p>OnCouponUpdate - событие, вызываемое в случае успешного изменения информации о купоне.</p>.
     *
     * @param mixed $intID    идентификатор изменяемого купона
     * @param array $arFields Ассоциативный массив параметров купона. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/update.php">CCatalogDiscountCoupon::Update</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscountcoupon/update.php">CCatalogDiscountCoupon::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncouponupdate.php
     *
     * @author Bitrix
     */
    public static function OnCouponUpdate($intID, $arFields) {}

    /**
     * <p>OnDiscountAdd - событие, вызываемое в случае успешного добавления скидки.</p>.
     *
     * @param mixed $intID    идентификатор добавленной скидки
     * @param array $arFields Ассоциативный массив параметров скидки. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount_add.php">CCatalogDiscount::Add</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount_add.php">CCatalogDiscount::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ondiscountadd.php
     *
     * @author Bitrix
     */
    public static function OnDiscountAdd($intID, $arFields) {}

    /**
     * <p>OnDiscountDelete - событие, вызываемое при удалении существующей скидки в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.delete.php">CCatalogDiscount::Delete</a>. Может быть использовано для выполнения каких-либо действий при удалении скидки.</p>.
     *
     * @param mixed $intID идентификатор скидки
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.delete.php">CCatalogDiscount::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ondiscountdelete.php
     *
     * @author Bitrix
     */
    public static function OnDiscountDelete($intID) {}

    /**
     * <p>OnDiscountUpdate - событие, вызываемое в случае успешного изменения параметров скидки.</p>.
     *
     * @param mixed $intID    идентификатор изменяемой скидки
     * @param array $arFields Ассоциативный массив параметров скидки. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.update.php">CCatalogDiscount::Update</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.update.php">CCatalogDiscount::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ondiscountupdate.php
     *
     * @author Bitrix
     */
    public static function OnDiscountUpdate($intID, $arFields) {}

    /**
     * после OnBeforeDocumentDelete в методе CCatalogStoreDocsBarcodeAll::OnBeforeDocumentDelete.
     * <i>Вызывается в методе:</i><br>
     * CCatalogStoreDocsBarcodeAll::OnBeforeDocumentDelete<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/index.php
     *
     * @author Bitrix
     */
    public static function OnDocumentBarcodeDelete($id) {}

    /**
     * после OnDocumentBarcodeDelete в методе CCatalogStoreDocsElementAll::OnDocumentBarcodeDelete.
     * <i>Вызывается в методе:</i><br>
     * CCatalogStoreDocsElementAll::OnDocumentBarcodeDelete<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/index.php
     *
     * @author Bitrix
     */
    public static function OnDocumentElementDelete($id) {}

    /**
     * <p>OnGenerateCoupon - событие, вызываемое в функции <b>CatalogGenerateCoupon()</b>. Позволяет заменить стандартный метод генерации кода купона.</p> <p></p> <div class="note"> <b>Примечание:</b> длина купона не может быть больше 32 символов.</div>.
     *
     * @return string <p>Сгенерированный код купона.</p><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongeneratecoupon.php
     *
     * @author Bitrix
     */
    public static function OnGenerateCoupon() {}

    /**
     * <p>OnGetDiscountResult - событие, вызываемое перед окончанием работы метода <b>CCatalogDiscount::GetDiscount</b>. Позволяет выполнить некоторые действия над полученными результатами работы этого метода.</p>.
     *
     * @param array &$arResult Массив выбранных скидок
     *
     * @return mixed <p>Нет.</p><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetdiscountresult.php
     *
     * @author Bitrix
     */
    public static function OnGetDiscountResult(&$arResult) {}

    /**
     * в начале метода CCatalogDiscSave::GetDiscount.
     * <i>Вызывается в методе:</i><br>
     * CCatalogDiscountSave::GetDiscount<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/index.php
     *
     * @author Bitrix
     */
    public static function OnGetDiscountSave(...$params) {}

    /**
     * <p>OnGetNearestQuantityPrice - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getnearestquantityprice.3c16046d.php">CCatalogProduct::GetNearestQuantityPrice</a>. Позволяет заменить стандартный метод поиска количества товара, доступного для покупки.</p>.
     *
     * @param int   $intProductID идентификатор товара
     * @param int   $quantity
     * @param array $arUserGroups количество товара, ближайшее продаваемое количество к которому
     *                            необходимо найти
     *
     * @return mixed <p>В результате работы обработчика могут быть возвращены
     *               следующие значения:</p><ul> <li> <i>true</i> - обработчик ничего не сделал,
     *               будет выполнена работа метода <a
     *               href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getnearestquantityprice.3c16046d.php">CCatalogProduct::GetNearestQuantityPrice</a>;</li>
     *               <li> <i>false</i> - доступное для покупки количество найдено не было,
     *               работа метода прерывается;</li> <li>ближайшее к заданному количество
     *               товара, которое можно положить в корзину.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getnearestquantityprice.3c16046d.php">CCatalogProduct::GetNearestQuantityPrice</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetnearestquantityprice.php
     *
     * @author Bitrix
     */
    public static function OnGetNearestQuantityPrice($intProductID, $quantity, $arUserGroups) {}

    /**
     * <p>OnGetNearestQuantityPriceResult - событие, вызываемое перед окончанием работы метода <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getnearestquantityprice.3c16046d.php">CCatalogProduct::GetNearestQuantityPrice</a>. Позволяет выполнить некоторые действия над полученным результатом работы этого метода.</p>.
     *
     * @param int &$nearestQuantity Количество товара (результат работы метода <a
     *                              href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getnearestquantityprice.3c16046d.php">CCatalogProduct::GetNearestQuantityPrice</a>).
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getnearestquantityprice.3c16046d.php">CCatalogProduct::GetNearestQuantityPrice</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetnearestquantitypriceresult.php
     *
     * @author Bitrix
     */
    public static function OnGetNearestQuantityPriceResult(&$nearestQuantity) {}

    /**
     * <p>OnGetOptimalPrice - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getoptimalprice.7c16046d.php">CCatalogProduct::GetOptimalPrice</a>. Позволяет заменить стандартный метод выборки наименьшей цены для товара (использование этого обработчика для реализации алгоритмов, требующих информации о корзине, невозможно).</p>.
     *
     * @param int    $intProductID      идентификатор товара
     * @param int    $quantity
     * @param array  $arUserGroups      количество товара
     * @param string $renewal           массив групп, которым принадлежит пользователь
     * @param array  $arPrices          (Y|N) Флаг продления подписки
     * @param string $siteID            массив цен
     * @param array  $arDiscountCoupons идентификатор сайта, для которого производится вычисление
     *
     * @return mixed <p>В результате работы обработчика могут быть возвращены
     *               следующие значения:</p><ul> <li> <i>true</i> - обработчик ничего не сделал,
     *               будет выполнена работа метода <a
     *               href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getoptimalprice.7c16046d.php">CCatalogProduct::GetOptimalPrice</a>;</li>
     *               <li> <i>false</i> - возникла ошибка, работа метода прерывается;</li>
     *               <li>массив, описывающий наименьшую цену для товара.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getoptimalprice.7c16046d.php">CCatalogProduct::GetOptimalPrice</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetoptimalprice.php
     *
     * @author Bitrix
     */
    public static function OnGetOptimalPrice($intProductID, $quantity, $arUserGroups, $renewal, $arPrices, $siteID, $arDiscountCoupons) {}

    /**
     * <p>OnGetOptimalPriceResult - событие, вызываемое перед окончанием работы метода <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getoptimalprice.7c16046d.php">CCatalogProduct::GetOptimalPrice</a>. Позволяет выполнить некоторые действия над полученным результатом работы этого метода.</p>.
     *
     * @param array &$arResult Массив, описывающий наименьшую цену для товара
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__getoptimalprice.7c16046d.php">CCatalogProduct::GetOptimalPrice</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetoptimalpriceresult.php
     *
     * @author Bitrix
     */
    public static function OnGetOptimalPriceResult(&$arResult) {}

    /**
     * <p>OnCountPriceWithDiscount - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__countpricewithdiscount.9c16046d.php">CCatalogProduct::CountPriceWithDiscount</a>. Позволяет заменить стандартный метод вычисления цены, получающейся после применения цепочки скидок.</p>.
     *
     * @param float  $price       цена
     * @param string $currency    валюта цены
     * @param array  $arDiscounts Массив ассоциативных массивов скидок. Вид массива смотрите в <a
     *                            href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__countpricewithdiscount.9c16046d.php">CCatalogProduct::CountPriceWithDiscount</a>.
     *
     * @return mixed <p>В результате работы обработчика могут быть возвращены
     *               следующие значения:</p><ul> <li> <i>true</i> - обработчик ничего не сделал,
     *               будет выполнена работа метода <a
     *               href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__countpricewithdiscount.9c16046d.php">CCatalogProduct::CountPriceWithDiscount</a>;</li>
     *               <li> <i>false</i> - возникла ошибка, работа метода прерывается;</li>
     *               <li>величина цены.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__countpricewithdiscount.9c16046d.php">CCatalogProduct::CountPriceWithDiscount</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncountpricewithdiscount.php
     *
     * @author Bitrix
     */
    public static function OnCountPriceWithDiscount($price, $currency, $arDiscounts) {}

    /**
     * <p>OnCountPriceWithDiscountResult - событие, вызываемое перед окончанием работы метода <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__countpricewithdiscount.9c16046d.php">CCatalogProduct::CountPriceWithDiscount</a>. Позволяет выполнить некоторые действия над полученным результатом работы этого метода.</p>.
     *
     * @param float &$currentPrice_min Цена после применения цепочки скидок
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__countpricewithdiscount.9c16046d.php">CCatalogProduct::CountPriceWithDiscount</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncountpricewithdiscountresult.php
     *
     * @author Bitrix
     */
    public static function OnCountPriceWithDiscountResult(&$currentPrice_min) {}

    /**
     * при вычислении накопительной скидки.
     * <i>Вызывается в методе:</i><br>
     * CCatalogDiscountSave::__SaleOrderSumm<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/index.php
     *
     * @author Bitrix
     */
    public static function OnSaleOrderSumm($arOrderFilter) {}

    /**
     * OnBeforePriceAdd - событие, вызываемое перед добавлением новой цены товара. На вход получает ID цены и ссылку на массив полей цены (см. <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/add.php">CPrice::Add </a>).
     *
     * @param array &$arFields Ассоциативный массив параметров ценового предложения.
     *                         Допустимые параметры:          <ul> <li> <b>PRODUCT_ID </b> - код товара;</li>
     *                         <li> <b>EXTRA_ID</b> - код наценки;</li>          	            <li> <b>CATALOG_GROUP_ID</b> - код
     *                         типа цены;</li>          	            <li> <b>PRICE</b> - цена;</li>          	            <li>
     *                         <b>CURRENCY</b> - валюта цены;</li>          	            <li> <b>QUANTITY_FROM</b> - количество
     *                         товара, начиная с приобретения которого действует эта цена;</li>
     *                         <li> <b>QUANTITY_TO</b> - количество товара, при приобретении
     *                         которого заканчивает действие эта цена. 	              <p></p> <div class="note">
     *                         <b>Примечание:</b> если необходимо, чтобы значения параметров
     *                         <b>QUANTITY_FROM</b> и <b>QUANTITY_TO</b> не были 	 заданы, необходимо указать у них
     *                         в качестве значения false либо не задавать поля <b>QUANTITY_FROM</b> и
     *                         <b>QUANTITY_TO</b> в измененном массиве. </div>            	</li>          	 	 </ul>        Если
     *                         установлен код наценки, то появляется возможность автоматически
     *                         пересчитывать эту цену при изменении базовой цены или процента
     *                         наценки.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li> <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/add.php">CPrice::Add </a> </li> </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforepriceadd.php
     *
     * @author Bitrix
     */
    public static function OnBeforePriceAdd(&$arFields) {}

    /**
     * OnBeforePriceUpdate - событие, вызываемое перед обновлением существующей цены. На входе получает ID цены и ссылку на массив полей.
     *
     * @param mixed $intID     идентификатор цены
     * @param array &$arFields Ассоциативный массив параметров ценового предложения.
     *                         Допустимые параметры:          <ul> <li> <b>PRODUCT_ID </b> - код товара;</li>
     *                         <li> <b>EXTRA_ID</b> - код наценки;</li>          	            <li> <b>CATALOG_GROUP_ID</b> - код
     *                         типа цены;</li>          	            <li> <b>PRICE</b> - цена;</li>          	            <li>
     *                         <b>CURRENCY</b> - валюта цены;</li>          	            <li> <b>QUANTITY_FROM</b> - количество
     *                         товара, начиная с приобретения которого действует эта цена;</li>
     *                         <li> <b>QUANTITY_TO</b> - количество товара, при приобретении
     *                         которого заканчивает действие эта цена. 	              <p></p> <div class="note">
     *                         <b>Примечание:</b> если необходимо, чтобы значения параметров
     *                         <b>QUANTITY_FROM</b> и <b>QUANTITY_TO</b> не были заданы, необходимо указать у них в
     *                         качестве значения false либо не задавать поля <b>QUANTITY_FROM</b> и
     *                         <b>QUANTITY_TO</b> в измененном массиве. </div>            	</li>          	 	 </ul>        Если
     *                         установлен код наценки, то появляется возможность автоматически
     *                         пересчитывать эту цену при изменении базовой цены или процента
     *                         наценки.
     *
     * @return bool <p>Может вернуть <i>false</i>, если нужно воспрепятствовать обновлению.
     *              В противном случае нужно вернуть значение <i>true</i>.</p>
     *
     * <h4>Example</h4>
     * <pre bgcolor="#323232" style="padding:5px;">
     * //Обработчик запрещает менять валюту цен на любую, кроме рублей
     * function NationalCurrency(ID, &amp;arFields)
     * {
     *    if (array_key_exists('CURRENCY', $arFields) &amp;&amp; $arFields['CURRENCY'] != 'RUB')
     * {
     *       return false;
     *    }
     *
     *    else
     *    {
     *       return true;
     *    }
     * }
     * </pre>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforepriceupdate.php
     *
     * @author Bitrix
     */
    public static function OnBeforePriceUpdate($intID, &$arFields) {}

    /**
     * <b>OnBeforePriceDelete</b> - событие, вызываемое перед удалением существующей цены товара в методе CPrice::Delete(). На вход получает ID цены товара (см. <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/cprice__delete.9afc6f2b.php">CPrice::Delete </a>). Если обработчик возвращает false, удаление будет отменено.
     *
     * @param int $ID код цены товара (ценового предложения)
     *
     * @return OnBeforePriceDelete <ul> <li> <i>true</i>, если удаление разрешено </li>   <li> <i>false</i>, если удаление
     *                                  запрещено </li> </ul>
     *
     * <h4>Example</h4>
     * <pre bgcolor="#323232" style="padding:5px;">
     * В процессе выгрузки после обновления цены товара все ценовые предложения, которых нет в файле выгрузки, удаляются. Для предотвращения удаления цены можно использовать обработчик (пример рабочий, но замедляющий работу системы):
     * AddEventHandler("catalog", "OnBeforePriceDelete", "BXOnBeforePriceDelete");
     *
     * function BXOnBeforePriceDelete($ID) {
     *     $arPrice = CPrice::GetByID($ID);
     *     if ($arPrice["CATALOG_GROUP_ID"] == 12){
     *         return false;
     *     }
     * }
     * </pre>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforepricedelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforePriceDelete($ID) {}

    /**
     * <b> OnPriceDelete</b> - событие, вызываемое при удалении существующей цены товара в методе CPrice::Delete(). На вход получает ID цены товара (см. <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/cprice__delete.9afc6f2b.php">CPrice::Delete </a>). Может быть использовано для выполнения каких-либо действий при удалении цены. Возвращаемое значение обработчика игнорируется.
     *
     * @param int $ID код цены товара (ценового предложения)
     *
     * @return mixed
     *
     * <h4>See Also</h4>
     * <ul> <li><a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/cprice__delete.9afc6f2b.php">CPrice::Delete
     * </a></li> </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onpricedelete.php
     *
     * @author Bitrix
     */
    public static function OnPriceDelete($ID) {}

    /**
     * <b>OnBeforeProductPriceDelete</b> - событие, вызываемое перед удалением существующих цен товара в методе CPrice::DeleteByProduct(). На вход получает ID товара и массив ID цен, не подлежащих удалению. Если обработчик возвращает <i>false</i>, удаление будет отменено.
     *
     * @param int   $ProductID       код товара
     * @param array &$arExceptionIDs Массив, содержащий ID цен, которые необходимо оставить (не удалять)
     *
     * @return mixed <ul> <li> <i>true</i>, если удаление разрешено </li>   <li> <i>false</i>, если удаление
     *                    запрещено </li> </ul>
     *
     * <h4>Example</h4>
     * <pre bgcolor="#323232" style="padding:5px;">
     * <b>Запрет на удаление цен для товаров</b> (обработчик в файле <i>/bitrix/php_interface/init.php</i>)function DeleteProductPriceStop ($intID,&amp;$arExceptionIDs)<br>{<br>   return false;<br>}<br>AddEventHandler("catalog", "OnBeforeProductPriceDelete", "DeleteProductPriceStop");<br>
     * <b>Запрет на удаление рублевых цен для товаров</b>function DeleteProductPriceStopRub ($intID,&amp;$arExceptionIDs)<br>{<br>   if (CModule::IncludeModule('catalog'))<br>   {<br>      $rsPrices = CPrice::GetList(array(),array('PRODUCT_ID' =&gt; $intID,'CURRENCY' =&gt; 'RUB'));<br>      while ($arPrice = $rsPrices-&gt;Fetch())<br>      {<br>         $arExceptionIDs[] = $arPrice['ID'];<br>      }<br>   }<br>   return true;<br>}<br>AddEventHandler("catalog", "OnBeforeProductPriceDelete", "DeleteProductPriceStopRub");<br>
     * </pre>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforeproductpricedelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforeProductPriceDelete($ProductID, &$arExceptionIDs) {}

    /**
     * <i>OnProductPriceDelete</i> - событие, вызываемое в процессе удаления существующих цен товара в методе CPrice::DeleteByProduct(). На вход получает ID товара и массив ID цен, не подлежащих удалению.
     *
     * @param int   $ProductID      код товара
     * @param array $arExceptionIDs Массив, содержащий ID цен, которые необходимо оставить (не удалять)
     *
     * @return mixed
     *
     * <h4>See Also</h4>
     * <p><b>Методы</b></p><ul> <li> <a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/deletebyproduct.php">CPrice::DeleteByProduct</a> </li>
     * <li> <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/cprice__delete.9afc6f2b.php">CPrice::Delete</a>
     * </li> </ul><p><b>События</b></p><ul><li> <a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforeproductpricedelete.php">OnBeforeProductPriceDelete</a>
     * </li></ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onproductpricedelete.php
     *
     * @author Bitrix
     */
    public static function OnProductPriceDelete($ProductID, $arExceptionIDs) {}

    /**
     * <p>Событие вызывается в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__add.933e0eb4.php">CCatalogProduct::Add</a> перед добавлением товара. Позволяет изменить вносимые данные до вызова <b>CCatalogProduct::CheckFields</b> либо вообще отменить запись.</p>.
     *
     * @param array &$arFields Ассоциативный массив, ключами которого являются названия
     *                         параметров товара, а значениями - новые значения параметров.<br>
     *                         Допустимые ключи: <ul> <li> <b>ID</b> - код товара (элемента каталога -
     *                         обязательный);</li> 	<li> <b>QUANTITY</b> - количество товара на складе;</li> 	<li>
     *                         <b>QUANTITY_TRACE</b> - флаг (Y/N) "уменьшать ли количество при заказе";</li> 	<li>
     *                         <b>WEIGHT</b> - вес единицы товара;</li> 	<li> <b>PRICE_TYPE</b> - тип цены (S -
     *                         одноразовый платеж, R - регулярные платежи, T - пробная подписка;)</li>
     *                         <li> <b>RECUR_SCHEME_TYPE</b> - тип периода подписки ("H" - час, "D" - сутки, "W" -
     *                         неделя, "M" - месяц, "Q" - квартал, "S" - полугодие, "Y" - год);</li> <li>
     *                         <b>RECUR_SCHEME_LENGTH</b> - длина периода подписки;</li> <li> <b>TRIAL_PRICE_ID</b> - код
     *                         товара, для которого данный товар является пробным;</li> <li>
     *                         <b>WITHOUT_ORDER</b> - флаг "Продление подписки без оформления заказа";</li>
     *                         <li> <b>VAT_ID</b> - код НДС;</li> <li> <b>VAT_INCLUDED</b> - флаг (Y/N) включен ли НДС в
     *                         цену.</li> </ul>
     *
     * @return bool <p>Возвращает <i>false</i> при отказе, возвращает <i>true</i> при успешном
     *              разрешении на добавление.</p><a name="examples"></a>
     *
     * <h4>Example</h4>
     * <pre bgcolor="#323232" style="padding:5px;">
     * AddEventHandler("catalog", "OnBeforeProductAdd", Array("My_Class", "OnBeforeProductAdd"));
     *
     * class My_Class
     * {
     *   function OnBeforeProductAdd(&amp;$arFields)
     *   {
     *     $arFields["QUANTITY_TRACE"] = "Y";
     *     return true;
     *   }
     * }
     * </pre>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforeproductadd.php
     *
     * @author Bitrix
     */
    public static function OnBeforeProductAdd(&$arFields) {}

    /**
     * <p>OnBeforeCatalogDelete - событие, вызываемое перед удалением записи о том, что инфоблок является торговым каталогом. Вызывается в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalog/ccatalog__delete.b8b22efb.php">CCatalog::Delete</a>.</p>.
     *
     * @param mixed $intID код информационного блока - каталога
     *
     * @return bool <ul> <li> <i>true</i> - удаление разрешено;</li> <li> <i>false</i> - удаление
     *                   отменено.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalog/ccatalog__delete.b8b22efb.php">CCatalog::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecatalogdelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCatalogDelete($intID) {}

    /**
     * <p>OnBeforeGroupAdd - событие, вызываемое перед добавлением нового типа цены в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__add.c71829a2.php">CCatalogGroup::Add</a>. Позволяет изменить данные до вызова <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/checkfields.php">CCatalogGroup::CheckFields</a> или отменить создание.</p>.
     *
     * @param array &$arFields Ассоциативный массив параметров типа цены. Перечень допустимых
     *                         ключей массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__add.c71829a2.php">CCatalogGroup::Add</a>.
     *
     * @return bool <p>Возвращает <i>false</i> при отказе, возвращает <i>true</i> при успешном
     *              разрешении на добавление.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__add.c71829a2.php">CCatalogGroup::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforegroupadd.php
     *
     * @author Bitrix
     */
    public static function OnBeforeGroupAdd(&$arFields) {}

    /**
     * <p>OnBeforeGroupDelete - событие, вызываемое перед удалением типа цены в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__delete.dbdc5f0d.php">CCatalogGroup::Delete</a>. Событие будет вызвано только в том случае, если тип цены реально существует и не является базовым.</p>.
     *
     * @param mixed $intID код удаляемого типа цены
     *
     * @return bool <ul> <li> <i>true</i> - удаление разрешено;</li> <li> <i>false</i> - удаление
     *                   отменено.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__delete.dbdc5f0d.php">CCatalogGroup::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforegroupdelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforeGroupDelete($intID) {}

    /**
     * <p>OnBeforeGroupUpdate - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__update.a6d06df4.php">CCatalogGroup::Update</a> перед обновлением типа цены. Позволяет изменить данные до вызова <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/checkfields.php">CCatalogGroup::CheckFields</a> или отменить обновление.</p>.
     *
     * @param mixed $intID     код изменяемого типа цены
     * @param array &$arFields Ассоциативный массив параметров типа цены. Перечень допустимых
     *                         ключей массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__update.a6d06df4.php">CCatalogGroup::Update</a>.
     *
     * @return bool <p>Может вернуть <i>false</i>, если нужно воспрепятствовать обновлению.
     *              В противном случае нужно вернуть значение <i>true</i>.</p>
     *
     * <h4>Example</h4>
     * <pre bgcolor="#323232" style="padding:5px;">
     * AddEventHandler("catalog", "OnBeforeGroupUpdate", Array("My_Class", "OnBeforeGroupUpdate"));
     *
     * class My_Class
     * {
     * //запрещает редактировать базовый тип цен
     *     function OnBeforeGroupUpdate($ID, &amp;$arFields)
     *     {
     *         $base = (string)(isset($arFields['BASE']) ? $arFields['BASE'] : '');
     *         if ($base == '')
     *         {
     *             $groupIterator = CCatalogGroup::GetListEx(
     *                 array(),
     *                 array('ID' =&gt; $ID),
     *                 false,
     *                 false,
     *                 array('ID', 'BASE')
     *             );
     *             if ($group = $groupIterator-&gt;Fetch())
     *             {
     *                 $base = $group['BASE'];
     *                 unset($group);
     *             }
     *             unset($groupIterator);
     *         }
     *         return ($base != 'Y');
     *     }
     * }
     * </pre>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforegroupupdate.php
     *
     * @author Bitrix
     */
    public static function OnBeforeGroupUpdate($intID, &$arFields) {}

    /**
     * <p>OnBeforeProductUpdate - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__update.bc9a623b.php">CCatalogProduct::Update</a> перед обновлением параметров товара. Позволяет изменить данные до вызова <b>CCatalogProduct::CheckFields</b> либо отменить обновление.</p>.
     *
     * @param mixed $intID     идентификатор товара
     * @param array &$arFields Ассоциативный массив параметров товара. Перечень допустимых
     *                         ключей массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__update.bc9a623b.php">CCatalogProduct::Update</a>.
     *
     * @return bool <p>Может вернуть <i>false</i>, если нужно воспрепятствовать обновлению.
     *              В противном случае нужно вернуть значение <i>true</i>.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__update.a6d06df4.php">CCatalogGroup::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforeproductupdate.php
     *
     * @author Bitrix
     */
    public static function OnBeforeProductUpdate($intID, &$arFields) {}

    /**
     * <p>OnCatalogDelete - событие, вызываемое при удалении записи о том, что инфоблок является торговым каталогом. Вызывается в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalog/ccatalog__delete.b8b22efb.php">CCatalog::Delete</a> и может быть использовано для выполнения каких-либо действий при удалении.</p>.
     *
     * @param mixed $intID идентификатор информационного блока - каталога
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalog/ccatalog__delete.b8b22efb.php">CCatalog::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncatalogdelete.php
     *
     * @author Bitrix
     */
    public static function OnCatalogDelete($intID) {}

    /**
     * <p>OnGetDiscount - событие, вызываемое в методе <b>CCatalogDiscount::GetDiscount</b>. Позволяет заменить стандартный метод выбора скидок.</p>.
     *
     * @param int    $intProductID      идентификатор товара
     * @param int    $intIBlockID       идентификатор инфоблока
     * @param array  $arCatalogGroups   массив идентификаторов типов цен, для которых необходимо вернуть
     *                                  скидки
     * @param array  $arUserGroups      массив групп, к которым принадлежит пользователь
     * @param string $strRenewal        флаг "Продление подписки"
     * @param string $siteID            идентификатор сайта
     * @param array  $arDiscountCoupons Массив купонов, которые влияют на выборку скидок. Если задано
     *                                  значение <i>false</i>, то массив купонов будет взят из
     *                                  <b>CCatalogDiscountCoupon::GetCoupons</b>. Если будет передан пустой массив купонов,
     *                                  то купонные скидки учитываться не будут вообще.
     * @param bool   $boolSKU           Определяет нужно ли выполнять проверку (true), что товар является
     *                                  торговым предложением, или проверку не проводить (false). <br><br>Если
     *                                  параметр принимает значение true и товар является торговым
     *                                  предложением, то выборка скидок будет сделана и для основного
     *                                  товара.
     * @param bool   $boolGetIDS        параметр определяет возвращать только идентификаторы скидок (true)
     *                                  или полную информацию по скидкам (false)
     *
     * @return mixed <p>В результате работы обработчика могут быть возвращены
     *               следующие значения:</p><ul> <li> <i>true</i> - обработчик ничего не сделал,
     *               будет выполнена работа метода <b>CCatalogDiscount::GetDiscount</b>;</li> <li> <i>false</i> -
     *               возникла ошибка, работа метода прерывается;</li> <li>массив, где
     *               каждый элемент - это идентификатор скидки (если <i>boolGetIDS</i> равен
     *               <i>true</i>) или ассоциативный массив (<i>boolGetIDS</i> принимает значение
     *               <i>false</i>) с ключами: <ul> <li> <b>ID</b> - код записи;</li> 	<li> <b>TYPE</b> - тип
     *               записи;</li> 	<li> <b>SITE_ID</b> - сайт;</li> 	<li> <b>ACTIVE</b> - флаг активности;</li> 	<li>
     *               <b>ACTIVE_FROM</b> - дата начала действия скидки;</li> 	<li> <b>ACTIVE_TO</b> - дата
     *               окончания действия скидки;</li> 	<li> <b>RENEWAL</b> - флаг "Скидка на
     *               продление";</li> 	<li> <b>NAME</b> - название скидки;</li> 	<li> <b>SORT</b> - индекс
     *               сортировки;</li> 	<li> <b>MAX_DISCOUNT</b> - максимальная величина скидки;</li>
     *               <li> <b>VALUE_TYPE</b> - тип скидки (P - в процентах, F - фиксированая
     *               величина);</li> 	<li> <b>VALUE</b> - величина скидки;</li> 	<li> <b>CURRENCY</b> -
     *               валюта;</li> 	<li> <b>PRIORITY</b> - приоритет применимости;</li> 	<li> <b>LAST_DISCOUNT</b>
     *               - флаг "Прекратить дальнейшее применение скидок";</li> 	<li> <b>COUPON</b> -
     *               код купона;</li> 	<li> <b>COUPON_ONE_TIME</b> - тип купона (Y - купон на 1 позицию
     *               заказа, O - купон на 1 заказ, N - многоразовый купон);</li> 	<li>
     *               <b>COUPON_ACTIVE</b> - флаг активности купона;</li> 	<li> <b>UNPACK</b> - строка
     *               фильтра, который проверяет попадание товара под скидку.</li> </ul> </li>
     *               </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetdiscount.php
     *
     * @author Bitrix
     */
    public static function OnGetDiscount($intProductID, $intIBlockID, $arCatalogGroups, $arUserGroups, $strRenewal, $siteID, $arDiscountCoupons, $boolSKU, $boolGetIDS) {}

    /**
     * <p>OnGroupAdd - событие, вызываемое в случае успешного создания нового типа цены.</p>.
     *
     * @param int   $groupID  идентификатор типа цены
     * @param array $arFields Ассоциативный массив параметров типа цены. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__add.c71829a2.php">CCatalogGroup::Add</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__add.c71829a2.php">CCatalogGroup::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongroupadd.php
     *
     * @author Bitrix
     */
    public static function OnGroupAdd($groupID, $arFields) {}

    /**
     * <p>OnGroupDelete - событие, вызываемое при удалении существующего типа цены в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__delete.dbdc5f0d.php">CCatalogGroup::Delete</a>. Может быть использовано для выполнения каких-либо действий при удалении типа цены.</p> <p></p> <div class="note"> <b>Примечание:</b> событие может быть вызвано, если тип цены не является базовым.</div>.
     *
     * @param mixed $intID идентификатор типа цены
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__delete.dbdc5f0d.php">CCatalogGroup::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongroupdelete.php
     *
     * @author Bitrix
     */
    public static function OnGroupDelete($intID) {}

    /**
     * <p>OnGroupUpdate - событие, вызываемое в случае успешного изменения типа цены.</p>.
     *
     * @param mixed $intID    код изменяемого типа цены
     * @param array $arFields Ассоциативный массив параметров типа цены. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__update.a6d06df4.php">CCatalogGroup::Update</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccataloggroup/ccataloggroup__update.a6d06df4.php">CCatalogGroup::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongroupupdate.php
     *
     * @author Bitrix
     */
    public static function OnGroupUpdate($intID, $arFields) {}

    /**
     * <p>OnPriceAdd - событие, вызываемое в случае успешного создания нового ценового предложения (новой цены) для товара.</p>.
     *
     * @param mixed $intID    идентификатор добавленного ценового предложения
     * @param array $arFields Ассоциативный массив параметров ценового предложения. Перечень
     *                        допустимых ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/add.php">CPrice::Add</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/add.php">CPrice::Add</a></li> </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onpriceadd.php
     *
     * @author Bitrix
     */
    public static function OnPriceAdd($intID, $arFields) {}

    /**
     * <p>OnPriceUpdate - событие, вызываемое в случае успешного изменения ценового предложения (цены) товара.</p>.
     *
     * @param mixed $intID    код изменяемого ценового предложения
     * @param array $arFields Ассоциативный массив параметров ценового предложения. Перечень
     *                        допустимых ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/update.php">CPrice::Update</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/cprice/update.php">CPrice::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onpriceupdate.php
     *
     * @author Bitrix
     */
    public static function OnPriceUpdate($intID, $arFields) {}

    /**
     * <p>OnProductAdd - событие, вызываемое в случае успешного добавления параметров товара к элементу каталога.</p>.
     *
     * @param mixed $intID    идентификатор товара
     * @param array $arFields Ассоциативный массив параметров товара. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__add.933e0eb4.php">CCatalogProduct::Add</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__add.933e0eb4.php">CCatalogProduct::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onproductadd.php
     *
     * @author Bitrix
     */
    public static function OnProductAdd($intID, $arFields) {}

    /**
     * <p>OnProductUpdate - событие, вызываемое в случае успешного изменения параметров товара.</p>.
     *
     * @param mixed $intID    идентификатор товара
     * @param array $arFields Ассоциативный массив параметров товара. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__update.bc9a623b.php">CCatalogProduct::Update</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogproduct/ccatalogproduct__update.bc9a623b.php">CCatalogProduct::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onproductupdate.php
     *
     * @author Bitrix
     */
    public static function OnProductUpdate($intID, $arFields) {}

    /**
     * <p>OnGetDiscountByPrice - событие, вызываемое при вычислении скидки на цену с кодом <i>productPriceID</i> товара для пользователя, принадлежащего к группам пользователей <i>arUserGroups</i>. Позволяет изменить логику работы метода <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.getdiscountbyprice.php">CCatalogDiscount::GetDiscountByPrice</a>.</p>.
     *
     * @param int    $productPriceID    код цены
     * @param array  $arUserGroups      массив групп, которым принадлежит пользователь
     * @param string $renewal           флаг "Продление подписки"
     * @param string $siteID            идентификатор сайта
     * @param array  $arDiscountCoupons Массив купонов, которые влияют на выборку скидок. Если задано
     *                                  значение <i>false</i>, то массив купонов будет взят из
     *                                  <b>CCatalogDiscountCoupon::GetCoupons</b>. Если будет передан пустой массив купонов,
     *                                  то купонные скидки учитываться не будут вообще.
     *
     * @return mixed <p>Если обработчик возвращает значение, отличное от <i>true</i>, то это
     *               значение будет возвращено и как результат работы метода <a
     *               href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.getdiscountbyprice.php">CCatalogDiscount::GetDiscountByPrice</a>.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.getdiscountbyprice.php">CCatalogDiscount::GetDiscountByPrice</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetdiscountbyprice.php
     *
     * @author Bitrix
     */
    public static function OnGetDiscountByPrice($productPriceID, $arUserGroups, $renewal, $siteID, $arDiscountCoupons) {}

    /**
     * <p>OnGetDiscountByProduct - событие, вызываемое при вычислении скидки на товар с кодом <i>productID</i> для пользователя, принадлежащего к группам пользователей <i>arUserGroups</i>.</p>.
     *
     * @param int    $productID         код товара
     * @param array  $arUserGroups      массив групп, которым принадлежит пользователь
     * @param string $renewal           флаг "Продление подписки"
     * @param array  $arCatalogGroups   массив типов цен, для которых искать скидку
     * @param string $siteID            идентификатор сайта
     * @param array  $arDiscountCoupons Массив купонов, которые влияют на выборку скидок. Если задано
     *                                  значение <i>false</i>, то массив купонов будет взят из
     *                                  <b>CCatalogDiscountCoupon::GetCoupons</b>. Если будет передан пустой массив купонов,
     *                                  то купонные скидки учитываться не будут вообще.
     *
     * @return mixed <p>Если обработчик возвращает значение, отличное от <i>true</i>, то это
     *               значение будет возвращено и как результат работы метода <a
     *               href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.getdiscountbyproduct.php">CCatalogDiscount::GetDiscountByProduct</a>.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogdiscount/ccatalogdiscount.getdiscountbyproduct.php">CCatalogDiscount::GetDiscountByProduct</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/ongetdiscountbyproduct.php
     *
     * @author Bitrix
     */
    public static function OnGetDiscountByProduct($productID, $arUserGroups, $renewal, $arCatalogGroups, $siteID, $arDiscountCoupons) {}

    /**
     * Событие компонента catalog.import.1c перед началом импорта XML по справочнику.
     * Место отправки в локальной копии компонента не найдено.
     *
     * @param array  $arParams      параметры подключения компонента обмена
     * @param string $ABS_FILE_NAME полный путь к XML-файлу обмена
     *
     * @return string <p>Если возвращает непустую строку, то обмен завершается с
     *                сообщением об ошибке равным этой строке.</p><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecatalogimport1c.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCatalogImport1C($arParams, $ABS_FILE_NAME) {}

    /**
     * Событие компонента catalog.import.1c после импорта XML по справочнику.
     * Место отправки в локальной копии компонента не найдено.
     *
     * @param array  $arParams      параметры подключения компонента обмена
     * @param string $ABS_FILE_NAME полный путь к XML-файлу обмена
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onsuccesscatalogimport1c.php
     *
     * @author Bitrix
     */
    public static function OnSuccessCatalogImport1C($arParams, $ABS_FILE_NAME) {}

    /**
     * <p>OnBeforeStoreProductAdd - событие, вызываемое перед созданием новой записи о добавлении товара на склад. Позволяет изменить данные до вызова <b>CCatalogStoreProduct::CheckFields</b> или отменить запись.</p>.
     *
     * @param array $arFields Ассоциативный массив параметров. Допустимые ключи:          <ul>
     *                        <li>PRODUCT_ID - ID товара;</li>                    <li>STORE_ID - ID склада;</li> 		   		  <li>AMOUNT -
     *                        количество товара.</li>                  </ul>
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li> <a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstoreproduct/add.php">CCatalogStoreProduct::Add</a> </li>
     *  </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforestoreproductadd.php
     *
     * @author Bitrix
     */
    public static function OnBeforeStoreProductAdd(&$arFields) {}

    /**
     * <p>OnBeforeStoreProductDelete - событие, вызываемое перед удалением записи из таблицы остатков товара с кодом ID в методе <b>CCatalogStoreProductAll::Delete</b>. Если обработчик возвращает <i>false</i>, то удаление будет отменено. </p>.
     *
     * @param mixed $intID код записи для удаления
     *
     * @return mixed <ul> <li> <i>true</i> - удаление разрешено;</li> <li> <i>false</i> -  удаление
     *                    отменено.</li> </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforestoreproductdelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforeStoreProductDelete($intID) {}

    /**
     * <p>OnBeforeStoreProductUpdate - событие, вызываемое перед изменением записи в таблице остатков товара. Позволяет изменить данные до вызова <b>CCatalogStoreProduct::CheckFields</b> или отменить обновление.</p>.
     *
     * @param mixed $intID
     * @param array $arFields Ассоциативный массив параметров. Допустимые ключи: 	    <ul> <li>PRODUCT_ID
     *                        - ID товара;</li>                    <li>STORE_ID - ID склада;</li> 		   		  <li>AMOUNT -
     *                        количество товара.</li> 		  </ul>
     *
     * @return mixed <p>Нет.</p><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforestoreproductupdate.php
     *
     * @author Bitrix
     */
    public static function OnBeforeStoreProductUpdate($intID, &$arFields) {}

    /**
     * <p>OnStoreProductAdd - событие, вызываемое в случае успешного создания новой записи о добавлении товара на склад.</p>.
     *
     * @param mixed $intID    код записи
     * @param array $arFields Ассоциативный массив параметров. Допустимые ключи:          <ul>
     *                        <li>PRODUCT_ID - ID товара;</li>                    <li>STORE_ID - ID склада;</li> 		   		  <li>AMOUNT -
     *                        количество товара.</li>                  </ul>
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li> <a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstoreproduct/add.php">CCatalogStoreProduct::Add</a> </li>
     *  </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onstoreproductadd.php
     *
     * @author Bitrix
     */
    public static function OnStoreProductAdd($intID, $arFields) {}

    /**
     * <p>OnStoreProductDelete - событие, вызываемое в случае успешного удаления записи из таблицы остатков товара на складе (метод <b>CCatalogStoreProductAll::Delete</b>).</p>.
     *
     * @return mixed <p>Нет.</p><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onstoreproductdelete.php
     *
     * @author Bitrix
     */
    public static function OnStoreProductDelete($id) {}

    /**
     * <p>OnStoreProductUpdate - событие, вызываемое в случае успешного изменения записи в таблице остатков товара с кодом ID в методе <b>CCatalogStoreProductAll::Update</b>. </p>.
     *
     * @param mixed $intID    код записи для изменения
     * @param array $arFields Ассоциативный массив параметров. Допустимые ключи: 	    <ul> <li>PRODUCT_ID
     *                        - ID товара;</li>                    <li>STORE_ID - ID склада;</li> 		   		  <li>AMOUNT -
     *                        количество товара.</li> 		  </ul>
     *
     * @return mixed <p>Нет.</p><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onstoreproductupdate.php
     *
     * @author Bitrix
     */
    public static function OnStoreProductUpdate($intID, $arFields) {}

    /**
     * <p>OnBeforeCatalogStoreUpdate - событие, вызываемое в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/update.php">CCatalogStore::Update</a> перед обновлением параметров склада. Позволяет изменить данные до вызова <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/checkfields.php">CCatalogStore::CheckFields</a> или отменить обновление.</p>.
     *
     * @param mixed $intid     идентификатор изменяемого склада
     * @param array &$arFields Ассоциативный массив параметров склада. Перечень допустимых
     *                         ключей массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/update.php">CCatalogStore::Update</a>.
     *
     * @return bool <p>Может вернуть <i>false</i>, если нужно воспрепятствовать обновлению.
     *              В противном случае нужно вернуть значение <i>true</i>.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/update.php">CCatalogStore::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecatalogstoreupdate.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCatalogStoreUpdate($intid, &$arFields) {}

    /**
     * <p>OnCatalogStoreUpdate - событие, вызываемое в случае успешного изменения параметров склада.</p>.
     *
     * @param mixed $intid    идентификатор изменяемого склада
     * @param array $arFields Ассоциативный массив параметров склада. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/update.php">CCatalogStore::Update</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/update.php">CCatalogStore::Update</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncatalogstoreupdate.php
     *
     * @author Bitrix
     */
    public static function OnCatalogStoreUpdate($intid, $arFields) {}

    /**
     * <p>OnBeforeCatalogStoreDelete - событие, вызываемое перед удалением склада в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/delete.php">CCatalogStore::Delete</a>.</p>.
     *
     * @param mixed $intid идентификатор удаляемого склада
     *
     * @return bool <ul> <li> <i>true</i> - удаление разрешено;</li> <li> <i>false</i> - удаление
     *                   отменено.</li> </ul>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/delete.php">CCatalogStore::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecatalogstoredelete.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCatalogStoreDelete($intid) {}

    /**
     * <p>OnCatalogStoreDelete - событие, вызываемое при удалении существующего склада в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/delete.php">CCatalogStore::Delete</a>. Может быть использовано для выполнения каких-либо действий при удалении склада.</p>.
     *
     * @param mixed $intid идентификатор склада
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a
     * href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/delete.php">CCatalogStore::Delete</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncatalogstoredelete.php
     *
     * @author Bitrix
     */
    public static function OnCatalogStoreDelete($intid) {}

    /**
     * <p>OnBeforeCatalogStoreAdd - событие, вызываемое перед добавлением нового склада в методе <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/add.php">CCatalogStore::Add</a>. Позволяет изменить данные до вызова <a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/checkfields.php">CCatalogStore::CheckFields</a> или отменить создание.</p>.
     *
     * @param array &$arFields Ассоциативный массив параметров склада. Перечень допустимых
     *                         ключей массива смотрите в <a
     *                         href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/add.php">CCatalogStore::Add</a>.
     *
     * @return bool <p>Возвращает <i>false</i> при отказе, возвращает <i>true</i> при успешном
     *              разрешении на добавление.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/add.php">CCatalogStore::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/onbeforecatalogstoreadd.php
     *
     * @author Bitrix
     */
    public static function OnBeforeCatalogStoreAdd(&$arFields) {}

    /**
     * <p>OnCatalogStoreAdd - событие, вызываемое в случае успешного добавления нового склада.</p>.
     *
     * @param int   $lastId   идентификатор добавленного склада
     * @param array $arFields Ассоциативный массив параметров склада. Перечень допустимых
     *                        ключей массива смотрите в <a
     *                        href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/add.php">CCatalogStore::Add</a>.
     *
     * @return mixed <p>Нет.</p>
     *
     * <h4>See Also</h4>
     * <ul> <li><a href="http://dev.1c-bitrix.ru/api_help/catalog/classes/ccatalogstore/add.php">CCatalogStore::Add</a></li>
     * </ul><br><br>
     *
     * @static
     *
     * @see http://dev.1c-bitrix.ru/api_help/catalog/events/oncatalogstoreadd.php
     *
     * @author Bitrix
     */
    public static function OnCatalogStoreAdd($lastId, $arFields) {}

    /**
     * Перед импортом в highload-блок. Строка, возвращённая обработчиком, используется как сообщение об ошибке.
     *
     * Источник: add/catalog.import.hl/component.php.
     */
    public static function OnBeforeCatalogImportHL($arParams, $ABS_FILE_NAME) {}

    /**
     * После успешного импорта в highload-блок.
     *
     * Источник: add/catalog.import.hl/component.php.
     */
    public static function OnSuccessCatalogImportHL($arParams, $ABS_FILE_NAME) {}

    /**
     * Перед добавлением штрихкода товара. Возврат false отменяет операцию.
     *
     * Источник: mysql/store_barcode.php.
     */
    public static function OnBeforeCatalogStoreBarCodeAdd(&$arFields) {}

    /**
     * После добавления штрихкода товара.
     *
     * Источник: mysql/store_barcode.php.
     */
    public static function OnCatalogStoreBarCodeAdd($lastId, $arFields) {}

    /**
     * Перед добавлением комплекта товара. Возврат false отменяет операцию.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnBeforeProductSetAdd(&$arFields) {}

    /**
     * После добавления комплекта товара.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnProductSetAdd($intID, $arFields) {}

    /**
     * Перед изменением комплекта товара. Возврат false отменяет операцию.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnBeforeProductSetUpdate($intID, &$arFields) {}

    /**
     * После изменения комплекта товара.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnProductSetUpdate($intID, $arFields) {}

    /**
     * Перед удалением комплекта товара. Возврат false отменяет операцию.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnBeforeProductSetDelete($intID) {}

    /**
     * После удаления комплекта товара.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnProductSetDelete($intID) {}

    /**
     * Перед пересчётом доступности комплекта. Поля передаются по ссылке.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnBeforeProductSetAvailableUpdate($productID, &$fields) {}

    /**
     * После пересчёта доступности комплекта.
     *
     * Источник: mysql/product_set.php.
     */
    public static function OnProductSetAvailableUpdate($productID, $fields) {}

    /**
     * Перед добавлением штрихкода складского документа. Возврат false отменяет операцию.
     *
     * Источник: mysql/store_docs_barcode.php.
     */
    public static function OnBeforeCatalogStoreDocsBarcodeAdd(&$arFields) {}

    /**
     * После добавления штрихкода складского документа.
     *
     * Источник: mysql/store_docs_barcode.php.
     */
    public static function OnCatalogStoreDocsBarcodeAdd($lastId, $arFields) {}

    /**
     * Перед добавлением складского документа. Возврат false отменяет операцию.
     *
     * Источник: mysql/store_docs.php.
     */
    public static function OnBeforeDocumentAdd(&$arFields) {}

    /**
     * После добавления складского документа.
     *
     * Источник: mysql/store_docs.php.
     */
    public static function OnDocumentAdd($lastId, $arFields) {}

    /**
     * Перед добавлением позиции складского документа. Возврат false отменяет операцию.
     *
     * Источник: mysql/store_docs_element.php.
     */
    public static function OnBeforeCatalogStoreDocsElementAdd(&$arFields) {}

    /**
     * После добавления позиции складского документа.
     *
     * Источник: mysql/store_docs_element.php.
     */
    public static function OnCatalogStoreDocsElementAdd($lastId, $arFields) {}

    /**
     * После изменения количества товара. Модель товара также вызывает событие
     * при изменении доступности, если включена поддержка устаревших событий.
     *
     * Источник: general/product.php.
     */
    public static function OnProductQuantityTrace($productId, $arProduct) {}

    /**
     * Перед изменением штрихкода товара. Возврат false отменяет операцию.
     *
     * Источник: general/store_barcode.php.
     */
    public static function OnBeforeCatalogStoreBarCodeUpdate($id, &$arFields) {}

    /**
     * После изменения штрихкода товара.
     *
     * Источник: general/store_barcode.php.
     */
    public static function OnCatalogStoreBarCodeUpdate($id, $arFields) {}

    /**
     * Перед удалением штрихкода товара.
     *
     * Источник: general/store_barcode.php.
     */
    public static function OnBeforeCatalogStoreBarCodeDelete($id) {}

    /**
     * После удаления штрихкода товара.
     *
     * Источник: general/store_barcode.php.
     */
    public static function OnCatalogStoreBarCodeDelete($id) {}

    /**
     * Перед изменением позиции складского документа. Возврат false отменяет операцию.
     *
     * Источник: general/store_docs_element.php.
     */
    public static function OnBeforeCatalogStoreDocsElementUpdate($id, &$arFields) {}

    /**
     * После изменения позиции складского документа.
     *
     * Источник: general/store_docs_element.php.
     */
    public static function OnCatalogStoreDocsElementUpdate($id, $arFields) {}

    /**
     * Перед удалением позиции складского документа. Возврат false отменяет операцию.
     *
     * Источник: general/store_docs_element.php.
     */
    public static function OnBeforeCatalogStoreDocsElementDelete($id) {}

    /**
     * После удаления позиции складского документа.
     *
     * Источник: general/store_docs_element.php.
     */
    public static function OnCatalogStoreDocsElementDelete($id) {}

    /**
     * Перед изменением складского документа. Возврат false отменяет операцию.
     *
     * Источник: general/store_docs.php.
     */
    public static function OnBeforeDocumentUpdate($id, &$arFields) {}

    /**
     * После изменения складского документа.
     *
     * Источник: general/store_docs.php.
     */
    public static function OnDocumentUpdate($id, $arFields, $oldFields) {}

    /**
     * Перед удалением комплектов товара заданного типа. Возврат false отменяет операцию.
     *
     * Источник: general/product_set.php.
     */
    public static function OnBeforeProductAllSetsDelete($intProductID, $intSetType) {}

    /**
     * После удаления комплектов товара заданного типа.
     *
     * Источник: general/product_set.php.
     */
    public static function OnProductAllSetsDelete($intProductID, $intSetType) {}

    /**
     * Перед изменением штрихкода складского документа. Возврат false отменяет операцию.
     *
     * Источник: general/store_docs_barcode.php.
     */
    public static function OnBeforeCatalogStoreDocsBarcodeUpdate($id, &$arFields) {}

    /**
     * После изменения штрихкода складского документа.
     *
     * Источник: general/store_docs_barcode.php.
     */
    public static function OnStoreDocsBarcodeUpdate($id, $arFields) {}

    /**
     * Перед удалением штрихкода складского документа. Возврат false отменяет операцию.
     *
     * Источник: general/store_docs_barcode.php.
     */
    public static function OnBeforeCatalogStoreDocsBarcodeDelete($id) {}

    /**
     * После удаления штрихкода складского документа.
     *
     * Источник: general/store_docs_barcode.php.
     */
    public static function OnCatalogStoreDocsBarcodeDelete($id) {}

    /**
     * После расчёта суммы заказов для накопительной скидки.
     *
     * Источник: general/discount_save.php.
     */
    public static function OnSaleOrderSummResult(&$arOrderSumm) {}

    /**
     * После удаления складского документа и его связанных записей.
     * Передаётся идентификатор документа.
     *
     * Источник: general/store_docs.php.
     */
    public static function OnDocumentDelete($id) {}

    /**
     * При отправке уведомления подписчику. Параметры содержат данные уведомления выбранного типа.
     *
     * Источник: lib/subscribe.php.
     */
    public static function OnSubscribeSubmit(\Bitrix\Main\Event $event) {}

    /**
     * При сборе типов контактов подписки. Параметр 0 содержит список типов контактов по ссылке.
     *
     * Источник: lib/subscribe.php.
     */
    public static function onAddContactType(\Bitrix\Main\Event $event) {}

    /**
     * При сборе системных полей товара. Параметры события отсутствуют.
     *
     * Источник: lib/product/systemfield.php.
     */
    public static function OnProductUserFieldBuildList(\Bitrix\Main\Event $event) {}

    /**
     * При выборе провайдера контрагентов. Параметры события отсутствуют.
     *
     * Источник: lib/v2/Contractor/Provider/Manager.php.
     */
    public static function onGetContractorsProvider(\Bitrix\Main\Event $event) {}

    /**
     * При выборе конвертера контрагентов. Параметры события отсутствуют.
     *
     * Источник: lib/v2/Contractor/Provider/Manager.php.
     */
    public static function onGetContractorsConverter(\Bitrix\Main\Event $event) {}

    /**
     * Перед сохранением настроек прав ролей. Параметры события содержат сохраняемые настройки.
     *
     * Источник: lib/Access/Service/RolePermissionService.php.
     */
    public static function onBeforeCatalogRolePermissionSave(\Bitrix\Main\Event $event) {}

    /**
     * После сохранения настроек прав ролей. Параметры события содержат настройки прав.
     *
     * Источник: lib/Access/Service/RolePermissionService.php.
     */
    public static function onAfterCatalogRolePermissionSave(\Bitrix\Main\Event $event) {}

    /**
     * При завершении выгрузки подборки. Параметры QUEUE_ID, ERROR_PRODUCTS и FACEBOOK_PRODUCT_IDS.
     *
     * Источник: lib/v2/Integration/Seo/Facebook/FacebookFacade.php.
     */
    public static function onFacebookCompilationExportFinished(\Bitrix\Main\Event $event) {}

    /**
     * Перед преобразованием типа товаров в административном списке. Параметры PRODUCT_IDS и TYPE.
     *
     * Источник: lib/grid/productaction.php.
     */
    public static function onBeforeConvertProductsType(\Bitrix\Main\Event $event) {}

    /**
     * При сборе описаний атомов условий скидок каталога для интерфейса.
     *
     * Источник: general/catalog_cond.php.
     */
    public static function onBuildDiscountInterfaceAtoms(\Bitrix\Main\Event $event) {}

    /**
     * При сборе описаний контролов условий скидок каталога для интерфейса.
     *
     * Источник: general/catalog_cond.php.
     */
    public static function onBuildDiscountInterfaceControls(\Bitrix\Main\Event $event) {}

    /**
     * При сборе атомов условий скидок каталога. Результат обработчика добавляется в список.
     *
     * Источник: general/catalog_cond.php.
     */
    public static function OnCondCatAtomBuildList() {}

    /**
     * При сборе контролов условий скидок каталога. Результат обработчика добавляется в список.
     *
     * Источник: general/catalog_cond.php.
     */
    public static function OnCondCatControlBuildList() {}

    /**
     * Перед подготовкой полей при добавлении. Ключи fields, external_fields и actions. Обработчик может изменить данные через Model\EventResult или отменить операцию, добавив ошибку.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnBeforeAdd.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnBeforeAdd(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * После подготовки полей перед добавлением. Ключи fields, external_fields и actions.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnAdd.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnAdd(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * После попытки добавления. Ключи id, fields, external_fields, actions и success.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnAfterAdd.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnAfterAdd(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * Перед подготовкой изменяемых полей. Ключи id, fields, external_fields и actions. Обработчик может изменить данные через Model\EventResult или отменить операцию, добавив ошибку.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnBeforeUpdate.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnBeforeUpdate(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * После подготовки полей перед обновлением. Ключи id, fields, external_fields и actions.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnUpdate.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnUpdate(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * После попытки обновления. Ключи id, fields, external_fields, actions и success.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnAfterUpdate.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnAfterUpdate(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * В начале удаления. Ключ id. Ошибка в Model\EventResult отменяет удаление.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnBeforeDelete.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnBeforeDelete(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * Перед удалением из ORM-таблицы. Ключ id.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnDelete.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnDelete(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * После попытки удаления. Ключи id и success.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnAfterDelete.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnAfterDelete(\Bitrix\Catalog\Model\Event $event) {}

    /**
     * При построении списка полей внутреннего кеша модели. Параметров нет. Обработчик может вернуть дополнительные поля.
     *
     * Для регистрации используй полное имя класса модели и суффикс ::OnBuildCachedFieldList.
     * Источники: lib/model/entity.php, lib/model/event.php.
     */
    public static function OnBuildCachedFieldList(\Bitrix\Catalog\Model\Event $event) {}
}
