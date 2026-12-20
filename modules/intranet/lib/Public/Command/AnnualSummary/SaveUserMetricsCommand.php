<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\Result;

final class SaveUserMetricsCommand extends AbstractCommand
{
	public function __construct(
		public readonly int $userId,
		public readonly array $values,
	)
	{
	}

	protected function execute(): Result
	{
		try
		{
			(new SaveUserMetricsCommandHandler())($this);

			return new Result();
		}
		catch (AccessDeniedException)
		{
			return (new Result())->addError(new Error('Access denied.', 'ACCESS_DENIED'));
		}
		catch (ArgumentException | ObjectNotFoundException $exception)
		{
			return (new Result())->addError(new Error($exception->getMessage(), 'INVALID_METRICS'));
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('Annual summary metrics could not be saved.', 'METRICS_SAVE_FAILED'));
		}
	}
}
