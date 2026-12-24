<?php

declare(strict_types=1);

namespace Bitrix\Market\Controller;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Market\Controller\ActionFilter\UninstallFormAccess;
use Bitrix\Market\Internal\Services\AiSearch\Visitor;
use Bitrix\Market\Internal\Services\UninstallForm\RemovalEventSender;
use Bitrix\Market\Internal\Services\UninstallForm\SimilarAppsProvider;

class UninstallForm extends Controller
{
	public function getSimilarAppsAction(SimilarAppsProvider $provider, string $appCode): AjaxJson
	{
		return AjaxJson::createSuccess(['items' => $provider->getSimilar($appCode)]);
	}

	public function sendSimilarBlockShownAction(
		RemovalEventSender $sender,
		string $seedAppCode,
		array $shownAppCodes,
	): AjaxJson
	{
		$sender->sendSimilarBlockShown($seedAppCode, $shownAppCodes, Visitor::createCurrent());

		return AjaxJson::createSuccess();
	}

	public function sendSimilarAppClickedAction(
		RemovalEventSender $sender,
		string $seedAppCode,
		string $appCode,
		int $position,
	): AjaxJson
	{
		$sender->sendSimilarAppClicked($seedAppCode, $appCode, $position, Visitor::createCurrent());

		return AjaxJson::createSuccess();
	}

	protected function getDefaultPreFilters(): array
	{
		$defaultPreFilters = parent::getDefaultPreFilters();
		$defaultPreFilters[] = new ActionFilter\Scope(ActionFilter\Scope::NOT_REST);
		$defaultPreFilters[] = new UninstallFormAccess();

		return $defaultPreFilters;
	}
}
