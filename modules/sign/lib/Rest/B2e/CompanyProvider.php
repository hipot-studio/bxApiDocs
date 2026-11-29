<?php

namespace Bitrix\Sign\Rest\B2e;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Translation;
use Bitrix\Rest\AccessException;
use Bitrix\Rest\APAuth\Auth as ApAuth;
use Bitrix\Rest\AuthTypeException;
use Bitrix\Rest\Exceptions\ObjectNotFoundException;
use Bitrix\Rest\Oauth\Auth as OauthAuth;
use Bitrix\Rest\RestException;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Operation\GetRegisteredCompanies;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\ProviderCode;
use Bitrix\Sign\Item\Integration\Crm\MyCompany;
use Bitrix\Sign\Item\Integration\Crm\MyCompanyCollection;
use Bitrix\Sign\Service\Integration\Crm\MyCompanyService;
use Bitrix\Main;
use CRestServer;
use CRestUtil;
use IRestService;

Loader::includeModule('rest');

final class CompanyProvider extends IRestService
{
	public const LIMIT = 100;
	public const LIMIT_MAX = 1000;

	private const DEFAULT_LANGUAGE = 'en';

	/** The authorization types the method serves; any other one is denied. */
	private const ALLOWED_AUTH_TYPES = [OauthAuth::AUTH_TYPE, ApAuth::AUTH_TYPE];

	public static function onRestServiceBuildDescription(): array
	{
		return [
			'sign.b2e' => [
				'sign.b2e.company.provider.list' => ['callback' => [self::class, 'list'], 'options' => []],
			],
		];
	}

	/**
	 * @param array $query Input parameters ($_GET, $_POST).
	 * @param int $start (int)$query['start']
	 * @param CRestServer $restServer REST server.
	 *
	 * @throws AccessException
	 * @throws RestException
	 */
	public static function list(array $query, $start, CRestServer $restServer): array
	{
		self::checkAuth($restServer);
		self::checkAccess(['sign.b2e', 'crm'], $restServer);
		self::checkAccessToActions([
			ActionDictionary::ACTION_B2E_DOCUMENT_ADD,
		]);

		$companyUuid = self::getStringParameter($query, 'companyUuid');
		$companyCrmId = self::getIntParameter($query, 'companyCrmId', 0, minValue: 0);

		if (!$companyUuid && !$companyCrmId)
		{
			throw new RestException("Parameter 'companyUuid' or 'companyCrmId' is required");
		}

		if ($companyUuid)
		{
			self::checkAccess(['humanresources.hcmlink'], $restServer);
		}

		$language = self::getLanguage($query);
		$limit = self::getIntParameter($query, 'limit', self::LIMIT, minValue: 1, maxValue: self::LIMIT_MAX);
		$offset = self::getIntParameter($query, 'offset', 0, minValue: 0);

		$result = [];
		try
		{
			$providerVisibilityService = Container::instance()->getProviderVisibilityService();
			$myCompanyService = Container::instance()->getCrmMyCompanyService();
			[$myCompanies, $myCompany] = self::getMyCompany($companyUuid, $companyCrmId, $myCompanyService);
			if (!$myCompany)
			{
				throw new ObjectNotFoundException("Company was not found.");
			}
			if (empty($myCompany->taxId))
			{
				throw new RestException(
					'Unable to access company requisites.'
					. ' Check that the user has CRM permissions and the company has a tax ID configured.',
					'BAD_REQUEST',
				);
			}
			$registeredCompaniesOperation = new GetRegisteredCompanies(
				myCompanies: $myCompanies,
				forDocumentInitiatedByType: InitiatedByType::COMPANY,
			);
			$registeredCompaniesOperationResult = $registeredCompaniesOperation->launch();

			if (!$registeredCompaniesOperationResult->isSuccess())
			{
				throw self::createSigningServiceRefusal($registeredCompaniesOperationResult);
			}

			$registeredCompanies = $registeredCompaniesOperation->getResultData();
			$registeredByTaxId = $registeredCompanies[$myCompany->taxId] ?? [];
			$providers = $registeredByTaxId['providers'] ?? null;

			if (is_array($providers))
			{
				$autoregisterProvidersResult = self::autoregisterProviders($providers, $myCompany);

				$eligibleProviderCount = 0;
				foreach ($providers as $provider)
				{
					if ($providerVisibilityService->isProviderHidden($provider['code']))
					{
						continue;
					}

					if ($eligibleProviderCount < $offset)
					{
						$eligibleProviderCount += 1;
						continue;
					}
					if (($eligibleProviderCount - $offset) >= $limit)
					{
						break;
					}

					$providerCode = $provider['code'] ?? null;
					$providerName = ProviderCode::getProviderName($providerCode, $language);
					if (!empty($provider['name']))
					{
						$providerName .= ' - ' . $provider['name'];
					}

					$date = null;
					if (is_numeric($provider['date'] ?? null))
					{
						$date = Main\Type\DateTime::createFromTimestamp($provider['date']);
					}

					$expires = null;
					if (is_numeric($provider['expires'] ?? null))
					{
						$expires = Main\Type\DateTime::createFromTimestamp($provider['expires']);
						$daysLeft = floor(((int)$provider['expires'] - time()) / 86400);
						// Skip expired providers
						if ($daysLeft < 1)
						{
							continue;
						}
					}

					$result[] = [
						'code' => $provider['code'],
						'uid' => $provider['uid'],
						'name' => $providerName,
						'date' => $date?->format(\DateTimeInterface::ATOM),
						'expires' => $expires?->format(\DateTimeInterface::ATOM),
					];

					$eligibleProviderCount += 1;
				}

				// A refusal of the signing service stops the call only when it left nothing to answer
				// with: the demo company of the onboarding is refused ses-ru and keeps ses-ru-express.
				if ($eligibleProviderCount === 0 && !$autoregisterProvidersResult->isSuccess())
				{
					throw self::createSigningServiceRefusal($autoregisterProvidersResult);
				}
			}
		}
		catch (RestException $refusal)
		{
			// Rebuilding it would read the code by getCode(), which answers 0 for a code named as a
			// string, and the caller would lose what tells the causes of the refusal apart.
			throw $refusal;
		}
		catch (\Exception $error)
		{
			throw new RestException($error->getMessage(), $error->getCode());
		}

		return $result;
	}

