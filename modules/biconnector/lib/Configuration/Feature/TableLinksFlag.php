<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Configuration\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The rollout switch of the links between table rows. Off by default.
 *
 * Asked through Configuration\Feature::isTableLinksEnabled() only: the links ride on the rules on rows, and that
 * conjunction lives there. Turned on after the rules on rows are released and never turned off.
 */
final class TableLinksFlag extends AbstractFlag
{
}
