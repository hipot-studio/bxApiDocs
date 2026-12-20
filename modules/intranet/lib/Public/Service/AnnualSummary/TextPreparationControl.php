<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Service\AnnualSummary;

use Bitrix\Intranet\Public\Command\AnnualSummary\PrepareUserTextChoicesCommand;
use Bitrix\Intranet\Public\Provider\AnnualSummary\GenerationUserProvider;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\SystemException;

final class TextPreparationControl
{
	public function regenerateForUser(int $userId): void
	{
		(new AdminAccess())->assertAllowed();
		if ($userId <= 0 || $userId > 2147483647)
		{
			throw new ArgumentException('User ID must be a positive int32.', 'userId');
		}

		if ((new UserRepository())->getUserById($userId) === null)
		{
			throw new ObjectNotFoundException('User is unavailable.');
		}

		$provider = new GenerationUserProvider();
		$summaries = $provider->getSummaries($userId);
		if ($provider->getTop($summaries, $provider->getThresholds())->empty())
		{
			throw new SystemException('Annual summary has no eligible metrics.');
		}

		if (!(new PrepareUserTextChoicesCommand($userId))->run()->isSuccess())
		{
			throw new SystemException('Annual summary texts could not be prepared.');
		}
	}
}
