<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard;

use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * Arguments of biconnector.builder.dashboard.update, named as update_dashboard_metadata names them.
 * There is no confirmation step: a published dashboard is refused instead.
 */
final class UpdateDashboardRequest extends Request
{
	#[PositiveNumber]
	public int $dashboardId;

	/** New title of the dashboard; omitted keeps the current one, blank is refused. */
	public ?string $name = null;

	/** New description, as in the "About the report" form; an empty string clears it, omitted keeps it. */
	public ?string $description = null;
}
