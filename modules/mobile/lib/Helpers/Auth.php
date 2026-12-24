<?php

namespace Bitrix\Mobile\Helpers;

use Bitrix\Intranet\Public\Service\OtpSettingsService;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Security\Mfa\Otp;
use Bitrix\Security\Mfa\OtpType;
use CBitrix24;

class Auth
{
	public static function getOtpSocketConfig($config): array
	{
		$result = [
			'jsonRpc' => false,
			'url' => null,
		];

		$isJsonRpc = (isset($config['server']['version']) && $config['server']['version'] >= 5);
		$request = Context::getCurrent()->getRequest();
		$isSecure = $request->isHttps();
		$path = $isSecure ? $config['server']['websocket_secure'] : $config['server']['websocket'];
		if ($path)
		{
			if (isset($config['jwt']) && is_string($config['jwt']) && $config['jwt'] !== '')
			{
				$path = $path . '?token=' . $config['jwt'];
			}
			else
			{
				$channels = [];
				if (isset($config['channels']) && is_array($config['channels']))
				{
					foreach ($config['channels'] as $type => $channel)
					{
						if (!isset($channel['id']))
						{
							continue;
						}
						$channels[] = $channel['id'];
					}
				}

				$path = $path . '?CHANNEL_ID=' . urlencode(implode('/', $channels));
			}

			if (isset($config['server']['mode']) && $config['server']['mode'] === "shared" && isset($config['clientId']))
			{
				$path = $path . "&clientId=" . $config['clientId'];
			}

			if ($isJsonRpc)
			{
				$path = $path . "&jsonRpc=true";
			}
			else
			{
				$path = $path . "&binaryMode=true";
			}

			$result['jsonRpc'] = $isJsonRpc;
			$result['url'] = $path;
		}

		return $result;
	}

	public static function handleSecurityData(): array
	{
		global $APPLICATION, $USER;

		$userData = Context::getCurrent()->getServer()->parseAuthRequest();
		$login = $userData["basic"]["username"];
		if (!$login)
		{
			$login = $_REQUEST["USER_LOGIN"] ?? '';
		}

		if ($USER->isAuthorized() || !$login)
		{
			return [];
		}

		$result = [];

		if (Loader::includeModule('bitrix24') && ($captchaInfo = CBitrix24::getStoredCaptcha()))
		{
			if (($captchaInfo['captchaContract'] ?? null) === 'web_proof_v1')
			{
				return self::getWebProofCaptchaData($captchaInfo);
			}
			else
			{
				$result["captchaCode"] = $captchaInfo["captchaCode"];
				$result["captchaURL"] = $captchaInfo["captchaURL"];
			}
		}
		elseif ($APPLICATION->NeedCAPTHAForLogin($login))
		{
			$result["captchaCode"] = $APPLICATION->CaptchaGetCode();
		}

		//is recovery code was sent
		$didUserSendRecoveryCode = isset($_POST["USER_OTP"]) && isset($_POST["TYPE"]) && $_POST["TYPE"] == 'OTP';
		if ($didUserSendRecoveryCode)
		{
			if (!$result["captchaCode"])
			{
				$result["error"] = ['message' => "Failed to authorize with OTP.", 'code' => 'WRONG_OTP'];
			}
		}
		else
		{
			if (Loader::includeModule("security") && Otp::isOtpRequired())
			{
				$result["needOtp"] = true;
				if ($otpParams = Otp::getDeferredParams())
				{
					$result["otpType"] = $otpParams['OTP_TYPE'];
					$result["otpRequiredByMandatory"] = Otp::isOtpRequiredByMandatory();

					$portalUserId = self::resolvePortalUserId($otpParams);
					if ($portalUserId !== null)
					{
						$result['userId'] = $portalUserId;
					}
				}


				/**
				 * @var ?OtpSettingsService $otpService
				 */
				$otpService = null;
				$serviceLocator = \Bitrix\Main\DI\ServiceLocator::getInstance();

				if (
					Loader::includeModule('intranet')
					&& $serviceLocator->has('intranet.service.settings.otp')
				)
				{
					$otpService = $serviceLocator->get('intranet.service.settings.otp');
				}

				if (
					$otpService
					&& ($otpParams['OTP_TYPE'] ?? null) === OtpType::Push->value
				)
				{
					$userId = self::resolvePortalUserId($otpParams);
					if ($userId !== null)
					{
						$result['canLoginBySms'] = $otpService->canLoginBySms($userId);
						$result['canLoginByEmail'] = $otpService->canLoginByEmail($userId);
					}
					$result['canUseRecoveryCodes'] = $otpService->isRecoveryCodesEnabled();
				}

				if (
					$otpService
					&& $otpService->isMessengerConfirmOffered((int)$APPLICATION->GetPageProperty('api_version'))
				)
				{
					$portalUserId = self::resolvePortalUserId(is_array($otpParams) ? $otpParams : []);
					$result['canUseMessengerConfirm'] =
						$portalUserId !== null && $otpService->canUseMessengerConfirm($portalUserId)
					;
				}
			}
		}

		return $result;
	}

