<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Consultation;

use Bitrix\Bitrix24\Public\Provider\Qualification\CompanyIndustryProvider;
use Bitrix\Main\Loader;
use Bitrix\UI\Form\FeedbackForm;
use Throwable;

final class ConsultationFormConfigProvider
{
	/**
	 * Returns the config of the partner consultation form for BX.UI.Feedback.PartnerForm.show.
	 * The form of the zone and language and the remaining server presets are chosen by ui.
	 *
	 * @return array{id: string, preserveBusiness?: true, presets: array{source: string, business?: string}}
	 */
	public function getConfig(ConsultationSource $source): array
	{
		if (!Loader::includeModule('ui') || !method_exists(FeedbackForm::class, 'setPreserveBusiness'))
		{
			return [
				'id' => $source->getFormId(),
				'presets' => ['source' => $source->value],
			];
		}

		return [
			'id' => $source->getFormId(),
			'preserveBusiness' => true,
			'presets' => [
				'source' => $source->value,
				'business' => $this->getBusiness(),
			],
		];
	}

	private function getBusiness(): string
	{
		try
		{
			if (!Loader::includeModule('bitrix24') || !class_exists(CompanyIndustryProvider::class))
			{
				return '';
			}

			$provider = new CompanyIndustryProvider();
			if (!is_callable([$provider, 'getTitle']))
			{
				return '';
			}

			$title = $provider->getTitle();

			return is_string($title) ? $title : '';
		}
		catch (Throwable)
		{
			return '';
		}
	}
}
