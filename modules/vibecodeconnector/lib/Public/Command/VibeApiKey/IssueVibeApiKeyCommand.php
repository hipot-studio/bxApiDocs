<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\VibeApiKey;

use Bitrix\Main;
use Bitrix\Main\Validation\Rule;

final class IssueVibeApiKeyCommand extends Main\Command\AbstractCommand
{
	public function __construct(
		#[Rule\PositiveNumber]
		public readonly int $userId,
		#[Rule\NotEmpty]
		public readonly string $consumer,
		#[\SensitiveParameter]
		public readonly string $rejectedApiKey = '',
	)
	{
	}

	protected function execute(): Main\Result
	{
		return (new IssueVibeApiKeyCommandHandler())($this);
	}
}
