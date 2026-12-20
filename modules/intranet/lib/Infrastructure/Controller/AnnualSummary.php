<?php

namespace Bitrix\Intranet\Infrastructure\Controller;

use Bitrix\Intranet\ActionFilter\UserType;
use Bitrix\Intranet\CurrentUser;
use Bitrix\Intranet\Exception\AnnualSummaryNotReadyException;
use Bitrix\Intranet\Public\Provider\AnnualSummary\CardsProvider;
use Bitrix\Intranet\Public\Service\AnnualSummary\CardSharing;
use Bitrix\Intranet\Public\Service\AnnualSummary\Visibility;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;

class AnnualSummary extends Controller
{
	protected function getDefaultPreFilters()
	{
		return [
			...parent::getDefaultPreFilters(),
			new UserType(['employee' , 'extranet']),
		];
	}

	public function getLinkAction(string $signedUserId, string $signedType): array
	{
		return [
			'link' => (new CardSharing())->publish(
				(int)CurrentUser::get()->getId(),
				$signedUserId,
				$signedType,
				LANGUAGE_ID,
			),
		];
	}

	/**
	 * @ajaxAction intranet.v2.AnnualSummary.load
	 */
	public function loadAction(): array
	{
		try
		{
			return CardsProvider::getSignedCards((int)CurrentUser::get()->getId(), requireReady: true);
		}
		catch (AnnualSummaryNotReadyException $exception)
		{
			$this->addError(new Error($exception->getMessage(), 'ANNUAL_SUMMARY_NOT_READY'));

			return [];
		}
	}

	/**
	 * @ajaxAction intranet.v2.AnnualSummary.feature
	 * @throws \Exception
	 */
	public function featureAction(string $signedUserId, string $signedType): array
	{
		return (new CardSharing())->getForUser((int)CurrentUser::get()->getId(), $signedUserId, $signedType)->toArray();
	}

	/**
	 * @ajaxAction intranet.v2.AnnualSummary.canFirstShow
	 * @throws \Exception
	 */
	public function canFirstShowAction(): bool
	{
		if (!CurrentUser::get()->getId())
		{
			return false;
		}

		return (new Visibility(CurrentUser::get()->getId()))->canForceShow();
	}

	/**
	 * @ajaxAction intranet.v2.AnnualSummary.canShow
	 */
	public function canShowAction(): bool
	{
		if (!CurrentUser::get()->getId())
		{
			return false;
		}

		return (new Visibility(CurrentUser::get()->getId()))->canShow();
	}

	/**
	 * @ajaxAction intranet.v2.AnnualSummary.markShow
	 * @return bool
	 */
	public function markShowAction(): bool
	{
		return \CUserOptions::SetOption('intranet', 'annual_summary_last_show', time());
	}

	/**
	 * @ajaxAction intranet.v2.AnnualSummary.getFeatureByCode
	 * @return array
	 */
	public function getFeatureByCodeAction(string $code): array
	{
		return (new CardSharing())->resolveShortCode($code);
	}
}
