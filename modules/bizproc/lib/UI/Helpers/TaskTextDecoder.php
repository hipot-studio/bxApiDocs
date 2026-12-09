<?php

namespace Bitrix\Bizproc\UI\Helpers;

/**
 * Task PARAMETERS read via CBPTaskService::GetList() come escaped: CDBResult::GetNext()
 * runs htmlspecialcharsEx() over the array unserialized by CBPTaskResult::fetch().
 * That escaping touches only top-level scalars, nested arrays such as PARAMETERS['Buttons'] stay raw.
 */
class TaskTextDecoder
{
	public static function decode(mixed $value, string $default = ''): string
	{
		if (\CBPHelper::isEmptyValue($value))
		{
			return $default;
		}

		return html_entity_decode(htmlspecialcharsback(\CBPHelper::stringify($value)));
	}

	/** $default is returned as is and treated as trusted HTML. */
	public static function toHtml(mixed $value, string $default = ''): string
	{
		if (\CBPHelper::isEmptyValue($value))
		{
			return $default;
		}

		return htmlspecialcharsbx(self::decode($value));
	}
}
