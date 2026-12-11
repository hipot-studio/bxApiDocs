<?php

namespace Bitrix\Crm\Service\Timeline\OriginActivity;

use Bitrix\Crm\Service\Timeline\Layout\Action\JsEvent;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockFactory;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\LineOfTextBlocks;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Link;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Main\Localization\Loc;

final class SubjectBlockFactory
{
	public static function createSubjectLink(int $activityId, string $subject): Link
	{
		return (new Link())
			->setValue($subject)
			->setAction((new JsEvent('Activity:ShowOrigin'))->addActionParamInt('activityId', $activityId))
		;
	}

	public static function createCreatedFromLine(int $activityId, string $subject, string $creator): ?LineOfTextBlocks
	{
		Loc::loadMessages(__DIR__ . '/../Item/Configurable.php');
		$template = Loc::getMessage('CRM_TIMELINE_BLOCK_CREATED_FROM');
		if (!is_string($template) || $template === '')
		{
			return null;
		}

		$creator = trim($creator);
		$line = ContentBlockFactory::createLineOfTextFromTemplate($template, [
			'#CREATOR#' => $creator !== '' ? (new Text())->setValue($creator) : null,
			'#SUBJECT#' => self::createSubjectLink($activityId, $subject),
		]);
		foreach ($line->getContentBlocks() as $block)
		{
			if ($block instanceof Text)
			{
				$block->setColor(Text::COLOR_BASE_50)->setFontSize(Text::FONT_SIZE_SM);
			}
		}

		return $line;
	}
}
