<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Feature;

use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;

/**
 * State of the system field settings for the editor of an item, as the client reads it.
 *
 * The key travels in the settings of the editor next to `mainCanHandleUfTooltips` and carries the state
 * of the switch only: access codes, texts of descriptions and languages stay on the server.
 *
 * Only the switch of the descriptions is here, because only it is read by a client. The item of the
 * availability decides by the descriptor of the field instead ({@see
 * \Bitrix\Crm\Service\EditorAdapter::prepareEntityFieldAvailabilityConfigs()}): a switched off
 * feature sends no projection, and a descriptor without one draws no item. A second flag next to this
 * one would be a name nobody asks for.
 *
 * @internal
 */
class EditorSettingsFeatureFlags
{
	public function getFlags(): array
	{
		// Not taken from the locator: an instance from there lives until the end of the process, and a
		// test walking the states of the switches would get its first memoized answer.
		$feature = new SystemFieldFeature();

		return [
			'crmSystemFieldDescriptionEnabled' => $feature->isDescriptionEnabled(),
		];
	}
}
