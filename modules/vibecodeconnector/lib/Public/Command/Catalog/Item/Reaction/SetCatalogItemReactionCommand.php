<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\Reaction;

use Bitrix\Main;
use Bitrix\Vibecodeconnector\Internal\Exception\CatalogItemNotFoundException;

final class SetCatalogItemReactionCommand extends Main\Command\AbstractCommand
{
	private readonly SetCatalogItemReactionCommandHandler $handler;

	public function __construct(
		public readonly int $userId,
		public readonly int $catalogItemId,
		public readonly bool $selected,
		?SetCatalogItemReactionCommandHandler $handler = null,
	)
	{
		$this->handler = $handler ?? new SetCatalogItemReactionCommandHandler();
	}

	protected function execute(): Main\Result
	{
		try
		{
			$state = ($this->handler)($this);
		}
		catch (\Throwable $exception)
		{
			$code = match (true)
			{
				$exception instanceof CatalogItemNotFoundException => 'ITEM_NOT_FOUND',
				$exception instanceof Main\AccessDeniedException => 'ACCESS_DENIED',
				default => 'REACTION_SAVE_FAILED',
			};

			$message = match ($code)
			{
				'ITEM_NOT_FOUND' => 'Catalog item not found',
				'ACCESS_DENIED' => 'Access denied',
				default => 'Could not save the reaction',
			};

			return (new Main\Result())->addError(new Main\Error($message, $code));
		}

		return (new Main\Result())->setData(['catalogItemId' => $this->catalogItemId] + $state);
	}
}
