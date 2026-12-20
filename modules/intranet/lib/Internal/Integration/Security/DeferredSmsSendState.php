<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Security;

use Bitrix\Intranet\Contract\Repository\UserRepository as UserRepositoryContract;
use Bitrix\Intranet\Entity\User;
use Bitrix\Intranet\Internal\Entity\Otp\SmsSendBinding;
use Bitrix\Intranet\Internal\Entity\Otp\SmsSendResult;
use Bitrix\Intranet\Internal\Entity\Otp\SmsSendState;
use Bitrix\Intranet\Internal\Service\Otp\SmsSendOutcomeResolver;
use Bitrix\Intranet\Repository\UserRepository;

final class DeferredSmsSendState
{
	private readonly DeferredLoginAttempt $attempt;
	private readonly UserRepositoryContract $userRepository;
	private readonly DeferredSmsSendStateRepository $stateRepository;
	private readonly SmsSendOutcomeResolver $outcomeResolver;

	public function __construct(
		?DeferredLoginAttempt $attempt = null,
		?UserRepositoryContract $userRepository = null,
		?DeferredSmsSendStateRepository $stateRepository = null,
		?SmsSendOutcomeResolver $outcomeResolver = null,
	)
	{
		$this->attempt = $attempt ?? new DeferredLoginAttempt();
		$this->userRepository = $userRepository ?? new UserRepository();
		$this->stateRepository = $stateRepository ?? new DeferredSmsSendStateRepository();
		$this->outcomeResolver = $outcomeResolver ?? new SmsSendOutcomeResolver();
	}

	/**
	 * Binds the SMS about to be sent to the current login attempt. Call it before sending.
	 */
	public function capture(): ?SmsSendBinding
	{
		if ($this->attempt->claimId() === '')
		{
			return null;
		}

		$user = $this->userRepository->getUserById($this->attempt->getUserId());

		return $user === null ? null : $this->getBinding($user);
	}

	public function read(User $user): ?SmsSendState
	{
		$binding = $this->getBinding($user);

		return $binding === null ? null : $this->stateRepository->find($binding);
	}

	/**
	 * Remembers how the send has ended, unless the attempt or the phone has changed since capture().
	 */
	public function record(SmsSendBinding $binding, SmsSendResult $result): void
	{
		$userId = $this->attempt->getUserId();
		if ($userId !== $binding->userId || $this->attempt->getId() !== $binding->attemptId)
		{
			return;
		}

		$user = $this->userRepository->getUserById($userId);
		if ($user === null || $this->getBinding($user)?->equals($binding) !== true)
		{
			return;
		}

		$this->stateRepository->save(
			$binding,
			$this->outcomeResolver->resolve($result, $this->stateRepository->find($binding)),
		);
	}

	private function getBinding(User $user): ?SmsSendBinding
	{
		$userId = $this->attempt->getUserId();
		$attemptId = $this->attempt->getId();
		$phone = $user->getAuthPhoneNumber();
		if ($userId <= 0 || $userId !== $user->getId() || $attemptId === '' || !$phone)
		{
			return null;
		}

		return new SmsSendBinding($userId, $attemptId, hash('sha256', $phone));
	}
}
