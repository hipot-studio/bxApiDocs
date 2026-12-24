<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\UI;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\Web\Json;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Buttons\JsCode;

/**
 * The toolbar button "Consultation" that opens the partner consultation form of ui. The caller includes ui.
 */
final class ConsultationButtonFactory
{
	public const EXTENSION = 'ui.feedback.partnerform';

	/**
	 * @param array{id: string, preserveBusiness?: true, presets: array{source: string, business?: string}} $config
	 *   {@see \Bitrix\Bizproc\Internal\Service\Consultation\ConsultationFormConfigProvider::getConfig()}
	 */
	public function create(array $config): Button
	{
		Extension::load(self::EXTENSION);

		return new Button([
			'text' => Loc::getMessage('BIZPROC_CONSULTATION_BUTTON_TEXT'),
			'color' => Color::LIGHT_BORDER,
			'dataset' => [
				'testid' => $config['id'],
			],
			'click' => new JsCode('BX.UI.Feedback.PartnerForm.show(' . Json::encode($config) . ');'),
		]);
	}
}
