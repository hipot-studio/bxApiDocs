<?php

namespace Bitrix\Seo\Checkout\Services;

use Bitrix\Main\Config\Option;
use Bitrix\Seo\Checkout\BaseApiObject;
use Bitrix\Seo\Checkout\Response;
use Bitrix\Seo\Checkout\Service;
use Bitrix\Seo\Service as SeoService;

/**
 * Sber B2B account on the portal side: organization profile from Sber Business ID,
 * the payee account chosen by the administrator and SBP B2B link operations via seoproxy.
 */
class AccountSberB2b extends BaseApiObject
{
	public const TYPE_CODE = 'sberb2b';

	private const OPTION_MODULE = 'seo';
	private const OPTION_SELECTED_ACCOUNT = 'sberb2b_selected_account';
	private const OPTION_REAUTH_REQUIRED = 'sberb2b_reauth_required';
	private const CURRENCY_CODE_RUB = '810';

	public static function getService(): Service
	{
		return Service::getInstance();
	}

	/**
	 * Organization profile stored by seoproxy after the Sber Business ID sign-in.
	 */
	public function getProfile(): ?array
	{
		$auth = SeoService::getAuth(Service::getEngineCode(self::TYPE_CODE));
		$user = is_array($auth) && is_array($auth['user'] ?? null) ? $auth['user'] : [];
		if (empty($user['inn']))
		{
			return null;
		}

		$accounts = [];
		foreach ($user['accounts'] ?? [] as $account)
		{
			// An SBP B2B link is paid in rubles: accounts in other currencies (code in positions 6-8) are skipped.
			if (is_array($account) && !empty($account['number']) && self::isRubleAccount((string)$account['number']))
			{
				$accounts[] = [
					'NUMBER' => (string)$account['number'],
					'BIC' => (string)($account['bic'] ?? ''),
					'CORR_NUMBER' => (string)($account['corr_number'] ?? ''),
				];
			}
		}

		return [
			'ID' => (string)($user['id'] ?? $user['inn']),
			'TITLE' => (string)(($user['name'] ?? '') ?: ($user['full_name'] ?? '')),
			'INN' => (string)$user['inn'],
			'KPP' => (string)($user['kpp'] ?? ''),
			'ACCOUNTS' => $accounts,
			'SELECTED_ACCOUNT' => static::getSelectedAccount(),
		];
	}

	/**
	 * The sign-in is stored at seoproxy, but it came without an organization profile.
	 * An unavailable client info is not a missing profile: the sign-in may still be valid.
	 */
	public static function isProfileMissing(): bool
	{
		$auth = SeoService::getAuth(Service::getEngineCode(self::TYPE_CODE));
		if (!is_array($auth) || $auth === [])
		{
			return false;
		}

		$user = is_array($auth['user'] ?? null) ? $auth['user'] : [];

		return empty($user['inn']);
	}

	public static function getSelectedAccount(): string
	{
		return (string)Option::get(self::OPTION_MODULE, self::OPTION_SELECTED_ACCOUNT, '');
	}

	public static function setSelectedAccount(string $account): void
	{
		Option::set(self::OPTION_MODULE, self::OPTION_SELECTED_ACCOUNT, preg_replace('/\D/', '', $account));
	}

	/**
	 * Sber Business ID authorization is no longer valid: links cannot be created until the user signs in again.
	 */
	public static function isReauthRequired(): bool
	{
		return Option::get(self::OPTION_MODULE, self::OPTION_REAUTH_REQUIRED, 'N') === 'Y';
	}

	public static function markReauthRequired(): void
	{
		Option::set(self::OPTION_MODULE, self::OPTION_REAUTH_REQUIRED, 'Y');
	}

	private static function clearReauthRequired(): void
	{
		Option::delete(self::OPTION_MODULE, ['name' => self::OPTION_REAUTH_REQUIRED]);
	}

	/**
	 * Reloads the organization profile and accounts from Sber Business ID by the current client token.
	 */
	public function refreshProfile(): Response
	{
		$response = $this->send('profile.refresh');
		SeoService::clearClientsCache(Service::getEngineCode(self::TYPE_CODE));

		if ($response->isSuccess())
		{
			static::clearReauthRequired();
		}

		return $response;
	}

	public function createPaymentLink(array $linkData): Response
	{
		return $this->send('link.create', ['linkData' => $linkData]);
	}

	public function getTransactionList(string $linkId): Response
	{
		return $this->send('link.transactions', ['linkId' => $linkId]);
	}

	private static function isRubleAccount(string $number): bool
	{
		return strlen($number) < 8 || substr($number, 5, 3) === self::CURRENCY_CODE_RUB;
	}

	public static function removeAuth(): void
	{
		static::getService()->getAuthAdapter(self::TYPE_CODE)->removeAuth();
		Option::delete(self::OPTION_MODULE, ['name' => self::OPTION_SELECTED_ACCOUNT]);
		static::clearReauthRequired();
	}

	private function send(string $methodName, array $parameters = []): Response
	{
		$response = $this->getRequest()->send([
			'methodName' => $methodName,
			'parameters' => $parameters,
		]);

		if (
			$response instanceof ResponseSberb2b
			&& $response->getErrorCode() === ResponseSberb2b::ERROR_REAUTH_REQUIRED
		)
		{
			static::markReauthRequired();
		}

		return $response;
	}
}