	/**
	 * The value names the folder a provider name is read from, so a language outside the delivery is
	 * answered in English instead of reaching the path of the file to include.
	 *
	 * @throws RestException
	 */
	private static function getLanguage(array $query): string
	{
		$language = $query['language'] ?? self::DEFAULT_LANGUAGE;
		if (!is_string($language))
		{
			throw new RestException("Parameter 'language' must be a string", 'BAD_REQUEST');
		}

		return Translation::isDefaultTranslationLang($language) ? $language : self::DEFAULT_LANGUAGE;
	}

	/**
	 * filter_var() answers a value that is not a scalar with false instead of the default of the
	 * option, and an empty answer would come after the providers are registered in the signing service.
	 *
	 * @throws RestException
	 */
	private static function getIntParameter(
		array $query,
		string $name,
		int $defaultValue,
		int $minValue,
		?int $maxValue = null,
	): int
	{
		$value = $query[$name] ?? $defaultValue;
		if (!is_scalar($value))
		{
			throw new RestException("Parameter '{$name}' must be an integer", 'BAD_REQUEST');
		}

		$options = ['min_range' => $minValue, 'default' => $defaultValue];
		if ($maxValue !== null)
		{
			$options['max_range'] = $maxValue;
		}

		return filter_var($value, FILTER_VALIDATE_INT, ['options' => $options]);
	}

	/**
	 * The value names a company the method then registers with the providers in the signing service, so
	 * a value that is not a string is refused here instead of reaching that registration as the word
	 * Array.
	 *
	 * @throws RestException
	 */
	private static function getStringParameter(array $query, string $name): string
	{
		$value = $query[$name] ?? '';
		if (!is_scalar($value))
		{
			throw new RestException("Parameter '{$name}' must be a string", 'BAD_REQUEST');
		}

		return (string)$value;
	}

