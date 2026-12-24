<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Internal\Integration\Mail\Label;

use Bitrix\Mail\Helper\Dto\MailMessage;
use Bitrix\Mail\Internal\Service\Label\LabelColor;
use Bitrix\Mail\Internals\MessageLabelTable;
use Bitrix\Mail\Internals\UserLabelTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

final class MessageLabels
{
	private readonly \Closure $bindingsLoader;
	private readonly \Closure $labelsLoader;
	private readonly \Closure $colorResolver;

	public function __construct(
		?callable $bindingsLoader = null,
		?callable $labelsLoader = null,
		?callable $colorResolver = null,
	)
	{
		$this->bindingsLoader = $bindingsLoader === null
			? static fn (array $mailboxIds, array $messageIds, int $userId): array => MessageLabelTable::query()
				->registerRuntimeField('OWNER', new Reference(
					'OWNER',
					UserLabelTable::class,
					Join::on('this.LABEL_ID', 'ref.ID')->where('ref.USER_ID', $userId),
					['join_type' => Join::TYPE_INNER],
				))
				->setSelect(['LABEL_ID', 'MESSAGE_ID', 'MAILBOX_ID'])
				->whereIn('MAILBOX_ID', $mailboxIds)
				->whereIn('MESSAGE_ID', $messageIds)
				->fetchAll()
			: $bindingsLoader(...)
		;
		$this->labelsLoader = $labelsLoader === null
			? static function (int $userId, array $labelIds): array {
				$select = ['ID', 'NAME', 'MAILBOX_ID'];
				if (UserLabelTable::getEntity()->hasField('COLOR'))
				{
					$select[] = 'COLOR';
				}

				return UserLabelTable::getList([
					'select' => $select,
					'filter' => ['=USER_ID' => $userId, '@ID' => $labelIds],
					'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
				])->fetchAll();
			}
			: $labelsLoader(...)
		;
		$this->colorResolver = $colorResolver === null
			? static fn (mixed $color): string => class_exists(LabelColor::class)
				? LabelColor::resolve($color)->value
				: 'blue'
			: $colorResolver(...)
		;
	}

	/**
	 * @param MailMessage[] $messages
	 * @return MailMessage[]
	 */
	public function enrichMessages(array $messages, int $userId): array
	{
		$targets = [];
		foreach ($messages as $message)
		{
			if (($message->mailboxId ?? 0) > 0 && ($message->id ?? 0) > 0)
			{
				$targets[] = ['mailboxId' => $message->mailboxId, 'messageId' => $message->id];
			}
		}

		$labels = $this->load($targets, $userId);
		foreach ($messages as $message)
		{
			$mailboxId = $message->mailboxId ?? 0;
			$messageId = $message->id ?? 0;
			$message->labels = ($mailboxId > 0 && $messageId > 0)
				? ($labels[$mailboxId][$messageId] ?? [])
				: []
			;
		}

		return $messages;
	}

	/**
	 * Adds labels of the representative message to every grouped row.
	 */
	public function enrichConversationRows(array $items, int $userId, int $mailboxId): array
	{
		$targets = [];
		foreach ($items as $item)
		{
			$messageId = $this->representativeMessageId($item);
			if ($messageId > 0)
			{
				$targets[] = ['mailboxId' => $mailboxId, 'messageId' => $messageId];
			}
		}

		$labels = $this->load($targets, $userId);
		foreach ($items as &$item)
		{
			$messageId = $this->representativeMessageId($item);
			$item['labels'] = $labels[$mailboxId][$messageId] ?? [];
			if (is_array($item['message'] ?? null))
			{
				$item['message']['labels'] = $item['labels'];
			}
		}
		unset($item);

		return $items;
	}

	/**
	 * @param array<int, array{mailboxId: int, messageId: int}> $targets
	 * @return array<int, array<int, array<int, array{id: int, name: string, color: string, mailboxId: int}>>>
	 */
	private function load(array $targets, int $userId): array
	{
		if ($userId <= 0 || $targets === [])
		{
			return [];
		}

		$requested = [];
		foreach ($targets as $target)
		{
			$requested[$target['mailboxId']][$target['messageId']] = true;
		}

		$bindings = ($this->bindingsLoader)(
			array_map('intval', array_keys($requested)),
			array_values(array_unique(array_column($targets, 'messageId'))),
			$userId,
		);
		if ($bindings === [])
		{
			return [];
		}

		$bound = [];
		$labelIds = [];
		foreach ($bindings as $binding)
		{
			$mailboxId = (int)($binding['MAILBOX_ID'] ?? 0);
			$messageId = (int)($binding['MESSAGE_ID'] ?? 0);
			$labelId = (int)($binding['LABEL_ID'] ?? 0);
			if ($labelId > 0 && isset($requested[$mailboxId][$messageId]))
			{
				$bound[$mailboxId][$messageId][$labelId] = true;
				$labelIds[$labelId] = true;
			}
		}

		if ($labelIds === [])
		{
			return [];
		}

		$labels = ($this->labelsLoader)($userId, array_map('intval', array_keys($labelIds)));
		$result = [];
		foreach ($labels as $label)
		{
			$labelId = (int)($label['ID'] ?? 0);
			$scope = (int)($label['MAILBOX_ID'] ?? 0);
			$name = (string)($label['NAME'] ?? '');
			if ($labelId <= 0 || $name === '')
			{
				continue;
			}

			foreach ($bound as $mailboxId => $messages)
			{
				if ($scope !== 0 && $scope !== $mailboxId)
				{
					continue;
				}
				foreach ($messages as $messageId => $ids)
				{
					if (isset($ids[$labelId]))
					{
						$result[$mailboxId][$messageId][] = [
							'id' => $labelId,
							'name' => $name,
							'color' => ($this->colorResolver)($label['COLOR'] ?? null),
							'mailboxId' => $scope,
						];
					}
				}
			}
		}

		return $result;
	}

	private function representativeMessageId(array $item): int
	{
		return (int)($item['representativeMessageId'] ?? $item['message']['id'] ?? 0);
	}
}
