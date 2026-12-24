<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Auth;

use Bitrix\Main;
use Bitrix\Rest\Internal\Repository;
use Bitrix\Rest\Internal\Service\Admission\AdmissionCheck;
use Bitrix\Rest\Internal\Service\Admission\AdmissionOutcomeDto;
use Bitrix\Rest\Internal\Service\Admission\LiftedDenialDto;
use Bitrix\Rest\Public\Dto\Auth\AdmissionDto;

class AuthorizeUserCommandHandler
{
	protected Repository\Auth\AuthorizationRepository $repo;
	protected bool $needToLog = true;
	protected \CUser $userAuthorizer;

	public function __construct(
		?Repository\Auth\AuthorizationRepository $repo = null,
		?bool $needToLog = null,
		?\CUser $userAuthorizer = null,
	)
	{
		$this->repo = $repo ?? new Repository\Auth\AuthorizationRepository();
		$this->needToLog = $needToLog ?? Main\Config\Option::get('main', 'event_log_login_success', 'N') === 'Y';
		if ($userAuthorizer)
		{
			$this->userAuthorizer = $userAuthorizer;
		}
		else
		{
			global $USER;

			if (!is_object($USER))
			{
				throw new Main\ObjectNotFoundException('user object not found');
			}

			$this->userAuthorizer = $USER;
		}
	}

	public function __invoke(AuthorizeUserCommand $command): void
	{
		$userId = $command->userId;
		$applicationType = (string)($command->applicationType ?? 'undefined');
		$applicationId = (int)$command->applicationId;
		$currentHour = $command->timePeriod ?? new Main\Type\DateTime(date('Y-m-d H'), 'Y-m-d H');

		if (($userId <= 0 || $this->userAuthorizer->Authorize($userId, false, false, $applicationId)))
		{
			setSessionExpired(true);

			if ($this->needToLog)
			{
				$this->repo->saveAuthorization(
					$userId,
					$applicationType,
					$applicationId,
					$currentHour,
					$this->makeInternalAdmission($command->admission),
				);
			}
		}
		else
		{
			throw new Main\AccessDeniedException();
		}
	}

	private function makeInternalAdmission(?AdmissionDto $admission): ?AdmissionOutcomeDto
	{
		if ($admission === null)
		{
			return null;
		}

		$liftedDenials = [];
		foreach ($admission->liftedDenials as $denial)
		{
			$liftedDenials[] = new LiftedDenialDto(
				AdmissionCheck::from($denial->deniedBy),
				$denial->reason,
				$denial->module,
			);
		}

		$verdict = $admission->verdict === null ? null : AdmissionCheck::from($admission->verdict);

		return new AdmissionOutcomeDto($verdict, $liftedDenials);
	}
}
