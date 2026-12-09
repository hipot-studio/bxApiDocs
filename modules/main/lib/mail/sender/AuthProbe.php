<?php

declare(strict_types=1);

namespace Bitrix\Main\Mail\Sender;

use Bitrix\Main\Mail\Context;
use Bitrix\Main\Mail\Smtp\Config;

class AuthProbe
{
	public function afterDirectRobotSend(Context $context): void
	{
		if (!$context->consumeDirectRobotAuthProbe())
		{
			return;
		}

		try
		{
			$selection = $context->getSelectedSmtp();
			if (
				$selection === null
				|| !is_int($selection['senderId'] ?? null)
				|| !is_string($selection['generation'] ?? null)
				|| !($selection['config'] ?? null) instanceof Config
			)
			{
				return;
			}

			$recorder = $this->createRecorder();
			$order = $recorder->reserve($selection['senderId'], $selection['generation']);
			if ($order === null)
			{
				return;
			}

			$outcome = $selection['config']->checkAuthOutcome(2);
			$recorder->record($selection['senderId'], $selection['generation'], $order, $outcome);
		}
		catch (\Throwable)
		{
			// Diagnostic failures must not affect the sent message.
		}
	}

	protected function createRecorder(): AuthStateRecorder
	{
		return new AuthStateRecorder();
	}
}
