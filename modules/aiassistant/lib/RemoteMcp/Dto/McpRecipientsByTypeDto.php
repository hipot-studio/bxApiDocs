<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;

class McpRecipientsByTypeDto
{
	/**
	 * @var McpAuthSharingDto[]
	 */
	public array $users = [];

	/**
	 * @var McpAuthSharingDto[]
	 */
	public array $departments = [];

	/**
	 * @var McpAuthSharingDto[]
	 */
	public array $others = [];

	public static function createFromCollection(McpAuthSharingCollection $collection): self
	{
		$instance = new self();

		foreach ($collection as $recipient)
		{
			if ($recipient->entityType === SharingEntityType::User)
			{
				$instance->users[] = $recipient;
				continue;
			}

			if ($recipient->entityType === SharingEntityType::Department)
			{
				$instance->departments[] = $recipient;
				continue;
			}

			$instance->others[] = $recipient;
		}

		return $instance;
	}
}