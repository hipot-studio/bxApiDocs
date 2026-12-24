<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Application;

use Bitrix\Main;

class RenamePersonalAppCommand extends Main\Command\AbstractCommand
{
	public function __construct(
		public readonly int $userId,
		public readonly string $clientId,
		public readonly ?string $title,
		public readonly array $menuTitles = [],
	)
	{
	}

	protected function execute(): Main\Result
	{
		$result = new Main\Result();
		$result->setData([(new RenamePersonalAppCommandHandler())($this)]);

		return $result;
	}

	public function toArray(): array
	{
		return [
			'userId' => $this->userId,
			'clientId' => $this->clientId,
			'title' => $this->title,
			'menuTitles' => $this->menuTitles,
		];
	}
}
