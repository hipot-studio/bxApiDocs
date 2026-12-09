<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Consultation;

final class ConsultationFormConfigProvider
{
	/**
	 * Returns the config of the partner consultation form for BX.UI.Feedback.PartnerForm.show.
	 * The form of the zone and language and the server presets, business included, are chosen by ui.
	 *
	 * @return array{id: string, presets: array{source: string}}
	 */
	public function getConfig(ConsultationSource $source): array
	{
		return [
			'id' => $source->getFormId(),
			'presets' => [
				'source' => $source->value,
			],
		];
	}
}
