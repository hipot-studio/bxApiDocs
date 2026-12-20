<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\Otp;

use Bitrix\Intranet\Internal\Entity\Otp\SmsSendResult;
use Bitrix\Intranet\Internal\Entity\Otp\SmsSendState;
use Bitrix\Intranet\Internal\Enum\Otp\SmsSendOutcome;

final class SmsSendOutcomeResolver
{
	public function resolve(SmsSendResult $result, ?SmsSendState $previous): SmsSendState
	{
		$outcome = $result->isSent ? SmsSendOutcome::Sent : SmsSendOutcome::Failed;
		// A request refused by the resend limit sends nothing, so it tells nothing new about the last SMS.
		if ($result->isTimeout && $previous !== null)
		{
			$outcome = $previous->outcome;
		}

		return new SmsSendState($outcome, $result->resendAt ?? $previous?->resendAt);
	}
}
