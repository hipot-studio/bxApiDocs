<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3;

use Bitrix\Main\Engine\Action;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Translation;
use Bitrix\Main\UserTable;
use Bitrix\Rest\APAuth;
use Bitrix\Rest\OAuth;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Sign\Rest\V3\Attribute\NoBatch;
use Bitrix\Sign\Rest\V3\Attribute\RequiresKeyScope;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Service\B2e\LegalInfo\CollabGuestChecker;

/**
 * Base controller of the sign REST v3 methods.
 *
 * Admission is decided in processBeforeAction(): the core runs it before the action filters, the
 * idempotency filter included, so a replayed call is admitted anew. The class lies outside the
 * controller namespace the REST v3 schema scans, so it never becomes a method itself.
 */
abstract class SignRestController extends RestController
{
	private const ALLOWED_AUTH_TYPES = [OAuth\Auth::AUTH_TYPE, APAuth\Auth::AUTH_TYPE];
	private const BATCH_METHOD = 'batch';
	private const FALLBACK_RESPONSE_LANGUAGE = 'en';

	final protected function processBeforeAction(Action $action): bool
	{
		$actionName = $action->getName();
		$server = $this->getServer();

		if ($server === null || !in_array($server->getAuthType(), self::ALLOWED_AUTH_TYPES, true))
		{
			throw SignRestException::fromCode(ErrorCode::AuthTypeNotAllowed);
		}

		$actionMethod = new \ReflectionMethod($this, $this->generateActionMethodName($actionName));

		$grantedScopes = $server->getAuthScope();
		foreach ($this->getRequiredKeyScopes($actionMethod) as $scope)
		{
			if (!in_array($scope, $grantedScopes, true))
			{
				throw SignRestException::fromCode(
					ErrorCode::ScopeRequired,
					messageReplacement: ['#SCOPE#' => $scope],
				);
			}
		}

		if ($server->getMethod() === self::BATCH_METHOD && $actionMethod->getAttributes(NoBatch::class) !== [])
		{
			throw SignRestException::fromCode(ErrorCode::BatchNotSupported);
		}

		$this->checkAvailability();
		$this->checkActionRights($actionName);

		return parent::processBeforeAction($action);
	}

	public function getResponseLanguage(): string
	{
		$language = parent::getResponseLanguage();

		return Translation::isDefaultTranslationLang($language) ? $language : self::FALLBACK_RESPONSE_LANGUAGE;
	}

	/**
	 * Refuses the call when the feature behind the controller is off on the portal.
	 * A refusal is thrown as SignRestException.
	 */
	protected function checkAvailability(): void
	{
	}

	/**
	 * Refuses the call when the key owner lacks the global rights the action needs.
	 * A refusal is thrown as SignRestException.
	 *
	 * Refuses every action unless the heir overrides it: a key with the scope of the path reaches any
	 * method under it, so an action nobody checks the rights of must stay closed.
	 */
	protected function checkActionRights(string $action): void
	{
		throw SignRestException::fromCode(ErrorCode::B2eAccessDenied);
	}

	/**
	 * An active intranet caller, excluding service accounts and collab guests.
	 * An empty EXTERNAL_AUTH_ID is not required: an employee signed in through LDAP carries a mark there too.
	 */
	final protected function isPerson(int $userId): bool
	{
		if ($userId < 1)
		{
			return false;
		}

		$row = UserTable::query()
			->setSelect(['ID'])
			->where('ID', $userId)
			->where('REAL_USER', 'expr', true)
			->where('ACTIVE', 'Y')
			->setLimit(1)
			->fetch()
		;

		if (!is_array($row) || !Loader::includeModule('intranet') || !Loader::includeModule('humanresources'))
		{
			return false;
		}

		return !(new CollabGuestChecker())->isGuest($userId)
			&& (new \Bitrix\Intranet\Entity\User($userId))->isIntranet();
	}

	/**
	 * @return list<string>
	 */
	private function getRequiredKeyScopes(\ReflectionMethod $actionMethod): array
	{
		$attributes = [];
		for ($class = new \ReflectionClass($this); $class !== false; $class = $class->getParentClass())
		{
			array_push($attributes, ...$class->getAttributes(RequiresKeyScope::class));
		}
		array_push($attributes, ...$actionMethod->getAttributes(RequiresKeyScope::class));

		$scopes = array_map(
			static fn(\ReflectionAttribute $attribute): string => $attribute->newInstance()->scope,
			$attributes,
		);

		return array_values(array_unique($scopes));
	}
}
