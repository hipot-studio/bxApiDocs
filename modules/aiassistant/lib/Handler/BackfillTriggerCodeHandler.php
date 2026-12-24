<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Handler;

use Bitrix\AiAssistant\Trigger\Action\BaseAction;
use Bitrix\AiAssistant\Trigger\Model\TriggerTable;
use Bitrix\Main\Loader;

final class BackfillTriggerCodeHandler
{
	public static function backfillTriggerCodeAgent(): string
	{
		if (!Loader::includeModule('aiassistant'))
		{
			return __METHOD__ . '();';
		}

		$rows = TriggerTable::query()
			->setSelect(['ID', 'CLASS_FOR_WORK', 'MODULE_NAME'])
			->where('CODE', null)
			->fetchAll()
		;

		foreach ($rows as $row)
		{
			$module = (string)$row['MODULE_NAME'];
			$class = (string)$row['CLASS_FOR_WORK'];

			if ($module === '' || !Loader::includeModule($module))
			{
				continue;
			}

			if (!class_exists($class) || !is_subclass_of($class, BaseAction::class))
			{
				continue;
			}

			try
			{
				$code = $class::getCode();
			}
			catch (\Throwable)
			{
				continue;
			}

			if ($code !== '')
			{
				TriggerTable::update((int)$row['ID'], ['CODE' => $code]);
			}
		}

		return '';
	}
}
