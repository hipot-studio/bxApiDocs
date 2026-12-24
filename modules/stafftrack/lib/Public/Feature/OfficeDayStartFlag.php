<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The start of the work day from the office: the automatic start by the zone of the own office and the ban of the
 * start outside the offices of the portal, both under one flag. The offices themselves are asked by the admission of
 * the feature and not required here: a requirement would switch the flag off as a whole, and the tariff of the
 * offices locks the settings rather than hiding them.
 */
final class OfficeDayStartFlag extends AbstractFlag
{
}
