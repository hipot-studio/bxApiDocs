<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Dto;

use Bitrix\Mobile\Dto\Dto;

/**
 * Field values of the mobile task list filter.
 *
 * tmpFields carries a map of web filter field code => value in the web Options
 * format: date fields use the _datesel/_from/_to suffixes, number fields use
 * _numsel/_from/_to. The full-text search string is materialized as the FIND
 * field. currentFilterId is the id of the saved filter the client currently
 * shows; the server materializes the resolved tmpFields into the shared
 * tmp_filter slot regardless of it.
 */
final class TaskFilterValues extends Dto
{
	public array $tmpFields = [];
	public string $search = '';
	public string $currentFilterId = '';
}
