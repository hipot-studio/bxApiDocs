<?php

/**
 *
 * Класс-контейнер событий модуля <b>perfmon</b>
 *
 */
class _CEventsPerfmon
{
	/**
	 * При построении схемы браузера таблиц. Метод CPerfomanceSchema::Init
	 * объединяет массивы, возвращённые обработчиками.
	 *
	 * @return array Схема с ключами модуля, таблицы и столбца. Ключ ~actions
	 * под именем таблицы задаёт действия для её строк.
	 * Источник: classes/general/schema.php.
	 *
	 * @link https://dev.1c-bitrix.ru/api_help/perfmon/events/index.php
	 * @author Bitrix
	 */
	public static function OnGetTableSchema()
	{
	}
}

?>
