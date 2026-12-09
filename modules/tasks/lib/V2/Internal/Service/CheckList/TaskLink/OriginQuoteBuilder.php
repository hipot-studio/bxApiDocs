<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Text\PlainTextExtractor;
use Bitrix\Tasks\V2\Internal\Service\Link\LinkService;

/**
 * Builds the origin quote block for the description of a task derived from a checklist item.
 * The block is a static snapshot: renaming the task, the checklist or the item later does not update it.
 *
 * The link is a plain link to the source task: a link carrying chat action parameters keeps the
 * slider from opening and addresses the checklist of the card it is clicked in, while the quote
 * always lives in another task.
 */
class OriginQuoteBuilder
{
	public const TEXT_LIMIT = 255;

	private const ELLIPSIS = '...';

	public function __construct(
		private readonly LinkService $linkService,
		private readonly PlainTextExtractor $plainTextExtractor,
	)
	{
		Loc::loadMessages(__FILE__);
	}

	public function build(
		Entity\Task $sourceTask,
		Entity\CheckList\CheckListItem $item,
		string $checkListTitle,
		int $userId,
	): string
	{
		$lines = [
			'[B]' . $this->buildHead($sourceTask, $userId) . '[/B]',
			$this->buildCheckListLine($checkListTitle),
			$this->buildItemLine((string)$item->title),
		];

		$filledLines = array_filter($lines, static fn (string $line): bool => $line !== '');

		return '[QUOTE]' . implode("\n", $filledLines) . '[/QUOTE]';
	}

	private function buildHead(Entity\Task $sourceTask, int $userId): string
	{
		$head = $this->message('TASK', $this->escapeBrackets((string)$sourceTask->title));

		$link = (string)$this->linkService->get($sourceTask, $userId);

		return $link === '' ? $head : "[URL={$link}]{$head}[/URL]";
	}

	/**
	 * A checklist with no title of its own leaves no empty quotes behind: the line goes away with the title.
	 */
	private function buildCheckListLine(string $checkListTitle): string
	{
		$title = $this->escapeBrackets($this->flatten($checkListTitle));

		return $title === '' ? '' : $this->message('CHECKLIST', $title);
	}

	/**
	 * The quote renders the tags of its own frame, so the item comes in as the text it shows and not as its BBCode:
	 * left as it is stored, the markup of the item would end up visible as escaped brackets.
	 *
	 * An item with no text of its own leaves no empty quotes behind either: the line goes away with the text.
	 */
	private function buildItemLine(string $itemTitle): string
	{
		$text = $this->plainTextExtractor->extract($itemTitle);
		$title = $this->escapeBrackets($this->flatten($text));

		return $title === '' ? '' : $this->message('ITEM', $title);
	}

	private function message(string $code, string $title): string
	{
		return (string)Loc::getMessage("TASKS_CHECKLIST_ORIGIN_QUOTE_{$code}", ['#TITLE#' => $title]);
	}

	private function flatten(string $text): string
	{
		$text = trim(HTMLToTxt(nl2br($text), '', [], 0));

		if (mb_strlen($text) <= self::TEXT_LIMIT)
		{
			return $text;
		}

		return mb_substr($text, 0, self::TEXT_LIMIT) . self::ELLIPSIS;
	}

	/**
	 * Keeps interpolated text inert: only the tags of the block itself may stay active.
	 */
	private function escapeBrackets(string $text): string
	{
		return str_replace(['[', ']'], ['&#91;', '&#93;'], $text);
	}
}