	/**
	 * The code the signing service named is what tells a company that will never register - an unknown
	 * tax id, answered with B2E_COMPANY_NAME_NOT_FOUND - from a service that is out of reach, so the
	 * refusal leaves with that code instead of a line of our own.
	 */
	private static function createSigningServiceRefusal(Main\Result $result): RestException
	{
		$codes = array_filter(array_map(
			static fn(Main\Error $error): string => (string)$error->getCode(),
			$result->getErrors(),
		));

		return new RestException(
			implode('; ', $result->getErrorMessages()),
			(string)(reset($codes) ?: 'INTERNAL_ERROR'),
		);
	}

	/**
	 * @return array{0: MyCompanyCollection, 1: ?MyCompany}
	 */
	private static function getMyCompany(
		string $companyUuid,
		int $companyCrmId,
		MyCompanyService $myCompanyService,
	): array
	{
		if ($companyUuid)
		{
			if (!Loader::includeModule('humanresources'))
			{
				return [new MyCompanyCollection(), null];
			}

			$company = Container::instance()->getHcmLinkService()->getCompanyByUniqueId($companyUuid);
			if ($company === null)
			{
				return [new MyCompanyCollection(), null];
			}

			$myCompanies = $myCompanyService->listWithTaxIds(inIds: [$company->myCompanyId], checkRequisitePermissions: true);
			$myCompany = $myCompanies->toArray()[0] ?? null;

			return [$myCompanies, $myCompany];
		}

		$myCompanies = $myCompanyService->listWithTaxIds(inIds: [$companyCrmId], checkRequisitePermissions: true);
		$myCompany = $myCompanies->toArray()[0] ?? null;

		return [$myCompanies, $myCompany];
	}

	/**
	 * Registers the virtual providers of the company in the signing service, takes the ones it refused
	 * out of the list and answers with their refusals. The service declares providers it will not
	 * always register - for the demo company of the onboarding it declares ses-ru, whose name it then
	 * looks up in the state register and does not find - so one refusal must not take down the links
	 * the company does have.
	 *
	 * @param array $providersList providers of the company; the refused ones are taken out
	 * @param MyCompany $myCompany
	 * @return Main\Result refusals of the signing service, each with the code it named
	 */
	protected static function autoregisterProviders(array &$providersList, MyCompany $myCompany): Main\Result
	{
		$result = new Main\Result();
		$registeredProviders = [];

		foreach ($providersList as $provider)
		{
			if (!($provider['virtual'] ?? false) || !($provider['autoRegister'] ?? false))
			{
				$registeredProviders[] = $provider;
				continue;
			}

			$registrationResult = Container::instance()->getApiService()->post('v1/b2e.company.registerByClient', [
				'taxId' => $myCompany->taxId,
				'providerCode' => $provider['code'] ?? null,
				'providerData' => [
					'providerUid' => '',
					'companyName' => $myCompany->name,
				],
			]);

			if (!$registrationResult->isSuccess())
			{
				$result->addErrors($registrationResult->getErrors());
				continue;
			}

			if ($id = $registrationResult->getData()['id'] ?? null)
			{
				$provider['uid'] = $id;
			}

			$registeredProviders[] = $provider;
		}

		$providersList = $registeredProviders;

		return $result;
	}

	/**
	 * @throws AccessException
	 */
	private static function checkAuth(CRestServer $restServer): void
	{
		global $USER;

		if (!$USER->isAuthorized())
		{
			throw new AccessException("User authorization required");
		}

		if (!in_array($restServer->getAuthType(), self::ALLOWED_AUTH_TYPES, true))
		{
			throw new AuthTypeException('Application or incoming webhook context required');
		}

		if (!Storage::instance()->isB2eAvailable())
		{
			throw new AccessException();
		}
	}

	protected static function checkAccess(array $moduleIds, CRestServer $restServer): void
	{
		$scopes = $restServer->getAuthScope();
		foreach ($moduleIds as $moduleId)
		{
			if (!in_array($moduleId, $scopes, true))
			{
				throw new AccessException();
			}
		}
	}

	protected static function checkAccessToActions(array $actions): void
	{
		$accessController = (new AccessController(CurrentUser::get()->getId()));
		foreach ($actions as $action)
		{
			if ($accessController->check($action) !== true)
			{
				throw new AccessException();
			}
		}
	}
}
