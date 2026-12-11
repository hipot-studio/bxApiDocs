<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Marketplace;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class SendTrialNotificationCommand extends AbstractCommand
{
	public const ACTIVATION = 'activation';
	public const REMINDER = 'reminder';

	/**
	 * Creates a request to send an activation or reminder notification.
	 *
	 * @param string $type
	 */
	public function __construct(public readonly string $type)
	{
		if (!in_array($type, [self::ACTIVATION, self::REMINDER], true))
		{
			throw new \InvalidArgumentException('Unsupported marketplace trial notification type.');
		}
	}

	protected function execute(): Result
	{
		$result = new Result();
		try
		{
			(new SendTrialNotificationCommandHandler())($this);
		}
		catch (\Throwable $exception)
		{
			$result->addError(new Error($exception->getMessage(), $exception->getCode()));
		}

		return $result;
	}

	/**
	 * Returns the notification type.
	 *
	 * @return array
	 */
	public function toArray(): array
	{
		return ['type' => $this->type];
	}
}
