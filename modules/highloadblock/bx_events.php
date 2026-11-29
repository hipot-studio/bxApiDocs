<?php

/**
 * Подсказки ORM-событий записей highload-блоков.
 *
 * Через ORM EventManager регистрируй событие для класса данных, который вернул
 * HighloadBlockTable::compileEntity()->getDataClass(). При прямой регистрации
 * через Main EventManager модуль — пустая строка, имя — \ИмяБлока::OnBeforeAdd
 * и аналогично для остальных стадий. Совместимое имя имеет вид ИмяБлокаOnBeforeAdd.
 * Ядро отправляет обе формы. У совместимых событий обновления отсутствуют primary
 * и oldFields, а у событий удаления передаётся только id.
 * HighloadBlockTable также отправляет стандартные ORM-события при изменении
 * описания блока. Для них регистрируй обработчик на HighloadBlockTable.
 *
 * Источники: ../lib/datamanager.php, ../lib/highloadblocktable.php,
 * ../../main/lib/orm/data/datamanager.php, ../../main/lib/orm/event.php.
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/highloadblock/highloadblocktable/index.php
 * @link https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=43&LESSON_ID=33906
 */
class _CEventsHighloadblock
{
	/** Перед добавлением записи. Параметры fields и object. EventResult может изменить поля или отменить операцию. */
	public static function OnBeforeAdd(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** Перед записью подготовленных полей. Параметры fields и object. */
	public static function OnAdd(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** После добавления записи. Параметры id, primary, fields и object. */
	public static function OnAfterAdd(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** Перед изменением записи. Параметры id, primary, fields, object и oldFields. EventResult может изменить поля или отменить операцию. */
	public static function OnBeforeUpdate(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** Перед записью изменений. Параметры id, primary, fields, object и oldFields. */
	public static function OnUpdate(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** После записи изменений. Параметры id, primary, fields, object и oldFields. */
	public static function OnAfterUpdate(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** Перед удалением записи. Параметры id, primary и oldFields. Ошибка в EventResult отменяет удаление. */
	public static function OnBeforeDelete(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** Перед удалением строки. Параметры id, primary и oldFields. */
	public static function OnDelete(\Bitrix\Main\ORM\Event $event)
	{
	}

	/** После удаления строки. Параметры id, primary и oldFields. */
	public static function OnAfterDelete(\Bitrix\Main\ORM\Event $event)
	{
	}
}
