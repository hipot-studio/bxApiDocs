<?php

namespace Bitrix\Market\Controller;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Market\Application\Installed;
use Bitrix\Market\Application\InstalledListAccess;
use Bitrix\Market\Internal\Config\Feature\UninstallFormFlag;
use Bitrix\Market\Internal\Services\AiSearch\SearchTelemetryTracker;
use Bitrix\Market\Internal\Services\AiSearch\Visitor;
use Bitrix\Market\Internal\Services\UninstallForm\RemovalReasonStorage;
use Bitrix\Market\Public\Command\ReviewSupport\SendReviewToSupportCommand;
use Bitrix\Market\Public\Provider\ReviewSupportProvider;
use Bitrix\Market\Rest\Actions;
use Bitrix\Market\Rest\Transport;
use Bitrix\Rest\AppTable;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Market\Link;
use Bitrix\Rest\Engine\Access;
use Bitrix\Rest\Marketplace\Client;
use Bitrix\Rest\Public\Command\Application\AppInstallRequest\CreateAppInstallRequestCommand;

class Application extends Controller
{
	public function getContextAction(string $from = ''): array
	{
		$landingCode = '';
		if (Loader::includeModule('rest')) {
			$landingCode = Access::getHelperCode(Access::ACTION_BUY);
		}

		return [
			'linkInstall' => Link::getInstallPage('', null, null, null, $from),
			'subscriptionLinkBuy' => Link::getSubscriptionBuy($from),
			'subscriptionBuyLandingCode' => $landingCode,
		];
	}

	public function installAction(
		string $code,
		int $version = 0,
		string $checkHash = null,
		string $installHash = null,
		$from = null,
		bool $createSystemUser = false,
		string $searchContext = '',
		?SearchTelemetryTracker $searchTelemetryTracker = null,
	): array
	{
		if (!Loader::includeModule('rest')) {
			return [
				'error' => 'ERROR_LOADS_MODULE_REST',
				'errorDescription' => Loc::getMessage('MARKET_ERROR_LOADS_MODULE_REST'),
			];
		}

		$installResult = \Bitrix\Rest\Marketplace\Application::install(
			$code,
			$version,
			$checkHash,
			$installHash,
			$from,
			$createSystemUser,
		);
		if (isset($installResult['success']) && $installResult['success']) {
			Client::getNumUpdates();
		}

		$searchTelemetryTracker ??= ServiceLocator::getInstance()->get(SearchTelemetryTracker::class);
		$searchTelemetryTracker->trackInstallCompleted($code, $installResult, $searchContext);

		return $installResult;
	}

	public function uninstallAction(
		string $code,
		string $clean = 'N',
		string $from = null,
		string $reasonCode = '',
		string $reasonText = '',
	): array
	{
		if (!Loader::includeModule('rest')) {
			return [
				'error' => 'ERROR_LOADS_MODULE_REST',
				'errorDescription' => Loc::getMessage('MARKET_ERROR_LOADS_MODULE_REST'),
			];
		}

		if (
			Feature::isEnabled(UninstallFormFlag::class)
			&& InstalledListAccess::isAdmin()
		)
		{
			try
			{
				(new RemovalReasonStorage())->keep($code, $reasonCode, $reasonText, Visitor::createCurrent());
			}
			catch (\Throwable)
			{
			}
		}

		return \Bitrix\Rest\Marketplace\Application::uninstall($code, ($clean === 'Y'), $from);
	}

	public function reinstallAction(int $id): array
	{
		if (!Loader::includeModule('rest')) {
			return [
				'error' => 'ERROR_LOADS_MODULE_REST',
				'errorDescription' => Loc::getMessage('MARKET_ERROR_LOADS_MODULE_REST'),
			];
		}

		return \Bitrix\Rest\Marketplace\Application::reinstall($id);
	}

	public function setRightsAction(string $appCode, array $rights = []): array
	{
		$result = [
			'error' => 'ERROR_LOADS_MODULE_REST',
			'errorDescription' => Loc::getMessage('MARKET_ERROR_LOADS_MODULE_REST'),
		];

		if (Loader::includeModule('rest')) {
			$app = AppTable::getByClientId($appCode);
			if ($app['ID'] > 0) {
				$result = \Bitrix\Rest\Marketplace\Application::setRights((int)$app['ID'], $rights);
			}
		}

		return $result;
	}

	public function getRightsAction(string $appCode)
	{
		$result = [
			'error' => 'ERROR_LOADS_MODULE_REST',
			'errorDescription' => Loc::getMessage('MARKET_ERROR_LOADS_MODULE_REST'),
		];

		if (Loader::includeModule('rest')) {
			$app = AppTable::getByClientId($appCode);
			if ($app['ID'] > 0) {
				$result = \Bitrix\Rest\Marketplace\Application::getRights((int)$app['ID']);
			}
		}

		return $result;
	}

