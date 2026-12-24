<?php

namespace Bitrix\Mobile\Controller;

use Bitrix\Intranet\Public\Enum\Otp\MessengerConfirmationTransport;
use Bitrix\Intranet\Public\Service\Otp\MessengerConfirmationEndpoint;
use Bitrix\Main\Engine\ActionFilter\Authentication;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Security\Controller\PushOtp;
use Bitrix\Security\Mfa\Otp;
use Bitrix\Security\Mfa\OtpType;

class Auth extends Controller
{
	// The domain constant lives in intranet, which may be absent: this branch reports the very fact of it.
	private const ERROR_UNAVAILABLE = 'unavailable';

	public function sendOtpRequestAction(): array
	{
		$result = [];
		if (Loader::includeModule("security") && Otp::isOtpRequired())
		{
			$otpParams = Otp::getDeferredParams();
			$result["otpType"] = $otpParams['OTP_TYPE'];

			if (empty($otpParams['OTP_TYPE']))
			{
				$this->addError(new Error(0, "OTP type is not specified"));
			}
			elseif ($otpParams['OTP_TYPE'] !== OtpType::Push->value)
			{
				$this->addError(new Error(1, "Wrong OTP type"));
			}
			else
			{
				$config = PushOtp::getPullConfig();
				$controller = new PushOtp();
				if ($controller->sendMobilePushAction($config['channelTag']) === null)
				{
					foreach ($controller->getErrors() as $error)
					{
						$this->addError($error);
					}
				}
				else
				{
					$result['otpSocketConfig'] = \Bitrix\Mobile\Helpers\Auth::getOtpSocketConfig($config['pullConfig']);
					$result["otpDevice"] = $otpParams['DEVICE_INFO'] ?? null;
				}
			}
		}
		else
		{
			$this->addError(new Error(2, "OTP is not required"));
		}

		return $result;
	}

	public function sendMessengerConfirmationRequestAction(): ?array
	{
		$endpoint = $this->getMessengerConfirmationEndpoint();

		return $endpoint === null ? null : $this->respondMessengerConfirmation($endpoint->createRequest());
	}

	public function getMessengerConfirmationRequestStatusAction(string $requestId): ?array
	{
		$endpoint = $this->getMessengerConfirmationEndpoint();

		return $endpoint === null ? null : $this->respondMessengerConfirmation($endpoint->readStatus($requestId));
	}

	public function cancelMessengerConfirmationRequestAction(string $requestId): ?array
	{
		$endpoint = $this->getMessengerConfirmationEndpoint();

		return $endpoint === null ? null : $this->respondMessengerConfirmation($endpoint->cancel($requestId));
	}

	public
	function configureActions()
	{
		$messengerConfirmation = [
			'-prefilters' => [
				Authentication::class,
				HttpMethod::class,
			],
			'+prefilters' => [
				new HttpMethod([HttpMethod::METHOD_POST]),
			],
		];

		return [
			'sendOtpRequest' => [
				'-prefilters' => [
					Authentication::class,
				],
			],
			'sendMessengerConfirmationRequest' => $messengerConfirmation,
			'getMessengerConfirmationRequestStatus' => $messengerConfirmation,
			'cancelMessengerConfirmationRequest' => $messengerConfirmation,
		];
	}

	private function getMessengerConfirmationEndpoint(): ?MessengerConfirmationEndpoint
	{
		if (!Loader::includeModule('intranet'))
		{
			$this->addError(new Error('Messenger confirmation is not available.', self::ERROR_UNAVAILABLE));

			return null;
		}

		return new MessengerConfirmationEndpoint(MessengerConfirmationTransport::Mobile->getSessionKey());
	}

	private function respondMessengerConfirmation(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}
}
