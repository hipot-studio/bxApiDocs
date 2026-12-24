<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\MessageView\AvatarManager;

// Sender photos are scoped to a message, mailbox and mailbox address, not just the sender address.
final class AvatarConfigLoader
{
	public function __construct(
		private readonly AvatarManager $avatarManager,
	)
	{
	}

	/**
	 * @param array[] $rows rows of the details query of the list, or address fields of letters read alike
	 * @return array Result of AvatarManager::getAvatarParamsFromMessagesHeaders()
	 */
	public function load(array $rows): array
	{
		$messages = [];
		foreach ($rows as $row)
		{
			$messages[] = [
				'ID' => (int)($row['MESSAGE_ID'] ?? 0),
				'MAILBOX_ID' => (int)($row['MAILBOX_ID'] ?? 0),
				'__email' => (string)($row['MAILBOX_EMAIL'] ?? ''),
				'__access_level' => 1,
				'FIELD_FROM' => (string)($row['FIELD_FROM'] ?? ''),
				'FIELD_TO' => (string)($row['FIELD_TO'] ?? ''),
				'FIELD_CC' => (string)($row['FIELD_CC'] ?? ''),
				'FIELD_BCC' => (string)($row['FIELD_BCC'] ?? ''),
			];
		}

		return $this->avatarManager->getAvatarParamsFromMessagesHeaders($messages);
	}
}
