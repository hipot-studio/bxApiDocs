<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Consistency;

use Bitrix\Tasks\Internals\Log\LogFacade;
use Closure;
use Throwable;

class PostCommitActionCollection
{
	/** @var Closure[] */
	private array $actions = [];

	public function add(Closure $action): void
	{
		$this->actions[] = $action;
	}

	public function execute(): void
	{
		foreach ($this->actions as $action)
		{
			try
			{
				$action();
			}
			catch (Throwable $throwable)
			{
				LogFacade::logThrowable($throwable);
			}
		}

		$this->actions = [];
	}
}
