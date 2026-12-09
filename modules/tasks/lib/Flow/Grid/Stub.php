<?php

namespace Bitrix\Tasks\Flow\Grid;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;

/**
 * Empty result markup of the flow list grid. The grid prints it unescaped, so a branch is the only input:
 * nothing but static phrases can reach the markup.
 */
enum Stub: string
{
	case FilterEmpty = 'filterEmpty';
	case Empty = 'empty';
	case EmptyExtranet = 'emptyExtranet';
	case PageEmpty = 'pageEmpty';

	/**
	 * Returns the stub markup of the branch: a second level heading and the text under it.
	 *
	 * @return string
	 */
	public function render(): string
	{
		$markup = '<h2 class="tasks-flow__list-stub-title">' . HtmlFilter::encode($this->getTitle()) . '</h2>';

		$description = $this->getDescription();
		if ($description !== null)
		{
			$markup .= '<p class="tasks-flow__list-stub-description">' . HtmlFilter::encode($description) . '</p>';
		}

		return
			'<div class="tasks-flow__list-stub" data-testid="tasks-flow-list-empty" data-branch="' . $this->value . '">'
			. $markup
			. '</div>';
	}

	private function getTitle(): string
	{
		return (string)match ($this)
		{
			self::FilterEmpty => Loc::getMessage('TASKS_FLOW_LIST_STUB_NO_DATA_TITLE'),
			self::Empty => Loc::getMessage('TASKS_FLOW_LIST_STUB_TITLE'),
			self::EmptyExtranet => Loc::getMessage('TASKS_FLOW_LIST_STUB_DESCRIPTION'),
			self::PageEmpty => Loc::getMessage('TASKS_FLOW_LIST_STUB_PAGE_EMPTY_TITLE'),
		};
	}

	private function getDescription(): ?string
	{
		return match ($this)
		{
			self::FilterEmpty => (string)Loc::getMessage('TASKS_FLOW_LIST_STUB_NO_DATA_DESCRIPTION'),
			self::Empty => (string)Loc::getMessage('TASKS_FLOW_LIST_STUB_DESCRIPTION'),
			self::EmptyExtranet => null,
			self::PageEmpty => (string)Loc::getMessage('TASKS_FLOW_LIST_STUB_PAGE_EMPTY_DESCRIPTION'),
		};
	}
}
