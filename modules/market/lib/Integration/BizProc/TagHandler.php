<?php

namespace Bitrix\Market\Integration\BizProc;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Automation\Engine\Template;
use CBPDocumentEventType;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Market\Integration\TagHandlerInterface;
use Bitrix\Market\Tag\Manager;

/**
 * class TagHandler
 *
 * @package Bitrix\Market\Integration\BizProc
 */
class TagHandler implements TagHandlerInterface
{
	private const MODULE_ID = 'bizproc';
	private const TAG_COUNT_PREFIX = 'bizproc|';
	private const RECALCULATE_AGENT_NAME = self::class . '::recalculateAgent();';
	private const RECALCULATE_DELAY = 300;

	/**
	 * Return tags list
	 * @return array
	 */
	public static function list(): array
	{
		return static::listTemplateTag();
	}

	/**
	 * Event on add bizproc
	 * @param Event $event
	 */
	public static function onEventAdd(Event $event)
	{
		static::addRecalculateAgent();
	}

	/**
	 * Event on delete bizproc
	 * @param Event|null $event
	 */
	public static function onEventDelete(Event $event)
	{
		static::addRecalculateAgent();
	}

	public static function recalculateAgent(): string
	{
		\CAgent::RemoveAgent(static::RECALCULATE_AGENT_NAME, 'market');
		try
		{
			Manager::replaceByCodePrefix(static::MODULE_ID, static::TAG_COUNT_PREFIX, static::listTemplateTag());
		}
		catch (\Throwable $e)
		{
			static::addRecalculateAgent();

			throw $e;
		}

		return '';
	}

	private static function addRecalculateAgent(): void
	{
		\CAgent::AddAgent(
			static::RECALCULATE_AGENT_NAME,
			'market',
			'N',
			static::RECALCULATE_DELAY,
			'',
			'Y',
			(new DateTime())->add('+' . static::RECALCULATE_DELAY . ' seconds')->toString(),
			100,
			false,
			false
		);
	}

	private static function listTemplateTag(): array
	{
		$result = [];
		if (Loader::includeModule(static::MODULE_ID))
		{
			$res = WorkflowTemplateTable::getList(
				[
					'select' => [
						'ID',
						'AUTO_EXECUTE',
						'MODULE_ID',
						'ENTITY',
						'DOCUMENT_TYPE',
						'DOCUMENT_STATUS',
					],
				]
			);

			while ($item = $res->fetch())
			{
				$value = 1;
				$code = $item['MODULE_ID'] . '|' . $item['AUTO_EXECUTE'];
				if (CBPDocumentEventType::Automation === (int)$item['AUTO_EXECUTE'])
				{
					$template = new Template(
						[
							$item['MODULE_ID'],
							$item['ENTITY'],
							$item['DOCUMENT_TYPE'],
						],
						$item['DOCUMENT_STATUS']
					);
					$value = 0;
					if ($template->getId() > 0)
					{
						$value = count($template->getRobots());
					}
				}

				$result[$code] = [
					'MODULE_ID' => static::MODULE_ID,
					'CODE' => static::TAG_COUNT_PREFIX . $code,
					'VALUE' => ($result[$code]['VALUE'] ?? 0) + $value,
				];
			}
		}

		return array_values($result);
	}
}