<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Dto;

use Bitrix\Mobile\Dto\Dto;

/**
 * Request filter of the mobile project list (StatefulList screen).
 *
 * searchString/presetId carry the search bar of the preset client, tmpFields carries the
 * field values of the unified filter client in the web Options format (date fields use the
 * _datesel/_from/_to suffixes, the search string is materialized as the FIND field). Both
 * shapes are accepted unconditionally: which one arrives depends on the client build, not
 * on the portal feature flag. counterFilterId is a mechanism of its own and comes with both.
 */
final class ProjectV2RequestFilter extends Dto
{
	public string $searchString = '';
	public string $presetId = '';
	public string $counterFilterId = '';
	public array $tmpFields = [];
}