	public function reviewSupportAvailabilityAction(
		string $appCode, $currentRating,
	): AjaxJson
	{
		$result = (new ReviewSupportProvider())->getAvailabilityForReview(
			(int)CurrentUser::get()->getId(), $appCode, $currentRating,
		);

		return AjaxJson::createSuccess($result->getData());
	}

	public function executeReviewSupportAction(
		string $appCode, $currentRating, string $reviewText,
	): AjaxJson
	{
		$result = (new SendReviewToSupportCommand(
			(int)CurrentUser::get()->getId(), $appCode, $currentRating, $reviewText,
		))->run();

		return AjaxJson::createSuccess($result->getData());
	}

	public function addReviewAction(string $appCode, string $reviewText, int $currentRating, string $isSite): AjaxJson
	{
		if ($isSite != 'Y' && empty(Installed::getByCode($appCode))) {
			return AjaxJson::createError();
		}

		$response = Transport::instance()->call(
			Actions::METHOD_ADD_REVIEW,
			$this->getReviewFields($appCode, $reviewText, $currentRating),
		);

		return AjaxJson::createSuccess([
			'success' => $response['SUCCESS'] === 'Y' ? 'Y' : 'N',
			'can_review' => $response['CAN_REVIEW'] === 'Y' ? 'Y' : 'N',
			'review_info' => $response['REVIEW_INFO'] ?? [],
			'rating' => $response['RATING'] ?? [],
			'error' => (array)($response['ERROR'] ?? []),
		]);
	}

	public function editReviewAction(int $reviewId, string $appCode, string $reviewText, int $currentRating, string $isSite): AjaxJson
	{
		if ($isSite != 'Y' && empty(Installed::getByCode($appCode))) {
			return AjaxJson::createError();
		}

		$fields = $this->getReviewFields($appCode, $reviewText, $currentRating);
		$fields['review_id'] = $reviewId;

		$response = Transport::instance()->call(
			Actions::METHOD_EDIT_REVIEW,
			$fields,
		);

		return AjaxJson::createSuccess([
			'success' => $response['SUCCESS'] === 'Y' ? 'Y' : 'N',
			'review_info' => $response['REVIEW_INFO'] ?? [],
			'error' => (array)($response['ERROR'] ?? []),
		]);
	}

	private function getReviewFields(string $appCode, string $reviewText, int $currentRating): array
	{
		global $USER;

		$userName = $USER->GetFirstName() . ' ' . mb_substr($USER->GetLastName(), 0, 1) . '.';
		$fields = [
			'app_code' => $appCode,
			'rating' => $currentRating,
			'user_id' => $USER->GetID(),
			'user_name_hash' => md5($userName),
			'text_hash' => md5($reviewText),
		];

		if (function_exists('bx_sign')) {
			$fields['hash'] = bx_sign(md5(implode('|', $fields)));
		}

		$fields['user_name'] = $userName;
		$fields['user_email'] = $USER->GetEmail();
		$fields['text'] = $reviewText;

		return $fields;
	}

	public function requestInstallAction(string $code, ?string $version = null, ?string $checkHash = null, ?string $installHash = null): AjaxJson
	{
		if (!Loader::includeModule('rest'))
		{
			$this->addError(new Error(
				Loc::getMessage('MARKET_ERROR_LOADS_MODULE_REST'),
				'ERROR_LOADS_MODULE_REST',
			));

			return AjaxJson::createError($this->errorCollection);
		}

		$normalizedVersion = ($version !== null && $version !== '') ? $version : '1';

		$userId = (int)CurrentUser::get()->getId();
		$command = new CreateAppInstallRequestCommand($code, $normalizedVersion, $userId, $checkHash, $installHash);
		$result = $command->run();

		if (!$result->isSuccess())
		{
			return AjaxJson::createError($result->getErrorCollection());
		}

		return AjaxJson::createSuccess();
	}

	public function configureActions(): array
	{
		$actions = parent::configureActions();
		foreach (['reviewSupportAvailability', 'executeReviewSupport'] as $action)
		{
			$actions[$action] = [
				'-prefilters' => [ActionFilter\HttpMethod::class],
				'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
			];
		}

		return $actions;
	}

	protected function getDefaultPreFilters(): array
	{
		$defaultPreFilters = parent::getDefaultPreFilters();
		$defaultPreFilters[] = new ActionFilter\Scope(ActionFilter\Scope::NOT_REST);

		return $defaultPreFilters;
	}
}
