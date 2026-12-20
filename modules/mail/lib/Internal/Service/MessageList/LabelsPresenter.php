<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Internal\Service\Label\LabelColor;
use Bitrix\Mail\Internal\Service\Label\LabelService;
use Bitrix\Mail\Internals\UserLabelTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Localization\Loc;

final class LabelsPresenter
{
	public function __construct(private readonly LabelService $service = new LabelService())
	{
	}

	/** Reads only the visible page, with one binding batch per mailbox and shared label metadata. */
	public function load(array $items, ScreenContext $context): array
	{
		if (!$context->labelsEnabled || $items === [])
		{
			return [];
		}

		$idsByMailbox = [];
		foreach ($items as $item)
		{
			$idsByMailbox[(int)$item['MAILBOX_ID']][] = (int)$item['MESSAGE_ID'];
		}

		$bindings = $this->service->getLabelIdsByMailboxMessages($context->userId, $idsByMailbox);
		$labelIds = [];
		foreach ($bindings as $messages)
		{
			foreach ($messages as $ids)
			{
				foreach ($ids as $labelId)
				{
					$labelIds[$labelId] = true;
				}
			}
		}

		if ($labelIds === [])
		{
			return [];
		}

		$labels = UserLabelTable::getList([
			'select' => ['ID', 'NAME', 'MAILBOX_ID', 'COLOR'],
			'filter' => ['=USER_ID' => $context->userId, '@ID' => array_keys($labelIds)],
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
		])->fetchAll();
		$mailboxNames = $context->isAllMailMode ? $this->loadMailboxNames(array_keys($idsByMailbox)) : [];
		$byMailbox = [];
		foreach ($bindings as $mailboxId => $messages)
		{
			foreach ($messages as $messageId => $ids)
			{
				$boundIds = array_fill_keys($ids, true);
				foreach ($labels as $label)
				{
					$scope = (int)$label['MAILBOX_ID'];
					if (!isset($boundIds[(int)$label['ID']]) || ($scope !== 0 && $scope !== $mailboxId))
					{
						continue;
					}

					$name = (string)$label['NAME'];
					if ($name === '')
					{
						continue;
					}

					$mailboxName = (string)($mailboxNames[$scope] ?? '');
					$byMailbox[$mailboxId][$messageId][] = [
						'id' => (int)$label['ID'],
						'name' => $name,
						'color' => LabelColor::resolve($label['COLOR'])->value,
						'title' => $mailboxName === '' ? $name : (string)Loc::getMessage(
							'MAIL_MESSAGE_LIST_LABELS_PRESENTER_OF_MAILBOX',
							['#NAME#' => $name, '#MAILBOX#' => $mailboxName],
						),
						'filterAria' => (string)Loc::getMessage(
							'MAIL_MESSAGE_LIST_LABELS_PRESENTER_FILTER_ARIA',
							['#NAME#' => $name],
						),
					];
				}
			}
		}

		return $byMailbox;
	}

	private function loadMailboxNames(array $mailboxIds): array
	{
		$names = [];
		$mailboxes = MailboxTable::getList([
			'select' => ['ID', 'NAME'],
			'filter' => ['@ID' => $mailboxIds],
		]);
		while ($mailbox = $mailboxes->fetch())
		{
			$names[(int)$mailbox['ID']] = (string)$mailbox['NAME'];
		}

		return $names;
	}
}