	private static function getWebProofCaptchaData(array $captchaInfo): array
	{
		$captchaUrl = $captchaInfo['captchaURL'] ?? null;
		if (
			($captchaInfo['error'] ?? null) !== 'CAPTCHA_REQUIRED'
			|| ($captchaInfo['captchaTarget'] ?? null) !== 'portal.checkout'
			|| !is_string($captchaInfo['challengeId'] ?? null)
			|| $captchaInfo['challengeId'] === ''
			|| !is_string($captchaUrl)
			|| filter_var($captchaUrl, FILTER_VALIDATE_URL) === false
			|| parse_url($captchaUrl, PHP_URL_SCHEME) !== 'https'
			|| !is_int($captchaInfo['expiresAt'] ?? null)
			|| $captchaInfo['expiresAt'] <= 0
		)
		{
			return [];
		}

		$result = [
			'error' => $captchaInfo['error'],
			'captchaContract' => $captchaInfo['captchaContract'],
			'captchaTarget' => $captchaInfo['captchaTarget'],
			'challengeId' => $captchaInfo['challengeId'],
			'captchaURL' => $captchaInfo['captchaURL'],
			'expiresAt' => $captchaInfo['expiresAt'],
		];
		if (
			isset($captchaInfo['provider_type'])
			&& is_string($captchaInfo['provider_type'])
			&& in_array($captchaInfo['provider_type'], ['bitrix', 'google', 'yandex'], true)
		)
		{
			$result['provider_type'] = $captchaInfo['provider_type'];
		}

		return $result;
	}

	public static function isTrustedOtpDevice(mixed $appUuid, Otp $otp): bool
	{
		if (!is_string($appUuid) || $appUuid === '')
		{
			return false;
		}

		$deviceId = self::getTrustedOtpDeviceId($otp);
		if ($deviceId === null)
		{
			return false;
		}

		return strtoupper($appUuid) === strtoupper($deviceId);
	}

	public static function hasTrustedOtpDevice(Otp $otp): bool
	{
		return self::getTrustedOtpDeviceId($otp) !== null;
	}

	private static function getTrustedOtpDeviceId(Otp $otp): ?string
	{
		if (!$otp->isActivated() || $otp->getType() !== OtpType::Push)
		{
			return null;
		}

		$deviceId = $otp->getInitParams()['deviceInfo']['id'] ?? null;
		if (!is_string($deviceId) || $deviceId === '')
		{
			return null;
		}

		return $deviceId;
	}

	private static function resolvePortalUserId(array $otpParams): ?int
	{
		$userId = (int)($otpParams['USER_ID'] ?? 0);

		return $userId > 0 ? $userId : null;
	}
}
