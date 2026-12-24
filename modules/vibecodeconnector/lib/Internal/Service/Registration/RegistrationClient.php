<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Registration;

use Bitrix\Vibecodeconnector\Internal\Exception\RegistrationFailedException;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\AbstractMicroserviceClient;

final class RegistrationClient extends AbstractMicroserviceClient
{
	private const ACTION_REGISTER = 'register';
	private const ACTION_UNREGISTER = 'unregister';
	private const SOURCE_COWORK = 'cowork';

	public function register(bool $fromCowork = false): RegistrationResponse
	{
		$result = $this->performRequest(
			self::ACTION_REGISTER,
			$fromCowork ? ['source' => self::SOURCE_COWORK] : [],
		);
		if (!$result->isSuccess())
		{
			$first = $result->getErrors()[0] ?? null;

			throw new RegistrationFailedException(
				'Registration failed: ' . implode('; ', $result->getErrorMessages()),
				$first?->getCode() !== null ? (string)$first->getCode() : null,
			);
		}

		return RegistrationResponse::fromData($result->getData());
	}

	public function unregister(string $iss): void
	{
		if ($iss === '')
		{
			throw new RegistrationFailedException('iss must not be empty', 'ISS_REQUIRED');
		}

		$parameters = [
			'iss' => $iss,
		];

		$result = $this->performRequest(self::ACTION_UNREGISTER, $parameters);
		if (!$result->isSuccess())
		{
			$errors = $result->getErrors();
			$first = $errors[0] ?? null;

			throw new RegistrationFailedException(
				'Unregister failed: ' . implode('; ', $result->getErrorMessages()),
				$first?->getCode() !== null ? (string)$first->getCode() : null,
			);
		}
	}
}
